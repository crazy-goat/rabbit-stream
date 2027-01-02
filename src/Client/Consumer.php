<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Client;

use Closure;
use CrazyGoat\RabbitStream\Contract\ConsumerInterface;
use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Internal\ConsumerSubscription;
use CrazyGoat\RabbitStream\Internal\ResponseListeners;
use CrazyGoat\RabbitStream\Request\CreditRequestV1;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\Request\UnsubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\ConsumerUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\CreditResponseV1;
use CrazyGoat\RabbitStream\Response\MetadataUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;
use CrazyGoat\RabbitStream\Response\SubscribeResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Util\ReferenceLength;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Consumes messages from a stream subscription.
 *
 * Chunk-vs-message semantics: the server delivers whole chunks (one Deliver
 * frame = one chunk, atomic on the wire, containing anywhere from 1 to
 * thousands of messages) and its credit system is chunk-granular — 1 credit
 * grants exactly 1 future chunk delivery. `maxBufferSize`, by contrast, is a
 * MESSAGE bound: the target ceiling on unread messages held in memory. Because
 * a delivered chunk is never split or dropped (at-least-once delivery, no
 * message is ever discarded once it arrives), the buffer can transiently hold
 * more than `maxBufferSize` messages: no new credit is granted once the buffer
 * is full, but every chunk already granted (in flight) still arrives in full,
 * so the overshoot is bounded by the chunks in flight — at most `creditsInFlight`
 * chunks, each granted while it was within the target in force at grant time
 * (≤ `MAX_CREDIT`) — not by a single chunk. What `maxBufferSize` actually
 * controls is credit: once the unread count reaches or exceeds it, no further
 * credit is granted, so the server stops delivering new chunks until the buffer
 * drains back below the limit. Credits withheld this way are remembered
 * (`pendingCredits`, itself a chunk-granular counter) and granted back once
 * the unread count drops below `maxBufferSize`: that threshold is a single gate,
 * not a per-credit headroom calculation. At that point all pending credits are
 * sent in one go, up to `creditTarget - creditsInFlight` and `MAX_CREDIT`, as
 * the application drains the buffer via read()/readOne(). Outstanding (in-flight,
 * i.e. sent-but-not-yet-consumed) credit is bounded by the adaptive `creditTarget`
 * only at the moment each chunk's credit is granted: `observeChunkSize()` may
 * later shrink `creditTarget` below `creditsInFlight` (a larger chunk raises the
 * average and lowers the target), and granted credit is not revocable, so
 * in-flight can transiently exceed the current target (it stays ≤ `MAX_CREDIT`).
 * `initialCredit` is the floor of the target.
 */
class Consumer implements ConsumerInterface
{
    /**
     * Largest credit value that is safe to put in a Credit frame. The protocol
     * specifies the field as `int16`: values above 32767 become negative, so
     * the subscription's credit goes below zero and it silently stops delivering.
     * Subscribe's initial credit does not have this problem, but the same cap
     * is applied everywhere for one consistent limit.
     */
    public const MAX_CREDIT = CreditRequestV1::MAX_CREDIT;

    /**
     * Default adaptive credit window: keep roughly this many bytes of chunks in
     * flight, converted to a chunk count using the observed chunk size (#500).
     */
    public const DEFAULT_CREDIT_WINDOW_BYTES = 8 * 1024 * 1024;

    /**
     * Default message-granular back-pressure ceiling: the target number of
     * unread messages held in the client-side buffer before new credit is
     * withheld (see the constructor and `maxBufferSize`).
     */
    public const DEFAULT_MAX_BUFFER_SIZE = 1000;

    /** @var Message[] */
    private array $buffer = [];
    private int $bufferHead = 0;
    private int $unreadCount = 0;
    private int $messagesProcessed = 0;
    private int $lastOffset = 0;
    private ?int $deliveryOffsetFilter = null;
    private bool $hasProcessedMessage = false;

    /** CommittedChunkId of the last chunk delivered to the current subscription. */
    private ?int $committedChunkId = null;

    /** Credit units (1 unit = 1 chunk) withheld because the buffer had no room when a chunk arrived. */
    private int $pendingCredits = 0;

    private ?ProtocolException $creditError = null;

    /**
     * A credit or auto-commit write that failed after messages were taken from the
     * buffer (#1298). The messages are returned first, and the next call throws it.
     */
    private ?Throwable $writeError = null;

    /**
     * True from the moment a Subscribe of this consumer is sent until its
     * SubscribeResponse is read from the socket (#1270). A chunk seen in this window
     * belongs to an earlier subscription with the same id. The broker answers a
     * Credit sent for an earlier consumer that used this id before that consumer's
     * Subscribe, so a credit error seen in this window is stale too (#885).
     */
    private bool $awaitingSubscribeResponse = false;

    /** Credit units (1 unit = 1 chunk) already sent to the server but not yet consumed by a delivered chunk. */
    private int $creditsInFlight = 0;

    /**
     * Chunks the consumer currently wants in flight. Starts at initialCredit and,
     * when creditWindowBytes > 0, follows creditWindowBytes / observed chunk size
     * (never below initialCredit, never above MAX_CREDIT).
     */
    private int $creditTarget;

    /** Exponential moving average of delivered chunk sizes in bytes (0 until the first chunk). */
    private float $avgChunkBytes = 0.0;

    /**
     * Whether this consumer is currently allowed to receive messages. Always
     * true for a non-single-active-consumer subscription. A single active
     * consumer subscription starts as inactive and flips per the broker's
     * ConsumerUpdate query (see subscribe()).
     */
    private bool $active;

    private ?Closure $consumerUpdateCallback = null;

    /**
     * Subscription lifecycle state (lost/recreated flags,
     * re-subscribe back-off, stream-recreate probe): see
     * {@see ConsumerSubscription}.
     */
    private readonly ConsumerSubscription $subscription;

    /** Called with the subscription id once close() has run, so the owning Connection can reclaim it (#388). */
    private readonly ?Closure $onClose;
    private readonly ?Closure $postFilter;
    private float $lastAutoCommitAt;
    private readonly LoggerInterface $logger;
    private bool $closed = false;

    /**
     * Create a consumer and immediately subscribe it.
     *
     * The Subscribe request is sent from the constructor, so a broker rejection
     * or a transport failure surfaces here rather than on the first read(). The
     * constructor only completes the Subscribe round trip; it never waits for
     * messages.
     *
     * @param StreamConnection $connection Connection this consumer subscribes on.
     * @param string $stream Stream to consume from.
     * @param int $subscriptionId Subscription id already reserved on $connection.
     * @param OffsetSpec $offset Initial offset to consume from (inclusive; see
     *                            OffsetSpec::offset()).
     * @param string|null $name Consumer name. Required by storeOffset()/queryOffset()
     *                            and by single-active-consumer grouping; null for an
     *                            anonymous consumer.
     * @param int $autoCommit Store the last processed offset automatically after
     *                            this many processed messages; `0` disables the count trigger.
     *                            With this or $autoCommitIntervalSeconds set, auto-commit
     *                            is enabled: close() and the deactivation of a single
     *                            active consumer also store the final offset.
     * @param int $initialCredit Initial (and minimum) number of chunks in flight,
     *                            1..MAX_CREDIT. It is the floor of the adaptive
     *                            credit target, not a cap on outstanding credit:
     *                            the target may grow above it via $creditWindowBytes.
     * @param int $maxBufferSize Message-bound back-pressure ceiling: the target
     *                            maximum number of unread messages held in memory. A
     *                            delivered chunk is atomic and is never split or
     *                            dropped, so no new credit is granted once the
     *                            buffer is full, yet every chunk already granted
     *                            (in flight) still lands in full: the buffer may
     *                            exceed this by the chunks in flight (each granted
     *                            within the target in force then, ≤ MAX_CREDIT; a
     *                            later shrink of creditTarget does not revoke them),
     *                            not by a single chunk. When the unread count reaches
     *                            or exceeds this value no further credit is granted,
     *                            so the server stops delivering new chunks until
     *                            read()/readOne() drains the buffer below the limit.
     *                            Withheld credits are remembered (pendingCredits, a
     *                            chunk-granular counter) and sent together once the
     *                            unread count drops below this threshold, up to the
     *                            `creditTarget - creditsInFlight` and `MAX_CREDIT` caps.
     *                            This is a single gate, not a per-credit headroom
     *                            calculation. Must be positive. See the class
     *                            docblock for details on chunk/message and credit
     *                            interactions.
     * @param array<int, string> $filterValues Stream filtering values (protocol
     *                            keys `filter.0`, `filter.1`, ... — broker-side,
     *                            chunk-granular; see Producer::sendWithFilter()).
     * @param bool $matchUnfiltered When $filterValues is non-empty, also deliver
     *                            messages published with no filter value.
     * @param bool $singleActiveConsumer Join the broker's single-active-consumer
     *                            group for $name (which is then required).
     * @param string|null $superStream Name of the super stream this stream is a
     *                            partition of, if any.
     * @param int $creditWindowBytes Target bytes in flight. Credit is chunk-granular
     *                            on the wire, and chunk size depends on how the
     *                            producer published (thousands of messages per chunk
     *                            for a batching producer on a plain stream, a handful
     *                            for a super-stream partition fed one message at a
     *                            time). The consumer measures the chunk size it sees
     *                            and grants ceil(creditWindowBytes / avgChunk) credits
     *                            (at least initialCredit), so small chunks over a
     *                            network do not collapse the window to a few messages
     *                            per round trip (#500). The target never exceeds
     *                            MAX_CREDIT. 0 disables the adaptation and keeps
     *                            exactly initialCredit chunks in flight.
     * @param int $maxDecodeDepth Maximum AMQP nesting depth accepted when a delivered
     *                            message is decoded (#397's limit, made configurable from
     *                            here by #450). Decoding is lazy — it happens inside
     *                            Message on the first accessor call — so the limit travels
     *                            with each Message instead of being applied in read().
     *                            The default of 32 is ample for real messages; raise it
     *                            only for a producer that legitimately nests deeper, and
     *                            keep in mind that a deeply nested frame costs one PHP
     *                            stack frame per level.
     * @param callable|null $postFilter Optional client-side predicate called with each
     *                            delivered Message before buffering (#1155). Returning false
     *                            drops the message (broker filter already applied); dropped
     *                            messages do not count as processed. Null keeps every message.
     * @param float|null $autoCommitIntervalSeconds Time-based auto-commit trigger in
     *                            seconds (#1158): stores the last processed offset at most once
     *                            per interval, evaluated when messages are processed. Must be
     *                            greater than 0 when set; null disables the time trigger.
     *                            Enables auto-commit on its own, see $autoCommit.
     * @param callable|null $onClose Called with the subscription id once close()
     *                            has run, so the owning Connection can reclaim it.
     * @param bool $verifyCrc Whether every delivered chunk's CRC-32 is verified
     *                            against its data section (#403). On by default;
     *                            disable only in throughput-critical deployments
     *                            that accept the risk of silently consuming
     *                            corrupted chunks.
     * @param LoggerInterface|null $logger PSR-3 logger for warnings (a restart after the
     *                            stream was recreated, see wasStreamRecreated());
     *                            defaults to a NullLogger. Also logs metrics collector failures.
     * @param int $maxUncompressedChunkSize Ceiling in bytes for the total declared
     *                            uncompressed size of the compressed sub-batches of one
     *                            delivered chunk (default 32 MiB). A chunk above it is
     *                            rejected before the crossing sub-batch is inflated. The
     *                            broker can put several batches in one chunk. A higher
     *                            value allows more memory per chunk.
     * @param MetricsCollectorInterface|null $metricsCollector Optional metrics hooks (#1156).
     * @throws InvalidArgumentException If $maxBufferSize is not positive, $initialCredit
     *                            is outside 1..MAX_CREDIT, $autoCommit or $creditWindowBytes is
     *                            negative, $maxDecodeDepth or $maxUncompressedChunkSize is below 1,
     *                            $singleActiveConsumer is set without $name, $name is
     *                            longer than 255 bytes while $singleActiveConsumer is set
     *                            or auto-commit is enabled, or the serialized Subscribe
     *                            request exceeds the negotiated outgoing frame size.
     * @throws ProtocolException If the broker rejects the Subscribe with a non-OK
     *                            response code.
     * @throws ConnectionException If the socket is not connected or the Subscribe
     *                            write/read fails.
     * @throws DeserializationException If the Subscribe response frame cannot be
     *                            deserialized.
     * @throws TimeoutException If the Subscribe response does not arrive in time.
     */
    public function __construct(
        private readonly StreamConnection $connection,
        private readonly string $stream,
        private readonly int $subscriptionId,
        private readonly OffsetSpec $offset,
        private readonly ?string $name = null,
        private readonly int $autoCommit = 0,
        private readonly int $initialCredit = 10,
        private readonly int $maxBufferSize = self::DEFAULT_MAX_BUFFER_SIZE,
        private readonly array $filterValues = [],
        private readonly bool $matchUnfiltered = false,
        private readonly bool $singleActiveConsumer = false,
        private readonly ?string $superStream = null,
        private readonly int $creditWindowBytes = self::DEFAULT_CREDIT_WINDOW_BYTES,
        private readonly int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH,
        ?callable $onClose = null,
        private readonly bool $verifyCrc = true,
        ?callable $postFilter = null,
        private readonly ?float $autoCommitIntervalSeconds = null,
        ?LoggerInterface $logger = null,
        private readonly int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
        private ?MetricsCollectorInterface $metricsCollector = null,
    ) {
        if ($this->maxUncompressedChunkSize < 1) {
            throw new InvalidArgumentException('maxUncompressedChunkSize must be at least 1');
        }
        $this->onClose = $onClose !== null ? Closure::fromCallable($onClose) : null;
        $this->postFilter = $postFilter !== null ? Closure::fromCallable($postFilter) : null;
        $this->logger = $logger ?? new NullLogger();
        if ($this->maxBufferSize <= 0) {
            throw new InvalidArgumentException('maxBufferSize must be greater than 0');
        }
        if ($this->initialCredit <= 0 || $this->initialCredit > self::MAX_CREDIT) {
            throw new InvalidArgumentException('initialCredit must be between 1 and ' . self::MAX_CREDIT);
        }
        if ($this->autoCommit < 0) {
            throw new InvalidArgumentException('autoCommit must be >= 0');
        }
        if ($this->creditWindowBytes < 0) {
            throw new InvalidArgumentException('creditWindowBytes must be >= 0');
        }
        if ($this->autoCommitIntervalSeconds !== null && $this->autoCommitIntervalSeconds <= 0) {
            throw new InvalidArgumentException('autoCommitIntervalSeconds must be greater than 0');
        }
        $this->lastAutoCommitAt = microtime(true);
        if ($this->maxDecodeDepth < 1) {
            throw new InvalidArgumentException('maxDecodeDepth must be greater than 0');
        }
        $this->creditTarget = $this->initialCredit;
        if ($this->singleActiveConsumer && $this->name === null) {
            throw new InvalidArgumentException(
                'singleActiveConsumer requires a consumer name (the broker groups '
                . 'single active consumers by reference/name)'
            );
        }
        if ($this->singleActiveConsumer) {
            ReferenceLength::assertValid($this->name, 'single-active-consumer name');
        } elseif ($this->name !== null && $this->isAutoCommitEnabled()) {
            // Auto-commit stores the offset after a message is read. A name that the
            // broker rejects would fail there, after the message left the buffer (#932).
            ReferenceLength::assertValid($this->name, 'consumer name');
        }
        $this->active = !$this->singleActiveConsumer;
        $this->subscription = new ConsumerSubscription(
            $this->connection,
            $this->subscriptionId,
            $this->stream,
            $this->offset,
            $this->filterValues,
            $this->matchUnfiltered,
            $this->singleActiveConsumer,
            $this->name,
            $this->superStream,
            $this->resetDeliveryState(...),
            $logger ?? new NullLogger(),
        );
        $this->subscribe();
    }

    /**
     * Override the default single-active-consumer resume logic.
     *
     * @param callable $callback Called with (bool $active, Consumer $this): ?OffsetSpec.
     *                           Return null to keep the current position (offsetType 0).
     */
    public function onConsumerUpdate(callable $callback): void
    {
        $this->consumerUpdateCallback = Closure::fromCallable($callback);
    }

    /**
     * Whether this consumer is currently allowed to receive messages.
     *
     * Always true for a non-single-active-consumer subscription; for a
     * single-active-consumer subscription it follows the broker's ConsumerUpdate
     * and may be false while another group member holds the active slot. While it
     * is false, readOne() and read() return no message. On deactivation the
     * unread messages of the lost partition are dropped, and the position is
     * stored only when it is ahead of the stored offset.
     *
     * @return bool True when the broker has this consumer active, false while a
     *                            single-active-consumer handover has it paused.
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Whether the broker dropped this subscription (MetadataUpdate: stream
     * deleted or leader moved) and it has not been re-established yet. The
     * next read()/readOne() keeps trying to re-subscribe.
     *
     * @return bool True while the subscription is lost, false once it has been
     *                            re-established (or was never lost).
     */
    public function isSubscriptionLost(): bool
    {
        return $this->subscription->isLost();
    }

    /**
     * Number of successful re-subscriptions after a MetadataUpdate.
     *
     * @return int Count of times this consumer has re-established its subscription.
     */
    public function getResubscribeCount(): int
    {
        return $this->subscription->getResubscribeCount();
    }

    /**
     * Whether this consumer restarted from its initial OffsetSpec because the
     * stream was deleted and recreated.
     *
     * A restart delivers the new stream from the initial OffsetSpec, so offsets
     * the application saved for the old stream are no longer valid. The value
     * becomes true when the re-subscribe to the recreated stream succeeds, and
     * it stays true for the lifetime of this consumer, also after a later leader
     * move or reconnect. While the stream is still missing it is false. Each
     * restart also logs one warning.
     *
     * A leader move normally gives no signal. In rare cases a healthy stream looks
     * shorter than what was consumed (a slow quorum after an election, or a new or
     * lagging replica). The consumer then restarts, and this restart also sets the
     * value and logs the warning.
     *
     * A recreated stream that already grew past the last processed offset before
     * the client serviced the MetadataUpdate cannot be detected. A consumer that
     * has processed no message (since its creation or its last restart) sees a
     * recreate only when a re-subscribe meets the missing stream. So false is not a
     * proof that the stream is the same.
     *
     * @return bool True once this consumer restarted on a recreated stream.
     */
    public function wasStreamRecreated(): bool
    {
        return $this->subscription->wasStreamRecreated();
    }

    private function onStreamUnavailable(?object $update): void
    {
        $this->subscription->onStreamUnavailable($this->hasProcessedMessage, $update);
    }

    /**
     * Re-arm this consumer after its connection was re-established (GitHub #916).
     *
     * A redial opens a socket on which the broker never saw this subscription,
     * so the consumer is put into the same state as after a MetadataUpdate:
     * the subscription counts as lost, unread chunks and credit accounting are
     * dropped, and the next read()/readOne() re-subscribes from the last
     * processed offset through resubscribeIfLost(). The reconnect itself never
     * changes the resume position. A recreate verdict already proven by an
     * earlier MetadataUpdate is kept: the #933 resume logic must still restart
     * from the original OffsetSpec when the socket dropped before the
     * re-subscribe could run, and only resubscribeIfLost() may clear it.
     *
     * @internal Called by Connection after a successful automatic reconnect; not part
     *           of the public API.
     */
    public function onConnectionReestablished(): void
    {
        if ($this->closed) {
            return;
        }

        $this->subscription->markLostForReconnect();
    }

    /**
     * Clear the delivery state of a subscription the broker no longer knows.
     *
     * This is the Consumer half of
     * {@see ConsumerSubscription::resetForLostSubscription()}: the buffer,
     * credit accounting, active flag and credit error live here, while the
     * subscription-lifecycle state (lost flag, re-subscribe back-off) lives
     * in the helper. Shared by the MetadataUpdate path
     * (onStreamUnavailable()) and the automatic reconnect path
     * (onConnectionReestablished()).
     */
    private function resetDeliveryState(): void
    {
        // A credit error may have arrived for the dropped subscription before
        // its MetadataUpdate; it must not poison the replacement subscription.
        $this->creditError = null;
        // Nothing is in flight any more: the broker forgot the subscription and
        // with it every outstanding credit.
        $this->creditsInFlight = 0;
        $this->pendingCredits = 0;
        // Reset unread messages as well: the broker resumes from lastOffset + 1
        // (or the initial OffsetSpec when nothing was processed), so retaining
        // them would append duplicates after re-subscription.
        $this->buffer = [];
        $this->bufferHead = 0;
        $this->unreadCount = 0;
        $this->active = !$this->singleActiveConsumer;
        // The new subscription can be on another stream of the same name.
        $this->committedChunkId = null;
    }

    /**
     * Try once to re-establish a lost subscription. Returns true when the
     * subscription is live again (or was never lost), false when the stream is
     * still missing/unavailable and the next attempt is scheduled (back-off). It is
     * also false when a MetadataUpdate that follows the SubscribeResponse lost the
     * new subscription before this call returned; the next attempt is then due at once.
     * A request without a reply also returns false; a Subscribe that was not answered
     * is removed with an Unsubscribe before the next one. A nested call, made by a
     * handler while this consumer re-subscribes, returns false without a request.
     * On a closed consumer there is nothing to do: it returns true without a request.
     *
     * @return bool True when the subscription is live again (or was never lost),
     *                            false when the stream is still unavailable, or its
     *                            statistics are not settled after a leader election,
     *                            and a retry has been scheduled; false also when the
     *                            new subscription was already lost again (no back-off).
     * @throws ProtocolException If the broker rejects the re-subscribe with any
     *                            error other than STREAM_NOT_EXIST / STREAM_NOT_AVAILABLE.
     * @throws UnexpectedResponseException If the StreamStats reply used to pick the
     *                            resume offset is not a StreamStats response.
     * @throws ConnectionException If the socket is not connected or a re-subscribe
     *                            write/read fails.
     * @throws DeserializationException If a re-subscribe response frame cannot be
     *                            deserialized.
     * @throws TimeoutException If a write cannot start in time, or a handler that runs during the
     *                            re-subscribe throws it.
     * @throws InvalidArgumentException If the re-subscribe Subscribe frame exceeds the
     *                            negotiated outgoing frame size.
     */
    public function resubscribeIfLost(): bool
    {
        // The subscription id is released and can belong to another consumer.
        if ($this->closed) {
            return true;
        }
        $resubscribed = $this->subscription->resubscribeIfLost(
            $this->hasProcessedMessage,
            $this->lastOffset,
            function (OffsetSpec $offset, bool $streamRecreated, Closure $confirm): void {
                if ($streamRecreated) {
                    // The position belongs to the old stream. Forget it before the
                    // Subscribe: the ConsumerUpdate of the new subscription, a later
                    // resume and close() must not use it, also when the Subscribe fails.
                    $this->hasProcessedMessage = false;
                    $this->lastOffset = 0;
                    $this->messagesProcessed = 0;
                }
                // Reconnect now, not inside the Subscribe request: the reconnect
                // would clear the "Subscribe sent" mark of the request it precedes.
                $this->subscription->reconnectIfLost();
                // A handler run since the start of this re-subscribe can have closed the consumer.
                if ($this->closed) {
                    return;
                }
                $this->sendSubscribe($offset, $confirm, $this->subscription->getSubscribeTimeout());
            },
        );
        // Also when a handler closed the consumer during the re-subscribe: no Credit then.
        if ($resubscribed === null || $this->closed) {
            return true;
        }
        if (!$resubscribed) {
            return false;
        }
        $this->sendPendingCredits();
        return true;
    }

    /**
     * Whether resubscribeIfLost() of this consumer is running now.
     *
     * @internal For SuperStreamConsumer; not part of the public API.
     *
     * @return bool True while a re-subscribe is in progress.
     */
    public function isResubscribing(): bool
    {
        return $this->subscription->isResubscribing();
    }

    /**
     * Bound the requests of the next re-subscribe by the end of the caller's read.
     *
     * @param float|null $deadline microtime(true) at which the read ends, or null for none.
     * @internal Called by SuperStreamConsumer around resubscribeIfLost().
     */
    public function setReadDeadline(?float $deadline): void
    {
        $this->subscription->setReadDeadline($deadline);
    }

    /**
     * Default ConsumerUpdate resume logic for a single active consumer:
     *  - activation (active=true): resume one past the stored offset (which is
     *    the offset of the last processed message, see storeOffset()), or at
     *    the consumer's initial OffsetSpec when nothing is stored yet.
     *  - deactivation (active=false): store this member's position when it is
     *    ahead of the stored offset (see storeOwnPositionIfAhead()), drop the
     *    unread messages of the partition, and reply "none".
     *
     * Re-entrancy: this runs inside StreamConnection::readLoop()'s server-push
     * dispatch and queryOffset() performs a nested round trip. That is safe
     * because Consumer uses StreamConnection::request(), which matches replies
     * by correlation ID and parks responses that belong to an outer request.
     * The activation path already relies on this.
     */
    private function defaultConsumerUpdateHandler(ConsumerUpdateResponseV1 $query): ?OffsetSpec
    {
        $this->active = $query->isActive();

        if (!$this->active) {
            // Save the position first. The state is cleared before the store, so a
            // failing queryOffset() cannot leave a stale buffer or stale counters.
            $position = $this->lastOffset;
            $processed = $this->messagesProcessed;
            $this->buffer = [];
            $this->bufferHead = 0;
            $this->unreadCount = 0;
            // The position of this member is stale once it is demoted. Without this
            // reset, a close() after reactivation would store it (see close()).
            $this->messagesProcessed = 0;
            $this->hasProcessedMessage = false;
            $this->lastOffset = 0;
            $this->storeOwnPositionIfAhead($position, $processed);
        }

        if ($this->consumerUpdateCallback instanceof Closure) {
            $offset = ($this->consumerUpdateCallback)($this->active, $this);
            $this->setDeliveryOffsetFilter($offset);
            return $offset;
        }

        if (!$this->active) {
            return null;
        }

        // The stored value is the offset of the last processed message, so resume
        // one past it: OffsetSpec::offset() is inclusive (#396). A null offset
        // means nothing has been stored yet (NO_OFFSET), so resume from the
        // consumer's initial OffsetSpec instead.
        $offset = $this->queryOffset();

        $resume = $offset === null ? $this->offset : OffsetSpec::offset(ConsumerSubscription::nextOffsetAfter($offset));
        $this->setDeliveryOffsetFilter($resume);
        return $resume;
    }

    /**
     * Store the position of this member when it is ahead of the offset stored on the broker.
     *
     * Runs in the deactivation branch of defaultConsumerUpdateHandler(), after the
     * state is cleared and before the ConsumerUpdate reply is sent. The broker
     * activates the successor only after it gets that reply, so the store reaches
     * the broker before the successor resumes. The store is monotonic: a position
     * that is not ahead of the stored offset is never written. A missing stored
     * offset counts as behind, so the position is written. If queryOffset() throws,
     * no store happens; the caller has already cleared the state.
     *
     * @param int $position  Offset of the last processed message, before the clear.
     * @param int $processed Messages processed since the last auto-commit, before the clear.
     */
    private function storeOwnPositionIfAhead(int $position, int $processed): void
    {
        if (!$this->isAutoCommitEnabled() || $this->name === null || $processed === 0) {
            return;
        }

        $stored = $this->queryOffset();
        if ($stored === null || $position > $stored) {
            $this->storeOffset($position);
        }
    }

    private function setDeliveryOffsetFilter(?OffsetSpec $offset): void
    {
        $this->deliveryOffsetFilter = $offset?->getType() === OffsetSpec::TYPE_OFFSET
            ? $offset->getValue()
            : null;
    }

    private function subscribe(): void
    {
        if ($this->singleActiveConsumer) {
            // Registered before the subscribe request is sent: simple, and the handler is
            // there whenever the ConsumerUpdate is read. The broker sends the
            // SubscribeResponse before any Deliver or ConsumerUpdate of the new
            // subscription (rabbit_stream_reader.erl, handle_subscription/5).
            $this->connection->registerConsumerUpdateHandler(
                $this->subscriptionId,
                fn(ConsumerUpdateResponseV1 $query): ?OffsetSpec => $this->defaultConsumerUpdateHandler($query)
            );
        }

        $this->connection->registerCreditErrorHandler(
            $this->subscriptionId,
            function (CreditResponseV1 $response): bool {
                // A credit error before our own SubscribeResponse belongs to a Credit sent for
                // an earlier consumer with this subscription id: the broker answers frames in
                // order, so it arrives before our reply. Our own Credit cannot be sent yet (#885).
                if ($this->awaitingSubscribeResponse) {
                    return false;
                }
                // The broker answers a Credit with PRECONDITION_FAILED when the single active
                // consumer is inactive. It keeps that credit and grants it again at activation,
                // so the counters stay valid and no credit is lost (#982). The broker sends
                // ConsumerUpdate(active=false) before this answer, so an answer that arrives
                // while the member is active has another cause and is still raised.
                if (
                    $this->singleActiveConsumer
                    && !$this->active
                    && $response->getResponseCode() === ResponseCodeEnum::PRECONDITION_FAILED->value
                ) {
                    return false;
                }
                // While the subscription is lost or being re-subscribed, the broker no longer
                // knows it. A SUBSCRIPTION_ID_NOT_EXIST answer then belongs to a Credit sent
                // before the stream was deleted, so it is stale and must not poison the
                // re-subscribed consumer (#881).
                if (
                    $this->subscription->isLost()
                    && $response->getResponseCode() === ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST->value
                ) {
                    return false;
                }
                $this->creditError = new ProtocolException(
                    sprintf(
                        'Credit rejected for subscription %d with response code 0x%04x',
                        $response->getSubscriptionId(),
                        $response->getResponseCode()
                    ),
                    responseCode: ResponseCodeEnum::tryFrom($response->getResponseCode())
                );
                // The server rejected the grant, so do not keep trying to replenish
                // credit as messages are consumed from the local buffer.
                $this->pendingCredits = 0;
                $this->creditsInFlight = 0;
                return true;
            }
        );

        $this->connection->registerSubscriber(
            $this->subscriptionId,
            function ($deliverResponse): void {
                // A chunk that arrives while the subscription is lost, or before the
                // SubscribeResponse, belongs to an old subscription. The re-subscribe resumes
                // from the offset that the broker sends again, so the chunk is dropped
                // unparsed: it adds no message to the buffer, does not change the
                // resume-offset filter, and a corrupt stale chunk does not throw (#993).
                //
                // This depends on the broker's order: it sends the SubscribeResponse before
                // any Deliver or ConsumerUpdate of the new subscription
                // (rabbit_stream_reader.erl, handle_subscription/5). Both conditions end when
                // that response is read from the socket, also when a nested request() reads
                // it (#1270).
                if ($this->subscription->isLost() || $this->awaitingSubscribeResponse) {
                    return;
                }
                $this->committedChunkId = $deliverResponse->getCommittedChunkId();
                // The chunk is atomic on the wire and is always accepted in
                // full — messages are never dropped, even past maxBufferSize.
                // parseMessages() yields Message objects directly, without an
                // intermediate ChunkEntry allocation per entry. getChunkView()
                // hands back the frame buffer plus offset/length instead of a
                // getChunkBytes() copy, so the chunk is parsed straight out of
                // the frame with no full-chunk copy anywhere on this path
                // (#412, #484).
                [$frameBuffer, $chunkOffset, $chunkLength] = $deliverResponse->getChunkView();
                $messagesToBuffer = [];
                $delivered = [];
                $deliveryOffsetFilter = $this->deliveryOffsetFilter;
                $parseException = null;
                try {
                    $messages = OsirisChunkParser::parseMessages(
                        $frameBuffer,
                        offset: $chunkOffset,
                        length: $chunkLength,
                        stream: $this->stream,
                        maxDepth: $this->maxDecodeDepth,
                        verifyCrc: $this->verifyCrc,
                        maxUncompressedChunkSize: $this->maxUncompressedChunkSize,
                    );
                    foreach ($messages as $message) {
                        if ($deliveryOffsetFilter !== null) {
                            if ($message->getOffset() < $deliveryOffsetFilter) {
                                continue;
                            }
                            $deliveryOffsetFilter = null;
                        }
                        if ($this->postFilter instanceof Closure && !($this->postFilter)($message)) {
                            continue;
                        }
                        $messagesToBuffer[] = $message;
                    }

                    // A chunk is committed to the consumer buffer only after every
                    // entry has parsed successfully. A malformed tail must not make
                    // already-yielded messages visible as a partial chunk.
                    $this->deliveryOffsetFilter = $deliveryOffsetFilter;
                    // A demoted member drops the chunk: the broker has given the
                    // partition to another member. The credit is still counted below,
                    // but sendPendingCredits() sends nothing while the member is inactive.
                    if ($this->active) {
                        foreach ($messagesToBuffer as $message) {
                            $this->buffer[] = $message;
                            $this->unreadCount++;
                        }
                        $delivered = $messagesToBuffer;
                    }
                    $this->observeChunkSize($chunkLength);
                } catch (Throwable $exception) {
                    $parseException = $exception;
                    throw $exception;
                } finally {
                    // A chunk from a lost subscription never reaches this block (see the
                    // guard at the top of the callback), so it carries no credit (#884, #993).
                    // The broker has spent this credit by delivering the chunk even
                    // when parsing fails, so always replenish the credit window.
                    $this->creditsInFlight--;
                    if ($this->pendingCredits < self::MAX_CREDIT) {
                        $this->pendingCredits++;
                    }
                    try {
                        $this->sendPendingCredits();
                    } catch (Throwable $creditException) {
                        if (!$parseException instanceof Throwable) {
                            throw $creditException;
                        }
                    } finally {
                        // Last, when the chunk is buffered and its credit is
                        // counted: the collector may read frames or close this
                        // consumer. A failed credit write leaves the chunk
                        // readable, so it is still reported.
                        foreach ($delivered as $message) {
                            if ($this->metricsCollector instanceof MetricsCollectorInterface) {
                                $this->notifyMessageDelivered($message->getOffset());
                            }
                        }
                    }
                }
            },
        );

        $this->connection->registerMetadataUpdateHandler(
            $this->stream,
            "subscription-{$this->subscriptionId}",
            function (?MetadataUpdateResponseV1 $update = null): void {
                $this->onStreamUnavailable($update);
            }
        );

        try {
            // A MetadataUpdate read before the response is about an earlier subscription.
            // 30 s: the default of StreamConnection::request().
            $this->sendSubscribe($this->offset, $this->subscription->confirmSubscribed(...), 30.0);
        } catch (Throwable $e) {
            try {
                $this->connection->unregisterSubscriber($this->subscriptionId);
            } catch (Throwable) {
                // Cleanup is best effort; preserve the subscription failure.
            }
            try {
                $this->connection->unregisterConsumerUpdateHandler($this->subscriptionId);
            } catch (Throwable) {
                // Cleanup is best effort; preserve the subscription failure.
            }
            try {
                $this->connection->unregisterMetadataUpdateHandler(
                    $this->stream,
                    "subscription-{$this->subscriptionId}"
                );
            } catch (Throwable) {
                // Cleanup is best effort; preserve the subscription failure.
            }
            throw $e;
        }
    }

    /**
     * @param Closure(): void $onAccepted Runs when the acceptance is read, before any later
     *                                    frame (see ResponseListeners).
     */
    private function sendSubscribe(OffsetSpec $offset, Closure $onAccepted, float $timeout): void
    {
        $this->setDeliveryOffsetFilter($offset);

        // request() correlates the reply. The ConsumerUpdate of this subscription comes
        // after the SubscribeResponse (handle_subscription/5), but other server-push
        // frames can come inside this read, for example a ConsumerUpdate for another
        // subscription on the same connection, whose handler calls the nested
        // queryOffset(). Both round trips must get their own reply.
        $this->awaitingSubscribeResponse = true;
        $accepted = false;
        $accept = function () use (&$accepted, $onAccepted): void {
            if ($accepted) {
                return;
            }
            $accepted = true;
            $this->awaitingSubscribeResponse = false;
            $this->subscription->markSubscribeAnswered();
            // Chunks can arrive from here on, so the credit accounting starts now. The
            // initial credit is in the Subscribe; the rest grows it back to the adaptive
            // target of a previous subscription.
            $this->creditsInFlight = $this->initialCredit;
            $this->pendingCredits = $this->creditTarget - $this->initialCredit;
            $onAccepted();
        };
        try {
            $request = new SubscribeRequestV1(
                $this->subscriptionId,
                $this->stream,
                $offset,
                $this->initialCredit,
                $this->subscription->buildSubscribeProperties(),
            );
            // A rejection is not an acceptance: request() throws it.
            ResponseListeners::listen($request, function (object $reply) use ($accept): void {
                if ($reply instanceof SubscribeResponseV1) {
                    $accept();
                } else {
                    $this->subscription->markSubscribeAnswered();
                }
            });
            $this->subscription->markSubscribeSent();
            $this->connection->request($request, $timeout);
            // Already run by the connection; a test double of it does not do that.
            $accept();
        } catch (ProtocolException $e) {
            // A rejection is an answer. A test double of the connection does not tell the listener.
            if (!$this->connection->wasThrownByHandler($e)) {
                $this->subscription->markSubscribeAnswered();
            }
            throw $e;
        } finally {
            $this->awaitingSubscribeResponse = false;
        }
    }

    /**
     * Wait for messages and return everything received as a batch.
     *
     * Blocks until at least one message is buffered or $timeout elapses, then
     * drains the whole in-memory buffer in one call. Frames other than Deliver
     * (heartbeats, a producer's publish confirms on the same connection,
     * ConsumerUpdate) are handled transparently and do not end the wait. When
     * nothing arrived within $timeout it returns an empty array — never null;
     * use readOne() for the single-message form. While isActive() is false it
     * waits up to $timeout for the broker to activate this consumer, then returns
     * an empty array.
     *
     * A lost subscription is re-established inside the wait. A request without a
     * reply is retried, so the call can run past $timeout by up to the wait of
     * one re-subscribe request (see the consuming guide). A read nested in a
     * re-subscribe of the same consumer returns at once.
     *
     * @param float $timeout Seconds to wait for at least one message before
     *                            returning whatever the buffer holds; `0` returns
     *                            immediately with whatever is already buffered — it
     *                            does not poll the socket.
     * @return Message[] Every buffered unread message, oldest first; an empty array
     *                            when none arrived within $timeout.
     * @throws ProtocolException If a re-subscribe or an automatic reconnect fails with a
     *                             non-retryable broker error, the broker rejected a credit grant, the
     *                             offset query of a single-active-consumer handover fails, or a
     *                             server-push frame has an unexpected version.
     * @throws UnexpectedResponseException If the StreamStats reply of a re-subscribe, the
     *                             QueryOffset reply of a handover or a reply of an automatic reconnect
     *                             has the wrong type.
     * @throws ConnectionException If the socket is not connected, or a read or write fails.
     * @throws DeserializationException If a delivered chunk or a frame cannot be deserialized.
     * @throws TimeoutException If a write (credit, auto-commit StoreOffset, heartbeat echo, close
     *                             acknowledgement, ConsumerUpdate reply) does not start in time, or an
     *                             offset query request gets no reply.
     * @throws InvalidArgumentException If a re-subscribe or auto-commit StoreOffset frame exceeds the
     *                             negotiated outgoing frame size.
     */
    public function read(float $timeout = 5.0): array
    {
        $this->throwWriteError();
        $this->throwCreditError();
        $this->awaitMessages($timeout);
        $this->throwCreditError();

        return $this->drain();
    }

    /**
     * Wait for messages, recovering once from a lost socket when opt-in reconnect is on.
     *
     * With no reconnect handler this is waitForMessages() unchanged. With one,
     * a ConnectionException raised by the wait can mean the socket died; the
     * connection is re-established and what is left of the caller's timeout is
     * spent waiting on the new socket. A TimeoutException is not a lost socket
     * and is always rethrown, as is the original failure when the socket could
     * not be re-established (for example after a server-initiated Close).
     *
     * @param float $timeout Seconds to wait for at least one message.
     * @throws ConnectionException If the socket is lost and cannot be recovered,
     *                            or the caller disabled automatic reconnect.
     * @throws DeserializationException If a frame cannot be deserialized.
     * @throws ProtocolException If a re-subscribe fails with a broker error.
     * @throws UnexpectedResponseException If a re-subscribe receives an unexpected reply.
     * @throws InvalidArgumentException If a re-subscribe frame exceeds the outgoing frame size.
     * @throws TimeoutException If a write of the wait cannot start within the socket timeout.
     */
    private function awaitMessages(float $timeout): void
    {
        $deadline = microtime(true) + $timeout;

        $this->connection->ensureConnected();

        try {
            $this->waitForMessages($timeout);

            return;
        } catch (ConnectionException $exception) {
            // A read timeout is not a lost socket, and without opt-in reconnect
            // the caller keeps seeing the failure it always did.
            if ($exception instanceof TimeoutException || !$this->connection->isReconnectEnabled()) {
                throw $exception;
            }
        }

        // The read that met the dead socket cannot be continued on it. Reconnect
        // and spend what is left of the caller's timeout on the new socket; the
        // reconnect marks this subscription lost, so waitForMessages() first
        // re-subscribes from the last processed offset.
        $this->connection->ensureConnected();
        if (!$this->connection->isConnected()) {
            // Nothing to recover (for example the broker closed the session on
            // purpose): report the failure the caller met.
            throw $exception;
        }

        $remaining = $deadline - microtime(true);
        if ($remaining > 0) {
            $this->waitForMessages($remaining);
        }
    }

    /**
     * Block until at least one message is buffered or $timeout elapses.
     *
     * Frames other than Deliver (heartbeats, publish confirms of a producer on
     * the same connection, ConsumerUpdate of a single-active-consumer handover)
     * are dispatched to their handlers and do NOT end the wait: an empty result
     * from read()/readOne() therefore means "no message within $timeout", not
     * "some other frame arrived first".
     */
    private function waitForMessages(float $timeout): void
    {
        $deadline = microtime(true) + $timeout;
        $outerDeadline = $this->subscription->getReadDeadline();
        $this->subscription->setReadDeadline($deadline);
        try {
            $this->waitUntil($deadline, $timeout);
        } finally {
            $this->subscription->setReadDeadline($outerDeadline);
        }
    }

    private function waitUntil(float $deadline, float $timeout): void
    {
        while (!$this->hasUnread() && $timeout > 0) {
            // Credit held back while the buffer was full or the member was inactive
            // must reach the broker before the wait, or nothing is delivered.
            $this->sendPendingCredits();
            $resubscribed = $this->resubscribeIfLost();
            // The new subscription can deliver before its Subscribe returns (#1270).
            if ($this->hasUnread()) {
                break;
            }
            if (!$resubscribed) {
                // A read nested in a re-subscribe of this consumer gets no message
                // before that ends, and reading frames here would discard the reply
                // that the re-subscribe waits for.
                if ($this->subscription->isResubscribing()) {
                    return;
                }
                // Stream still gone: keep servicing the socket until the next
                // attempt is due (or the caller's deadline passes).
                $slice = min($timeout, max(0.0, $this->subscription->getNextResubscribeAt() - microtime(true)));
                if ($slice > 0) {
                    $this->connection->readLoop(maxFrames: 1, timeout: $slice);
                }
                $timeout = $deadline - microtime(true);
                continue;
            }
            // 0 dispatched frames = timeout, stop() or disconnect: nothing more to wait for.
            if ($this->connection->readLoop(maxFrames: 1, timeout: $timeout) === 0) {
                return;
            }
            $timeout = $deadline - microtime(true);
        }
    }

    /**
     * Whether at least one already-buffered, not-yet-read message is currently
     * held in memory (no I/O — purely a check against the in-process buffer).
     *
     * @return bool True when read()/readOne() can return a message without
     *                            blocking or touching the socket.
     */
    public function hasUnread(): bool
    {
        return $this->unreadCount > 0;
    }

    /**
     * Non-blocking drain of whatever messages are already buffered, without
     * reading any incoming frames (no readLoop() call; it may still send a
     * withheld-credit frame). While isActive() is false it returns an empty array
     * and sends no credit. Returns an empty array if nothing is buffered —
     * mirrors the tail of read() exactly, so read() itself is defined in terms
     * of this method.
     *
     * A write that fails after messages were taken from the buffer does not cost
     * them: this call returns them, and the next drain(), read() or readOne()
     * throws the failure once, before it takes anything from the buffer. The write
     * itself is tried again with the next messages.
     *
     * @return Message[] Every buffered unread message, oldest first; an empty array
     *                            when the buffer is empty.
     * @throws ConnectionException If the socket is not connected or a write fails while
     *                            sending withheld credit or auto-commit StoreOffset.
     * @throws TimeoutException If a withheld credit or auto-commit StoreOffset write does
     *                            not start within the socket timeout.
     */
    public function drain(): array
    {
        $this->throwWriteError();
        if ($this->unreadCount === 0 || !$this->active) {
            $this->sendPendingCredits();
            return [];
        }

        // Elements before bufferHead were already unset by readOne() (their keys
        // are gone, not just skipped), so what remains in $this->buffer already
        // IS exactly the unread subset — only re-indexing (array_values) is needed.
        $messages = $this->bufferHead === 0 ? $this->buffer : array_values($this->buffer);
        $this->buffer = [];
        $this->bufferHead = 0;
        $this->unreadCount = 0;

        // The messages are out of the buffer, so a failing write must not throw here:
        // they would be lost (#1298).
        try {
            $this->sendPendingCredits();
        } catch (Throwable $e) {
            $this->writeError = $e;
        }

        if ($messages !== []) {
            $lastMsg = end($messages);
            $this->lastOffset = $lastMsg->getOffset();
            $this->hasProcessedMessage = true;
            $this->messagesProcessed += count($messages);
            try {
                $this->maybeAutoCommit();
            } catch (Throwable $e) {
                $this->writeError ??= $e;
            }
        }

        return $messages;
    }

    /**
     * Wait for a single message and return it.
     *
     * Blocks until at least one message is buffered or $timeout elapses, then
     * removes and returns the oldest message. Frames other than Deliver
     * (heartbeats, a producer's publish confirms, ConsumerUpdate) are handled
     * transparently and do not end the wait. Unlike read(), which returns the
     * whole batch, this returns one message or null on timeout. While isActive()
     * is false it waits up to $timeout for the broker to activate this consumer,
     * then returns null.
     *
     * @param float $timeout Seconds to wait for a message before giving up; `0`
     *                            returns immediately with whatever is already
     *                            buffered — it does not poll the socket.
     * @return Message|null The oldest unread message, or null when none arrived
     *                            within $timeout.
     * @throws ProtocolException If a re-subscribe or an automatic reconnect fails with a
     *                             non-retryable broker error, the broker rejected a credit grant, the
     *                             offset query of a single-active-consumer handover fails, or a
     *                             server-push frame has an unexpected version.
     * @throws UnexpectedResponseException If the StreamStats reply of a re-subscribe, the
     *                             QueryOffset reply of a handover or a reply of an automatic reconnect
     *                             has the wrong type.
     * @throws ConnectionException If the socket is not connected, or a read or write fails.
     * @throws DeserializationException If a delivered chunk or a frame cannot be deserialized.
     * @throws TimeoutException If a write (credit, auto-commit StoreOffset, heartbeat echo, close
     *                             acknowledgement, ConsumerUpdate reply) does not start in time, or an
     *                             offset query request gets no reply.
     * @throws InvalidArgumentException If a re-subscribe or auto-commit StoreOffset frame exceeds the
     *                             negotiated outgoing frame size.
     */
    public function readOne(float $timeout = 5.0): ?Message
    {
        $this->throwWriteError();
        $this->throwCreditError();
        $this->awaitMessages($timeout);
        $this->throwCreditError();

        return $this->readBuffered();
    }

    /**
     * The part of readOne() after the wait: take the oldest buffered message, also when
     * a credit error is stored.
     *
     * As in drain(), a write that fails after the message was taken does not throw
     * here: the next readOne() does, or takeWriteError() returns it.
     *
     * @internal For SuperStreamConsumer; not part of the public API.
     *
     * @throws ConnectionException If nothing is buffered, and the socket is not connected
     *                            or withheld credit cannot be written.
     * @throws TimeoutException If such a write does not start within the socket timeout.
     * @return Message|null The oldest unread message, or null when the buffer is empty or
     *                            the consumer is not active.
     */
    public function readBuffered(): ?Message
    {
        // A paused single-active-consumer member returns nothing until the broker
        // activates it again.
        if ($this->unreadCount === 0 || !$this->active) {
            $this->sendPendingCredits();
            return null;
        }

        $message = $this->buffer[$this->bufferHead];
        unset($this->buffer[$this->bufferHead]);
        $this->bufferHead++;
        $this->unreadCount--;

        // Release the (now-fully-consumed) backing array rather than letting it
        // grow unboundedly across many readOne() calls.
        if ($this->unreadCount === 0) {
            $this->buffer = [];
            $this->bufferHead = 0;
        }

        $this->lastOffset = $message->getOffset();
        $this->hasProcessedMessage = true;
        $this->messagesProcessed++;
        // As in drain(): the message must be returned, also when a write fails.
        try {
            $this->maybeAutoCommit();
            $this->sendPendingCredits();
        } catch (Throwable $e) {
            $this->writeError = $e;
        }

        return $message;
    }

    /**
     * Store the offset of the last processed message for this consumer's name on the broker.
     *
     * The stored value follows the convention of the Java, Go and .NET clients:
     * it is the offset of the last processed message. Resume with
     * `OffsetSpec::offset($stored + 1)`, because `OffsetSpec::offset()` is
     * inclusive. Values written by this library up to 1.x are next offsets
     * (last processed + 1); resume from them at the stored value itself, and
     * see the upgrade notes before mixing the two. Auto-commit and `close()`
     * use the same convention.
     *
     * @param int $offset Offset of the last processed message
     * @throws ProtocolException If this consumer has no name (offsets are
     *                            name-scoped on the broker).
     * @throws InvalidArgumentException If the consumer name is longer than 255 bytes.
     * @throws ConnectionException If the socket is not connected or the write fails.
     * @throws TimeoutException If the write does not complete within the socket timeout.
     */
    public function storeOffset(int $offset): void
    {
        if ($this->name === null) {
            throw new ProtocolException('Cannot store offset for unnamed consumer');
        }
        ReferenceLength::assertValid($this->name, 'consumer reference');
        $this->connection->sendMessage(
            new StoreOffsetRequestV1($this->name, $this->stream, $offset)
        );
    }

    /**
     * Query the offset stored on the broker for this consumer's name.
     *
     * `null` means nothing has been stored yet for this name/stream pair — the
     * broker's `NO_OFFSET` (`0x13`) answer, which is normal on a first run
     * rather than an error (#467). Any other non-OK response code still raises
     * a ProtocolException.
     *
     * @return int|null The stored offset of the last processed message (the
     *             value storeOffset() wrote), or null when no offset is stored.
     *             Values written by this library up to 1.x are next offsets.
     * @throws ProtocolException If this consumer has no name, or the broker returns a
     *                            non-OK response code other than NO_OFFSET.
     * @throws UnexpectedResponseException If the server replies with something other
     *                            than a QueryOffset response.
     * @throws InvalidArgumentException If the consumer name is longer than 255 bytes.
     * @throws ConnectionException If the socket is not connected or the request fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function queryOffset(): ?int
    {
        if ($this->name === null) {
            throw new ProtocolException('Cannot query offset for unnamed consumer');
        }
        ReferenceLength::assertValid($this->name, 'consumer reference');
        $response = $this->connection->request(
            new QueryOffsetRequestV1($this->name, $this->stream)
        );
        if (!$response instanceof QueryOffsetResponseV1) {
            throw UnexpectedResponseException::create(QueryOffsetResponseV1::class, $response);
        }
        return $response->getOffset();
    }

    /**
     * Unsubscribe on the broker and release the subscription id.
     *
     * Idempotent: a second call is a no-op, so the subscription id cannot be
     * handed back twice (and then to two live consumers at once).
     *
     * close() never redials. A subscription the broker already dropped is
     * released locally without an Unsubscribe, and with automatic reconnect
     * enabled a transport already known to be lost is not reopened just to say
     * goodbye or to persist the final auto-commit offset. Skipping that store
     * means the last partial batch is not persisted and a resume redelivers from
     * the last stored offset (at-least-once, the existing delivery model). A
     * connection without automatic reconnect keeps the previous behaviour of
     * attempting the store and the Unsubscribe and reporting their failure. The
     * subscription id is released in every case.
     *
     * @throws ProtocolException If the broker rejects the Unsubscribe with a non-OK response code, or
     *                             a ConsumerUpdate handler of a sibling consumer, run while close()
     *                             waits for the reply, fails with it.
     * @throws UnexpectedResponseException If such a sibling handler gets a reply of the wrong type.
     * @throws ConnectionException If the socket is not connected or the exchange fails.
     * @throws DeserializationException If the Unsubscribe response frame cannot be deserialized.
     * @throws TimeoutException If a write does not start in time, or the Unsubscribe response does
     *                             not arrive in time.
     * @throws InvalidArgumentException If the auto-commit StoreOffset or the Unsubscribe frame exceeds
     *                             the negotiated outgoing frame size.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        // One gate for both frames close() may send. close() releases resources;
        // it never redials. With automatic reconnect enabled, a transport that is
        // already known to be lost is not reopened just to say goodbye: a redial
        // here would mark every sibling subscription lost and then fail the
        // exchange against a socket that never saw this id. The same rule covers
        // the final auto-commit store below: skipping it means the last partial
        // batch is not persisted and a resume redelivers from the last stored
        // offset (at-least-once, which is already the delivery model). A
        // connection without automatic reconnect keeps the previous behaviour of
        // attempting both and reporting the failure (#916).
        $canSend = $this->connection->isConnected() || !$this->connection->isReconnectEnabled();

        $this->connection->unregisterSubscriber($this->subscriptionId);
        $this->connection->unregisterMetadataUpdateHandler($this->stream, "subscription-{$this->subscriptionId}");

        try {
            // A paused member stores nothing: its position may be older than the
            // one the active member has already stored (see
            // defaultConsumerUpdateHandler()). Inside the try so the id is still
            // released when the store fails (a loss not detected yet, or
            // reconnect off). The offset of a stream that was deleted and
            // recreated is not stored on the new one (#1104).
            if (
                $canSend
                && $this->isAutoCommitEnabled()
                && $this->name !== null
                && $this->messagesProcessed > 0
                && $this->active
                && !$this->subscription->isRestartPending()
            ) {
                $this->storeOffset($this->lastOffset);
            }

            // A lost subscription is already gone on the broker: Unsubscribe
            // would only earn SUBSCRIPTION_ID_NOT_EXIST.
            // Not so after an unanswered Subscribe: the broker may have the subscription.
            $unknown = $this->subscription->isSubscribeOutcomeUnknown();
            if ((!$this->subscription->isLost() || $unknown) && $canSend) {
                try {
                    $this->connection->request(
                        new UnsubscribeRequestV1($this->subscriptionId)
                    );
                } catch (ProtocolException $e) {
                    if (
                        !$unknown
                        || $e->getResponseCode() !== ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST
                        || $this->connection->wasThrownByHandler($e)
                    ) {
                        throw $e;
                    }
                }
            }
        } finally {
            // Nothing is sent for the released id from here on.
            $this->subscription->markSubscribeAnswered();
            $this->buffer = [];
            $this->bufferHead = 0;
            $this->unreadCount = 0;
            // No credit for a subscription that no longer exists.
            $this->pendingCredits = 0;
            // The id goes back to the pool even when the store or the Unsubscribe
            // fails — this consumer will never use it again either way (#388).
            if ($this->onClose instanceof Closure) {
                ($this->onClose)($this->subscriptionId);
            }
        }
    }

    /**
     * Whether close() has already run.
     *
     * @return bool True once close() has released the subscription; later calls to
     *                            close() are then no-ops.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Whether a count or a time trigger is set; either one enables the final store
     * on close() and on deactivation (#1252).
     */
    private function isAutoCommitEnabled(): bool
    {
        return $this->autoCommit > 0 || $this->autoCommitIntervalSeconds !== null;
    }

    /**
     * Set (or clear) the metrics collector reported to by this consumer (#1156).
     *
     * @param MetricsCollectorInterface|null $collector The collector, or null to disable.
     * Connection::setMetricsCollector() calls this for every tracked consumer.
     */
    public function setMetricsCollector(?MetricsCollectorInterface $collector): void
    {
        $this->metricsCollector = $collector;
    }

    private function notifyMessageDelivered(int $offset): void
    {
        if (!$this->metricsCollector instanceof MetricsCollectorInterface) {
            return;
        }
        try {
            $this->metricsCollector->messageDelivered($offset);
        } catch (Throwable $exception) {
            $this->logger->error('Metrics collector failed on messageDelivered', [
                'offset' => $offset,
                'exception' => $exception,
            ]);
        }
    }

    private function maybeAutoCommit(): void
    {
        if ($this->name === null || !$this->active) {
            return;
        }
        $countDue = $this->autoCommit > 0 && $this->messagesProcessed >= $this->autoCommit;
        // Time-based trigger (#1158): evaluated here, when messages are processed,
        // because PHP has no background timer thread; an idle consumer stores on
        // its next processed message (or on close()).
        $intervalDue = $this->autoCommitIntervalSeconds !== null
            && $this->messagesProcessed > 0
            && microtime(true) - $this->lastAutoCommitAt >= $this->autoCommitIntervalSeconds;
        if ($countDue || $intervalDue) {
            // The offset of the last processed message, the same convention as
            // storeOffset(): a resume adds 1 and starts at the next message (#930).
            $this->storeOffset($this->lastOffset);
            $this->messagesProcessed = 0;
            $this->lastAutoCommitAt = microtime(true);
        }
    }

    /**
     * The committed chunk id that the broker sent with the last chunk delivered to
     * this consumer (Deliver version 2): the id (first offset) of the last chunk
     * that was committed then. It can help to estimate the lag, for example as the
     * distance to Message::getOffset() of the last processed message. It is not the
     * offset of a processed message, so do not store it with storeOffset().
     *
     * The value belongs to the newest delivered chunk, whose messages can still be
     * unread. It changes only when a chunk arrives.
     *
     * @return int|null Null before the first chunk of the current subscription (also
     *                  after a re-subscribe or a reconnect), and when the broker
     *                  sends Deliver version 1 (older than RabbitMQ 3.11, or no
     *                  command version exchange).
     */
    public function getCommittedChunkId(): ?int
    {
        return $this->committedChunkId;
    }

    /**
     * Current in-flight chunk target (see creditWindowBytes in the constructor).
     *
     * @return int Number of chunks the adaptive credit window currently wants in
     *             flight (never below initialCredit, never above MAX_CREDIT).
     */
    public function getCreditTarget(): int
    {
        return $this->creditTarget;
    }

    /**
     * Fold a delivered chunk's size into the running average and re-derive the
     * in-flight chunk target. When the target grows, the missing credit units are
     * queued as pending so sendPendingCredits() grants them; when it shrinks, the
     * replacement credit stays withheld until in-flight credit drops below it.
     */
    private function observeChunkSize(int $chunkBytes): void
    {
        if ($this->creditWindowBytes <= 0) {
            return;
        }
        $this->avgChunkBytes = $this->avgChunkBytes <= 0.0
            ? (float) $chunkBytes
            : $this->avgChunkBytes * 0.8 + $chunkBytes * 0.2;

        $wanted = (int) ceil($this->creditWindowBytes / max(1.0, $this->avgChunkBytes));
        $this->creditTarget = min(self::MAX_CREDIT, max($this->initialCredit, $wanted));

        $missing = $this->creditTarget - ($this->creditsInFlight + $this->pendingCredits);
        if ($missing > 0) {
            $this->pendingCredits = min(self::MAX_CREDIT, $this->pendingCredits + $missing);
        }
    }

    /**
     * The stored credit rejection, null when there is none.
     *
     * @internal For SuperStreamConsumer; not part of the public API.
     *
     * @return ProtocolException|null The rejection, or null while the broker accepted every grant.
     */
    public function getCreditError(): ?ProtocolException
    {
        return $this->creditError;
    }

    private function throwWriteError(): void
    {
        $error = $this->takeWriteError();
        if ($error instanceof Throwable) {
            throw $error;
        }
    }

    /**
     * Return the write failure that the next call would throw, and forget it.
     *
     * @internal For SuperStreamConsumer; not part of the public API.
     *
     * @return Throwable|null The stored failure, or null when no write failed.
     */
    public function takeWriteError(): ?Throwable
    {
        $error = $this->writeError;
        $this->writeError = null;

        return $error;
    }

    private function throwCreditError(): void
    {
        if ($this->creditError instanceof ProtocolException) {
            throw $this->creditError;
        }
    }

    /**
     * Grant back credit (chunk units) that was previously withheld, as far as
     * buffer headroom (message units, checked as a threshold — see class docblock)
     * and the adaptive creditTarget cap on outstanding (in-flight) credit allow.
     */
    private function sendPendingCredits(): void
    {
        // The broker answers a Credit for an inactive single-active-consumer
        // subscription with PRECONDITION_FAILED. The credit waits until activation.
        // A lost subscription has no broker-side credit to grant (#884). Its credit
        // is granted again by resubscribeIfLost().
        if (
            $this->creditError instanceof ProtocolException
            || $this->subscription->isLost()
            || !$this->active
            || $this->pendingCredits <= 0
        ) {
            return;
        }

        // No credit is granted at all while the buffer is at/over its message
        // bound; a chunk already in flight may still land (it's never dropped),
        // but no new one is invited until the buffer drains below the limit.
        if ($this->unreadCount >= $this->maxBufferSize) {
            return;
        }

        $creditHeadroom = $this->creditTarget - $this->creditsInFlight;
        $creditsToSend = min($this->pendingCredits, $creditHeadroom, self::MAX_CREDIT);
        if ($creditsToSend <= 0) {
            return;
        }

        $this->connection->sendMessage(
            new CreditRequestV1($this->subscriptionId, $creditsToSend)
        );
        $this->pendingCredits -= $creditsToSend;
        $this->creditsInFlight += $creditsToSend;
    }
}

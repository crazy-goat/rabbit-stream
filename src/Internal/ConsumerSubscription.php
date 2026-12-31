<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use Closure;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Request\UnsubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;
use WeakMap;

/**
 * Subscription lifecycle of a {@see \CrazyGoat\RabbitStream\Client\Consumer}: the lost/recreated
 * flags, the re-subscribe back-off and the StreamStats probe that tells a
 * deleted-and-recreated stream from a leader move. Moved from Consumer
 * (#917 stage 5); the Consumer keeps its public API and delegates to one
 * instance of this class.
 *
 * This class owns only the subscription-lifecycle state. Delivery state
 * (buffer, credits, active flag, credit error) stays in the Consumer: the
 * reset of a lost subscription therefore delegates that half to the
 * Consumer through the injected callback, and sending the Subscribe frame
 * (which sets the delivery-offset filter and the in-flight credits) stays
 * in the Consumer as the injected send callable of resubscribeIfLost().
 *
 * @internal Not part of the public API; may change in any release.
 */
final class ConsumerSubscription
{
    private const RESUBSCRIBE_INITIAL_BACKOFF = 0.05;
    private const RESUBSCRIBE_MAX_BACKOFF = 1.0;

    /**
     * Timeout of the StreamStats probe that runs inside the MetadataUpdate
     * dispatch (see detectStreamRecreated()). A deleted stream answers at
     * once and a leader move answers from the new leader; a timeout only makes
     * the probe inconclusive, so it must not stall the read loop for long.
     * The probe runs while read()/readOne() service the frame, so a caller
     * timeout can be overrun by up to this value.
     */
    private const STREAM_IDENTITY_PROBE_TIMEOUT = 5.0;

    /**
     * Bounds of the StreamStats and Unsubscribe requests of a re-subscribe (#1256).
     * The wait is what is left of the caller's read, but at least the floor, so
     * that a short read() can still make progress, and at most the maximum. The
     * floor doubles after a request without a reply, up to 30 s (the default of
     * StreamConnection::request()), so a slow broker is not asked with a too
     * short wait for ever.
     */
    private float $minRequestTimeout = 1.0;
    private float $maxRequestTimeout = 5.0;
    private float $maxRequestFloor = 30.0;

    /**
     * Timeout of the Subscribe of a re-subscribe. It does not follow the caller's
     * read timeout: a Subscribe that is given up is removed and sent again, so a
     * short wait would loop on a slow but healthy broker. A local broker answers
     * in milliseconds; 10 s also covers a member lookup during a leader election.
     * It doubles after a Subscribe without a reply, up to the 30 s that
     * StreamConnection::request() waits by default.
     */
    private float $initialSubscribeTimeout = 10.0;
    private float $maxSubscribeTimeout = 30.0;

    private int $requestTimeouts = 0;
    private int $subscribeTimeouts = 0;

    /** End of the caller's read, or null when there is none. */
    private ?float $readDeadline = null;

    /** True while resubscribeIfLost() runs, to stop a nested call (#1282). */
    private bool $resubscribing = false;

    /**
     * True from the moment a Subscribe is sent until the broker's answer to it is
     * read. While it stays true after the request ended (no reply in time, or a
     * handler threw during the wait), the broker may or may not have the
     * subscription, so it is removed before the id is used again (#1256).
     */
    private bool $subscribeOutcomeUnknown = false;

    /**
     * Set by a MetadataUpdate for the stream: the broker dropped the
     * subscription. read()/readOne() re-subscribe transparently (with back-off
     * while the stream is being recreated) before waiting for messages.
     */
    private bool $subscriptionLost = false;

    /**
     * Set once the stream was seen to be gone while the subscription was lost:
     * it was deleted (STREAM_NOT_EXIST), or recreated and still empty or shorter
     * than what was consumed. All mean that the offsets the consumer processed no
     * longer describe the stream, so the next resume restarts from the original
     * OffsetSpec. A leader move keeps the stream's data and leaves this false.
     */
    private bool $streamRecreated = false;

    /**
     * Last offset processed in the replaced stream, for the log record: the
     * Consumer forgets it before the Subscribe, which can need several attempts.
     */
    private ?int $replacedStreamOffset = null;

    /**
     * Public verdict behind Consumer::wasStreamRecreated(). Unlike
     * $streamRecreated, which only steers the pending resume, it is never
     * cleared: the application must be able to read it after the resume.
     */
    private bool $restartedAfterRecreate = false;

    /**
     * Probe verdicts by MetadataUpdate frame: StreamConnection gives one frame
     * object to the handlers of every consumer of the stream, so they share one
     * probe (#1105). The entry goes away with the frame.
     *
     * @var WeakMap<object, bool>|null
     */
    private static ?WeakMap $probeVerdicts = null;

    /** A restart on a recreated stream that is not logged yet. */
    private bool $restartUnlogged = false;

    private float $nextResubscribeAt = 0.0;
    private float $resubscribeBackoff = self::RESUBSCRIBE_INITIAL_BACKOFF;
    private int $resubscribeCount = 0;

    /** @var Closure(): void */
    private readonly Closure $resetDeliveryState;

    /**
     * @param StreamConnection $connection Connection the consumer subscribes on.
     * @param int $subscriptionId Subscription id of the consumer, for the log record.
     * @param string $stream Stream to consume from.
     * @param OffsetSpec $offset Initial offset of the consumer (inclusive).
     * @param array<int, string> $filterValues Filter values for Subscribe properties.
     * @param bool $matchUnfiltered Whether unfiltered messages are delivered too.
     * @param bool $singleActiveConsumer Whether this is a single-active consumer.
     * @param string|null $name Consumer name (single-active grouping / StoreOffset reference).
     * @param string|null $superStream Super-stream name, or null for a plain stream.
     * @param callable $resetDeliveryState Clears the Consumer's delivery state
     *                                     (buffer, credits, active flag) when a
     *                                     subscription is reset; see
     *                                     resetForLostSubscription().
     * @param LoggerInterface $logger Receives the warning about a recreated stream.
     */
    public function __construct(
        private readonly StreamConnection $connection,
        private readonly int $subscriptionId,
        private readonly string $stream,
        private readonly OffsetSpec $offset,
        private readonly array $filterValues,
        private readonly bool $matchUnfiltered,
        private readonly bool $singleActiveConsumer,
        private readonly ?string $name,
        private readonly ?string $superStream,
        callable $resetDeliveryState,
        private readonly LoggerInterface $logger,
    ) {
        $this->resetDeliveryState = Closure::fromCallable($resetDeliveryState);
    }

    public function isLost(): bool
    {
        return $this->subscriptionLost;
    }

    /**
     * Whether the stream is known to be recreated and the restart on it is still
     * pending, so the processed offset does not belong to the current stream.
     */
    public function isRestartPending(): bool
    {
        return $this->streamRecreated;
    }

    /**
     * Whether a re-subscribe of this consumer restarted from the original
     * OffsetSpec because the stream was deleted and recreated.
     */
    public function wasStreamRecreated(): bool
    {
        return $this->restartedAfterRecreate;
    }

    public function getResubscribeCount(): int
    {
        return $this->resubscribeCount;
    }

    public function getNextResubscribeAt(): float
    {
        return $this->nextResubscribeAt;
    }

    public function isResubscribing(): bool
    {
        return $this->resubscribing;
    }

    public function isSubscribeOutcomeUnknown(): bool
    {
        return $this->subscribeOutcomeUnknown;
    }

    public function markSubscribeSent(): void
    {
        $this->subscribeOutcomeUnknown = true;
    }

    /** The broker accepted or rejected the Subscribe. Must not do I/O. */
    public function markSubscribeAnswered(): void
    {
        $this->subscribeOutcomeUnknown = false;
    }

    public function setReadDeadline(?float $deadline): void
    {
        $this->readDeadline = $deadline;
    }

    public function getReadDeadline(): ?float
    {
        return $this->readDeadline;
    }

    public function getSubscribeTimeout(): float
    {
        return min($this->maxSubscribeTimeout, $this->initialSubscribeTimeout * 2 ** $this->subscribeTimeouts);
    }

    private function requestTimeout(): float
    {
        $remaining = $this->readDeadline === null
            ? $this->maxRequestTimeout
            : $this->readDeadline - microtime(true);
        $floor = min($this->maxRequestFloor, $this->minRequestTimeout * 2 ** $this->requestTimeouts);

        return max($floor, min($this->maxRequestTimeout, $remaining));
    }

    /**
     * @param bool $hasProcessedMessage Whether the consumer already read a message.
     * @param object|null $update The MetadataUpdate frame that reported the loss.
     */
    public function onStreamUnavailable(bool $hasProcessedMessage, ?object $update = null): void
    {
        // The probe below reads frames, so it can dispatch another MetadataUpdate
        // for the same stream before it returns. Probe only on the transition to
        // lost: a repeated frame is the same loss event and must not nest another
        // probe (each level could wait for the whole probe timeout).
        $wasLost = $this->subscriptionLost;
        $this->subscriptionLost = true;
        // Probe before anything else can consume the news: the broker answers a
        // stats request for a deleted stream with STREAM_NOT_EXIST, and a leader
        // move still reports the stream. Only an unanswered question keeps the
        // old heuristics (see detectStreamRecreated()).
        if (!$wasLost && !$this->streamRecreated && $this->detectStreamRecreated($hasProcessedMessage, $update)) {
            $this->streamRecreated = true;
        }
        $this->resetForLostSubscription();
    }

    /**
     * Mark the subscription lost after the connection was re-established
     * (GitHub #916), without touching a recreate verdict that an earlier
     * MetadataUpdate already proved: the #933 resume logic must still restart
     * from the original OffsetSpec when the socket dropped before the
     * re-subscribe could run, and only resubscribeIfLost() may clear it.
     */
    public function markLostForReconnect(): void
    {
        $this->subscriptionLost = true;
        // The new socket never saw a Subscribe of this consumer.
        $this->subscribeOutcomeUnknown = false;
        // $streamRecreated is deliberately left as it is: a MetadataUpdate may
        // already have proven that the stream was deleted and recreated, and
        // that evidence must survive until the resubscribe consumes it (#933).
        $this->resetForLostSubscription();
    }

    /**
     * Drop everything that belonged to a subscription the broker no longer knows.
     *
     * Shared by the MetadataUpdate path (onStreamUnavailable()) and the
     * automatic reconnect path (markLostForReconnect()). The delivery half
     * (buffer, credits, active flag, credit error) lives in the Consumer
     * and runs through the injected callback; the back-off state is reset
     * here so the next re-subscribe attempt is due immediately.
     */
    public function resetForLostSubscription(): void
    {
        ($this->resetDeliveryState)();
        $this->resubscribeBackoff = self::RESUBSCRIBE_INITIAL_BACKOFF;
        $this->nextResubscribeAt = microtime(true);
    }

    /**
     * Try once to re-establish a lost subscription.
     *
     * @param bool $hasProcessedMessage Whether the consumer already read a message.
     * @param int $lastOffset Offset of the last processed message.
     * @param callable(OffsetSpec, bool, Closure(): void): void $sendSubscribe Sends the
     *        Subscribe frame for the resume offset (Consumer::sendSubscribe()). The flag
     *        is true when the stream was recreated: the caller must first forget its old
     *        position. It must call the closure once, when the broker's acceptance is
     *        read: from then on the subscription is live, and a later MetadataUpdate
     *        loses it again, also before $sendSubscribe returns (#1270).
     * @return bool|null Null when the subscription was never lost, true when it
     *                   is live again, false when it was lost again while the
     *                   Subscribe was waited for, the stream is still
     *                   missing/unavailable, or its statistics are not settled
     *                   after a leader election, or a request got no reply in time,
     *                   and the next attempt is scheduled (back-off). Also false,
     *                   without a request, for a nested call.
     * @throws ProtocolException If the broker rejects the re-subscribe with any
     *                            error other than STREAM_NOT_EXIST / STREAM_NOT_AVAILABLE.
     * @throws UnexpectedResponseException If the StreamStats reply used to pick the
     *                            resume offset is not a StreamStats response.
     * @throws \CrazyGoat\RabbitStream\Exception\ConnectionException If the socket is not connected or a re-subscribe
     *                            write/read fails.
     * @throws \CrazyGoat\RabbitStream\Exception\DeserializationException If a re-subscribe response frame cannot be
     *                            deserialized.
     * @throws TimeoutException If a write cannot start in time, or a handler that runs during the wait
     *                            throws it. A re-subscribe request without a reply is retried, not thrown.
     * @throws InvalidArgumentException If the re-subscribe Subscribe frame exceeds the
     *                            negotiated outgoing frame size.
     */
    public function resubscribeIfLost(bool $hasProcessedMessage, int $lastOffset, callable $sendSubscribe): ?bool
    {
        if (!$this->subscriptionLost) {
            return null;
        }
        // A handler run by a re-subscribe (also by the reconnect inside it) can
        // read this consumer: a second Subscribe with the same id would be rejected.
        if ($this->resubscribing || microtime(true) < $this->nextResubscribeAt) {
            return false;
        }

        $this->resubscribing = true;
        try {
            return $this->resubscribe($hasProcessedMessage, $lastOffset, $sendSubscribe);
        } finally {
            $this->resubscribing = false;
        }
    }

    /**
     * The reconnect of ensureConnected(), when there is one to do. A request does
     * it too, but too late for the callers of this method: see Consumer::sendSubscribe().
     */
    public function reconnectIfLost(): void
    {
        if ($this->connection->isReconnectEnabled() && !$this->connection->isConnected()) {
            $this->connection->ensureConnected();
        }
    }

    /**
     * @param callable(OffsetSpec, bool, Closure(): void): void $sendSubscribe
     */
    private function resubscribe(bool $hasProcessedMessage, int $lastOffset, callable $sendSubscribe): bool
    {
        // Outside the try below: a failed reconnect is not a request without a reply.
        $this->reconnectIfLost();

        $resubscribedBefore = $this->resubscribeCount;
        $subscribing = false;
        try {
            if ($this->subscribeOutcomeUnknown) {
                $this->removeUnconfirmedSubscription();
            }
            $resume = $this->resumeOffset($hasProcessedMessage, $lastOffset);
            if (!$resume instanceof OffsetSpec) {
                $this->scheduleRetry();
                return false;
            }
            if ($this->streamRecreated && $hasProcessedMessage) {
                $this->replacedStreamOffset = $lastOffset;
            }
            $subscribing = true;
            $sendSubscribe($resume, $this->streamRecreated, $this->confirmResubscribed(...));
        } catch (TimeoutException $e) {
            // Only a request of this method that got no reply is retried here.
            // A write that could not start is thrown, as is a handler's timeout.
            if (
                $this->resubscribeCount !== $resubscribedBefore
                || !$this->connection->isReplyTimeout($e)
                || $this->connection->wasThrownByHandler($e)
            ) {
                throw $e;
            }
            if ($subscribing) {
                $this->subscribeTimeouts++;
            } else {
                $this->requestTimeouts++;
            }
            $this->logger->warning('No reply while re-subscribing, retrying', [
                'subscriptionId' => $this->subscriptionId,
                'stream' => $this->stream,
                'exception' => $e,
            ]);
            $this->scheduleRetry();
            return false;
        } catch (ProtocolException $e) {
            // Once the Subscribe is accepted, the error comes from a later frame
            // and says nothing about this subscription.
            if ($this->resubscribeCount !== $resubscribedBefore || $this->connection->wasThrownByHandler($e)) {
                throw $e;
            }
            $retryable = in_array(
                $e->getResponseCode(),
                [ResponseCodeEnum::STREAM_NOT_EXIST, ResponseCodeEnum::STREAM_NOT_AVAILABLE],
                true
            );
            if (!$retryable) {
                throw $e;
            }
            if ($e->getResponseCode() === ResponseCodeEnum::STREAM_NOT_EXIST) {
                // The stream was deleted while we were trying to re-subscribe,
                // so whatever is created next starts its offsets over.
                $this->streamRecreated = true;
            }
            $this->scheduleRetry();
            return false;
        } finally {
            $this->logRestart();
        }

        return !$this->subscriptionLost;
    }

    /**
     * Unsubscribe the id of a Subscribe whose answer never arrived. The broker
     * reads the frames in order, so it has handled that Subscribe by now, and
     * "no such subscription" means that it did not create it.
     */
    private function removeUnconfirmedSubscription(): void
    {
        try {
            $this->connection->request(new UnsubscribeRequestV1($this->subscriptionId), $this->requestTimeout());
        } catch (ProtocolException $e) {
            if (
                $e->getResponseCode() !== ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST
                || $this->connection->wasThrownByHandler($e)
            ) {
                throw $e;
            }
        }
        $this->subscribeOutcomeUnknown = false;
        // A ConsumerUpdate of the removed subscription may have activated the member.
        ($this->resetDeliveryState)();
    }

    /**
     * The broker accepted the first Subscribe: a loss reported before its reply
     * was read is about an earlier subscription.
     */
    public function confirmSubscribed(): void
    {
        $this->subscriptionLost = false;
    }

    /**
     * The broker accepted the re-subscribe. Runs while the reply is read, before
     * any later frame, so it must not do I/O.
     */
    private function confirmResubscribed(): void
    {
        $this->subscriptionLost = false;
        if ($this->streamRecreated) {
            $this->restartedAfterRecreate = true;
            $this->restartUnlogged = true;
        }
        // The position now refers to the stream that answered the Subscribe;
        // a later loss is judged on its own evidence.
        $this->streamRecreated = false;
        $this->resubscribeCount++;
        $this->requestTimeouts = 0;
        $this->subscribeTimeouts = 0;
    }

    /**
     * Reported only after the Subscribe succeeded: retries of one recreate give
     * one record, and a stream that stays deleted gives none.
     */
    private function logRestart(): void
    {
        if (!$this->restartUnlogged) {
            return;
        }
        $lastOffset = $this->replacedStreamOffset;
        $this->restartUnlogged = false;
        $this->replacedStreamOffset = null;
        $this->logger->warning(sprintf(
            'Consumer %d on stream "%s" restarted from its initial OffsetSpec: '
            . 'the stream was deleted and recreated',
            $this->subscriptionId,
            $this->stream
        ), [
            'subscriptionId' => $this->subscriptionId,
            'stream' => $this->stream,
            'lastOffset' => $lastOffset,
        ]);
    }

    private function scheduleRetry(): void
    {
        $this->nextResubscribeAt = microtime(true) + $this->resubscribeBackoff;
        $this->resubscribeBackoff = min($this->resubscribeBackoff * 2, self::RESUBSCRIBE_MAX_BACKOFF);
    }

    /**
     * The resume offset one past a stored last-processed offset. The broker
     * stores a bare uint64, so the stored value can be PHP_INT_MAX, which
     * cannot be incremented: $offset + 1 becomes a float and OffsetSpec::offset()
     * would raise a TypeError outside the library exception hierarchy (#1108).
     *
     * @throws ProtocolException When the stored offset cannot be incremented.
     */
    public static function nextOffsetAfter(int $storedOffset): int
    {
        if ($storedOffset === PHP_INT_MAX) {
            throw new ProtocolException(sprintf(
                'Cannot resume past stored offset %d: it cannot be incremented',
                $storedOffset
            ));
        }

        return $storedOffset + 1;
    }

    /**
     * Where to resume after the broker dropped the subscription, or null when
     * the stream statistics do not tell yet and the caller must retry.
     *
     * A leader move keeps the stream's data, so continuing right after the last
     * processed message is correct. A deleted and recreated stream starts its
     * offsets over: continuing at the old offset would skip the first messages
     * of the new stream (or wait forever until it grew past that offset), so the
     * consumer restarts from its original OffsetSpec.
     *
     * StreamStats has no field that identifies a stream across a recreate, so
     * the evidence is the stream's content (see also detectStreamRecreated()):
     *
     * - `committed_offset` >= lastOffset: the data is there, resume after it.
     * - The commit position is not settled: retry. It is not stored on disk, so
     *   after a leader election a replicated stream reports `committed_offset`
     *   and `committed_chunk_id` -1 until a quorum has confirmed the log again
     *   (5-160 ms on RabbitMQ 4), and it can then rise in steps. The log itself
     *   is known at once: `last_chunk_id` is >= 0, or >= lastOffset.
     * - Otherwise the stream is shorter than what was consumed: recreated.
     *
     * The last rule can be wrong on a healthy stream when `committed_offset` is
     * >= 0 but still rising and lastOffset is inside the last chunk, or when the
     * answering node is a new or lagging replica. A restart is the smaller harm
     * there: it delivers messages again, while a missed recreate skips messages.
     *
     * A recreate that is complete and repopulated past lastOffset before the
     * client services the MetadataUpdate looks like a healthy stream. It resumes
     * at lastOffset + 1 and can skip messages.
     *
     * Brokers before RabbitMQ 4.3 do not report `committed_offset`, and a replica
     * that follows an older leader during a rolling upgrade reports it as -1 next
     * to a valid `committed_chunk_id`. Both resume after lastOffset.
     * `committed_chunk_id` is only the first offset of the last committed chunk,
     * so it can be lower than lastOffset and cannot replace the comparison.
     */
    private function resumeOffset(bool $hasProcessedMessage, int $lastOffset): ?OffsetSpec
    {
        if (!$hasProcessedMessage) {
            return $this->offset;
        }
        if ($this->streamRecreated) {
            return $this->offset;
        }
        $response = $this->connection->request(new StreamStatsRequestV1($this->stream), $this->requestTimeout());
        if (!$response instanceof StreamStatsResponseV1) {
            throw UnexpectedResponseException::create(StreamStatsResponseV1::class, $response);
        }
        $stats = self::statsByKey($response);
        $committedOffset = $stats['committed_offset'] ?? null;
        if ($committedOffset === -1 && ($stats['committed_chunk_id'] ?? -1) >= 0) {
            $committedOffset = null;
        }
        if ($committedOffset === null || $committedOffset >= $lastOffset) {
            return OffsetSpec::offset(self::nextOffsetAfter($lastOffset));
        }
        // Without last_chunk_id (no known broker) the log counts as committed.
        $lastChunkId = $stats['last_chunk_id'] ?? $committedOffset;
        if ($lastChunkId >= $lastOffset || ($committedOffset < 0 && $lastChunkId >= 0)) {
            return null;
        }
        // Remembered, because a failed Subscribe is retried and the new stream
        // can grow past lastOffset in the meantime.
        $this->streamRecreated = true;
        return $this->offset;
    }

    /** @return array<string, int> */
    private static function statsByKey(StreamStatsResponseV1 $response): array
    {
        $stats = [];
        foreach ($response->getStats() as $stat) {
            $stats[$stat->getKey()] = $stat->getValue();
        }
        return $stats;
    }

    /**
     * Whether the stream this consumer read from is gone.
     *
     * Runs while the subscription is lost. The broker answers a stats request
     * for a stream that no longer exists with STREAM_NOT_EXIST; a stream that
     * was recreated but has received no message yet reports both
     * `committed_offset` and `last_chunk_id` as -1. A stream this consumer has
     * already read from keeps its log through a leader move. `committed_offset`
     * -1 alone proves nothing: a healthy stream reports it for a short time after
     * a leader election, next to a `last_chunk_id` >= 0 (see resumeOffset()).
     * Every other outcome (a timeout, a leader that is not elected yet,
     * an unexpected reply) is inconclusive and leaves the resume heuristics in
     * resumeOffset() in charge; the caller keeps retrying the re-subscribe and
     * a STREAM_NOT_EXIST answer there also marks the stream as recreated.
     *
     * One MetadataUpdate frame gets at most one probe for all consumers of the
     * stream on the connection (#1105). Sharing is safe because the verdict
     * depends only on the reply, not on the consumer's offset; a consumer that
     * has read nothing is never marked. An inconclusive verdict is shared too:
     * the probe is deliberately not repeated, so no more requests meet a leader
     * election. resumeOffset() is the only retry, and it has limits. It runs at
     * the consumer's next read, not in the dispatch, so after an inconclusive
     * probe a stream that is recreated and grows past lastOffset before that
     * read is missed and messages are skipped; no consumer gets an earlier
     * probe of its own. It backs off while the stream is unavailable or its
     * statistics are not settled, or the request gets no reply; an unexpected
     * reply is thrown.
     *
     * The answers were verified on RabbitMQ 4.4. A broker that does not report
     * `committed_offset` (before RabbitMQ 4.3) leaves the answer inconclusive.
     * A reply without `last_chunk_id` (no known broker) is judged by
     * `committed_offset` alone.
     */
    private function detectStreamRecreated(bool $hasProcessedMessage, ?object $update): bool
    {
        if (!$hasProcessedMessage) {
            return false;
        }
        if ($update === null) {
            return $this->probeStreamRecreated();
        }
        self::$probeVerdicts ??= new WeakMap();

        return self::$probeVerdicts[$update] ??= $this->probeStreamRecreated();
    }

    private function probeStreamRecreated(): bool
    {
        try {
            $response = $this->connection->request(
                new StreamStatsRequestV1($this->stream),
                self::STREAM_IDENTITY_PROBE_TIMEOUT
            );
        } catch (ProtocolException $exception) {
            return $exception->getResponseCode() === ResponseCodeEnum::STREAM_NOT_EXIST;
        } catch (Throwable) {
            return false;
        }
        if (!$response instanceof StreamStatsResponseV1) {
            return false;
        }
        $stats = self::statsByKey($response);

        return isset($stats['committed_offset'])
            && $stats['committed_offset'] < 0
            && ($stats['last_chunk_id'] ?? -1) < 0;
    }

    /** @return array<string, string> */
    public function buildSubscribeProperties(): array
    {
        $properties = [];
        foreach ($this->filterValues as $index => $value) {
            $properties["filter.{$index}"] = $value;
        }
        if ($this->filterValues !== []) {
            $properties['match-unfiltered'] = $this->matchUnfiltered ? 'true' : 'false';
        }
        if ($this->singleActiveConsumer) {
            // The broker groups single active consumers by this "name" property
            // (the same reference used for StoreOffset/QueryOffset) — it rejects
            // single-active-consumer=true without it.
            $properties['single-active-consumer'] = 'true';
            $properties['name'] = (string) $this->name;
        }
        if ($this->superStream !== null) {
            $properties['super-stream'] = $this->superStream;
        }
        return $properties;
    }
}

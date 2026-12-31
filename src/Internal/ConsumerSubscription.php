<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use Psr\Log\LoggerInterface;
use Throwable;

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

    private float $nextResubscribeAt = 0.0;
    private float $resubscribeBackoff = self::RESUBSCRIBE_INITIAL_BACKOFF;
    private int $resubscribeCount = 0;

    /** @var \Closure(): void */
    private readonly \Closure $resetDeliveryState;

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
        $this->resetDeliveryState = \Closure::fromCallable($resetDeliveryState);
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

    public function onStreamUnavailable(bool $hasProcessedMessage): void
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
        if (!$wasLost && !$this->streamRecreated && $this->detectStreamRecreated($hasProcessedMessage)) {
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
     * @param callable(OffsetSpec, bool): void $sendSubscribe Sends the Subscribe frame
     *        for the resume offset (Consumer::sendSubscribe()). The flag is true when
     *        the stream was recreated: the caller must first forget its old position.
     * @return bool|null Null when the subscription was never lost, true when it
     *                   is live again, false when the stream is still
     *                   missing/unavailable and the next attempt is scheduled
     *                   (back-off).
     * @throws ProtocolException If the broker rejects the re-subscribe with any
     *                            error other than STREAM_NOT_EXIST / STREAM_NOT_AVAILABLE.
     * @throws UnexpectedResponseException If the StreamStats reply used to pick the
     *                            resume offset is not a StreamStats response.
     * @throws \CrazyGoat\RabbitStream\Exception\ConnectionException If the socket is not connected or a re-subscribe
     *                            write/read fails.
     * @throws \CrazyGoat\RabbitStream\Exception\DeserializationException If a re-subscribe response frame cannot be
     *                            deserialized.
     * @throws \CrazyGoat\RabbitStream\Exception\TimeoutException If a re-subscribe response does not arrive in time.
     * @throws \InvalidArgumentException If the re-subscribe Subscribe frame exceeds the
     *                            negotiated outgoing frame size.
     */
    public function resubscribeIfLost(bool $hasProcessedMessage, int $lastOffset, callable $sendSubscribe): ?bool
    {
        if (!$this->subscriptionLost) {
            return null;
        }
        if (microtime(true) < $this->nextResubscribeAt) {
            return false;
        }

        try {
            $resume = $this->resumeOffset($hasProcessedMessage, $lastOffset);
            if ($this->streamRecreated && $hasProcessedMessage) {
                $this->replacedStreamOffset = $lastOffset;
            }
            $sendSubscribe($resume, $this->streamRecreated);
        } catch (ProtocolException $e) {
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
            $this->nextResubscribeAt = microtime(true) + $this->resubscribeBackoff;
            $this->resubscribeBackoff = min($this->resubscribeBackoff * 2, self::RESUBSCRIBE_MAX_BACKOFF);
            return false;
        }

        $restarted = $this->streamRecreated;
        $replacedStreamOffset = $this->replacedStreamOffset;
        $this->subscriptionLost = false;
        // The position now refers to the stream that answered the Subscribe;
        // a later loss is judged on its own evidence.
        $this->streamRecreated = false;
        $this->replacedStreamOffset = null;
        $this->resubscribeCount++;
        // Reported only here, after the Subscribe succeeded: retries of one
        // recreate give one record, and a stream that stays deleted gives none.
        if ($restarted) {
            $this->restartedAfterRecreate = true;
            $this->logger->warning(sprintf(
                'Consumer %d on stream "%s" restarted from its initial OffsetSpec: '
                . 'the stream was deleted and recreated',
                $this->subscriptionId,
                $this->stream
            ), [
                'subscriptionId' => $this->subscriptionId,
                'stream' => $this->stream,
                'lastOffset' => $replacedStreamOffset,
            ]);
        }
        return true;
    }

    /**
     * Where to resume after the broker dropped the subscription.
     *
     * A leader move keeps the stream's data, so continuing right after the last
     * processed message is correct. A deleted and recreated stream starts its
     * offsets over: continuing at the old offset would skip the first messages
     * of the new stream (or wait forever until it grew past that offset), so the
     * consumer restarts from its original OffsetSpec.
     *
     * StreamStats has no field that identifies a stream across a recreate: a
     * new stream starts again at `first_chunk_id` 0, `last_chunk_id` 0,
     * `committed_chunk_id` 0 and `committed_offset` 0, exactly like one that
     * never changed (RabbitMQ 4.4). The identity used here is therefore the
     * stream's content, sampled while the subscription is down
     * (see detectStreamRecreated()): a stream this consumer read from cannot
     * report an empty stream after a leader move, and STREAM_NOT_EXIST means it
     * was deleted. Such a recreate sets `$streamRecreated` and short-circuits
     * this method.
     *
     * Without that evidence the `committed_offset` check below still catches a
     * recreated stream that is shorter than what was consumed, and keeps a
     * leader move resuming after the last processed message.
     *
     * The probe runs when the client services the MetadataUpdate, not when the
     * broker sends it. A recreate that is complete (and repopulated past
     * lastOffset) before that moment looks like a healthy stream and still
     * resumes at lastOffset + 1, so it can skip messages: StreamStats has no
     * field that survives a recreate to detect it.
     *
     * `committed_chunk_id` is only the first message offset in the last committed
     * chunk, so it can be lower than lastOffset during normal consumption and
     * must not be used for this comparison.
     */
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
    private function resumeOffset(bool $hasProcessedMessage, int $lastOffset): OffsetSpec
    {
        if (!$hasProcessedMessage) {
            return $this->offset;
        }
        if ($this->streamRecreated) {
            return $this->offset;
        }
        $response = $this->connection->request(new StreamStatsRequestV1($this->stream));
        if (!$response instanceof StreamStatsResponseV1) {
            throw UnexpectedResponseException::create(StreamStatsResponseV1::class, $response);
        }
        foreach ($response->getStats() as $stat) {
            if ($stat->getKey() === 'committed_offset') {
                if ($stat->getValue() < $lastOffset) {
                    // Remembered, because a failed Subscribe is retried and the
                    // new stream can grow past lastOffset in the meantime.
                    $this->streamRecreated = true;
                    return $this->offset;
                }
                break;
            }
        }
        return OffsetSpec::offset(self::nextOffsetAfter($lastOffset));
    }

    /**
     * Whether the stream this consumer read from is gone.
     *
     * Runs while the subscription is lost. The broker answers a stats request
     * for a stream that no longer exists with STREAM_NOT_EXIST; a stream that
     * was recreated but has received no message yet reports
     * `committed_offset` -1. A stream this consumer has already read from
     * keeps its data through a leader move, so neither answer can come from a
     * move. Every other outcome (a timeout, a leader that is not elected yet,
     * an unexpected reply) is inconclusive and leaves the resume heuristics in
     * resumeOffset() in charge; the caller keeps retrying the re-subscribe and
     * a STREAM_NOT_EXIST answer there also marks the stream as recreated.
     *
     * The `committed_offset` -1 answer for an empty stream and the four
     * StreamStats keys were verified on RabbitMQ 4.4. A broker that reports the
     * key differently (the library supports RabbitMQ 3.9+) leaves the answer
     * inconclusive, so the committed-offset check in resumeOffset() still
     * applies; that is the behaviour before this probe existed, not a
     * regression.
     */
    private function detectStreamRecreated(bool $hasProcessedMessage): bool
    {
        if (!$hasProcessedMessage) {
            return false;
        }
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
        foreach ($response->getStats() as $stat) {
            if ($stat->getKey() === 'committed_offset') {
                return $stat->getValue() < 0;
            }
        }
        return false;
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

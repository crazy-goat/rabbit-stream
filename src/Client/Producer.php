<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Client;

use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;
use CrazyGoat\RabbitStream\Contract\ProducerInterface;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ClosedProducerException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Internal\ProducerDeclaration;
use CrazyGoat\RabbitStream\Request\DeletePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\PublishRequestV1;
use CrazyGoat\RabbitStream\Request\PublishRequestV2;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Util\ReferenceLength;
use CrazyGoat\RabbitStream\VO\PublishedMessage;
use CrazyGoat\RabbitStream\VO\PublishedMessageV2;
use CrazyGoat\RabbitStream\VO\PublishedSubBatch;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * High-level publisher for one stream.
 *
 * Recovery after MetadataUpdate: when the broker reports the stream as
 * unavailable (deleted, leader moved) it also forgets every publisher declared
 * on it. The producer registers a per-stream handler on the connection
 * ({@see StreamConnection::registerMetadataUpdateHandler()}) and marks itself
 * stale; the next send()/sendBatch()/sendBatchCompressed()/sendWithFilter() re-runs DeclarePublisher
 * (retrying with back-off for up to $redeclareTimeout seconds while the stream
 * is being recreated) before publishing. A PublishError with
 * PUBLISHER_NOT_EXIST or STREAM_NOT_AVAILABLE is treated the same way.
 *
 * Messages that were in flight when the stream or connection goes away are
 * never confirmed by the broker; they are reported to the onConfirm callback
 * as failed so the application can decide whether to resend them. A connection
 * loss uses CONNECTION_LOST_ERROR_CODE (a client-side code outside the broker's
 * 16-bit response-code range), and so does a failed DeletePublisher exchange in
 * close() on a live connection; a stream MetadataUpdate uses its response code;
 * and a close() confirm-drain timeout uses DRAIN_TIMEOUT_ERROR_CODE (its ids then
 * stay in getPendingConfirms()).
 * A named producer re-reads
 * its publishing sequence from the broker on re-declare, so ids never collide.
 *
 * Note: this handles the single-node / delete-and-recreate case. In a cluster,
 * a leader move to another node cannot be followed on the same connection
 * (publishers must be connected to the leader); the re-declare then fails
 * with STREAM_NOT_AVAILABLE after $redeclareTimeout.
 */
class Producer implements ProducerInterface
{
    public const DEFAULT_MAX_PENDING_CONFIRMS = 10000;
    /**
     * Client-side failure code assigned when a publish outcome becomes unknown:
     * a connection loss, or a failed DeletePublisher exchange in close() on a
     * live connection (GitHub #920).
     */
    public const CONNECTION_LOST_ERROR_CODE = 0x10000;
    /**
     * Client-side failure code assigned to publishes that close() could not
     * drain within $closeConfirmDrainTimeout (GitHub #989). Their outcome is
     * unknown: the broker may or may not have the message.
     */
    public const DRAIN_TIMEOUT_ERROR_CODE = 0x10001;
    /**
     * Client-side failure code assigned when the close() drain itself throws
     * (a malformed frame, a protocol error, or a throwing onConfirm callback)
     * before the in-flight publishes were confirmed (GitHub #1022). Their outcome
     * is unknown: the broker may or may not have the message.
     */
    public const CLOSE_DRAIN_FAILED_ERROR_CODE = 0x10002;
    public const DEFAULT_REDECLARE_TIMEOUT = 5.0;
    public const DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT = 2.0;
    private const DEFAULT_BACKPRESSURE_TIMEOUT = 30.0;
    /** Maximum records a sub-batch entry can declare (uint16 field). */
    private const MAX_SUB_BATCH_RECORDS = 65535;
    /**
     * Default maximum uncompressed record bytes of one compressed batch: the same
     * as the default per-chunk budget that OsirisChunkParser enforces on decode.
     */
    public const DEFAULT_MAX_UNCOMPRESSED_BATCH_SIZE = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE;
    private int $publishingId = 0;

    /**
     * Publishing ids that have been sent but not yet confirmed (nor reported as
     * failed). Keyed by id so a duplicate confirm for an already-confirmed id is
     * a no-op instead of drifting a bare counter (GitHub #521).
     *
     * @var array<int, true>
     */
    private array $pendingConfirms = [];

    /**
     * Publishing ids of a compressed sub-batch grouped under the lead id that
     * the broker confirms. The broker sees one entry and confirms only its lead
     * id; the producer fans that result out to every message id in the batch.
     *
     * @var array<int, list<int>>
     */
    private array $linkedConfirmGroups = [];

    /**
     * Publishing ids already reported as failed by a close() drain timeout
     * (#989). They stay in $pendingConfirms for visibility, but waitForConfirms()
     * must not wait for them again and failAllPending() must not report or
     * count them twice (#1101).
     *
     * @var array<int, true>
     */
    private array $drainTimeoutReportedIds = [];

    private readonly ?\Closure $onConfirm;

    /** Called with the publisher id once close() has run, so the owning Connection can reclaim it (#388). */
    private readonly ?\Closure $onClose;
    private bool $closed = false;

    /** @var list<string> Messages buffered by send() until the batch size is reached or flush() runs (#1165). */
    private array $buffer = [];
    private ?float $bufferedSince = null;

    /**
     * Cumulative number of unconfirmed publishes reported lost after a
     * connection loss, a broker-side publisher loss, a failed DeletePublisher
     * exchange in close(), or a bounded close() drain timeout. Those confirms
     * can no longer be observed by this producer, so
     * the ids are failed through onConfirm and logged instead of disappearing.
     */
    private int $lostConfirmCount = 0;

    private readonly LoggerInterface $logger;

    /**
     * Declaration state and exchange (stale flag, re-declarations, sequence
     * query; #917 stage 4). One instance per producer; pending-confirm
     * accounting stays in this class.
     */
    private readonly ProducerDeclaration $declaration;

    /**
     * Create a producer and immediately declare it on the broker.
     *
     * The DeclarePublisher round trip runs from the constructor, and a named
     * producer also runs a QueryPublisherSequence round trip, so a broker
     * rejection or a transport failure surfaces here rather than on the first
     * send(). The owning Connection allocates the publisher id and passes it
     * in; direct instantiation is not recommended — use
     * Connection::createProducer().
     *
     * @param StreamConnection $connection Connection the producer publishes on.
     * @param string $stream Stream to publish to.
     * @param int $publisherId Publisher id already reserved on $connection.
     * @param string|null $name Unique producer name for broker-side
     *                          deduplication; null (or "") for an anonymous
     *                          producer. A named producer queries its last
     *                          confirmed publishing sequence on construction, so
     *                          getLastPublishingId() can be non-null before the
     *                          first send().
     * @param callable|null $onConfirm Called with (ConfirmationStatus $status)
     *                          for each publish as confirms/errors arrive; null
     *                          to disable the callback. A throwing callback does
     *                          not skip the other publishes; the first exception
     *                          is rethrown to the code that read the frame.
     * @param int $maxPendingConfirms Hard back-pressure cap on outstanding
     *                          (unconfirmed) publishes; sends drain confirms
     *                          until there is room for the next publish or the
     *                          entire batch. A batch larger than a positive cap
     *                          is rejected. 0 disables the cap.
     * @param float $redeclareTimeout Seconds a publish keeps retrying
     *                          DeclarePublisher after a MetadataUpdate dropped
     *                          the publisher; 0 fails on the first attempt. Must
     *                          be >= 0.
     * @param callable|null $onClose Called with the publisher id once close()
     *                          has run, so the owning Connection can reclaim
     *                          it; null to disable the callback.
     * @param LoggerInterface|null $logger PSR-3 logger for warnings (e.g. lost
     *                          confirms); defaults to a NullLogger.
     * @param float $closeConfirmDrainTimeout Seconds close() waits for in-flight
     *                          publish confirms before abandoning them; defaults
     *                          to DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT. Must be >= 0.
     * @param int|null $batchSize Buffer this many send() messages and publish them as one
     *                                 batch when the buffer fills (#1165). Null (the default) sends
     *                                 every message immediately. Must be at least 1 and, when
     *                                 $maxPendingConfirms is positive, no larger than it.
     * @param float|null $lingerSeconds Flush the send() buffer once its oldest message is
     *                                 this many seconds old (#1154). Requires $batchSize; must be
     *                                 greater than 0 when set. Null (the default) disables it.
     * @param MetricsCollectorInterface|null $metricsCollector Optional metrics hooks (#1156).
     * @param int|null $sequenceFloor Lowest broker sequence to continue above, or
     *                          null for none. Connection::createSuperStreamProducer()
     *                          passes the sequence a 1.x client stored under the old
     *                          derived partition name, so publishing ids continue above
     *                          both it and the plain-name sequence (GitHub #931). The
     *                          producer resumes at max(querySequence(), $sequenceFloor)
     *                          + 1, on construction and after every re-declare.
     * @param int $maxUncompressedBatchSize Maximum uncompressed record bytes of one
     *                          sendBatchCompressed() batch (default 32 MiB). Consumers
     *                          must accept it: see their maxUncompressedChunkSize.
     * @throws InvalidArgumentException If $maxUncompressedBatchSize is below 1,
     *                          $redeclareTimeout or
     *                          $closeConfirmDrainTimeout is negative, or $name is longer
     *                          than 255 bytes.
     * @throws ConnectionException If the socket is not connected or the
     *                          DeclarePublisher/QueryPublisherSequence exchange
     *                          fails.
     * @throws DeserializationException If a handshake response frame cannot be
     *                          deserialized.
     * @throws ProtocolException If the broker rejects DeclarePublisher with a
     *                          non-OK response code, or a frame has an
     *                          unexpected version or command.
     * @throws TimeoutException If a handshake response does not arrive in time.
     * @throws UnexpectedResponseException If the QueryPublisherSequence reply is
     *                          not a QueryPublisherSequenceResponseV1.
     */
    public function __construct(
        private readonly StreamConnection $connection,
        private readonly string $stream,
        private readonly int $publisherId,
        private readonly ?string $name = null,
        ?callable $onConfirm = null,
        private readonly int $maxPendingConfirms = self::DEFAULT_MAX_PENDING_CONFIRMS,
        private readonly float $redeclareTimeout = self::DEFAULT_REDECLARE_TIMEOUT,
        ?callable $onClose = null,
        ?LoggerInterface $logger = null,
        private readonly float $closeConfirmDrainTimeout = self::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT,
        private readonly ?int $sequenceFloor = null,
        private readonly ?int $batchSize = null,
        private readonly ?float $lingerSeconds = null,
        private readonly int $maxUncompressedBatchSize = self::DEFAULT_MAX_UNCOMPRESSED_BATCH_SIZE,
        private ?MetricsCollectorInterface $metricsCollector = null,
    ) {
        if ($this->maxUncompressedBatchSize < 1) {
            throw new InvalidArgumentException('maxUncompressedBatchSize must be at least 1');
        }
        if ($this->redeclareTimeout < 0) {
            throw new InvalidArgumentException('redeclareTimeout must be >= 0');
        }
        if ($this->closeConfirmDrainTimeout < 0) {
            throw new InvalidArgumentException('closeConfirmDrainTimeout must be >= 0');
        }
        if ($this->lingerSeconds !== null && $this->lingerSeconds <= 0) {
            throw new InvalidArgumentException('lingerSeconds must be greater than 0');
        }
        if ($this->lingerSeconds !== null && $this->batchSize === null) {
            throw new InvalidArgumentException('lingerSeconds requires batchSize to be set');
        }
        if ($this->batchSize !== null && $this->batchSize < 1) {
            throw new InvalidArgumentException('batchSize must be at least 1');
        }
        if (
            $this->batchSize !== null && $this->maxPendingConfirms > 0
            && $this->batchSize > $this->maxPendingConfirms
        ) {
            throw new InvalidArgumentException(sprintf(
                'batchSize %d exceeds maxPendingConfirms limit %d',
                $this->batchSize,
                $this->maxPendingConfirms
            ));
        }
        if ($this->name !== null) {
            ReferenceLength::assertValid($this->name, 'producer name');
        }
        $this->onConfirm = $onConfirm !== null ? \Closure::fromCallable($onConfirm) : null;
        $this->onClose = $onClose !== null ? \Closure::fromCallable($onClose) : null;
        $this->logger = $logger ?? new NullLogger();
        $this->declaration = new ProducerDeclaration(
            $this->connection,
            $this->stream,
            $this->publisherId,
            $this->name,
            $this->sequenceFloor,
            $this->redeclareTimeout,
            self::CONNECTION_LOST_ERROR_CODE,
            $this->failAllPending(...),
        );
        $declared = false;
        try {
            $this->registerPublisherCallbacks();
            $this->declaration->declare();
            $declared = true;
            $this->publishingId = $this->declaration->initializePublishingId() ?? $this->publishingId;
        } catch (\Throwable $e) {
            try {
                $this->connection->unregisterPublisher($this->publisherId);
            } catch (\Throwable) {
                // Cleanup is best effort; preserve the construction failure.
            }
            try {
                $this->connection->unregisterConnectionLostHandler($this->publisherId);
            } catch (\Throwable) {
                // Cleanup is best effort; preserve the construction failure.
            }
            try {
                $this->connection->unregisterMetadataUpdateHandler(
                    $this->stream,
                    "publisher-{$this->publisherId}"
                );
            } catch (\Throwable) {
                // Cleanup is best effort; preserve the construction failure.
            }
            if ($declared) {
                try {
                    $this->connection->request(new DeletePublisherRequestV1($this->publisherId));
                } catch (\Throwable) {
                    // The broker-side declaration may remain if it cannot be deleted.
                }
            }
            throw $e;
        }
    }

    /**
     * Whether the broker has dropped this publisher (MetadataUpdate / fatal
     * PublishError) and the next publish will re-declare it first.
     *
     * @return bool True while the publisher is stale and the next publish will
     *              re-run DeclarePublisher before sending.
     */
    public function isStale(): bool
    {
        return $this->declaration->isStale();
    }

    /**
     * Number of successful re-declarations after a MetadataUpdate.
     *
     * @return int Count of successful re-declarations since construction; a
     *             number that keeps growing means the stream is flapping.
     */
    public function getRedeclareCount(): int
    {
        return $this->declaration->getRedeclareCount();
    }

    /**
     * Set (or clear) the metrics collector reported to by this producer (#1156).
     *
     * @param MetricsCollectorInterface|null $collector The collector, or null to disable.
     * Connection::setMetricsCollector() calls this for every tracked producer.
     */
    public function setMetricsCollector(?MetricsCollectorInterface $collector): void
    {
        $this->metricsCollector = $collector;
    }

    private function notifyMessagePublished(int $publishingId): void
    {
        if (!$this->metricsCollector instanceof MetricsCollectorInterface) {
            return;
        }
        try {
            $this->metricsCollector->messagePublished($publishingId);
        } catch (\Throwable $exception) {
            $this->logger->error('Metrics collector failed on messagePublished', [
                'publishingId' => $publishingId,
                'exception' => $exception,
            ]);
        }
    }

    private function notifyMessageConfirmed(int $publishingId): void
    {
        if (!$this->metricsCollector instanceof MetricsCollectorInterface) {
            return;
        }
        try {
            $this->metricsCollector->messageConfirmed($publishingId);
        } catch (\Throwable $exception) {
            $this->logger->error('Metrics collector failed on messageConfirmed', [
                'publishingId' => $publishingId,
                'exception' => $exception,
            ]);
        }
    }

    private function notifyPublishFailed(
        int $publishingId,
        int $errorCode,
        string $errorMessage
    ): void {
        if (!$this->metricsCollector instanceof MetricsCollectorInterface) {
            return;
        }
        try {
            $this->metricsCollector->publishFailed($publishingId, $errorCode, $errorMessage);
        } catch (\Throwable $exception) {
            $this->logger->error('Metrics collector failed on publishFailed', [
                'publishingId' => $publishingId,
                'exception' => $exception,
            ]);
        }
    }

    /**
     * Report and account for every publish whose outcome is now unknowable.
     * Clearing the set before callbacks prevents re-entrant notifications from
     * reporting an id twice.
     */
    private function failAllPending(int $code, string $reason): void
    {
        // Ids a close() drain timeout already reported (#989) stay visible in
        // pendingConfirms (GitHub #1101): exclude them here so they are neither
        // reported nor counted a second time.
        $lost = array_values(array_filter(
            array_keys($this->pendingConfirms),
            fn (int $id): bool => !isset($this->drainTimeoutReportedIds[$id])
        ));
        $lostCount = count($lost);
        if ($lostCount === 0) {
            return;
        }

        foreach ($lost as $lostId) {
            unset($this->pendingConfirms[$lostId], $this->linkedConfirmGroups[$lostId]);
        }
        $this->lostConfirmCount += $lostCount;

        $message = sprintf(
            'Producer %d on stream "%s" lost %d unconfirmed publish(es): %s',
            $this->publisherId,
            $this->stream,
            $lostCount,
            $reason
        );
        if ($lostCount > StreamConnection::MAX_LOGGED_PUBLISHING_IDS) {
            $message .= sprintf(
                ' (%d publishing ids in total; only the first %d are logged)',
                $lostCount,
                StreamConnection::MAX_LOGGED_PUBLISHING_IDS
            );
        }
        $this->logger->warning($message, [
            'publisherId' => $this->publisherId,
            'stream' => $this->stream,
            'reason' => $reason,
            'lostCount' => $lostCount,
            'publishingIds' => array_slice($lost, 0, StreamConnection::MAX_LOGGED_PUBLISHING_IDS),
        ]);

        $failure = $this->notifyLost($lost, $code, $reason);
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
    }

    /**
     * Report every id in $lost as failed through onConfirm, continuing after a
     * callback throws (GitHub #919). Each failed callback is logged.
     *
     * @param int[] $lost Publishing ids reported lost, in report order.
     * @param int $code Error code put on each failed ConfirmationStatus.
     * @param string $reason Human-readable loss reason for the metrics collector (#1156).
     * @return \Throwable|null The first callback exception, for the caller to
     *                         rethrow (or ignore, when the loss is not an error
     *                         of the operation that triggered it).
     */
    private function notifyLost(array $lost, int $code, string $reason): ?\Throwable
    {
        $failure = null;
        foreach ($lost as $id) {
            $this->notifyPublishFailed($id, $code, $reason);
        }
        if (!$this->onConfirm instanceof \Closure) {
            return null;
        }

        foreach ($lost as $id) {
            try {
                ($this->onConfirm)(new ConfirmationStatus(false, errorCode: $code, publishingId: $id));
            } catch (\Throwable $exception) {
                // A throwing callback must not skip the lost ids after it.
                $this->logger->error('Lost publish callback failed', [
                    'publisherId' => $this->publisherId,
                    'publishingId' => $id,
                    'exception' => $exception,
                ]);
                $failure ??= $exception;
            }
        }

        return $failure;
    }

    private function ensureDeclared(): void
    {
        $publishingId = $this->declaration->ensureDeclared();
        if ($publishingId !== null) {
            $this->publishingId = $publishingId;
        }
    }

    private function registerPublisherCallbacks(): void
    {
        $this->connection->registerPublisher(
            $this->publisherId,
            onConfirm: function (array $publishingIds): void {
                $failure = null;
                foreach ($publishingIds as $id) {
                    // close() already reported this id as failed (drain timeout).
                    if (isset($this->drainTimeoutReportedIds[$id])) {
                        continue;
                    }
                    // A duplicate confirm for an id that is no longer
                    // outstanding is ignored: decrementing a bare counter for
                    // it used to drift pendingConfirms far enough that
                    // waitForConfirms() could return before every real publish
                    // was confirmed (GitHub #521).
                    if (!isset($this->pendingConfirms[$id])) {
                        continue;
                    }
                    $linkedIds = $this->linkedConfirmGroups[$id] ?? [$id];
                    unset($this->linkedConfirmGroups[$id]);
                    foreach ($linkedIds as $linkedId) {
                        if (!isset($this->pendingConfirms[$linkedId])) {
                            continue;
                        }
                        unset($this->pendingConfirms[$linkedId]);
                        if ($this->metricsCollector instanceof MetricsCollectorInterface) {
                            $this->notifyMessageConfirmed($linkedId);
                        }
                        if ($this->onConfirm instanceof \Closure) {
                            try {
                                ($this->onConfirm)(new ConfirmationStatus(true, publishingId: $linkedId));
                            } catch (\Throwable $exception) {
                                // A throwing callback must not skip the confirms
                                // of the other ids in this frame.
                                $this->logger->error('Publish confirm callback failed', [
                                    'publisherId' => $this->publisherId,
                                    'publishingId' => $linkedId,
                                    'exception' => $exception,
                                ]);
                                $failure ??= $exception;
                            }
                        }
                    }
                }
                if ($failure instanceof \Throwable) {
                    throw $failure;
                }
            },
            onError: function (array $errors): void {
                $fatal = null;
                $failure = null;
                foreach ($errors as $error) {
                    if (
                        $error->getCode() === ResponseCodeEnum::PUBLISHER_NOT_EXIST->value
                        || $error->getCode() === ResponseCodeEnum::STREAM_NOT_AVAILABLE->value
                    ) {
                        $fatal = $error->getCode();
                    }
                    $publishingId = $error->getPublishingId();
                    // A duplicate error for an id that is no longer outstanding
                    // has already been reported; ignore it (GitHub #521).
                    if (
                        !isset($this->pendingConfirms[$publishingId])
                        || isset($this->drainTimeoutReportedIds[$publishingId])
                    ) {
                        continue;
                    }
                    $linkedIds = $this->linkedConfirmGroups[$publishingId] ?? [$publishingId];
                    unset($this->linkedConfirmGroups[$publishingId]);
                    foreach ($linkedIds as $linkedId) {
                        if (!isset($this->pendingConfirms[$linkedId])) {
                            continue;
                        }
                        unset($this->pendingConfirms[$linkedId]);
                        $this->notifyPublishFailed(
                            $linkedId,
                            $error->getCode(),
                            sprintf('broker publish error 0x%04x', $error->getCode())
                        );
                        if ($this->onConfirm instanceof \Closure) {
                            try {
                                ($this->onConfirm)(new ConfirmationStatus(
                                    false,
                                    errorCode: $error->getCode(),
                                    publishingId: $linkedId
                                ));
                            } catch (\Throwable $exception) {
                                // A throwing callback must not skip the errors of
                                // the other ids in this frame.
                                $this->logger->error('Publish error callback failed', [
                                    'publisherId' => $this->publisherId,
                                    'publishingId' => $linkedId,
                                    'exception' => $exception,
                                ]);
                                $failure ??= $exception;
                            }
                        }
                    }
                }
                // The broker does not know this publisher any more (we may have
                // missed the MetadataUpdate, e.g. it arrived on a frame nobody
                // read yet): re-declare before the next publish. This runs before
                // the rethrow, so a throwing callback cannot skip it.
                if ($fatal !== null && !$this->declaration->isStale()) {
                    try {
                        $this->declaration->markStale($fatal);
                    } catch (\Throwable $exception) {
                        // The lost-publish callbacks have all run. Keep the
                        // first exception, as for the publish error callbacks.
                        $failure ??= $exception;
                    }
                }
                if ($failure instanceof \Throwable) {
                    throw $failure;
                }
            }
        );
    }

    /**
     * Re-arm this producer after its connection was re-established (GitHub #916).
     *
     * The redial opened a new socket on which this publisher was not declared.
     * The producer is marked stale, so the next send()/sendBatch()/
     * sendBatchCompressed()/sendWithFilter() re-runs DeclarePublisher (with the same name, so the
     * broker resumes the publishing sequence), and the connection-lost handler
     * is armed again for the next loss. Publishes that were in flight were
     * already reported through onConfirm by the loss handler; they are never
     * resent.
     *
     * @internal Called by Connection after a successful automatic reconnect; not part
     *           of the public API.
     */
    public function onConnectionReestablished(): void
    {
        if ($this->closed) {
            return;
        }

        $this->declaration->setStale(self::CONNECTION_LOST_ERROR_CODE);
        // Pending ids are normally empty here — the loss handler already
        // reported them — but a loss path that never ran the handler must not
        // leave them counted forever.
        try {
            $this->failAllPending(self::CONNECTION_LOST_ERROR_CODE, 'the connection was re-established');
        } catch (\Throwable $exception) {
            $this->logger->error('Lost publish callback failed while re-arming after a reconnect', [
                'publisherId' => $this->publisherId,
                'exception' => $exception,
            ]);
        }

        $this->declaration->registerConnectionLostHandler();
    }

    private function assertNotClosed(): void
    {
        if ($this->closed) {
            throw new ClosedProducerException('Producer is closed; create a new producer to publish again');
        }
    }

    /**
     * Publish a single message.
     *
     * The message is encoded as a single AMQP 1.0 Data section wrapping the
     * raw payload bytes, so a consumer's Message::getBody() returns the exact
     * same string. Publishing a value that is already a full AMQP message would
     * wrap it a second time; use AmqpMessageEncoder::encodeDataSection() and
     * the low-level API for pre-encoded bytes instead.
     *
     * @param string $message plain payload (e.g. UTF-8 string or binary data). It is
     *                        automatically wrapped in an AMQP 1.0 Data section on the
     *                        wire, so a consumer's Message::getBody() returns the same
     *                        string unchanged. Use AmqpMessageEncoder::encodeDataSection()
     *                        when publishing pre-encoded bytes via the low-level API.
     * @param ?float $timeout socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or the
     *                        Publish/DeclarePublisher write or read fails.
     * @throws DeserializationException If a response or server-push frame read
     *                        while draining back-pressure cannot be deserialized.
     * @throws InvalidArgumentException If the serialized Publish request
     *                        exceeds the negotiated outgoing frame size.
     * @throws ProtocolException If the broker rejects a re-declare with a
     *                        non-OK response code, or a frame has an unexpected
     *                        version or command.
     * @throws TimeoutException If the write, a re-declare, or the
     *                        maxPendingConfirms back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function send(string $message, ?float $timeout = null): void
    {
        $this->assertNotClosed();
        if ($this->batchSize !== null) {
            // Linger (#1154): a buffer older than the linger limit flushes as
            // its own batch before the new message starts a fresh buffer.
            // Evaluated on send() only - PHP has no background timer thread.
            if ($this->buffer === []) {
                $this->bufferedSince = microtime(true);
            } elseif (
                $this->lingerSeconds !== null
                && $this->bufferedSince !== null
                && microtime(true) - $this->bufferedSince >= $this->lingerSeconds
            ) {
                $this->flushBuffer($timeout);
                $this->bufferedSince = microtime(true);
            }
            $this->buffer[] = $message;
            if (count($this->buffer) >= $this->batchSize) {
                $this->flushBuffer($timeout);
            }
            return;
        }
        $this->ensureDeclared();
        $this->applyBackpressure($timeout);
        // Both counters are advanced only after a successful write: a throwing
        // send() used to leave pendingConfirms raised forever, so every later
        // waitForConfirms() blocked for its full timeout and then threw, for a
        // message the broker had never seen (GitHub #395).
        $this->connection->sendMessage(new PublishRequestV1(
            $this->publisherId,
            new PublishedMessage($this->publishingId, AmqpMessageEncoder::encodeDataSection($message))
        ), $timeout);
        $publishingId = $this->publishingId++;
        $this->pendingConfirms[$publishingId] = true;
        // Last: the collector may call back into this producer.
        if ($this->metricsCollector instanceof MetricsCollectorInterface) {
            $this->notifyMessagePublished($publishingId);
        }
    }

    /**
     * Publish a single message tagged with a stream-filtering value.
     *
     * The frame version is chosen from the broker's negotiated command
     * versions: a non-null $filterValue needs Publish v2
     * (`PublishRequestV2`/`PublishedMessageV2`), which carries the per-message
     * `filterValue` the broker hashes into a per-chunk bloom filter. With a
     * null filter value, and on a broker that never negotiated Publish v2, the
     * plain v1 frame is sent instead — v1 has no filter field. Asking for a
     * non-null filter on such a broker is a hard error rather than a silent
     * unfiltered publish.
     *
     * Filtering is CHUNK-granular, not message-granular: a delivered chunk can
     * still contain non-matching messages, so callers that need exact filtering
     * must also post-filter on the consume side using the same filter value
     * convention.
     *
     * @param string      $message    plain payload (see send())
     * @param string|null $filterValue value hashed into the chunk's bloom filter;
     *                                 null publishes without a filter value (never
     *                                 matches an active filter, always delivered
     *                                 when `matchUnfiltered` is enabled)
     * @param ?float      $timeout    socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or the
     *                                 Publish/DeclarePublisher write or read fails.
     * @throws DeserializationException If a response or server-push frame read
     *                                 while draining back-pressure cannot be deserialized.
     * @throws InvalidArgumentException If the serialized Publish request
     *                                 exceeds the negotiated outgoing frame size.
     * @throws ProtocolException If $filterValue is not null but the broker does
     *                                 not support Publish v2, or a re-declare is
     *                                 rejected with a non-OK response code.
     * @throws TimeoutException If the write, a re-declare, or the
     *                                 maxPendingConfirms back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function sendWithFilter(string $message, ?string $filterValue, ?float $timeout = null): void
    {
        $this->assertNotClosed();
        $this->flushBuffer($timeout);
        $this->ensureDeclared();
        $this->applyBackpressure($timeout);

        if ($filterValue !== null && !$this->connection->supportsCommandVersion(KeyEnum::PUBLISH, 2)) {
            throw new ProtocolException(
                'The broker does not support Publish v2 (per-message filter values); '
                . 'cannot publish a message with a filter value'
            );
        }

        // Counters advance only after a successful write — see send() (#395).
        if ($filterValue === null) {
            // Publish v1 per the protocol: use it when there is no filter value.
            $this->connection->sendMessage(new PublishRequestV1(
                $this->publisherId,
                new PublishedMessage($this->publishingId, AmqpMessageEncoder::encodeDataSection($message))
            ), $timeout);
        } else {
            $this->connection->sendMessage(new PublishRequestV2(
                $this->publisherId,
                new PublishedMessageV2(
                    $this->publishingId,
                    $filterValue,
                    AmqpMessageEncoder::encodeDataSection($message)
                )
            ), $timeout);
        }
        $publishingId = $this->publishingId++;
        $this->pendingConfirms[$publishingId] = true;
        // Last: the collector may call back into this producer.
        if ($this->metricsCollector instanceof MetricsCollectorInterface) {
            $this->notifyMessagePublished($publishingId);
        }
    }

    /**
     * Publish multiple messages in a single batch.
     *
     * An empty array is a no-op and returns without touching the socket.
     *
     * @param string[] $messages plain payloads; each one is automatically wrapped in an
     *                           AMQP 1.0 Data section on the wire (see send())
     * @param ?float $timeout socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or the
     *                           Publish/DeclarePublisher write or read fails.
     * @throws DeserializationException If a response or server-push frame read
     *                           while draining back-pressure cannot be deserialized.
     * @throws InvalidArgumentException If the serialized Publish request
     *                           exceeds the negotiated outgoing frame size, or
     *                           the batch contains more messages than a positive
     *                           maxPendingConfirms limit.
     * @throws ProtocolException If the broker rejects a re-declare with a
     *                           non-OK response code, or a frame has an
     *                           unexpected version or command.
     * @throws TimeoutException If the write, a re-declare, or the
     *                           maxPendingConfirms back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function sendBatch(array $messages, ?float $timeout = null): void
    {
        $this->assertNotClosed();
        if ($messages === []) {
            return;
        }
        $this->flushBuffer($timeout);
        $firstId = $this->sendBatchInternal($messages, $timeout);
        $this->notifyPublishedRange($firstId, count($messages));
    }

    /**
     * Publish every message buffered by send() as one batch (#1165).
     *
     * No-op when no batch size is configured or the buffer is empty.
     * A failed flush keeps the buffer intact for a retry.
     *
     * @throws ConnectionException If the socket is not connected or a write/read fails.
     * @throws DeserializationException If a frame read while draining back-pressure
     *                           cannot be deserialized.
     * @throws InvalidArgumentException If the serialized request exceeds the frame size limit.
     * @throws ProtocolException If the broker rejects a re-declare or sends an unexpected frame.
     * @throws TimeoutException If the write or a back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function flush(): void
    {
        $this->assertNotClosed();
        $this->flushBuffer();
    }

    private function flushBuffer(?float $timeout = null): void
    {
        if ($this->buffer === []) {
            return;
        }
        $messages = $this->buffer;
        $firstId = $this->sendBatchInternal($messages, $timeout);
        $this->buffer = [];
        $this->bufferedSince = null;
        $this->notifyPublishedRange($firstId, count($messages));
    }

    /**
     * Report written messages. Call only when all producer state is updated:
     * the collector may call back into this producer.
     */
    private function notifyPublishedRange(int $firstId, int $count): void
    {
        for ($id = $firstId; $id < $firstId + $count; $id++) {
            if ($this->metricsCollector instanceof MetricsCollectorInterface) {
                $this->notifyMessagePublished($id);
            }
        }
    }

    /**
     * @param string[] $messages
     * @return int Publishing id of the first message.
     */
    private function sendBatchInternal(array $messages, ?float $timeout = null): int
    {
        if ($this->maxPendingConfirms > 0 && count($messages) > $this->maxPendingConfirms) {
            throw new InvalidArgumentException(
                sprintf(
                    'Batch size %d exceeds maxPendingConfirms limit %d',
                    count($messages),
                    $this->maxPendingConfirms
                )
            );
        }

        $this->ensureDeclared();
        $this->applyBackpressure($timeout, count($messages));
        $published = [];
        $publishingId = $this->publishingId;
        foreach ($messages as $message) {
            $published[] = new PublishedMessage($publishingId++, AmqpMessageEncoder::encodeDataSection($message));
        }
        // Counters advance only after a successful write — see send() (#395).
        $this->connection->sendMessage(new PublishRequestV1($this->publisherId, ...$published), $timeout);
        $firstId = $this->publishingId;
        for ($id = $firstId; $id < $publishingId; $id++) {
            $this->pendingConfirms[$id] = true;
        }
        $this->publishingId = $publishingId;

        return $firstId;
    }

    /**
     * Publish multiple messages as one gzip-compressed sub-batch entry.
     *
     * Every message is wrapped in an AMQP 1.0 Data section (see send()), framed
     * with a uint32 length prefix, concatenated and gzip-compressed (sub-batch
     * codec 1) into one Publish v1 sub-batch entry. The broker stores it as one
     * compressed Osiris sub-batch; this library's consumer reads it back with
     * the same messages, offsets and order.
     *
     * Confirmation semantics match sendBatch(): each message gets its own
     * publishing id, pendingConfirms slot and onConfirm outcome. The wire entry
     * carries the first id and the broker confirms only that lead id, so the
     * producer fans its confirmation (or error) out to every id in the batch.
     *
     * Empty arrays are a no-op. The batch is limited to 65535 messages (the
     * sub-batch record count is a uint16), an uncompressed inner payload of
     * maxUncompressedBatchSize bytes (default 32 MiB, like the consumer's
     * per-chunk budget) and the connection's
     * negotiated outgoing frame size, all checked before the frame is sent.
     * Needs the ext-zlib extension.
     *
     * @param string[] $messages plain payloads; each one is automatically wrapped in an
     *                           AMQP 1.0 Data section on the wire (see send())
     * @param ?float $timeout socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or the
     *                           Publish/DeclarePublisher write or read fails.
     * @throws DeserializationException If a response or server-push frame read
     *                           while draining back-pressure cannot be deserialized.
     * @throws InvalidArgumentException If the serialized compressed Publish
     *                           request exceeds the negotiated outgoing frame size, ext-zlib
     *                           is not loaded, the batch contains more than 65535 messages,
     *                           its uncompressed records exceed maxUncompressedBatchSize, or the batch contains
     *                           more messages than a positive maxPendingConfirms limit, or the
     *                           producer is named (compressed batches would silently weaken
     *                           deduplication, #1135).
     * @throws ProtocolException If the broker rejects a re-declare with a
     *                           non-OK response code, or a frame has an unexpected
     *                           version or command.
     * @throws TimeoutException If the write, a re-declare, or the
     *                           maxPendingConfirms back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function sendBatchCompressed(array $messages, ?float $timeout = null): void
    {
        $this->assertNotClosed();
        // A compressed sub-batch carries one lead publishing id and the broker
        // stores only that id, so on a named producer every inner message
        // would silently fall outside broker-side deduplication (#1135).
        if ($this->name !== null && $this->name !== '') {
            throw new InvalidArgumentException(
                'sendBatchCompressed() cannot be used on a named producer: the broker stores only the ' .
                'sub-batch lead publishing id, so deduplication would silently cover only the ' .
                'first message of each batch. Use sendBatch() for a named producer, or an ' .
                'anonymous producer for compressed batches'
            );
        }
        if ($messages === []) {
            return;
        }
        $this->flushBuffer($timeout);
        $count = count($messages);
        if ($this->maxPendingConfirms > 0 && $count > $this->maxPendingConfirms) {
            throw new InvalidArgumentException(
                sprintf(
                    'Batch size %d exceeds maxPendingConfirms limit %d',
                    $count,
                    $this->maxPendingConfirms
                )
            );
        }
        if ($count > self::MAX_SUB_BATCH_RECORDS) {
            throw new InvalidArgumentException(
                sprintf(
                    'Compressed batch size %d exceeds the sub-batch record limit of %d',
                    $count,
                    self::MAX_SUB_BATCH_RECORDS
                )
            );
        }
        if (!function_exists('gzencode')) {
            throw new InvalidArgumentException(
                'Publishing a compressed batch needs the ext-zlib PHP extension, which is not loaded'
            );
        }

        $this->ensureDeclared();
        $this->applyBackpressure($timeout, $count);

        $uncompressed = '';
        foreach ($messages as $message) {
            // Reject an oversized raw payload before paying for AMQP encoding
            // and another copy; the exact encoded check below still applies.
            if (strlen($uncompressed) + 4 + strlen($message) > $this->maxUncompressedBatchSize) {
                throw $this->uncompressedBatchTooLarge();
            }
            $encoded = AmqpMessageEncoder::encodeDataSection($message);
            $uncompressed .= pack('N', strlen($encoded)) . $encoded;
            if (strlen($uncompressed) > $this->maxUncompressedBatchSize) {
                throw $this->uncompressedBatchTooLarge();
            }
        }

        $compressed = gzencode($uncompressed);
        if ($compressed === false) {
            throw new InvalidArgumentException('Failed to gzip-compress the batch');
        }

        $leadId = $this->publishingId;
        $request = new PublishRequestV1(
            $this->publisherId,
            new PublishedSubBatch($leadId, $count, strlen($uncompressed), $compressed)
        );

        // Check the negotiated limit against the actual serialized compressed
        // frame before sending; the uncompressed batch size can be very
        // different from the compressed one. StreamConnection::sendFrame()
        // repeats the check as the backstop for every request.
        $maxFrameSize = $this->connection->getOutgoingMaxFrameSize();
        if ($maxFrameSize > 0) {
            $payloadSize = strlen($request->toStreamBuffer()->getContents());
            if ($payloadSize > $maxFrameSize) {
                throw new InvalidArgumentException(
                    "Frame size {$payloadSize} exceeds negotiated maximum frame size of {$maxFrameSize}"
                );
            }
        }

        // Counters advance only after a successful write — see send() (#395).
        $this->connection->sendMessage($request, $timeout);
        $linkedIds = [];
        for ($offset = 0; $offset < $count; $offset++) {
            $id = $leadId + $offset;
            $this->pendingConfirms[$id] = true;
            $linkedIds[] = $id;
        }
        if ($count > 1) {
            $this->linkedConfirmGroups[$leadId] = $linkedIds;
        }
        $this->publishingId = $leadId + $count;
        $this->notifyPublishedRange($leadId, $count);
    }

    private function uncompressedBatchTooLarge(): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'Compressed batch uncompressed records exceed the %d-byte limit (maxUncompressedBatchSize)',
            $this->maxUncompressedBatchSize
        ));
    }

    /**
     * Drain confirms/errors off the socket until there is room for the requested
     * number of publishes (0 maxPendingConfirms = unlimited, old fire-and-forget
     * behaviour). Reads one frame at a time so callbacks fire promptly.
     *
     * @throws TimeoutException if the deadline passes before enough confirms arrive
     */
    private function applyBackpressure(?float $timeout, int $publishesToSend = 1): void
    {
        if (
            $this->maxPendingConfirms <= 0
            || count($this->pendingConfirms) + $publishesToSend <= $this->maxPendingConfirms
        ) {
            return;
        }

        $deadline = microtime(true) + ($timeout ?? self::DEFAULT_BACKPRESSURE_TIMEOUT);
        while (($pending = count($this->pendingConfirms)) + $publishesToSend > $this->maxPendingConfirms) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new TimeoutException(
                    "Timed out waiting for pending confirms to drop below {$this->maxPendingConfirms} " .
                    "(currently {$pending})"
                );
            }
            $this->connection->readLoop(maxFrames: 1, timeout: $remaining);
        }
    }

    /**
     * Delete the publisher on the broker and release its id.
     *
     * Idempotent: a second call is a no-op, so the publisher id cannot be
     * handed back twice (and then to two live producers at once). The confirm
     * callback stays registered through the DeletePublisher exchange and any
     * still-in-flight confirms are drained (bounded) before the id is released.
     * close() never redials: with automatic reconnect enabled, a transport
     * already known to be lost is not reopened just to delete a publisher the
     * broker forgot, and the id is released locally. A connection without
     * automatic reconnect keeps the previous behaviour of attempting the
     * DeletePublisher and reporting its failure.
     * If the connection is lost, remaining IDs are immediately reported as failed
     * and counted by getLostConfirmCount(). The same happens when the
     * DeletePublisher exchange fails (also when a callback that runs during it
     * throws, because request() rethrows that exception): the in-flight IDs are
     * reported as failed (with CONNECTION_LOST_ERROR_CODE), logged once with the
     * reason "DeletePublisher failed in close()", and the exception from the
     * DeletePublisher exchange is rethrown. When the drain timeout expires
     * first, the IDs still unconfirmed are counted by getLostConfirmCount(),
     * logged, and reported once each through onConfirm as failed with
     * DRAIN_TIMEOUT_ERROR_CODE; they stay in getPendingConfirms(). A throwing
     * callback on that path is logged, and close() still returns normally.
     * If the drain itself throws (a malformed frame, a protocol error, or a
     * throwing onConfirm callback), the still-unconfirmed IDs are reported
     * once each as failed with CLOSE_DRAIN_FAILED_ERROR_CODE, counted by
     * getLostConfirmCount() and cleared from getPendingConfirms(), and the
     * exception is rethrown (GitHub #1022).
     *
     * @throws ConnectionException If the socket is not connected or the
     *                          DeletePublisher write or read fails.
     * @throws DeserializationException If a response or server-push frame read
     *                          while draining confirms cannot be deserialized.
     * @throws ProtocolException If the DeletePublisher response has an
     *                          unexpected version or command.
     * @throws TimeoutException If the DeletePublisher response does not arrive
     *                          in time.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        // Buffered sends go out first (#1165): a failing flush aborts close()
        // before the producer is marked closed, leaving the buffer intact
        // for a retry. Empty buffers skip this entirely.
        $this->flushBuffer();
        $this->closed = true;

        try {
            // close() releases resources; it never redials. With automatic
            // reconnect enabled, a disconnected transport is not brought back
            // just to delete a publisher the broker already forgot: the next
            // operation would reconnect, not close() (#916). A connection
            // without automatic reconnect keeps the previous behaviour of
            // attempting the release and reporting its failure.
            $canRelease = $this->connection->isConnected() || !$this->connection->isReconnectEnabled();
            if (!$this->declaration->isStale() && $canRelease) {
                // A stale publisher is already gone on the broker;
                // DeletePublisher would only earn a PUBLISHER_NOT_EXIST error.
                // The confirm callback must stay registered until the
                // DeletePublisher response has been read: PublishConfirm /
                // PublishError frames for messages still in flight may arrive
                // on the socket while we wait, and dropping them would leave
                // pendingConfirms raised forever (GitHub #474).
                try {
                    $this->connection->request(new DeletePublisherRequestV1($this->publisherId));
                } catch (\Throwable $e) {
                    // The confirms can no longer be drained after a failed
                    // DeletePublisher, so they are reported as lost (GitHub #920).
                    $this->failPendingAfterDeleteFailure($e);
                    throw $e;
                }
                try {
                    $this->drainPendingConfirms();
                } catch (\Throwable $e) {
                    // The drain itself failed (a malformed frame, a protocol
                    // error, or a throwing onConfirm callback): report the
                    // still-unconfirmed publishes as lost before the exception
                    // leaves close(), like the other loss paths (GitHub #1022).
                    $this->failPendingAfterDrainFailure($e);
                    throw $e;
                }
            }
        } finally {
            $this->connection->unregisterPublisher($this->publisherId);
            $this->connection->unregisterConnectionLostHandler($this->publisherId);
            $this->connection->unregisterMetadataUpdateHandler($this->stream, "publisher-{$this->publisherId}");
            // The id goes back to the pool even when DeletePublisher fails —
            // this producer will never use it again either way (#388).
            if ($this->onClose instanceof \Closure) {
                ($this->onClose)($this->publisherId);
            }
        }
    }

    /**
     * Report the in-flight publishes as lost after a failed DeletePublisher.
     * The DeletePublisher exception is the one close() rethrows, so a throwing
     * user callback is only logged (by failAllPending()) and not rethrown here.
     */
    /**
     * Report the in-flight publishes as lost after the close() drain threw.
     *
     * The drain exception is the one close() rethrows, so a throwing user
     * callback is only logged (by failAllPending()) and does not replace it
     * (GitHub #1022). A ConnectionException the drain already handled via
     * failPendingAfterConnectionLoss() leaves an empty pending set, so this
     * is a no-op then and nothing is counted twice.
     */
    private function failPendingAfterDrainFailure(\Throwable $cause): void
    {
        try {
            $this->failAllPending(
                self::CLOSE_DRAIN_FAILED_ERROR_CODE,
                'close() confirm drain failed: ' . $cause->getMessage()
            );
        } catch (\Throwable) {
            // failAllPending() has already logged the callback exception.
        }
    }

    private function failPendingAfterDeleteFailure(\Throwable $cause): void
    {
        try {
            $this->failAllPending(
                self::CONNECTION_LOST_ERROR_CODE,
                'DeletePublisher failed in close(): ' . $cause->getMessage()
            );
        } catch (\Throwable) {
            // failAllPending() has already logged the callback exception.
        }
    }

    /**
     * Report the in-flight publishes as lost after a ConnectionException.
     *
     * The ConnectionException is the failure the caller reconnects on, so a
     * throwing lost-publish callback is only logged (by failAllPending()) and
     * must not replace it (GitHub #979) — the same rule close() applies to a
     * failed DeletePublisher exchange.
     */
    private function failPendingAfterConnectionLoss(ConnectionException $cause): void
    {
        try {
            $this->failAllPending(self::CONNECTION_LOST_ERROR_CODE, $cause->getMessage());
        } catch (\Throwable) {
            // failAllPending() has already logged the callback exception.
        }
    }

    /**
     * Drain PublishConfirm/PublishError frames for messages published before
     * close(). Runs while the confirm callback is still registered so the
     * frames decrement pendingConfirms instead of being dropped.
     *
     * Bounded: if the broker never confirms the in-flight messages within
     * closeConfirmDrainTimeout, close() gives up rather than hanging. The
     * abandoned confirms are then lost, but they are counted in
     * getLostConfirmCount(), logged at warning level (GitHub #522) and reported
     * once each through onConfirm as failed with DRAIN_TIMEOUT_ERROR_CODE
     * (GitHub #989).
     */
    private function drainPendingConfirms(): void
    {
        // Bounded drain: leftover confirms after the timeout are reported
        // through the same path as other unknowable publishes. The pending ID
        // set can be unbounded in fire-and-forget mode, so the log carries
        // only a bounded prefix.
        if ($this->drainUntilZero($this->closeConfirmDrainTimeout)) {
            return;
        }

        // A local drain deadline is not proof that the connection is gone:
        // preserve the historical pending-ID view while recording that close()
        // can no longer observe their confirms.
        $lost = array_keys($this->pendingConfirms);
        $lostCount = count($lost);
        $this->lostConfirmCount += $lostCount;
        $message = sprintf(
            'Producer %d on stream "%s" closed after the %.1fs drain timeout with %d publish(es) '
            . 'still unconfirmed; their confirms are lost and each is reported through onConfirm as failed',
            $this->publisherId,
            $this->stream,
            $this->closeConfirmDrainTimeout,
            $lostCount
        );
        if ($lostCount > StreamConnection::MAX_LOGGED_PUBLISHING_IDS) {
            $message .= sprintf(
                ' (%d publishing ids in total; only the first %d are logged)',
                $lostCount,
                StreamConnection::MAX_LOGGED_PUBLISHING_IDS
            );
        }
        $this->logger->warning($message, [
            'publisherId' => $this->publisherId,
            'stream' => $this->stream,
            'reason' => 'close confirm drain timeout',
            'lostCount' => $lostCount,
            'publishingIds' => array_slice($lost, 0, StreamConnection::MAX_LOGGED_PUBLISHING_IDS),
        ]);

        // The ids stay in pendingConfirms (they are not handed out again, and
        // an application may still inspect them), so getLostConfirmCount() is
        // the only loss accounting for this path. A throwing callback is only
        // logged: the drain timeout is not an exception of the operation that
        // triggered it, so close() does not fail because of it (GitHub #989).
        foreach ($lost as $lostId) {
            $this->drainTimeoutReportedIds[$lostId] = true;
        }
        $this->notifyLost($lost, self::DRAIN_TIMEOUT_ERROR_CODE, 'close confirm drain timeout');
    }

    /**
     * Run readLoop() until pendingConfirms reaches 0 or the deadline expires.
     * Returns true when drained, false on timeout.
     */
    /**
     * Publishes still waiting for an outcome: pending minus the ids a close()
     * drain timeout already reported as failed (#989, #1101). Those ids can
     * never be confirmed again (the publisher is unregistered), so waiting
     * for them would only burn the whole timeout.
     */
    private function outstandingCount(): int
    {
        if ($this->drainTimeoutReportedIds === []) {
            return count($this->pendingConfirms);
        }

        return count(array_diff_key($this->pendingConfirms, $this->drainTimeoutReportedIds));
    }

    private function drainUntilZero(float $timeout): bool
    {
        $deadline = microtime(true) + $timeout;
        while ($this->outstandingCount() > 0) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return false;
            }
            try {
                $this->connection->readLoop(maxFrames: 1, timeout: $remaining);
            } catch (ConnectionException $e) {
                if (!$this->connection->isConnected()) {
                    $this->failPendingAfterConnectionLoss($e);
                }
                throw $e;
            }
        }

        return true;
    }

    /**
     * Whether close() has already run.
     *
     * @return bool True once close() has been called, even when the
     *              DeletePublisher exchange failed (the id is still released).
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Block until every outstanding publish has been confirmed or failed.
     * Buffered sends are flushed first, so they are awaited too (#1165).
     *
     * Returns immediately when nothing is outstanding. Reads
     * PublishConfirm/PublishError frames off the socket (dispatching them to
     * the onConfirm callback) until pendingConfirms reaches 0 or the deadline
     * passes. A timeout does not discard the outstanding confirms: they can
     * still arrive on a later waitForConfirms()/readLoop().
     *
     * An exception thrown by a user callback reaches the caller after every
     * callback of that frame ran. The exception of a confirming frame is the one
     * the caller gets; when the connection is lost, the ConnectionException wins
     * instead: every in-flight publish is still reported as lost through
     * onConfirm, and an exception thrown by that callback is logged, not
     * rethrown (GitHub #979).
     *
     * @param float $timeout Maximum seconds to wait for the outstanding confirms.
     * @throws TimeoutException If confirms are still outstanding when $timeout expires.
     * @throws InvalidArgumentException If flushing buffered sends exceeds the frame size limit.
     * @throws ConnectionException If the socket is not connected or a read fails; this
     *                       is the exception the caller gets even when the lost-publish
     *                       callback throws.
     * @throws DeserializationException If a PublishConfirm/PublishError or
     *                       other frame read while waiting cannot be deserialized.
     * @throws ProtocolException If a server-push frame read while waiting has
     *                       an unexpected version or command.
     */
    public function waitForConfirms(float $timeout = 5.0): void
    {
        $this->flushBuffer();
        if ($this->outstandingCount() === 0) {
            // Nothing is outstanding - or everything outstanding was already
            // reported as failed by a close() drain timeout and can never be
            // confirmed again (#1101). Do not wait for ids that cannot arrive.
            return;
        }

        try {
            if (!$this->drainUntilZero($timeout)) {
                throw new TimeoutException(
                    'Timed out waiting for ' . $this->outstandingCount() . ' publish confirms'
                );
            }
        } catch (ConnectionException $e) {
            if (!$this->connection->isConnected()) {
                $this->failPendingAfterConnectionLoss($e);
            }
            throw $e;
        }
    }

    /**
     * The publishing id of the most recent publish, or null if none was sent.
     *
     * Counter-intuitive for a named producer: the constructor queries the
     * broker's last confirmed sequence and resumes from sequence + 1, so this
     * can return a non-null id (0 when the broker stored nothing) BEFORE the
     * first send(). An anonymous producer's first publish uses id 0, so this
     * returns null until its first send() and 0 immediately after it.
     *
     * @return int|null Last publishing id used, or null when nothing has been
     *                  published yet (anonymous producer before its first send()).
     */
    public function getLastPublishingId(): ?int
    {
        return $this->publishingId === 0 ? null : $this->publishingId - 1;
    }

    /**
     * Number of publishes sent but not yet confirmed or reported failed.
     *
     * Grows on each successful send/sendBatch/sendBatchCompressed/sendWithFilter and shrinks as
     * PublishConfirm/PublishError frames are dispatched (via waitForConfirms(),
     * readLoop(), the maxPendingConfirms back-pressure drain or close()). On
     * connection loss, publisher loss (the stream was deleted or the broker
     * forgot the publisher) or a failed DeletePublisher in close(), any
     * remaining ids are reported failed and removed from this count. After a
     * close() confirm-drain timeout they are reported failed but stay counted
     * here; see getLostConfirmCount() for cumulative loss accounting.
     *
     * @return int Current number of outstanding (unconfirmed) publishes.
     */
    public function getPendingConfirms(): int
    {
        return count($this->pendingConfirms);
    }

    /**
     * Cumulative number of publishes whose outcomes became unknowable to this producer.
     *
     * Includes ids failed because the connection was lost (also when another
     * object detected that loss), the broker forgot the publisher, a
     * DeletePublisher exchange in close() failed, or the bounded close() confirm
     * drain expired. In each case the count increases only for ids still
     * outstanding; completed confirms/errors are excluded.
     * Connection-loss, broker-side publisher-loss and failed-DeletePublisher IDs
     * are reported through onConfirm and removed from getPendingConfirms(); IDs
     * left after a local close drain timeout are reported through onConfirm with
     * DRAIN_TIMEOUT_ERROR_CODE and remain visible in getPendingConfirms() for
     * compatibility.
     *
     * @return int Cumulative number of publishes reported lost (0 in normal
     *             operation).
     */
    public function getLostConfirmCount(): int
    {
        return $this->lostConfirmCount;
    }

    /**
     * Query the broker for this named producer's last confirmed publishing id.
     *
     * Used for deduplication: on reconnect a named producer resumes from the
     * returned id + 1, and the broker drops any publish whose id is <= the
     * stored sequence. Also called during construction (when the publishing
     * id is initialized), which is why a named producer's publishing id
     * — and therefore getLastPublishingId() — is set before the first send().
     *
     * @return int Highest publishing id the broker has confirmed for this
     *             producer's name on its stream (0 when nothing was stored).
     * @throws InvalidArgumentException If this is an anonymous producer (a
     *                          `null` or `""` name), for which there is no
     *                          sequence to query.
     * @throws ConnectionException If the socket is not connected or the
     *                          QueryPublisherSequence exchange fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws ProtocolException If the broker answers with a non-OK response
     *                          code, or a frame has an unexpected version or command.
     * @throws TimeoutException If the response does not arrive in time.
     * @throws UnexpectedResponseException If the reply is not a
     *                          QueryPublisherSequenceResponseV1.
     */
    public function querySequence(): int
    {
        return $this->declaration->querySequence();
    }
}

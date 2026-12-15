<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Contract;

use CrazyGoat\RabbitStream\Exception\ClosedProducerException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;

interface ProducerInterface
{
    /**
     * Publish a single message. With a batch size configured on the producer,
     * the message is buffered instead and sent when the buffer fills or
     * flush() is called (#1165).
     *
     * @param string $message plain payload; it is automatically wrapped in an AMQP 1.0
     *                        Data section on the wire, so consumers see the same string
     * @param ?float $timeout socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or a write/read fails.
     * @throws DeserializationException If a frame read while draining back-pressure
     *                        cannot be deserialized.
     * @throws InvalidArgumentException If the serialized request exceeds the frame size limit.
     * @throws ProtocolException If the broker rejects a re-declare or sends an unexpected frame.
     * @throws TimeoutException If the write or a back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function send(string $message, ?float $timeout = null): void;

    /**
     * Publish multiple messages in a single batch.
     *
     * @param string[] $messages plain payloads; each one is automatically wrapped in an
     *                           AMQP 1.0 Data section on the wire (see send())
     * @param ?float $timeout socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or a write/read fails.
     * @throws DeserializationException If a frame read while draining back-pressure
     *                           cannot be deserialized.
     * @throws InvalidArgumentException If the serialized request exceeds the frame size limit.
     * @throws ProtocolException If the broker rejects a re-declare or sends an unexpected frame.
     * @throws TimeoutException If the write or a back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function sendBatch(array $messages, ?float $timeout = null): void;

    /**
     * Publish multiple messages as one gzip-compressed sub-batch entry (codec 1).
     *
     * Each message is wrapped in an AMQP 1.0 Data section, prefixed with its
     * uint32 length, concatenated and gzip-compressed. The broker stores the
     * batch as one compressed Osiris sub-batch; the library's consumer reads it
     * back with the same messages, offsets and order. Requires ext-zlib.
     *
     * Each message keeps its own publishing id and confirmation outcome, exactly
     * like sendBatch(): the wire entry carries the first id and the producer
     * fans the broker's confirmation (or error) out to every id of the batch.
     *
     * @param string[] $messages plain payloads; each one is automatically wrapped in an
     *                           AMQP 1.0 Data section on the wire (see send())
     * @param ?float $timeout socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or a write/read fails.
     * @throws DeserializationException If a frame read while draining back-pressure
     *                           cannot be deserialized.
     * @throws InvalidArgumentException If the serialized compressed request exceeds the
     *                           frame size limit, ext-zlib is not loaded, the batch holds
     *                           more than 65535 messages, its uncompressed records exceed
     *                           maxUncompressedBatchSize (default 32 MiB), it is larger
     *                           than a positive maxPendingConfirms, or the producer is
     *                           named (compressed batches would silently weaken
     *                           deduplication, #1135).
     * @throws ProtocolException If the broker rejects a re-declare or sends an unexpected frame.
     * @throws TimeoutException If the write or a back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function sendBatchCompressed(array $messages, ?float $timeout = null): void;

    /**
     * Publish every message buffered by send() as one batch.
     *
     * Only meaningful when the producer was created with a batch size:
     * send() then buffers messages and flushes automatically when the
     * buffer reaches that size, or here on demand (#1165). With no batch
     * size configured, or an empty buffer, this is a no-op. Publishing
     * ids and pending-confirm slots are assigned at flush time, exactly
     * like sendBatch(); a failed flush keeps the buffer intact.
     *
     * @throws ConnectionException If the socket is not connected or a write/read fails.
     * @throws DeserializationException If a frame read while draining back-pressure
     *                           cannot be deserialized.
     * @throws InvalidArgumentException If the serialized request exceeds the frame size limit.
     * @throws ProtocolException If the broker rejects a re-declare or sends an unexpected frame.
     * @throws TimeoutException If the write or a back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function flush(): void;

    /**
     * Set (or clear) the metrics collector reported to by this producer (#1156).
     *
     * @param MetricsCollectorInterface|null $collector The collector, or null to disable.
     * A throwing collector is caught and logged; it never changes behaviour.
     */
    public function setMetricsCollector(?MetricsCollectorInterface $collector): void;



    /**
     * Publish a single message tagged with a stream-filtering value (Publish v2).
     * See Producer::sendWithFilter() for filtering semantics/caveats.
     *
     * @param string      $message     plain payload; see send()
     * @param string|null $filterValue value hashed into the chunk's bloom filter
     * @param ?float      $timeout     socket write timeout in seconds; null uses connection default
     * @throws ConnectionException If the socket is not connected or a write/read fails.
     * @throws DeserializationException If a frame read while draining back-pressure
     *                                 cannot be deserialized.
     * @throws InvalidArgumentException If the serialized request exceeds the frame size limit.
     * @throws ProtocolException If $filterValue is non-null but the broker lacks Publish v2,
     *                                 or a re-declare is rejected.
     * @throws TimeoutException If the write or a back-pressure drain times out.
     * @throws ClosedProducerException If the producer is already closed.
     */
    public function sendWithFilter(string $message, ?string $filterValue, ?float $timeout = null): void;

    /**
     * Delete the publisher on the broker and release its id.
     *
     * Idempotent; safe to call more than once. Does not close the connection.
     *
     * @throws ConnectionException If the socket is not connected or a write/read fails.
     * @throws DeserializationException If a frame read while draining confirms
     *                          cannot be deserialized.
     * @throws ProtocolException If the broker sends an unexpected response frame.
     * @throws TimeoutException If the DeletePublisher response does not arrive in time.
     */
    public function close(): void;

    /**
     * Block until every outstanding publish has been confirmed or reported failed.
     * Buffered sends are flushed first, so they are awaited too (#1165).
     *
     * Publishes a close() drain timeout already reported as failed are not waited
     * for again: they can never be confirmed (the publisher is unregistered), so
     * a waitForConfirms() after such a timeout returns at once instead of
     * burning the whole timeout or reporting the ids a second time (#1101).
     *
     * @param float $timeout Maximum seconds to wait for the outstanding confirms.
     * @throws TimeoutException If confirms are still outstanding when $timeout expires.
     * @throws InvalidArgumentException If flushing buffered sends exceeds the frame size limit.
     * @throws ConnectionException If the socket is not connected or a read fails.
     * @throws DeserializationException If a frame read while waiting cannot be deserialized.
     * @throws ProtocolException If a server-push frame read while waiting has an unexpected version or command.
     */
    public function waitForConfirms(float $timeout = 5.0): void;

    /**
     * The publishing id of the most recent publish, or null if none was sent.
     *
     * For a named producer the constructor queries the broker's last confirmed
     * sequence and resumes from sequence + 1, so this can be non-null before the
     * first send(). A super-stream partition producer can resume higher: it also
     * applies the 1.x migration floor and resumes at
     * max(sequence, floor) + 1.
     *
     * @return int|null Last publishing id used, or null when nothing has been
     *                  published yet (anonymous producer before its first send()).
     */
    public function getLastPublishingId(): ?int;

    /**
     * Query the broker for this named producer's last confirmed publishing id.
     *
     * @return int Highest publishing id confirmed for this producer's name.
     * @throws InvalidArgumentException If this is an anonymous producer (a `null` or `""` name).
     * @throws ConnectionException If the socket is not connected or the exchange fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws ProtocolException If the broker answers with a non-OK response code.
     * @throws TimeoutException If the response does not arrive in time.
     * @throws UnexpectedResponseException If the reply has an unexpected type.
     */
    public function querySequence(): int;

    /**
     * Whether the broker has dropped this publisher and the next publish will re-declare it.
     *
     * @return bool True while the publisher is stale.
     */
    public function isStale(): bool;

    /**
     * Number of successful re-declarations after a MetadataUpdate.
     *
     * @return int Count of successful re-declarations since construction.
     */
    public function getRedeclareCount(): int;

    /**
     * Whether close() has already run.
     *
     * @return bool True once close() has been called.
     */
    public function isClosed(): bool;

    /**
     * Number of publishes whose outcomes became unknowable to this producer.
     *
     * Includes publishes lost on connection loss, publisher loss (the stream was
     * deleted or the broker forgot the publisher), a failed DeletePublisher
     * exchange in close(), or a bounded close confirm-drain timeout. Each one is
     * reported through onConfirm as failed; a drain timeout uses
     * Producer::DRAIN_TIMEOUT_ERROR_CODE and leaves the ids in getPendingConfirms().
     * Publishes abandoned because the close() drain itself threw are reported
     * with Producer::CLOSE_DRAIN_FAILED_ERROR_CODE and cleared.
     *
     * @return int Cumulative number of publishes reported lost.
     */
    public function getLostConfirmCount(): int;

    /**
     * Number of publishes sent but not yet confirmed or reported failed.
     *
     * After a close() drain timeout the stranded ids are reported as failed
     * through onConfirm but stay counted here.
     *
     * @return int Current number of outstanding (unconfirmed) publishes.
     */
    public function getPendingConfirms(): int;
}

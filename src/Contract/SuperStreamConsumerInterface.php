<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Contract;

use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;

/**
 * Consumes messages from every partition of a super stream through one
 * object.
 *
 * Offset tracking is entirely PER-PARTITION (each partition is a distinct
 * stream with its own offset sequence) — there is no aggregate,
 * super-stream-wide offset. {@see self::storeOffset()} and
 * {@see self::queryOffset()} always operate on one named partition.
 */
interface SuperStreamConsumerInterface
{
    /**
     * Mark the current partition list stale after a reconnect, so the next
     * read re-resolves the topology on the new socket (GitHub #1131).
     */
    public function markPartitionsStale(): void;

    /**
     * Whether the partition list needs to be refreshed before the next read.
     *
     * @return bool True when a topology refresh is pending.
     */
    public function isPartitionsStale(): bool;

    /**
     * Re-resolve the partition list now (normally done lazily on the next read).
     * Consumers of partitions that disappeared are closed and dropped; a
     * consumer is created and subscribed for each partition that appeared.
     *
     * @throws ProtocolException If the super stream is unavailable or a new partition
     *         subscription is rejected.
     * @throws UnexpectedResponseException If the partitions resolver receives an unexpected response.
     * @throws InvalidArgumentException If a subscribe frame exceeds the outgoing frame size.
     * @throws ConnectionException If the resolver or a new subscription encounters a socket failure.
     * @throws DeserializationException If a response cannot be deserialized.
     * @throws TimeoutException If a response does not arrive in time.
     */
    public function refreshPartitions(): void;

    /**
     * Return whatever messages are already buffered across all partitions
     * without blocking; only if nothing is buffered anywhere does this wait,
     * until a message arrives or $timeout elapses, and then collect whatever
     * became buffered.
     *
     * @param float $timeout Seconds to wait for at least one buffered message
     *                       before returning; `0` returns immediately with
     *                       whatever is already buffered.
     * @return Message[] Messages from all partitions, each partition's buffered
     *                            messages oldest first; an empty array when none
     *                            arrived within $timeout.
     * @throws ProtocolException If a partition refresh, re-subscribe or automatic reconnect fails
     *                             with a non-retryable broker error,
     *                             the offset query of a single-active-consumer handover
     *                             fails, or a server-push frame has an unexpected version.
     * @throws UnexpectedResponseException If a Partitions, StreamStats, QueryOffset or automatic
     *                             reconnect reply has the wrong type.
     * @throws ConnectionException If the socket is not connected, a read or write fails, or a refresh
     *                             finds no free subscription id.
     * @throws DeserializationException If a delivered chunk or a frame cannot be deserialized.
     * @throws TimeoutException If a write does not start in time, or a request gets no reply.
     * @throws InvalidArgumentException If a frame exceeds the negotiated outgoing frame size, or a
     *                             refresh would exceed maxSubscribers.
     */
    public function read(float $timeout = 5.0): array;

    /**
     * Like {@see self::read()}, but returns at most one message, round-robining
     * fairly across partitions that currently have buffered data.
     *
     * @param float $timeout Seconds to wait for a message before giving up; `0`
     *                       returns immediately with whatever is already buffered.
     * @return Message|null The next message in round-robin order, or null when
     *                            none arrived within $timeout.
     * @throws ProtocolException If a partition refresh, re-subscribe or automatic reconnect fails
     *                             with a non-retryable broker error,
     *                             the offset query of a single-active-consumer handover
     *                             fails, the broker rejected a credit grant of the partition read from,
     *                             or a server-push frame has an unexpected version.
     * @throws UnexpectedResponseException If a Partitions, StreamStats, QueryOffset or automatic
     *                             reconnect reply has the wrong type.
     * @throws ConnectionException If the socket is not connected, a read or write fails, or a refresh
     *                             finds no free subscription id.
     * @throws DeserializationException If a delivered chunk or a frame cannot be deserialized.
     * @throws TimeoutException If a write does not start in time, or a request gets no reply.
     * @throws InvalidArgumentException If a frame exceeds the negotiated outgoing frame size, or a
     *                             refresh would exceed maxSubscribers.
     */
    public function readOne(float $timeout = 5.0): ?Message;

    /**
     * Store the offset of the last processed message for one partition's consumer name.
     *
     * The stored value follows the convention of {@see ConsumerInterface::storeOffset()}:
     * it is the offset of the last processed message, so resume at
     * `OffsetSpec::offset($stored + 1)`.
     *
     * @param string $partition Partition (physical stream) name.
     * @param int $offset Offset of the last processed message for that partition.
     * @throws InvalidArgumentException If $partition is not a partition of this super
     *                            stream, or the StoreOffset frame exceeds the negotiated
     *                            outgoing frame size.
     * @throws ProtocolException If the partition's consumer has no name.
     * @throws ConnectionException If the socket is not connected or the write fails.
     * @throws TimeoutException If the write does not complete within the socket timeout.
     */
    public function storeOffset(string $partition, int $offset): void;

    /**
     * Query the offset stored on the broker for one partition's consumer name.
     *
     * `null` means nothing has been stored yet for this partition (the broker
     * answered `NO_OFFSET`, `0x13`) — a normal first-run outcome, not an error.
     *
     * @param string $partition Partition (physical stream) name.
     * @return int|null The stored offset of the last processed message for this
     *                            partition, or null when no offset is stored.
     * @throws InvalidArgumentException If $partition is not a partition of this super stream.
     * @throws ProtocolException If the partition's consumer has no name, or the broker
     *                            returns a non-OK response code other than NO_OFFSET.
     * @throws UnexpectedResponseException If the server replies with something other
     *                            than a QueryOffset response.
     * @throws ConnectionException If the socket is not connected or the request fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function queryOffset(string $partition): ?int;

    /**
     * The partition (physical stream) names this consumer subscribes to.
     *
     * @return list<string> Partition stream names.
     */
    public function getPartitions(): array;

    /**
     * The underlying per-partition consumers, keyed by partition stream name.
     *
     * @return array<string, ConsumerInterface> Partition stream name => Consumer.
     */
    public function getConsumers(): array;

    /**
     * Whether one partition's consumer is currently allowed to receive messages.
     *
     * @param string $partition Partition (physical stream) name.
     * @return bool True when the broker has that partition's consumer active.
     * @throws InvalidArgumentException If $partition is not a partition of this super stream.
     */
    public function isActive(string $partition): bool;

    /**
     * Close every underlying partition consumer and release their subscription
     * ids. Idempotent per underlying consumer. Every partition is attempted; the
     * first exception is rethrown at the end.
     *
     * @throws ProtocolException If the broker rejects an Unsubscribe with a non-OK
     *                            response code, or a ConsumerUpdate handler of a
     *                            sibling consumer, run while close() waits for the
     *                            reply, fails with it.
     * @throws ConnectionException If the socket is not connected or an exchange fails.
     * @throws DeserializationException If an Unsubscribe response frame cannot be
     *                            deserialized.
     * @throws TimeoutException If an Unsubscribe response does not arrive in time.
     * @throws InvalidArgumentException If an Unsubscribe (or an auto-commit StoreOffset)
     *                            frame exceeds the negotiated outgoing frame size.
     * @throws UnexpectedResponseException If such a sibling handler gets a reply of the wrong type.
     */
    public function close(): void;
}

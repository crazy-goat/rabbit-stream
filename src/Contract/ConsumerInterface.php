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
 * A subscription that delivers messages from a single stream.
 *
 * This is the seam {@see \CrazyGoat\RabbitStream\Client\Consumer} implements
 * and the type {@see ConnectionInterface::createConsumer()} returns, so a test
 * double only has to satisfy this contract.
 */
interface ConsumerInterface
{
    /**
     * Wait for messages and return everything received as a batch.
     *
     * Blocks until at least one message is buffered or `$timeout` elapses, then
     * drains the whole in-memory buffer. Server-push frames other than Deliver
     * (heartbeats, a producer's confirms, ConsumerUpdate) are handled
     * transparently and do not end the wait.
     *
     * @param float $timeout Seconds to wait for at least one message before
     *                       returning whatever the buffer holds; `0` returns
     *                       immediately with whatever is already buffered and
     *                       does not poll the socket.
     * @return Message[] Every buffered unread message, oldest first; an empty
     *                            array when none arrived within $timeout.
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
     *                             acknowledgement, ConsumerUpdate reply) does not start in time, or a
     *                             re-subscribe or offset query request gets no reply.
     * @throws InvalidArgumentException If a re-subscribe or auto-commit StoreOffset frame exceeds the
     *                             negotiated outgoing frame size.
     */
    public function read(float $timeout = 5.0): array;

    /**
     * Wait for a single message and return it.
     *
     * Like {@see self::read()}, but removes and returns only the oldest
     * message. Server-push frames other than Deliver do not end the wait.
     *
     * @param float $timeout Seconds to wait for a message before giving up; `0`
     *                       returns immediately with whatever is already
     *                       buffered and does not poll the socket.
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
     *                             acknowledgement, ConsumerUpdate reply) does not start in time, or a
     *                             re-subscribe or offset query request gets no reply.
     * @throws InvalidArgumentException If a re-subscribe or auto-commit StoreOffset frame exceeds the
     *                             negotiated outgoing frame size.
     */
    public function readOne(float $timeout = 5.0): ?Message;

    /**
     * Set (or clear) the metrics collector reported to by this consumer (#1156).
     *
     * @param MetricsCollectorInterface|null $collector The collector, or null to disable.
     * A throwing collector is caught and logged; it never changes behaviour.
     */
    public function setMetricsCollector(?MetricsCollectorInterface $collector): void;



    /**
     * Whether at least one already-buffered, not-yet-read message is currently
     * held in memory (no I/O — purely a check against the in-process buffer).
     *
     * @return bool True when read()/readOne() can return a message without
     *                            blocking or touching the socket.
     */
    public function hasUnread(): bool;

    /**
     * Non-blocking drain of whatever messages are already buffered, without
     * reading any incoming frames (no readLoop() call; it may still send a
     * withheld-credit frame). Returns an empty array if nothing is buffered.
     *
     * @return Message[] Every buffered unread message, oldest first; an empty
     *                            array when the buffer is empty.
     * @throws ConnectionException If a withheld credit frame cannot be written.
     * @throws TimeoutException If a withheld credit frame cannot be written within
     *                            the socket timeout.
     */
    public function drain(): array;

    /**
     * Store the offset of the last processed message for this consumer's name on the broker.
     *
     * The stored value follows the convention of the Java, Go and .NET clients:
     * it is the offset of the last processed message. Resume with
     * `OffsetSpec::offset($stored + 1)`, because `OffsetSpec::offset()` is
     * inclusive. Values written by this library up to 1.x are next offsets
     * (last processed + 1); resume from them at the stored value itself, and
     * see the upgrade notes before mixing the two. The protocol defines no
     * StoreOffset response, so this is fire-and-forget.
     *
     * @param int $offset Offset of the last processed message.
     * @throws ProtocolException If this consumer has no name (offsets are
     *                            name-scoped on the broker).
     * @throws ConnectionException If the socket is not connected or the write fails.
     * @throws TimeoutException If the write does not complete within the socket timeout.
     * @throws InvalidArgumentException If the consumer name is longer than 255 bytes, or the
     *                            StoreOffset frame exceeds the negotiated outgoing frame size.
     */
    public function storeOffset(int $offset): void;

    /**
     * Query the offset stored on the broker for this consumer's name.
     *
     * `null` means nothing has been stored yet (the broker answered
     * `NO_OFFSET`, `0x13`) — a normal first-run outcome, not an error.
     *
     * @return int|null The stored offset of the last processed message, or null
     *                  when no offset is stored. Values written by this library
     *                  up to 1.x are next offsets.
     * @throws ProtocolException If this consumer has no name, or the broker returns a
     *                            non-OK response code other than NO_OFFSET.
     * @throws UnexpectedResponseException If the server replies with something other
     *                            than a QueryOffset response.
     * @throws ConnectionException If the socket is not connected or the request fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     * @throws InvalidArgumentException If the consumer name is longer than 255 bytes, or the
     *                            QueryOffset request exceeds the negotiated outgoing frame size.
     */
    public function queryOffset(): ?int;

    /**
     * Unsubscribe on the broker and release the subscription id.
     *
     * Idempotent: a second call is a no-op, so the subscription id cannot be
     * handed back twice (and then to two live consumers at once).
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
    public function close(): void;

    /**
     * Whether this consumer is currently allowed to receive messages. Always
     * true unless created with singleActiveConsumer, in which case it tracks
     * the broker's most recent ConsumerUpdate activation state. While the value
     * is false, read() and readOne() return no message. On deactivation the
     * unread messages of the lost partition are dropped, and the position is
     * stored only when it is ahead of the stored offset.
     *
     * @return bool True when the broker has this consumer active, false while a
     *                            single-active-consumer handover has it paused.
     */
    public function isActive(): bool;

    /**
     * Whether the broker dropped this subscription and it has not been re-established.
     *
     * @return bool True while the subscription is lost.
     */
    public function isSubscriptionLost(): bool;

    /**
     * Number of successful re-subscriptions after a MetadataUpdate.
     *
     * @return int Count of successful re-subscriptions since construction.
     */
    public function getResubscribeCount(): int;

    /**
     * Try once to re-establish a lost subscription.
     *
     * @return bool True when live (or never lost), false when unavailable and a retry is scheduled, or when
     *              the new subscription was lost again before the call returned (no back-off).
     * @throws ProtocolException If the broker rejects re-subscription with a non-retryable error.
     * @throws UnexpectedResponseException If the StreamStats reply is not a StreamStats response.
     * @throws ConnectionException If the socket is not connected or the request fails.
     * @throws DeserializationException If the response cannot be deserialized.
     * @throws TimeoutException If the re-subscribe response does not arrive in time.
     * @throws InvalidArgumentException If the Subscribe frame exceeds the negotiated outgoing frame size.
     */
    public function resubscribeIfLost(): bool;

    /**
     * Whether close() has already run.
     *
     * @return bool True once close() has released the subscription.
     */
    public function isClosed(): bool;

    /**
     * Current in-flight chunk target of the adaptive credit window.
     *
     * @return int Number of chunks currently wanted in flight.
     */
    public function getCreditTarget(): int;

    /**
     * Override the default single-active-consumer resume logic.
     *
     * @param callable $callback Called with (bool $active, ConsumerInterface $this): ?OffsetSpec.
     *                           Return null to keep the current position (offsetType 0).
     *                           The return value is checked when a ConsumerUpdate frame
     *                           is dispatched. It must be OffsetSpec|null; another type
     *                           raises TypeError.
     */
    public function onConsumerUpdate(callable $callback): void;
}

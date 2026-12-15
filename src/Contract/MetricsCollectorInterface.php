<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Contract;

/**
 * Synchronous metrics hooks for a connection's activity (#1156).
 *
 * Register an implementation with Connection::setMetricsCollector(); the
 * connection propagates it to the producers and consumers it creates
 * (including super-stream partitions). Every method is called inline from
 * the publish, confirm, delivery or reconnect path, once per message id
 * (compressed sub-batches report every inner id). A throwing implementation
 * is caught and logged at error level by the library; it never changes
 * publish or consume behaviour.
 */
interface MetricsCollectorInterface
{
    /**
     * A message carrying $publishingId was written to the socket.
     *
     * @param int $publishingId Publishing id of the accepted message.
     */
    public function messagePublished(int $publishingId): void;

    /**
     * The broker confirmed the message with $publishingId.
     *
     * @param int $publishingId Publishing id the broker confirmed.
     */
    public function messageConfirmed(int $publishingId): void;

    /**
     * A publish failed: broker publish error or a lost confirm (connection loss, close drain).
     *
     * @param int $publishingId Publishing id that failed.
     * @param int $errorCode Broker or client error code.
     * @param string $errorMessage Human-readable failure reason.
     */
    public function publishFailed(int $publishingId, int $errorCode, string $errorMessage): void;

    /**
     * A message with broker $offset was delivered into a consumer's buffer.
     *
     * @param int $offset Broker offset of the delivered message.
     */
    public function messageDelivered(int $offset): void;

    /**
     * The connection was lost for $reason (the transport failure message).
     *
     * @param string $reason Transport failure message.
     */
    public function connectionLost(string $reason): void;

    /** An automatic reconnect re-established the connection and repaired the subscriptions/publishers. */
    public function connectionReconnected(): void;
}

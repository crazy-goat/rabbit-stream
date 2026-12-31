<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Contract;

/**
 * Synchronous metrics hooks for a connection's activity (#1156).
 *
 * Register an implementation with Connection::setMetricsCollector(); the
 * connection passes it to its open producers and consumers, including
 * super-stream partitions, and to those created later. Every method is called
 * inline from the publish, confirm, delivery or reconnect path. A throwing
 * implementation is caught and logged at error level by the library; it never
 * changes publish or consume behaviour.
 *
 * Publishing ids are counted per producer, so two producers of one connection
 * report the same ids. Offsets are counted per stream in the same way.
 */
interface MetricsCollectorInterface
{
    /**
     * The Publish frame holding the message was written to the socket.
     *
     * Called once per written message, after the whole frame: each message of
     * a batch and of a compressed sub-batch has its own id. A message rejected
     * before the write (invalid argument, failed write, back-pressure timeout)
     * is not reported, and a buffered message is reported when its batch is
     * flushed. The library never sends a message again; when the application
     * does, that is a new publish and is reported again, even if a named
     * producer gets the same id and the broker discards it as a duplicate.
     *
     * @param int $publishingId Publishing id of the written message.
     */
    public function messagePublished(int $publishingId): void;

    /**
     * The broker confirmed the message with $publishingId. Called at most once
     * per published message, also for every message of a compressed sub-batch.
     *
     * @param int $publishingId Publishing id the broker confirmed.
     */
    public function messageConfirmed(int $publishingId): void;

    /**
     * A published message got no confirmation: a broker publish error, or an
     * unknown outcome (connection or publisher loss, close() drain). Each
     * published message ends with at most one of messageConfirmed() and
     * publishFailed().
     *
     * @param int $publishingId Publishing id that failed.
     * @param int $errorCode Broker response code, or a Producer::*_ERROR_CODE constant.
     * @param string $errorMessage Human-readable failure reason.
     */
    public function publishFailed(int $publishingId, int $errorCode, string $errorMessage): void;

    /**
     * A message with broker $offset was accepted into a consumer's buffer.
     *
     * This happens when the chunk is parsed, before the application reads the
     * message. Messages removed by the offset filter or the postFilter, and
     * chunks dropped because the subscription is lost or inactive, are not
     * reported. A buffered message that is discarded later (subscription lost,
     * close) stays counted, and is counted again if the broker delivers it
     * again.
     *
     * @param int $offset Broker offset of the delivered message.
     */
    public function messageDelivered(int $offset): void;

    /**
     * An established connection failed. Called once per lost connection, not
     * for close() and not for the sockets of failed reconnect attempts.
     *
     * @param string $reason Human-readable text; not a stable code.
     */
    public function connectionLost(string $reason): void;

    /**
     * An automatic reconnect (ReconnectSettings) opened a new session. Publishers
     * and subscriptions are restored lazily by the next publish or read. Not
     * called for failed attempts, and never without ReconnectSettings.
     */
    public function connectionReconnected(): void;
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use Closure;
use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Buffer\WriteBuffer;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Request\ConsumerUpdateReplyV1;
use CrazyGoat\RabbitStream\Request\HeartbeatRequestV1;
use CrazyGoat\RabbitStream\Response\ConsumerUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\CreditResponseV1;
use CrazyGoat\RabbitStream\Response\DeliverResponseV1;
use CrazyGoat\RabbitStream\Response\MetadataUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\PublishConfirmResponseV1;
use CrazyGoat\RabbitStream\Response\PublishErrorResponseV1;
use CrazyGoat\RabbitStream\Serializer\BinarySerializerInterface;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\PublishingError;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Server-push dispatch of {@see StreamConnection}: heartbeat echo,
 * publish confirm/error fan-out, delivery, credit errors, server-initiated
 * Close, MetadataUpdate fan-out and the ConsumerUpdate reply. Moved from
 * StreamConnection (#917 stage 7); StreamConnection keeps its public API,
 * the callback registries and the read loops, and delegates each frame to
 * one instance of this class.
 *
 * The registries stay in StreamConnection (register/unregister mutate
 * them there), so every handler receives the registry it reads as an
 * explicit parameter; the frame-sending and connection-teardown effects go
 * through the injected callables, and the server-close fields flow back
 * through by-ref parameters.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class StreamPushDispatcher
{
    /** @var Closure(string): void */
    private readonly Closure $sendFrame;

    /** @var Closure(string): ?Throwable */
    private readonly Closure $closeAfterFailure;

    /**
     * @param LoggerInterface $logger PSR-3 logger of the connection.
     * @param BinarySerializerInterface $serializer Frame serializer of the connection.
     * @param callable(string): void $sendFrame Sends one wrapped frame
     *        (StreamConnection::sendFrame() over wrapFrame()).
     * @param callable(string): ?Throwable $closeAfterFailure Closes the transport after
     *        a failure, given its cause, and returns the first connection-lost handler
     *        exception, if any (logged by the connection, never surfaced here).
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly BinarySerializerInterface $serializer,
        callable $sendFrame,
        callable $closeAfterFailure,
    ) {
        $this->sendFrame = Closure::fromCallable($sendFrame);
        $this->closeAfterFailure = Closure::fromCallable($closeAfterFailure);
    }

    public function handleHeartbeat(ReadBuffer $frame, ?Closure $heartbeatCallback): void
    {
        HeartbeatRequestV1::fromStreamBuffer($frame);
        $heartbeat = new HeartbeatRequestV1();
        $content = $this->serializer->serialize($heartbeat);
        ($this->sendFrame)($content);
        if ($heartbeatCallback instanceof Closure) {
            ($heartbeatCallback)();
        }
    }

    /** @param array<int, array{onConfirm: callable, onError: callable}> $publisherCallbacks */
    public function handlePublishConfirm(ReadBuffer $frame, array $publisherCallbacks): void
    {
        $confirm = PublishConfirmResponseV1::fromStreamBuffer($frame);
        if (!$confirm instanceof PublishConfirmResponseV1) {
            throw new DeserializationException('Failed to deserialize PublishConfirm frame');
        }
        $publisherId = $confirm->getPublisherId();
        if (isset($publisherCallbacks[$publisherId])) {
            ($publisherCallbacks[$publisherId]['onConfirm'])($confirm->getPublishingIds());
            return;
        }
        // Intentional tombstone guard: the publisher id was unregistered (e.g.
        // Producer::close() released it) or was never declared on this
        // connection. The frame is not dispatched, but it must not vanish
        // silently — every confirm on it is a lost confirm (GitHub #522).
        $publishingIds = $confirm->getPublishingIds();
        $count = count($publishingIds);
        $this->logger->warning(
            'Dropping PublishConfirm frame for unregistered publisher id'
            . $this->publishingIdTruncationNote($count),
            [
                'publisherId' => $publisherId,
                'frame' => 'PublishConfirm',
                'publishingIdCount' => $count,
                'publishingIds' => array_slice($publishingIds, 0, StreamConnection::MAX_LOGGED_PUBLISHING_IDS),
            ]
        );
    }

    /** @param array<int, array{onConfirm: callable, onError: callable}> $publisherCallbacks */
    public function handlePublishError(ReadBuffer $frame, array $publisherCallbacks): void
    {
        $error = PublishErrorResponseV1::fromStreamBuffer($frame);
        if (!$error instanceof PublishErrorResponseV1) {
            throw new DeserializationException('Failed to deserialize PublishError frame');
        }
        $publisherId = $error->getPublisherId();
        if (isset($publisherCallbacks[$publisherId])) {
            ($publisherCallbacks[$publisherId]['onError'])($error->getErrors());
            return;
        }
        // See handlePublishConfirm(): intentional tombstone guard, logged so a
        // dropped error frame is visible instead of silent (GitHub #522).
        $errors = $error->getErrors();
        $count = count($errors);
        $this->logger->warning(
            'Dropping PublishError frame for unregistered publisher id'
            . $this->publishingIdTruncationNote($count),
            [
                'publisherId' => $publisherId,
                'frame' => 'PublishError',
                'publishingIdCount' => $count,
                'publishingIds' => array_map(
                    static fn (PublishingError $e): int => $e->getPublishingId(),
                    array_slice($errors, 0, StreamConnection::MAX_LOGGED_PUBLISHING_IDS)
                ),
            ]
        );
    }

    /**
     * Human-readable suffix for a dropped-frame warning: empty while every id
     * fits in the context, otherwise states how many were left out (#522).
     */
    private function publishingIdTruncationNote(int $count): string
    {
        if ($count <= StreamConnection::MAX_LOGGED_PUBLISHING_IDS) {
            return '';
        }

        return sprintf(
            ' (%d publishing ids in total; only the first %d are logged)',
            $count,
            StreamConnection::MAX_LOGGED_PUBLISHING_IDS
        );
    }

    /** @param array<int, callable> $subscriberCallbacks */
    public function handleDeliver(ReadBuffer $frame, array $subscriberCallbacks): void
    {
        $deliver = DeliverResponseV1::fromStreamBuffer($frame);
        if (!$deliver instanceof DeliverResponseV1) {
            throw new DeserializationException('Failed to deserialize Deliver frame');
        }
        $subscriptionId = $deliver->getSubscriptionId();
        if (isset($subscriberCallbacks[$subscriptionId])) {
            ($subscriberCallbacks[$subscriptionId])($deliver);
        }
    }

    /** @param array<int, callable> $creditErrorHandlers */
    public function handleCreditResponse(ReadBuffer $frame, array $creditErrorHandlers): void
    {
        $response = CreditResponseV1::fromStreamBuffer($frame);
        if (!$response instanceof CreditResponseV1) {
            throw new DeserializationException('Failed to deserialize CreditResponse frame');
        }

        $subscriptionId = $response->getSubscriptionId();
        $context = [
            'subscriptionId' => $subscriptionId,
            'responseCode' => sprintf('0x%04x', $response->getResponseCode()),
        ];
        if (isset($creditErrorHandlers[$subscriptionId])) {
            if (($creditErrorHandlers[$subscriptionId])($response) === false) {
                $this->logger->debug('Credit response ignored by handler', $context);
                return;
            }
            $this->logger->warning('Credit request rejected by server', $context);
            return;
        }

        $this->logger->debug('Credit request rejected for unregistered subscription', $context);
    }

    /**
     * @param-out int $serverCloseCode
     * @param-out string $serverCloseReason
     */
    public function handleServerClose(
        ReadBuffer $frame,
        bool $debugLogging,
        ?int &$serverCloseCode,
        ?string &$serverCloseReason
    ): void {
        $frame->getUint16(); // key
        $frame->getUint16(); // version
        $correlationId = $frame->getUint32();
        $closingCode = $frame->getUint16();
        $closingReason = $frame->getString();
        $serverCloseCode = $closingCode;
        $serverCloseReason = $closingReason ?? '';
        if ($debugLogging) {
            $this->logger->debug(sprintf(
                'Server-initiated close: code=%d, reason=%s',
                $closingCode,
                $closingReason ?? ''
            ));
        }

        $response = (new WriteBuffer())
            ->addUInt16(KeyEnum::CLOSE_RESPONSE->value)
            ->addUInt16(1) // version
            ->addUInt32($correlationId)
            ->addUInt16(0x0001); // responseCode OK
        $content = $response->getContents();
        try {
            ($this->sendFrame)($content);
        } finally {
            // A handler exception is logged by closeAfterFailure(), not surfaced as
            // the result of processing the server's Close: the next operation on the
            // closed connection reports the server close itself (GitHub #979). The
            // close also runs when the acknowledgement write itself failed (for
            // example a zero-byte write timeout, which does not close the transport):
            // the connection must never be left marked connected after a server
            // Close (GitHub #1132).
            ($this->closeAfterFailure)(sprintf(
                'Broker closed the connection: code %d, %s',
                $closingCode,
                $closingReason ?? ''
            ));
        }
    }

    /**
     * @param array<string, array<string, callable>> $metadataUpdateHandlers
     */
    public function handleMetadataUpdate(
        ReadBuffer $frame,
        array $metadataUpdateHandlers,
        ?Closure $metadataUpdateCallback
    ): void {
        $update = MetadataUpdateResponseV1::fromStreamBuffer($frame);
        if (!$update instanceof MetadataUpdateResponseV1) {
            throw new DeserializationException('Failed to deserialize MetadataUpdate frame');
        }
        $this->logger->warning('MetadataUpdate: stream unavailable', [
            'stream' => $update->getStream(),
            'code' => sprintf('0x%04x', $update->getCode()),
        ]);
        // Copy: a handler may (un)register handlers for this stream while we iterate.
        $callbacks = $metadataUpdateHandlers[$update->getStream()] ?? [];
        if ($metadataUpdateCallback instanceof Closure) {
            $callbacks[] = $metadataUpdateCallback;
        }
        // A throwing handler does not stop the others. The first exception is
        // rethrown after all of them ran.
        $failure = null;
        foreach ($callbacks as $callback) {
            try {
                $callback($update);
            } catch (Throwable $exception) {
                $this->logger->error('MetadataUpdate handler failed; the other handlers still run', [
                    'stream' => $update->getStream(),
                    'exception' => $exception,
                ]);
                $failure ??= $exception;
            }
        }
        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }

    /** @param array<int, callable> $consumerUpdateHandlers */
    public function handleConsumerUpdate(
        ReadBuffer $frame,
        array $consumerUpdateHandlers,
        ?Closure $consumerUpdateCallback
    ): void {
        $query = ConsumerUpdateResponseV1::fromStreamBuffer($frame);
        if (!$query instanceof ConsumerUpdateResponseV1) {
            throw new DeserializationException('Failed to deserialize ConsumerUpdate frame');
        }

        try {
            $offsetType = OffsetSpec::TYPE_NONE;
            $offset = 0;

            $subscriptionHandler = $consumerUpdateHandlers[$query->getSubscriptionId()] ?? null;
            if ($subscriptionHandler !== null) {
                $offsetSpec = $subscriptionHandler($query);
                if ($offsetSpec !== null && !$offsetSpec instanceof OffsetSpec) {
                    throw new InvalidArgumentException(
                        'The per-subscription ConsumerUpdate handler must return OffsetSpec|null, got '
                        . get_debug_type($offsetSpec)
                    );
                }
                if ($offsetSpec instanceof OffsetSpec) {
                    [$offsetType, $offset] = [$offsetSpec->getType(), $offsetSpec->getValue() ?? 0];
                }
            } elseif ($consumerUpdateCallback instanceof Closure) {
                [$offsetType, $offset] = $this->resolveGlobalConsumerUpdateReply(($consumerUpdateCallback)($query));
            }

            if ($offsetType < 0 || $offsetType > 5) {
                throw new InvalidArgumentException(
                    "Invalid ConsumerUpdate reply offset type: {$offsetType} (must be 0-5)"
                );
            }

            $reply = new ConsumerUpdateReplyV1(
                responseCode: 0x0001,
                offsetType: $offsetType,
                offset: $offset,
            );
        } catch (Throwable $exception) {
            $this->logger->error(
                'ConsumerUpdate handler failed; sending a none reply before rethrowing',
                [
                    'correlationId' => $query->getCorrelationId(),
                    'subscriptionId' => $query->getSubscriptionId(),
                    'exception' => $exception,
                ]
            );

            $reply = new ConsumerUpdateReplyV1(
                responseCode: 0x0001,
                offsetType: OffsetSpec::TYPE_NONE,
                offset: 0,
            );
            $reply->withCorrelationId($query->getCorrelationId());
            $content = $this->serializer->serialize($reply);
            ($this->sendFrame)($content);

            throw $exception;
        }

        $reply->withCorrelationId($query->getCorrelationId());
        $content = $this->serializer->serialize($reply);
        ($this->sendFrame)($content);
    }

    /**
     * Validate the `[int $offsetType, int $offset]` a global onConsumerUpdate()
     * callback returned before it is destructured.
     *
     * The callback is typed only as `callable`, so nothing stops it from
     * returning `[]`, a one-element list, string keys or non-int values. PHP
     * would then raise an "Undefined array key" warning (or a "Cannot use int as
     * array" one) and hand `null` to the constructor, which fails with a raw
     * `TypeError` (GitHub #529). A malformed return is a caller error, so it is
     * reported here as an `InvalidArgumentException` naming the offending value.
     *
     * @param mixed $reply Return value of the global onConsumerUpdate() callback.
     * @return array{0: int, 1: int} The validated offset type and offset.
     * @throws InvalidArgumentException If the callback did not return a two-element
     *                                  list of ints.
     */
    private function resolveGlobalConsumerUpdateReply(mixed $reply): array
    {
        if (
            !is_array($reply)
            || !array_key_exists(0, $reply)
            || !array_key_exists(1, $reply)
            || !is_int($reply[0])
            || !is_int($reply[1])
        ) {
            throw new InvalidArgumentException(
                'The onConsumerUpdate() callback must return [int $offsetType, int $offset], got '
                . $this->describeConsumerUpdateReturn($reply)
            );
        }

        return [$reply[0], $reply[1]];
    }

    /**
     * Describe a malformed onConsumerUpdate() callback return for the error
     * message. A bare `array` is useless to the caller, so an array is reported
     * by the number of elements it has, or by the types at the two positions the
     * reply is read from.
     *
     * @param mixed $reply Return value of the global onConsumerUpdate() callback.
     */
    private function describeConsumerUpdateReturn(mixed $reply): string
    {
        if (!is_array($reply)) {
            return get_debug_type($reply);
        }

        if (!array_key_exists(0, $reply) || !array_key_exists(1, $reply)) {
            if (count($reply) !== 2) {
                return sprintf('array of %d element(s)', count($reply));
            }

            $reply = array_values($reply);
        }

        return sprintf('array{%s, %s}', get_debug_type($reply[0]), get_debug_type($reply[1]));
    }
}

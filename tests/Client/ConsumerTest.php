<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use ArrayObject;
use Closure;
use CrazyGoat\RabbitStream\Client\AmqpDecoder;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Internal\ConsumerSubscription;
use CrazyGoat\RabbitStream\Request\CreditRequestV1;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\Request\UnsubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\ConsumerUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\CreditResponseV1;
use CrazyGoat\RabbitStream\Response\DeliverResponseV1;
use CrazyGoat\RabbitStream\Response\MetadataUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Support\AmqpFixtures;
use CrazyGoat\RabbitStream\Tests\Support\CapturedClosures;
use CrazyGoat\RabbitStream\Tests\Support\CapturedObjects;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\Statistic;
use InvalidArgumentException as NativeInvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use stdClass;

class ConsumerTest extends TestCase
{
    /** Set while a test builds a consumer that reuses a closed consumer's subscription id (#885). */
    private bool $lateCreditErrorDuringSubscribe = false;

    private function makeConnection(): StreamConnection
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        return $connection;
    }

    /**
     * Sets the internal buffer array AND the unreadCount it must be kept in sync
     * with (see #408 — back-pressure accounting uses unreadCount, not the raw
     * array size), simulating messages having arrived via the deliver callback.
     *
     * @param Message[] $messages
     */
    private function setBuffer(Consumer $consumer, array $messages): void
    {
        (new ReflectionProperty($consumer, 'buffer'))->setValue($consumer, $messages);
        (new ReflectionProperty($consumer, 'unreadCount'))->setValue($consumer, count($messages));
    }

    /**
     * Mock connection that captures the callbacks the Consumer registers at
     * construction time, plus the Consumer built on top of it:
     *   [0] the connection mock,
     *   [1] the Consumer,
     *   [2] the deliver callback (route Deliver chunks through the real
     *       deliver path: chunk parsing -> buffer accounting -> credits),
     *   [3] the MetadataUpdate handler (lost subscription),
     *   [4] the CreditResponse handler (rejected credit).
     *
     * @return array{
     *     0: StreamConnection&\PHPUnit\Framework\MockObject\MockObject,
     *     1: Consumer,
     *     2: callable|null,
     *     3: callable|null,
     *     4: callable|null,
     * }
     */
    private function makeConsumerWithHandlers(
        ?OffsetSpec $offset = null,
        ?int $committedOffset = null,
        ?callable $postFilter = null
    ): array {
        $deliverCallback = null;
        $metadataHandler = null;
        $creditErrorHandler = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerCreditErrorHandler')
            ->willReturnCallback(function (int $id, callable $handler) use (&$creditErrorHandler): void {
                $creditErrorHandler = $handler;
            });
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$deliverCallback): void {
                $deliverCallback = $cb;
            });
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())->method('request')->willReturnCallback(
            static function (object $request) use ($committedOffset): object {
                if ($request instanceof StreamStatsRequestV1 && $committedOffset !== null) {
                    return new StreamStatsResponseV1([new Statistic('committed_offset', $committedOffset)]);
                }
                return new stdClass();
            }
        );
        $connection->expects($this->any())->method('sendMessage');

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            $offset ?? OffsetSpec::first(),
            postFilter: $postFilter,
        );

        return [$connection, $consumer, $deliverCallback, $metadataHandler, $creditErrorHandler];
    }

    private function setPendingCredits(Consumer $consumer, int $value): void
    {
        (new ReflectionProperty($consumer, 'pendingCredits'))->setValue($consumer, $value);
    }

    private function setCreditsInFlight(Consumer $consumer, int $value): void
    {
        (new ReflectionProperty($consumer, 'creditsInFlight'))->setValue($consumer, $value);
    }

    private function getPendingCredits(Consumer $consumer): int
    {
        $value = (new ReflectionProperty($consumer, 'pendingCredits'))->getValue($consumer);
        return is_int($value) ? $value : 0;
    }

    private function getCreditsInFlight(Consumer $consumer): int
    {
        $value = (new ReflectionProperty($consumer, 'creditsInFlight'))->getValue($consumer);
        return is_int($value) ? $value : 0;
    }

    /** @param CapturedObjects<object> $sent */
    private function countCreditRequests(CapturedObjects $sent): int
    {
        return count(array_filter(
            $sent->all(),
            static fn(object $request): bool => $request instanceof CreditRequestV1
        ));
    }

    public function testOffsetSubscribeFiltersEarlierMessagesWithinDeliveredChunkWithoutChangingChunkCredits(): void
    {
        [$consumer, $deliverCallback, $credits] = $this->consumerWithCapturedCredits(
            initialCredit: 1,
            creditWindowBytes: 0,
            offset: OffsetSpec::offset(105)
        );
        $deliverCallback($this->deliverOf($this->buildChunk(
            ['m100', 'm101', 'm102', 'm103', 'm104', 'm105', 'm106'],
            100
        )));

        $this->assertSame([1], $credits->getArrayCopy());
        $this->assertSame([105, 106], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->read(timeout: 0.0)
        ));
    }

    public function testMetricsCollectorReportsDeliveredMessages(): void
    {
        // GitHub #1156: each buffered message reports its broker offset;
        // a throwing collector must not break delivery.
        [, $consumer, $deliverCallback] = $this->makeConsumerWithHandlers(OffsetSpec::first());
        $this->assertIsCallable($deliverCallback);
        $collector = new class implements MetricsCollectorInterface {
            /** @var int[] */
            public array $published = [];
            /** @var int[] */
            public array $confirmed = [];
            /** @var list<array{0: int, 1: int, 2: string}> */
            public array $failed = [];
            /** @var int[] */
            public array $delivered = [];

            public function messagePublished(int $publishingId): void
            {
                $this->published[] = $publishingId;
            }
            public function messageConfirmed(int $publishingId): void
            {
                $this->confirmed[] = $publishingId;
            }
            public function publishFailed(int $publishingId, int $errorCode, string $errorMessage): void
            {
                $this->failed[] = [$publishingId, $errorCode, $errorMessage];
            }
            public function messageDelivered(int $offset): void
            {
                $this->delivered[] = $offset;
            }
            public function connectionLost(string $reason): void
            {
            }
            public function connectionReconnected(): void
            {
            }
        };
        $consumer->setMetricsCollector($collector);

        $deliverCallback($this->deliverOf($this->buildChunk(['m0', 'm1', 'm2'], 0)));
        $this->assertSame([0, 1, 2], $collector->delivered);
        $this->assertCount(3, $consumer->drain());
    }

    public function testPostFilterDropsRejectedMessagesBeforeBuffering(): void
    {
        // GitHub #1155: the predicate runs in the delivery callback; rejected
        // messages never reach drain()/read().
        [, $consumer, $deliverCallback] = $this->makeConsumerWithHandlers(
            postFilter: static fn(Message $message): bool => $message->getOffset() % 2 === 0,
        );
        $this->assertIsCallable($deliverCallback);

        $deliverCallback($this->deliverOf($this->buildChunk(['m0', 'm1', 'm2', 'm3'], 0)));

        $this->assertSame([0, 2], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->drain()
        ));
        $this->assertSame([], $consumer->drain());
    }

    public function testPostFilterExceptionPropagatesAndBuffersNothing(): void
    {
        [, $consumer, $deliverCallback] = $this->makeConsumerWithHandlers(
            postFilter: static function (Message $message): bool {
                throw new RuntimeException('predicate failed');
            },
        );
        $this->assertIsCallable($deliverCallback);

        try {
            $deliverCallback($this->deliverOf($this->buildChunk(['m0'], 0)));
            $this->fail('Expected the predicate exception to reach the caller');
        } catch (RuntimeException $exception) {
            $this->assertSame('predicate failed', $exception->getMessage());
        }
    }

    public function testNonAbsoluteOffsetSubscribeDoesNotFilterDeliveredMessages(): void
    {
        [, $consumer, $deliverCallback] = $this->makeConsumerWithHandlers(OffsetSpec::first());
        $this->assertIsCallable($deliverCallback);

        $deliverCallback($this->deliverOf($this->buildChunk(['m100', 'm101'], 100)));

        $this->assertSame([100, 101], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->drain()
        ));
    }

    public function testCreditErrorIsSurfacedOnConsumerReadAndStopsCreditReplenishment(): void
    {
        [$connection, $consumer, , , $creditErrorHandler] = $this->makeConsumerWithHandlers();
        $this->assertIsCallable($creditErrorHandler);
        $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x04, 'subscriptionId' => 1]));

        try {
            $consumer->read(timeout: 0);
            self::fail('Consumer::read() should surface a rejected credit grant');
        } catch (ProtocolException $exception) {
            $this->assertSame(ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST, $exception->getResponseCode());
            $this->assertStringContainsString('subscription 1', $exception->getMessage());
            $this->assertStringContainsString('0x0004', $exception->getMessage());
        }

        $this->setPendingCredits($consumer, 2);
        try {
            $consumer->readOne(timeout: 0);
            self::fail('Consumer::readOne() should surface a rejected credit grant');
        } catch (ProtocolException $exception) {
            $this->assertSame(ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST, $exception->getResponseCode());
        }
        $this->assertSame(2, $this->getPendingCredits($consumer));
    }

    /**
     * A single-active-consumer member with its deliver and credit error handlers captured.
     *
     * @return array{0: Consumer, 1: callable|null, 2: callable|null, 3: CapturedObjects<object>}
     */
    private function singleActiveConsumerWithHandlers(): array
    {
        $deliverCallback = null;
        $creditErrorHandler = null;
        /** @var CapturedObjects<object> $sent */
        $sent = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())
            ->method('registerCreditErrorHandler')
            ->willReturnCallback(function (int $id, callable $handler) use (&$creditErrorHandler): void {
                $creditErrorHandler = $handler;
            });
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(static function (object $request): object {
                if ($request instanceof QueryOffsetRequestV1) {
                    return QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => null]);
                }
                return new stdClass();
            });
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(static function (object $request) use ($sent): void {
                $sent->add($request);
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
            creditWindowBytes: 0,
        );

        return [$consumer, $deliverCallback, $creditErrorHandler, $sent];
    }

    /**
     * @param CapturedObjects<object> $sent
     * @return list<int> The credit units of every Credit frame, in send order.
     */
    private function creditUnitsSent(CapturedObjects $sent): array
    {
        $units = [];
        foreach ($sent->all() as $request) {
            if ($request instanceof CreditRequestV1) {
                $units[] = $request->toArray()['credit'];
            }
        }

        return $units;
    }

    public function testPreconditionFailedFromStepDownWhileCreditInFlightIsIgnoredAfterReactivation(): void
    {
        [$consumer, $deliverCallback, $creditErrorHandler, $sent] = $this->singleActiveConsumerWithHandlers();
        $this->setActive($consumer, true);
        $this->setCreditsInFlight($consumer, 0);
        $this->setPendingCredits($consumer, 2);
        (new ReflectionMethod($consumer, 'sendPendingCredits'))->invoke($consumer);
        $this->assertSame([2], $this->creditUnitsSent($sent));

        // The broker steps the member down while the Credit is in flight.
        $this->invokeConsumerUpdate($consumer, false);

        // The broker answers the Credit with PRECONDITION_FAILED and keeps the credit.
        $this->assertIsCallable($creditErrorHandler);
        $this->assertFalse(
            $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x11, 'subscriptionId' => 1])),
            'A PRECONDITION_FAILED caused by a step-down is ignored'
        );
        $this->assertSame(2, $this->getCreditsInFlight($consumer), 'The kept credit is still in flight');

        // The broker activates the member again. The read must not throw.
        $this->invokeConsumerUpdate($consumer, true);
        $this->assertNull($consumer->readOne(timeout: 0.0));

        // One chunk of two messages uses one kept credit, and one unit is granted back.
        $this->assertIsCallable($deliverCallback);
        $deliverCallback($this->deliverOf($this->buildChunk(['m0', 'm1'], 0)));
        $this->assertSame([0, 1], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->read(timeout: 0.0)
        ));
        $this->assertSame([2, 1], $this->creditUnitsSent($sent), 'Credit flows again after reactivation');
        $this->assertSame(2, $this->getCreditsInFlight($consumer), 'The window is not over-granted');
        $this->assertSame(0, $this->getPendingCredits($consumer));
    }

    public function testPreconditionFailedOnActiveSingleActiveMemberWithoutStepDownIsStillRaised(): void
    {
        [$consumer, , $creditErrorHandler] = $this->singleActiveConsumerWithHandlers();
        $this->setActive($consumer, true);
        $this->setPendingCredits($consumer, 2);

        // Nothing stepped the member down, so the broker cannot have refused the credit
        // because the member was inactive. The rejection is a real error.
        $this->assertIsCallable($creditErrorHandler);
        $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x11, 'subscriptionId' => 1]));

        try {
            $consumer->readOne(timeout: 0.0);
            self::fail('A PRECONDITION_FAILED on an active member without a step-down must be raised');
        } catch (ProtocolException $exception) {
            $this->assertSame(ResponseCodeEnum::PRECONDITION_FAILED, $exception->getResponseCode());
        }
        $this->assertSame(0, $this->getPendingCredits($consumer));
    }

    public function testResumeOffsetContinuesAfterLastProcessedMessageWithinCommittedChunk(): void
    {
        $this->assertResumeOffset(105, 100, 109, OffsetSpec::offset(106));
    }

    public function testResumeOffsetFallsBackWhenStreamWasRecreatedWithLowerCommittedOffset(): void
    {
        $this->assertResumeOffset(105, 0, 4, OffsetSpec::first());
    }

    public function testResubscribeFiltersEarlierMessagesInTheContainingChunk(): void
    {
        $deliverCallback = null;
        $metadataHandler = null;
        $subscribes = [];
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $callback) use (&$metadataHandler): void {
                    $metadataHandler = $callback;
                }
            );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(function (object $request) use (&$subscribes): object {
                if ($request instanceof SubscribeRequestV1) {
                    $subscribes[] = $request;
                }
                if ($request instanceof StreamStatsRequestV1) {
                    return new StreamStatsResponseV1([
                        new Statistic('committed_offset', 109),
                    ]);
                }
                return new stdClass();
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, 104);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
        $this->assertIsCallable($metadataHandler);
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());
        $this->assertCount(2, $subscribes);

        $this->assertIsCallable($deliverCallback);
        $deliverCallback($this->deliverOf($this->buildChunk(
            ['m100', 'm101', 'm102', 'm103', 'm104', 'm105', 'm106'],
            100
        )));

        $this->assertSame([105, 106], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->drain()
        ));
    }

    public function testStaleCreditErrorBeforeMetadataUpdateDoesNotPoisonResubscribedConsumer(): void
    {
        [, $consumer, , $metadataHandler, $creditErrorHandler] = $this->makeConsumerWithHandlers();
        $this->assertIsCallable($creditErrorHandler);

        // The stale response can arrive before MetadataUpdate marks the subscription lost.
        $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x04, 'subscriptionId' => 1]));
        $this->assertIsCallable($metadataHandler);
        $metadataHandler();

        $this->assertTrue($consumer->resubscribeIfLost());
        $this->assertFalse($consumer->isSubscriptionLost());

        // A stale error must not prevent normal reads after the subscription is restored.
        $this->assertSame([], $consumer->read(timeout: 0.0));
    }

    public function testLateCreditErrorForClosedConsumerDoesNotReachConsumerThatReusesTheId(): void
    {
        $metadataHandler = null;
        $creditErrorHandler = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('registerCreditErrorHandler')
            ->willReturnCallback(function (int $id, callable $handler) use (&$creditErrorHandler): void {
                $creditErrorHandler = $handler;
            });
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $callback) use (&$metadataHandler): void {
                    $metadataHandler = $callback;
                }
            );
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(function (object $request) use (&$creditErrorHandler): object {
                if ($request instanceof SubscribeRequestV1 && $this->lateCreditErrorDuringSubscribe) {
                    // The first consumer sent a Credit before it was lost and closed. The broker
                    // answers that Credit before it answers the Subscribe of the consumer that
                    // reuses subscription id 1, so the stale error arrives during that Subscribe.
                    $this->assertIsCallable($creditErrorHandler);
                    $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x04, 'subscriptionId' => 1]));
                }
                return new stdClass();
            });

        $first = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $this->assertIsCallable($metadataHandler);
        $metadataHandler();
        $first->close();

        $this->lateCreditErrorDuringSubscribe = true;
        $second = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $this->lateCreditErrorDuringSubscribe = false;

        $this->assertSame([], $second->read(timeout: 0.0));

        // A rejected credit on the live subscription of the second consumer is still an error.
        $this->assertIsCallable($creditErrorHandler);
        $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x04, 'subscriptionId' => 1]));
        try {
            $second->read(timeout: 0.0);
            self::fail('A credit error on the live subscription must still be raised');
        } catch (ProtocolException $exception) {
            $this->assertSame(ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST, $exception->getResponseCode());
        }
    }

    public function testStaleCreditErrorWhileResubscribingIsIgnoredAndLaterCreditErrorIsRaised(): void
    {
        $deliverCallback = null;
        $metadataHandler = null;
        $creditErrorHandler = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())
            ->method('registerCreditErrorHandler')
            ->willReturnCallback(function (int $id, callable $handler) use (&$creditErrorHandler): void {
                $creditErrorHandler = $handler;
            });
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $callback) use (&$metadataHandler): void {
                    $metadataHandler = $callback;
                }
            );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(function (object $request) use (&$creditErrorHandler): object {
                if ($request instanceof StreamStatsRequestV1) {
                    // The broker processed a Credit sent before the stream was deleted after it
                    // dropped the subscription: its SUBSCRIPTION_ID_NOT_EXIST answer arrives
                    // while the StreamStats reply is still pending.
                    $this->assertIsCallable($creditErrorHandler);
                    $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x04, 'subscriptionId' => 1]));
                    return new StreamStatsResponseV1([new Statistic('committed_offset', 109)]);
                }
                return new stdClass();
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, 104);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
        $this->assertIsCallable($metadataHandler);
        $metadataHandler();

        $this->assertTrue($consumer->resubscribeIfLost());
        $this->assertFalse($consumer->isSubscriptionLost());

        $this->assertIsCallable($deliverCallback);
        $deliverCallback($this->deliverOf($this->buildChunk(['m105', 'm106'], 105)));
        $this->assertSame([105, 106], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->read(timeout: 0.0)
        ));

        // A rejected credit on the live, re-subscribed subscription is still an error.
        $this->assertIsCallable($creditErrorHandler);
        $creditErrorHandler(CreditResponseV1::fromArray(['responseCode' => 0x04, 'subscriptionId' => 1]));
        try {
            $consumer->read(timeout: 0.0);
            self::fail('A credit error on the live subscription must still be raised');
        } catch (ProtocolException $exception) {
            $this->assertSame(ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST, $exception->getResponseCode());
        }
    }

    private function assertResumeOffset(
        int $lastOffset,
        int $committedChunkId,
        int $committedOffset,
        OffsetSpec $expected
    ): void {
        $metadataHandler = null;
        $subscribes = [];
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturnCallback(
            function (object $request) use (&$subscribes, $committedChunkId, $committedOffset): object {
                if ($request instanceof SubscribeRequestV1) {
                    $subscribes[] = $request;
                }
                if ($request instanceof StreamStatsRequestV1) {
                    return new StreamStatsResponseV1([
                        new Statistic('committed_chunk_id', $committedChunkId),
                        new Statistic('committed_offset', $committedOffset),
                    ]);
                }
                return new stdClass();
            }
        );

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, $lastOffset);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);

        $this->assertIsCallable($metadataHandler);
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertCount(2, $subscribes);
        $resumedSpec = (new ReflectionProperty($subscribes[1], 'offsetSpec'))->getValue($subscribes[1]);
        $this->assertInstanceOf(OffsetSpec::class, $resumedSpec);
        $this->assertSame($expected->getType(), $resumedSpec->getType());
        $this->assertSame($expected->getValue(), $resumedSpec->getValue());
    }

    public function testReadAcceptsFloatTimeout(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())->method('readLoop');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        // Test that float timeout is accepted (method signature)
        $reflection = new ReflectionMethod($consumer, 'read');
        $params = $reflection->getParameters();

        $this->assertCount(1, $params);
        $this->assertSame('timeout', $params[0]->getName());
        $type = $params[0]->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame('float', $type->getName());
        $this->assertSame(5.0, $params[0]->getDefaultValue());

        // Test calling with float timeout works
        $result = $consumer->read(timeout: 0.5);
        $this->assertSame([], $result);
    }

    public function testReadOneAcceptsFloatTimeout(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())->method('readLoop');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        // Test that float timeout is accepted (method signature)
        $reflection = new ReflectionMethod($consumer, 'readOne');
        $params = $reflection->getParameters();

        $this->assertCount(1, $params);
        $this->assertSame('timeout', $params[0]->getName());
        $type = $params[0]->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertSame('float', $type->getName());
        $this->assertSame(5.0, $params[0]->getDefaultValue());

        // Test calling with float timeout works
        $result = $consumer->readOne(timeout: 0.5);
        $this->assertNull($result);
    }

    public function testReadReturnsEmptyArrayOnTimeout(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())->method('readLoop');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $result = $consumer->read(timeout: 1);

        $this->assertSame([], $result);
    }

    public function testReadKeepsWaitingWhileNonDeliverFramesArrive(): void
    {
        // readLoop() reporting 1 dispatched frame but buffering no message models a
        // heartbeat / publish confirm / ConsumerUpdate arriving first: read() must
        // not treat that as "nothing within timeout" and keep waiting until the
        // deadline.
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());
        $calls = 0;
        $connection->expects($this->any())->method('readLoop')->willReturnCallback(function () use (&$calls): int {
            $calls++;
            usleep(2000);
            return 1;
        });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $start = microtime(true);
        $result = $consumer->read(timeout: 0.05);

        $this->assertSame([], $result);
        $this->assertGreaterThanOrEqual(0.05, microtime(true) - $start);
        $this->assertGreaterThan(1, $calls);
    }

    public function testReadReturnsMessageArrivingAfterNonDeliverFrames(): void
    {
        // Models the README Quick Start: a producer's PublishConfirms (or
        // heartbeats) arrive first, then a Deliver for this subscription.
        // read() must keep waiting through the unrelated frames and return
        // the delivered messages, not an empty array. The Deliver is routed
        // through the real deliver callback registered with
        // registerSubscriber() (chunk parsing -> buffer accounting -> credit
        // handling), so a regression in the subscriber wiring is caught too.
        // The readLoop() mock itself only stands in for "a frame was
        // dispatched" — it does not claim to reproduce the connection's
        // dispatch loop end to end.
        [$connection, $consumer, $deliverCallback] = $this->makeConsumerWithHandlers();
        $this->assertIsCallable($deliverCallback);

        $calls = 0;
        $forwarded = [];
        $connection->expects($this->any())->method('readLoop')->willReturnCallback(
            function (int $maxFrames, float $timeout) use (&$calls, &$forwarded, $deliverCallback): int {
                $calls++;
                $forwarded[] = [$maxFrames, $timeout];
                if ($calls >= 3) {
                    // Simulate a Deliver carrying one message having been
                    // dispatched: feed the chunk through the real deliver
                    // callback instead of injecting into the buffer directly.
                    $deliverCallback($this->deliverOf($this->buildOneEntryChunk('payload', 41)));
                }
                return 1;
            }
        );

        $result = $consumer->read(timeout: 5.0);

        $this->assertCount(1, $result);
        $this->assertSame(41, $result[0]->getOffset());
        $this->assertSame(3, $calls);
        // waitForMessages() must forward maxFrames: 1 and a remaining (positive,
        // non-increasing) slice of the caller's deadline on every iteration.
        $this->assertNotEmpty($forwarded);
        $previous = 5.0;
        foreach ($forwarded as [$maxFrames, $timeout]) {
            $this->assertSame(1, $maxFrames);
            $this->assertGreaterThan(0.0, $timeout);
            $this->assertLessThanOrEqual(5.0, $timeout);
            $this->assertLessThanOrEqual($previous, $timeout);
            $previous = $timeout;
        }
    }

    public function testReadOneKeepsWaitingWhileNonDeliverFramesArrive(): void
    {
        // Same scenario as read(), for readOne(): unrelated server-push frames
        // must not end the wait before the deadline.
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());
        $calls = 0;
        $connection->expects($this->any())->method('readLoop')->willReturnCallback(function () use (&$calls): int {
            $calls++;
            usleep(2000);
            return 1;
        });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $start = microtime(true);
        $this->assertNull($consumer->readOne(timeout: 0.05));

        $this->assertGreaterThanOrEqual(0.05, microtime(true) - $start);
        $this->assertGreaterThan(1, $calls);
    }

    public function testReadOneReturnsMessageArrivingAfterNonDeliverFrames(): void
    {
        // Same deliver-callback routing as the read() variant: the Deliver is
        // fed through the real callback from registerSubscriber(), and the
        // readLoop() mock verifies what waitForMessages() forwards.
        [$connection, $consumer, $deliverCallback] = $this->makeConsumerWithHandlers();
        $this->assertIsCallable($deliverCallback);

        $calls = 0;
        $forwarded = [];
        $connection->expects($this->any())->method('readLoop')->willReturnCallback(
            function (int $maxFrames, float $timeout) use (&$calls, &$forwarded, $deliverCallback): int {
                $calls++;
                $forwarded[] = [$maxFrames, $timeout];
                if ($calls >= 2) {
                    // Simulate a Deliver carrying one message having been
                    // dispatched, via the real deliver callback.
                    $deliverCallback($this->deliverOf($this->buildOneEntryChunk('payload', 7)));
                }
                return 1;
            }
        );

        $message = $consumer->readOne(timeout: 5.0);

        $this->assertNotNull($message);
        $this->assertSame(7, $message->getOffset());
        $this->assertSame(2, $calls);
        $this->assertNotEmpty($forwarded);
        foreach ($forwarded as [$maxFrames, $timeout]) {
            $this->assertSame(1, $maxFrames);
            $this->assertGreaterThan(0.0, $timeout);
            $this->assertLessThanOrEqual(5.0, $timeout);
        }
    }

    public function testReadWaitsThroughResubscribeBackoffAfterLostSubscription(): void
    {
        // Covers the resubscribeIfLost() === false slice branch of
        // waitForMessages(): after a MetadataUpdate marks the stream
        // unavailable and a re-subscribe attempt fails with STREAM_NOT_EXIST,
        // read() must keep waiting — issuing short readLoop() calls sized by
        // the remaining back-off — instead of returning early or busy-looping.
        $subscribeAttempts = 0;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$subscribeAttempts): object {
                if ($request instanceof SubscribeRequestV1) {
                    $subscribeAttempts++;
                    if ($subscribeAttempts > 1) {
                        throw new ProtocolException(
                            'stream does not exist',
                            0,
                            null,
                            ResponseCodeEnum::STREAM_NOT_EXIST
                        );
                    }
                }
                return new stdClass();
            });
        $connection->expects($this->any())->method('sendMessage');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $this->assertIsCallable($metadataHandler);

        $forwarded = [];
        $connection->expects($this->any())->method('readLoop')->willReturnCallback(
            function (int $maxFrames, float $timeout) use (&$forwarded): int {
                $forwarded[] = [$maxFrames, $timeout];
                usleep(1000);
                return 1;
            }
        );

        $metadataHandler();
        $start = microtime(true);
        $this->assertSame([], $consumer->read(timeout: 0.05));

        $this->assertGreaterThanOrEqual(
            2,
            $subscribeAttempts,
            'read() must retry the subscription after a MetadataUpdate'
        );
        $this->assertGreaterThanOrEqual(
            0.05,
            microtime(true) - $start,
            'read() must wait out the caller deadline, not give up after the failed re-subscribe'
        );
        $this->assertNotEmpty($forwarded, 'The back-off slice branch must keep servicing the connection');
        foreach ($forwarded as [$maxFrames, $timeout]) {
            $this->assertSame(1, $maxFrames);
            $this->assertGreaterThan(0.0, $timeout);
            $this->assertLessThanOrEqual(0.05, $timeout);
        }
    }

    public function testReadStopsWaitingWhenReadLoopDispatchesNothing(): void
    {
        // 0 dispatched frames = readLoop() hit its own timeout: read() must
        // return immediately instead of spinning. A disconnect throws.
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());
        $connection->expects($this->once())->method('readLoop')->willReturn(0);

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $this->assertSame([], $consumer->read(timeout: 5.0));
    }

    public function testReadOneReturnsNullOnTimeout(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())->method('readLoop');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $result = $consumer->readOne(timeout: 1);

        $this->assertNull($result);
    }

    public function testStoreOffsetThrowsForUnnamedConsumer(): void
    {
        $consumer = new Consumer($this->makeConnection(), 'test-stream', 1, OffsetSpec::first());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot store offset for unnamed consumer');
        $consumer->storeOffset(42);
    }

    public function testStoreOffsetSendsCorrectRequest(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $capturedRequest = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequest): void {
                if ($request instanceof StoreOffsetRequestV1) {
                    $capturedRequest = $request;
                }
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), 'my-consumer');
        $consumer->storeOffset(99);

        $this->assertInstanceOf(StoreOffsetRequestV1::class, $capturedRequest);
    }

    public function testQueryOffsetThrowsForUnnamedConsumer(): void
    {
        $consumer = new Consumer($this->makeConnection(), 'test-stream', 1, OffsetSpec::first());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot query offset for unnamed consumer');
        $consumer->queryOffset();
    }

    public function testQueryOffsetReturnsOffset(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');

        $mockResponse = $this->createMock(QueryOffsetResponseV1::class);
        $mockResponse->method('getOffset')->willReturn(77);

        // subscribe() and queryOffset() both go through the correlated request()
        $connection->expects($this->any())
            ->method('request')
            ->willReturnOnConsecutiveCalls(
                new stdClass(),
                $mockResponse
            );

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), 'my-consumer');
        $offset = $consumer->queryOffset();

        $this->assertSame(77, $offset);
    }

    public function testQueryOffsetReturnsNullForNoOffset(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');

        $mockResponse = $this->createMock(QueryOffsetResponseV1::class);
        $mockResponse->method('getOffset')->willReturn(null);

        $connection->expects($this->any())
            ->method('request')
            ->willReturnOnConsecutiveCalls(
                new stdClass(),
                $mockResponse
            );

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), 'my-consumer');

        $this->assertNull($consumer->queryOffset());
    }

    public function testCloseSendsUnsubscribeRequest(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $capturedRequest = null;
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function ($request) use (&$capturedRequest): object {
                if ($request instanceof UnsubscribeRequestV1) {
                    $capturedRequest = $request;
                }
                return new stdClass();
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $consumer->close();

        $this->assertInstanceOf(UnsubscribeRequestV1::class, $capturedRequest);
    }

    public function testCloseDoesNotStoreOffsetWhenNoMessagesProcessed(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $storeOffsetCalled = false;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$storeOffsetCalled): void {
                if ($request instanceof StoreOffsetRequestV1) {
                    $storeOffsetCalled = true;
                }
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 5,
        );
        $consumer->close();

        $this->assertFalse($storeOffsetCalled, 'storeOffset should not be called when no messages processed');
    }

    public function testReadBuffersMessagesViaCallback(): void
    {
        $registeredCallback = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$registeredCallback): void {
                $registeredCallback = $cb;
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        $this->assertNotNull($registeredCallback, 'registerSubscriber callback should be registered');
    }

    public function testAutoCommitIsDisabledWhenZero(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $storeOffsetCalled = false;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$storeOffsetCalled): void {
                if ($request instanceof StoreOffsetRequestV1) {
                    $storeOffsetCalled = true;
                }
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 0,
        );
        $consumer->close();

        $this->assertFalse($storeOffsetCalled, 'autoCommit=0 should not trigger storeOffset');
    }

    public function testAutoCommitIntervalStoresOnceTheIntervalElapses(): void
    {
        // GitHub #1158: with only the time trigger armed, processing
        // messages stores nothing until the interval has elapsed since
        // the last store; the store then resets count and timer.
        $deliverCallback = null;
        $storedOffsets = [];
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$deliverCallback): void {
                $deliverCallback = $cb;
            });
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$storedOffsets): void {
                if ($request instanceof StoreOffsetRequestV1) {
                    $storedOffsets[] = $request->toArray()['offset'];
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommitIntervalSeconds: 60.0,
        );
        $this->assertIsCallable($deliverCallback);

        $deliverCallback($this->deliverOf($this->buildChunk(['m0', 'm1'], 0)));
        $consumer->drain();
        $this->assertSame([], $storedOffsets, 'no store before the interval elapses');

        (new ReflectionProperty($consumer, 'lastAutoCommitAt'))
            ->setValue($consumer, microtime(true) - 3600);
        $deliverCallback($this->deliverOf($this->buildChunk(['m2'], 2)));
        $consumer->drain();
        $this->assertSame([2], $storedOffsets, 'the elapsed interval stores the last processed offset');

        $deliverCallback($this->deliverOf($this->buildChunk(['m3'], 3)));
        $consumer->drain();
        $this->assertSame([2], $storedOffsets, 'the store reset the timer, so the next message does not store again');
    }

    public function testCloseStoresTheLastProcessedOffsetWithOnlyTheInterval(): void
    {
        // GitHub #1252: the time trigger alone enables auto-commit.
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommitIntervalSeconds: 60.0,
        );
        $this->setBuffer($consumer, [new Message(100, 0, 'payload')]);
        $consumer->read(0.0);
        $this->assertSame([], $this->storedOffsetValues($stored));

        $consumer->close();

        $this->assertSame([100], $this->storedOffsetValues($stored));
    }

    public function testCloseDoesNotStoreAgainAfterAnIntervalStore(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommitIntervalSeconds: 60.0,
        );
        (new ReflectionProperty($consumer, 'lastAutoCommitAt'))
            ->setValue($consumer, microtime(true) - 3600);
        $this->setBuffer($consumer, [new Message(100, 0, 'payload')]);
        $consumer->read(0.0);

        $consumer->close();

        $this->assertSame([100], $this->storedOffsetValues($stored));
    }

    public function testCloseStoresNothingWithOnlyTheIntervalWhenNothingWasProcessed(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommitIntervalSeconds: 60.0,
        );

        $consumer->close();

        $this->assertSame([], $this->storedOffsetValues($stored));
    }

    public function testNameOver255BytesWithOnlyTheIntervalFailsAtCreation(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Consumer(
            $this->createMock(StreamConnection::class),
            'test-stream',
            1,
            OffsetSpec::first(),
            name: str_repeat('n', 256),
            autoCommitIntervalSeconds: 60.0,
        );
    }

    public function testNegativeAutoCommitFailsAtCreation(): void
    {
        $connection = $this->createMock(StreamConnection::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('autoCommit must be >= 0');

        new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), name: 'my-consumer', autoCommit: -1);
    }

    public function testAutoCommitIntervalMustBePositive(): void
    {
        $connection = $this->createMock(StreamConnection::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('autoCommitIntervalSeconds must be greater than 0');
        new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            autoCommitIntervalSeconds: 0.0,
        );
    }

    public function testReadOneIsConstantTimeAndReleasesBufferWhenDrained(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        $msg1 = $this->createMock(Message::class);
        $msg1->method('getOffset')->willReturn(0);
        $msg2 = $this->createMock(Message::class);
        $msg2->method('getOffset')->willReturn(1);

        $this->setBuffer($consumer, [$msg1, $msg2]);

        $bufferProp = new ReflectionProperty($consumer, 'buffer');
        $bufferHeadProp = new ReflectionProperty($consumer, 'bufferHead');
        $unreadCountProp = new ReflectionProperty($consumer, 'unreadCount');

        $result = $consumer->readOne();
        $this->assertSame($msg1, $result);

        // Head cursor advances instead of the whole array being reindexed
        // (array_shift-style); unreadCount — not the raw array size — reflects
        // what is actually left to read.
        $this->assertSame(1, $bufferHeadProp->getValue($consumer));
        $this->assertSame(1, $unreadCountProp->getValue($consumer));

        $result2 = $consumer->readOne();
        $this->assertSame($msg2, $result2);

        // Buffer fully drained: released back to an empty array, cursor reset.
        $this->assertSame([], $bufferProp->getValue($consumer));
        $this->assertSame(0, $bufferHeadProp->getValue($consumer));
        $this->assertSame(0, $unreadCountProp->getValue($consumer));
    }

    public function testReadReturnsAllBufferedMessages(): void
    {
        $connection = $this->makeConnection();
        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        $msg1 = $this->createMock(Message::class);
        $msg1->method('getOffset')->willReturn(0);
        $msg2 = $this->createMock(Message::class);
        $msg2->method('getOffset')->willReturn(1);

        $this->setBuffer($consumer, [$msg1, $msg2]);

        $result = $consumer->read();

        $this->assertCount(2, $result);
        $this->assertSame($msg1, $result[0]);
        $this->assertSame($msg2, $result[1]);

        $bufferProp = new ReflectionProperty($consumer, 'buffer');
        $unreadCountProp = new ReflectionProperty($consumer, 'unreadCount');
        $this->assertSame([], $bufferProp->getValue($consumer));
        $this->assertSame(0, $unreadCountProp->getValue($consumer));
    }

    public function testReadAfterPartialReadOneReturnsOnlyUnreadMessages(): void
    {
        $connection = $this->makeConnection();
        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        $msg1 = $this->createMock(Message::class);
        $msg1->method('getOffset')->willReturn(0);
        $msg2 = $this->createMock(Message::class);
        $msg2->method('getOffset')->willReturn(1);
        $msg3 = $this->createMock(Message::class);
        $msg3->method('getOffset')->willReturn(2);

        $this->setBuffer($consumer, [$msg1, $msg2, $msg3]);

        $first = $consumer->readOne();
        $this->assertSame($msg1, $first);

        // read() must return only msg2 and msg3 — the already-consumed msg1
        // (whose slot was unset, not merely skipped) must not reappear.
        $rest = $consumer->read();
        $this->assertSame([$msg2, $msg3], $rest);
    }

    public function testMaxBufferSizeMustBeGreaterThanZero(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $this->expectException(NativeInvalidArgumentException::class);
        $this->expectExceptionMessage('maxBufferSize must be greater than 0');

        new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), maxBufferSize: 0);
    }

    public function testMaxBufferSizeRejectsNegativeValues(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $this->expectException(NativeInvalidArgumentException::class);
        $this->expectExceptionMessage('maxBufferSize must be greater than 0');

        new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), maxBufferSize: -1);
    }

    public function testFailedChunkIsAtomicAndStillReturnsCredit(): void
    {
        [$consumer, $deliver, $credits] = $this->consumerWithCapturedCredits(2, 0);
        $chunk = $this->buildOneEntryChunk('first');
        $data = substr($chunk, 48);
        $inner = pack('N', 4) . 'test';
        $data .= pack('C', 0x80 | (5 << 4)); // sub-batch with an undefined codec
        $data .= pack('n', 1);
        $data .= pack('N', strlen($inner));
        $data .= pack('N', strlen($inner));
        $data .= $inner;
        $chunk = substr($chunk, 0, 32)
            . pack('N', crc32($data))
            . pack('N', strlen($data))
            . substr($chunk, 40, 8)
            . $data;
        // The test chunk header declares two entries and records: the valid plain
        // entry above followed by the compressed sub-batch.
        $chunk[2] = "\x00";
        $chunk[3] = "\x02";
        $chunk[4] = "\x00";
        $chunk[5] = "\x00";
        $chunk[6] = "\x00";
        $chunk[7] = "\x02";

        try {
            $deliver($this->deliverOf($chunk));
            self::fail('Expected a compressed sub-batch to be rejected');
        } catch (DeserializationException $exception) {
            $this->assertStringContainsString('Unsupported sub-batch codec 5 (UNKNOWN)', $exception->getMessage());
        }

        $this->assertFalse($consumer->hasUnread(), 'A failed chunk must not expose its successfully parsed prefix');
        $this->assertSame([], $consumer->read(0));
        $this->assertSame(2, (new ReflectionProperty($consumer, 'creditsInFlight'))->getValue($consumer));
        $this->assertSame(0, (new ReflectionProperty($consumer, 'pendingCredits'))->getValue($consumer));
        $this->assertSame([1], $credits->getArrayCopy(), 'The failed chunk credit must be granted back');
    }

    public function testDeliverCallbackNeverDropsMessagesEvenPastMaxBufferSize(): void
    {
        // #485: a whole chunk is always accepted into the buffer, even when it
        // overshoots maxBufferSize — messages are never dropped.
        $registeredCallback = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$registeredCallback): void {
                $registeredCallback = $cb;
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), maxBufferSize: 2);
        $this->assertIsCallable($registeredCallback);

        // Build a minimal one-entry Osiris chunk carrying a single-byte AMQP body.
        $chunkBytes = $this->buildOneEntryChunk('X');

        // Deliver 3 chunks of 1 message each — well past maxBufferSize=2.
        $deliver = new DeliverResponseV1(1, $chunkBytes);

        $registeredCallback($deliver);
        $registeredCallback($deliver);
        $registeredCallback($deliver);

        $unreadCountProp = new ReflectionProperty($consumer, 'unreadCount');
        $this->assertSame(3, $unreadCountProp->getValue($consumer), 'All 3 chunks worth of messages must be kept');
    }

    /**
     * @return array{0: Consumer, 1: callable, 2: ArrayObject<int, int>} consumer, deliver callback, credits sent
     */
    private function consumerWithCapturedCredits(
        int $initialCredit,
        int $creditWindowBytes,
        ?OffsetSpec $offset = null
    ): array {
        $registeredCallback = null;
        /** @var ArrayObject<int, int> $credits */
        $credits = new ArrayObject();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$registeredCallback): void {
                $registeredCallback = $cb;
            });
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use ($credits): void {
                if ($request instanceof CreditRequestV1) {
                    $credits[] = $request->toArray()['credit'];
                }
            });
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            $offset ?? OffsetSpec::first(),
            initialCredit: $initialCredit,
            maxBufferSize: 1_000_000,
            creditWindowBytes: $creditWindowBytes,
        );
        $this->assertIsCallable($registeredCallback);

        return [$consumer, $registeredCallback, $credits];
    }

    private function deliverOf(string $chunkBytes): DeliverResponseV1
    {
        return new DeliverResponseV1(1, $chunkBytes);
    }

    public function testCommittedChunkIdIsTheValueOfTheLastDeliveredChunk(): void
    {
        [, $consumer, $deliver] = $this->makeConsumerWithHandlers();
        $this->assertIsCallable($deliver);
        $chunk = $this->buildOneEntryChunk('X');

        $this->assertNull($consumer->getCommittedChunkId());
        $deliver(new DeliverResponseV1(1, $chunk, committedChunkId: 40));
        $this->assertSame(40, $consumer->getCommittedChunkId());
        $deliver(new DeliverResponseV1(1, $chunk, committedChunkId: 70));
        $this->assertSame(70, $consumer->getCommittedChunkId());
        // The broker answers with version 1: the older value is not kept.
        $deliver(new DeliverResponseV1(1, $chunk));
        $this->assertNull($consumer->getCommittedChunkId());
    }

    public function testCommittedChunkIdIsForgottenWithTheSubscriptionAndIgnoresStaleChunks(): void
    {
        [, $consumer, $deliver] = $this->makeConsumerWithHandlers();
        $this->assertIsCallable($deliver);
        $chunk = $this->buildOneEntryChunk('X');
        $deliver(new DeliverResponseV1(1, $chunk, committedChunkId: 40));

        $consumer->onConnectionReestablished();
        $this->assertNull($consumer->getCommittedChunkId());

        $deliver(new DeliverResponseV1(1, $chunk, committedChunkId: 50));
        $this->assertNull($consumer->getCommittedChunkId(), 'A chunk of the lost subscription is stale');
    }

    public function testSmallChunksGrowCreditTargetToFillByteWindow(): void
    {
        // #500: a ~40-byte chunk with a 4000-byte window should raise the in-flight
        // target to ~100 chunks and grant the missing credit immediately.
        [$consumer, $deliver, $credits] = $this->consumerWithCapturedCredits(10, 4000);
        $chunk = $this->buildOneEntryChunk('X');

        $deliver($this->deliverOf($chunk));

        $expectedTarget = (int) ceil(4000 / strlen($chunk));
        $this->assertSame($expectedTarget, $consumer->getCreditTarget());
        // One replacement credit + the units needed to grow from 10 to the target.
        $this->assertSame([1 + ($expectedTarget - 10)], $credits->getArrayCopy());
    }

    public function testLargeChunksKeepInitialCreditAsTarget(): void
    {
        // Window smaller than one chunk: target stays at initialCredit and each
        // delivered chunk is replaced by exactly one credit, as before #500.
        [$consumer, $deliver, $credits] = $this->consumerWithCapturedCredits(10, 16);
        $chunk = $this->buildOneEntryChunk('X');

        $deliver($this->deliverOf($chunk));
        $deliver($this->deliverOf($chunk));

        $this->assertSame(10, $consumer->getCreditTarget());
        $this->assertSame([1, 1], $credits->getArrayCopy());
    }

    public function testZeroCreditWindowDisablesAdaptation(): void
    {
        [$consumer, $deliver, $credits] = $this->consumerWithCapturedCredits(10, 0);
        $deliver($this->deliverOf($this->buildOneEntryChunk('X')));

        $this->assertSame(10, $consumer->getCreditTarget());
        $this->assertSame([1], $credits->getArrayCopy());
    }

    public function testCreditTargetIsCappedAtMaxCredit(): void
    {
        // RabbitMQ decodes the Credit field as a signed int16: 32768+ turns
        // negative and silently kills the subscription (verified on 4.3.5).
        [$consumer, $deliver, $credits] = $this->consumerWithCapturedCredits(10, 1_000_000_000);
        $deliver($this->deliverOf($this->buildOneEntryChunk('X')));

        $this->assertSame(Consumer::MAX_CREDIT, $consumer->getCreditTarget());
        $this->assertSame([Consumer::MAX_CREDIT - 9], $credits->getArrayCopy());
        $this->assertLessThanOrEqual(32767, max($credits->getArrayCopy()));
    }

    public function testInitialCreditMustBeWithinMaxCredit(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $this->expectException(InvalidArgumentException::class);
        new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), initialCredit: 0);
    }

    /**
     * Builds a minimal valid single-entry Osiris user-data chunk containing one
     * simple entry with the given raw entry bytes.
     */
    private function buildOneEntryChunk(string $entryData, int $firstOffset = 0): string
    {
        return $this->buildChunk([$entryData], $firstOffset);
    }

    /** @param list<string> $entries */
    private function buildChunk(array $entries, int $firstOffset): string
    {
        $dataSection = '';
        foreach ($entries as $entry) {
            $dataSection .= pack('N', strlen($entry)) . $entry;
        }
        $entryCount = count($entries);
        $dataLength = strlen($dataSection);

        $header = pack('C', 0x50); // magic=5, version=0
        $header .= pack('C', 0x00); // chunkType: user data
        $header .= pack('n', $entryCount); // numEntries
        $header .= pack('N', $entryCount); // numRecords
        $header .= pack('J', 1000); // timestamp
        $header .= pack('J', 1); // epoch
        $header .= pack('J', $firstOffset); // chunkFirstOffset
        $header .= pack('N', crc32($dataSection)); // chunkCrc
        $header .= pack('N', $dataLength); // dataLength
        $header .= pack('N', 0); // trailerLength
        $header .= pack('C', 0); // bloomSize
        $header .= "\x00\x00\x00"; // reserved

        return $header . $dataSection;
    }

    public function testVerifyCrcFalsePropagatesToParserAndDefaultVerifies(): void
    {
        // #403 round-1 review: Consumer(verifyCrc: ...) must reach the chunk
        // parser used inside the deliver callback.
        $chunkBytes = $this->buildOneEntryChunk('X');
        // Corrupt one byte inside the data section (past the 48-byte header,
        // within the single 'X' entry body), leaving the header — and its
        // declared CRC — untouched.
        $corrupted = $chunkBytes;
        $corrupted[52] = $corrupted[52] === 'X' ? 'Y' : 'X';

        // Default (verifyCrc on): the deliver callback throws on the corrupted chunk.
        $registeredCallback = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$registeredCallback): void {
                $registeredCallback = $cb;
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $this->assertIsCallable($registeredCallback);

        try {
            $registeredCallback($this->deliverOf($corrupted));
            $this->fail('Expected the default consumer to reject a CRC-corrupted chunk');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('CRC mismatch', $e->getMessage());
        }

        // verifyCrc: false: the same corrupted chunk is accepted.
        $permissiveCallback = null;
        $connection2 = $this->createMock(StreamConnection::class);
        $connection2->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$permissiveCallback): void {
                $permissiveCallback = $cb;
            });
        $connection2->expects($this->any())->method('sendMessage');
        $connection2->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer($connection2, 'test-stream', 1, OffsetSpec::first(), verifyCrc: false);
        $this->assertIsCallable($permissiveCallback);
        $permissiveCallback($this->deliverOf($corrupted));

        $unreadCount = (new ReflectionProperty($consumer, 'unreadCount'))->getValue($consumer);
        $this->assertSame(1, $unreadCount, 'verifyCrc: false must let the corrupted chunk through');
    }

    public function testNoCreditGrantedWhileUnreadCountAtOrOverMaxBufferSize(): void
    {
        $creditRequests = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$creditRequests): void {
                if ($request instanceof CreditRequestV1) {
                    $creditRequests[] = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), maxBufferSize: 2);

        $sendPendingCredits = new ReflectionMethod($consumer, 'sendPendingCredits');
        $unreadCountProp = new ReflectionProperty($consumer, 'unreadCount');

        // Below the bound: gate is open, but pendingCredits is 0 so nothing to send.
        $unreadCountProp->setValue($consumer, 1);
        $creditRequests = [];
        $sendPendingCredits->invoke($consumer);
        $this->assertCount(0, $creditRequests);

        // At/over the bound: gate closed regardless of pendingCredits.
        $unreadCountProp->setValue($consumer, 2);
        $this->setPendingCredits($consumer, 1);
        $creditRequests = [];
        $sendPendingCredits->invoke($consumer);

        $this->assertCount(0, $creditRequests, 'Credits should be withheld when unreadCount >= maxBufferSize');
        $this->assertSame(1, $this->getPendingCredits($consumer), 'pendingCredits must remain owed, not lost');
    }

    public function testPendingCreditsSentAfterReadDrainsBuffer(): void
    {
        $capturedRequest = null;

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequest): void {
                if ($request instanceof CreditRequestV1) {
                    $capturedRequest = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())->method('readLoop');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), maxBufferSize: 2);

        $msg1 = $this->createMock(Message::class);
        $msg1->method('getOffset')->willReturn(0);
        $msg2 = $this->createMock(Message::class);
        $msg2->method('getOffset')->willReturn(1);

        $this->setBuffer($consumer, [$msg1, $msg2]);
        // Simulate 2 chunks having been delivered without replenishing credit
        // (creditsInFlight dropped by 2 from its initial value), leaving 2
        // credit units owed.
        $this->setCreditsInFlight($consumer, 8);
        $this->setPendingCredits($consumer, 2);

        $consumer->read();

        $this->assertInstanceOf(
            CreditRequestV1::class,
            $capturedRequest,
            'Pending credits should be sent after read()'
        );
        $this->assertSame(2, $capturedRequest->toArray()['credit']);
        $this->assertSame(0, $this->getPendingCredits($consumer));
    }

    public function testPendingCreditsSentAfterReadOneDrainsBuffer(): void
    {
        $capturedRequest = null;

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequest): void {
                if ($request instanceof CreditRequestV1) {
                    $capturedRequest = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())->method('readLoop');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), maxBufferSize: 2);

        $msg1 = $this->createMock(Message::class);
        $msg1->method('getOffset')->willReturn(0);
        $msg2 = $this->createMock(Message::class);
        $msg2->method('getOffset')->willReturn(1);

        $this->setBuffer($consumer, [$msg1, $msg2]);
        $this->setCreditsInFlight($consumer, 9);
        $this->setPendingCredits($consumer, 1);

        $consumer->readOne();

        $this->assertInstanceOf(
            CreditRequestV1::class,
            $capturedRequest,
            'Pending credits should be sent after readOne()'
        );
        $this->assertSame(1, $capturedRequest->toArray()['credit']);
    }

    public function testNoCreditsSentWhenPendingCreditsIsZero(): void
    {
        $creditRequests = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$creditRequests): void {
                if ($request instanceof CreditRequestV1) {
                    $creditRequests[] = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        $this->setPendingCredits($consumer, 0);

        $sendPendingCredits = new ReflectionMethod($consumer, 'sendPendingCredits');
        $sendPendingCredits->invoke($consumer);

        $this->assertCount(0, $creditRequests, 'No credits should be sent when pendingCredits is 0');
    }

    public function testNoCreditsSentWhenPendingCreditsIsNegative(): void
    {
        $creditRequests = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$creditRequests): void {
                if ($request instanceof CreditRequestV1) {
                    $creditRequests[] = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());

        $this->setPendingCredits($consumer, -5);

        $sendPendingCredits = new ReflectionMethod($consumer, 'sendPendingCredits');
        $sendPendingCredits->invoke($consumer);

        $this->assertCount(0, $creditRequests, 'No credits should be sent when pendingCredits is negative');
    }

    public function testCreditsCappedAtMaxCredit(): void
    {
        $capturedRequest = null;

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequest): void {
                if ($request instanceof CreditRequestV1) {
                    $capturedRequest = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            initialCredit: 32767,
            maxBufferSize: 100000,
        );

        // No credit currently outstanding, so headroom (32,767) does not bind —
        // only the protocol's own uint16 credit field width does.
        $this->setCreditsInFlight($consumer, 0);
        $this->setPendingCredits($consumer, 70000);

        $sendPendingCredits = new ReflectionMethod($consumer, 'sendPendingCredits');
        $sendPendingCredits->invoke($consumer);

        $this->assertInstanceOf(CreditRequestV1::class, $capturedRequest);
        $this->assertSame(32767, $capturedRequest->toArray()['credit'], 'Credits should be capped at MAX_CREDIT');
        $this->assertSame(70000 - 32767, $this->getPendingCredits($consumer));
    }

    public function testCreditsCappedAtCreditTargetHeadroom(): void
    {
        // #473: outstanding (in-flight) credit must never exceed the credit
        // target, regardless of how many credit units are owed or how big the
        // buffer is.
        $capturedRequest = null;

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequest): void {
                if ($request instanceof CreditRequestV1) {
                    $capturedRequest = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            initialCredit: 100,
            maxBufferSize: 100000,
        );

        // 1 credit unit already outstanding — headroom is 99.
        $this->setCreditsInFlight($consumer, 1);
        $this->setPendingCredits($consumer, 200);

        $sendPendingCredits = new ReflectionMethod($consumer, 'sendPendingCredits');
        $sendPendingCredits->invoke($consumer);

        $this->assertInstanceOf(CreditRequestV1::class, $capturedRequest);
        $this->assertSame(
            99,
            $capturedRequest->toArray()['credit'],
            'Credits should be capped at creditTarget - creditsInFlight'
        );
        $this->assertSame(200 - 99, $this->getPendingCredits($consumer));
    }

    public function testPendingCreditsDecrementedCorrectlyAfterSend(): void
    {
        $capturedRequests = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                if ($request instanceof CreditRequestV1) {
                    $capturedRequests[] = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            initialCredit: 50,
            maxBufferSize: 100,
        );

        $this->setCreditsInFlight($consumer, 0);
        $this->setPendingCredits($consumer, 50);

        $sendPendingCredits = new ReflectionMethod($consumer, 'sendPendingCredits');
        $sendPendingCredits->invoke($consumer);

        $this->assertCount(1, $capturedRequests);
        $this->assertSame(50, $capturedRequests[0]->toArray()['credit']);
        $this->assertSame(0, $this->getPendingCredits($consumer), 'pendingCredits should be decremented to 0');
    }

    public function testPendingCreditsRemainOwedWhileBufferFullThenSentOnceItDrains(): void
    {
        $creditRequests = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$creditRequests): void {
                if ($request instanceof CreditRequestV1) {
                    $creditRequests[] = $request;
                }
            });
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            initialCredit: 10,
            maxBufferSize: 5,
        );

        $unreadCountProp = new ReflectionProperty($consumer, 'unreadCount');

        // Buffer full (unreadCount == maxBufferSize): 3 credit units owed, none sent.
        $unreadCountProp->setValue($consumer, 5);
        $this->setCreditsInFlight($consumer, 7);
        $this->setPendingCredits($consumer, 3);

        $sendPendingCredits = new ReflectionMethod($consumer, 'sendPendingCredits');
        $sendPendingCredits->invoke($consumer);

        $this->assertCount(0, $creditRequests, 'No credits should be sent while the buffer is full');
        $this->assertSame(3, $this->getPendingCredits($consumer), 'pendingCredits should remain unchanged');

        // Buffer drains below the bound: owed credits are now granted, bounded
        // by the creditTarget headroom (10 - 7 = 3).
        $unreadCountProp->setValue($consumer, 2);
        $sendPendingCredits->invoke($consumer);

        $this->assertCount(1, $creditRequests);
        $this->assertSame(3, $creditRequests[0]->toArray()['credit']);
        $this->assertSame(0, $this->getPendingCredits($consumer));
    }


    // ---------------------------------------------------------------------
    // A stored offset is the LAST PROCESSED offset, the same convention as the
    // Java, Go and .NET clients. A resume subscribes at stored + 1 (#930).
    // ---------------------------------------------------------------------

    public function testAutoCommitStoresTheLastProcessedOffset(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 1,
        );
        $this->setBuffer($consumer, [new Message(6, 0, 'payload')]);
        $consumer->read(0.0);

        $this->assertSame(
            [6],
            $this->storedOffsetValues($stored),
            'Offset 6 was processed, so the stored last processed offset is 6'
        );
    }

    public function testAutoCommitOnReadOneStoresTheLastProcessedOffset(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 1,
        );
        $this->setBuffer($consumer, [new Message(7, 0, 'payload')]);
        $consumer->readOne(0.0);

        $this->assertSame([7], $this->storedOffsetValues($stored));
    }

    public function testCloseStoresTheLastProcessedOffset(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 5,
        );
        $this->setBuffer($consumer, [new Message(100, 0, 'payload')]);
        $consumer->read(0.0);
        $this->assertSame(
            [],
            $this->storedOffsetValues($stored),
            'Below the auto-commit threshold, nothing is stored yet'
        );

        $consumer->close();

        $this->assertSame([100], $this->storedOffsetValues($stored));
    }

    public function testSingleActiveConsumerResumesAtInitialOffsetWhenNoOffsetStored(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request): object {
                if ($request instanceof QueryOffsetRequestV1) {
                    return QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => null]);
                }
                return new stdClass();
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::last(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );

        $resume = $this->invokeConsumerUpdate($consumer, true);

        // NO_OFFSET is a normal first-run answer: resume from the consumer's
        // initial OffsetSpec instead of throwing (#467).
        $this->assertInstanceOf(OffsetSpec::class, $resume);
        $this->assertSame(OffsetSpec::TYPE_LAST, $resume->getType());
    }

    public function testSingleActiveConsumerResumeFiltersEarlierMessagesFromDeliveredChunk(): void
    {
        $deliverCallback = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(static function (object $request): object {
                if ($request instanceof QueryOffsetRequestV1) {
                    return QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => 105]);
                }
                return new stdClass();
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );
        $resume = $this->invokeConsumerUpdate($consumer, true);
        $this->assertInstanceOf(OffsetSpec::class, $resume);
        $this->assertSame(106, $resume->getValue());
        $this->assertIsCallable($deliverCallback);

        $deliverCallback($this->deliverOf($this->buildChunk(
            ['m100', 'm101', 'm102', 'm103', 'm104', 'm105', 'm106'],
            100
        )));

        $this->assertSame([106], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->read(timeout: 0.0)
        ));
    }

    public function testSingleActiveConsumerResumesOnePastTheStoredOffset(): void
    {
        $requests = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);
                if ($request instanceof QueryOffsetRequestV1) {
                    return QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => 42]);
                }
                return new stdClass();
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );

        $resume = $this->invokeConsumerUpdate($consumer, true);

        // The stored 42 is the last processed offset, so the resume point is 43.
        // Subscribing at 42 would redeliver the last processed message (#930).
        $this->assertInstanceOf(OffsetSpec::class, $resume);
        $this->assertSame(43, $resume->getValue());
    }

    public function testSingleActiveConsumerActivationRejectsStoredOffsetOfPHPIntMax(): void
    {
        // GitHub #1108: PHP_INT_MAX + 1 is a float, so the activation resume must
        // fail with a library exception naming the stored value, not a TypeError.
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('registerSubscriber');
        $connection->method('sendMessage');
        $connection->method('readMessage')->willReturn(new stdClass());
        $connection->method('request')->willReturnCallback(
            static fn (object $request): object => $request instanceof QueryOffsetRequestV1
                ? QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => PHP_INT_MAX])
                : new stdClass()
        );

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Cannot resume past stored offset 9223372036854775807');
        $this->invokeConsumerUpdate($consumer, true);
    }

    public function testNextOffsetAfterIncrementsAndRejectsPHPIntMax(): void
    {
        $this->assertSame(43, ConsumerSubscription::nextOffsetAfter(42));

        $this->expectException(ProtocolException::class);
        ConsumerSubscription::nextOffsetAfter(PHP_INT_MAX);
    }
    private function setActive(Consumer $consumer, bool $active): void
    {
        (new ReflectionProperty($consumer, 'active'))->setValue($consumer, $active);
    }

    public function testDeactivationClearsTheUnreadBuffer(): void
    {
        [$connection] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );
        $this->setActive($consumer, true);
        $this->setBuffer($consumer, [new Message(4, 0, 'p1-m4'), new Message(5, 0, 'p1-m5')]);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertFalse($consumer->hasUnread());
        $this->assertSame([], $consumer->read(timeout: 0.0));
    }

    /**
     * A single-active consumer that read one message at $readOffset and is then demoted.
     *
     * @return array{Consumer, CapturedObjects<StoreOffsetRequestV1>}
     */
    private function consumerReadingOneMessageThenDemoted(?int $storedOffset, int $readOffset): array
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets($storedOffset);
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 5,
            singleActiveConsumer: true,
        );
        $this->setActive($consumer, true);
        $this->setBuffer($consumer, [new Message($readOffset, 0, 'payload')]);
        $consumer->read(timeout: 0.0);

        return [$consumer, $stored];
    }

    /** @param list<int> $expected */
    #[TestWith([40, [41]])]
    #[TestWith([null, [41]])]
    #[TestWith([51, []])]
    public function testDeactivationWithOnlyTheIntervalStoresAPositionAhead(?int $storedOffset, array $expected): void
    {
        // GitHub #1252, with the monotonic rule of #934.
        [$connection, $stored] = $this->connectionCapturingStoredOffsets($storedOffset);
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
            autoCommitIntervalSeconds: 60.0,
        );
        $this->setActive($consumer, true);
        $this->setBuffer($consumer, [new Message(41, 0, 'payload')]);
        $consumer->read(timeout: 0.0);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame($expected, $this->storedOffsetValues($stored));
    }

    public function testDeactivationStoresPositionAheadOfStoredOffset(): void
    {
        [$consumer, $stored] = $this->consumerReadingOneMessageThenDemoted(storedOffset: 40, readOffset: 41);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame([41], $this->storedOffsetValues($stored));
    }

    public function testDeactivationStoresPositionWhenNothingIsStored(): void
    {
        [$consumer, $stored] = $this->consumerReadingOneMessageThenDemoted(storedOffset: null, readOffset: 41);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame([41], $this->storedOffsetValues($stored));
    }

    public function testDeactivationDoesNotStoreOlderPosition(): void
    {
        [$consumer, $stored] = $this->consumerReadingOneMessageThenDemoted(storedOffset: 51, readOffset: 41);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame(
            [],
            $this->storedOffsetValues($stored),
            'A demoted member must not move the stored offset back to an older position'
        );
    }

    public function testDeactivationDoesNotStoreEqualPosition(): void
    {
        [$consumer, $stored] = $this->consumerReadingOneMessageThenDemoted(storedOffset: 41, readOffset: 41);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame([], $this->storedOffsetValues($stored));
    }

    public function testDeactivationResetsTheLastProcessedOffset(): void
    {
        [$consumer] = $this->consumerReadingOneMessageThenDemoted(storedOffset: 40, readOffset: 41);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame(0, (new ReflectionProperty($consumer, 'lastOffset'))->getValue($consumer));
    }

    public function testFailedQueryOffsetOnDeactivationLeavesNoStaleStateAfterReactivation(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(static function (object $request): object {
                if ($request instanceof QueryOffsetRequestV1) {
                    throw new TimeoutException('QueryOffset timed out');
                }
                return new stdClass();
            });
        /** @var CapturedObjects<StoreOffsetRequestV1> $stored */
        $stored = new CapturedObjects();
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(static function (object $request) use ($stored): void {
                if ($request instanceof StoreOffsetRequestV1) {
                    $stored->add($request);
                }
            });
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 5,
            singleActiveConsumer: true,
        );
        $this->setActive($consumer, true);
        $this->setBuffer($consumer, [
            new Message(3, 0, 'p1-m3'),
            new Message(4, 0, 'p1-m4'),
            new Message(5, 0, 'p1-m5'),
        ]);
        $this->assertSame(3, $consumer->readOne(timeout: 0.0)?->getOffset());

        try {
            $this->invokeConsumerUpdate($consumer, false);
            $this->fail('The failing queryOffset() must reach the caller');
        } catch (TimeoutException) {
            // Expected: the store fails after the state is cleared.
        }

        $this->assertFalse($consumer->hasUnread(), 'A failed deactivation must not keep stale messages');
        $this->assertSame([], $consumer->read(timeout: 0.0));
        $this->assertSame(
            0,
            (new ReflectionProperty($consumer, 'messagesProcessed'))->getValue($consumer),
            'The counters are reset even when the store fails'
        );

        $this->setActive($consumer, true);
        $this->assertNull($consumer->readOne(timeout: 0.0), 'The stale message 4 must not return after reactivation');
        $consumer->close();

        $this->assertSame(
            [],
            $this->storedOffsetValues($stored),
            'Neither close() nor the failed deactivation may store a position behind the successor'
        );
    }

    public function testDeactivationStoresNothingWhenNothingWasProcessed(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets(storedOffset: 40);
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 5,
            singleActiveConsumer: true,
        );
        $this->setActive($consumer, true);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame([], $this->storedOffsetValues($stored));
    }

    public function testDeactivationStoresPositionWithCallbackRegistered(): void
    {
        [$consumer, $stored] = $this->consumerReadingOneMessageThenDemoted(storedOffset: 40, readOffset: 41);
        $consumer->onConsumerUpdate(static fn(bool $active): ?OffsetSpec => null);

        $this->invokeConsumerUpdate($consumer, false);

        $this->assertSame([41], $this->storedOffsetValues($stored));
    }

    public function testReadOneReturnsNoMessageWhileInactive(): void
    {
        [$connection] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );
        $this->setBuffer($consumer, [new Message(4, 0, 'p1-m4')]);

        $this->assertNull($consumer->readOne(timeout: 0.0));
    }

    public function testDeliverChunkWhileInactiveIsDropped(): void
    {
        $deliverCallback = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );
        $this->assertIsCallable($deliverCallback);

        $deliverCallback($this->deliverOf($this->buildChunk(['m0', 'm1'], 0)));

        $this->assertFalse($consumer->hasUnread());
        $this->assertSame([], $consumer->read(timeout: 0.0));
    }

    public function testDrainReturnsNoMessageWhileInactive(): void
    {
        [$connection] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );
        $this->setBuffer($consumer, [new Message(4, 0, 'p1-m4')]);

        $this->assertSame([], $consumer->drain());
    }

    /**
     * @return array{0: StreamConnection&\PHPUnit\Framework\MockObject\MockObject, 1: CapturedObjects<object>}
     */
    private function connectionCapturingCreditAndQueryOffset(?int $storedOffset): array
    {
        /** @var CapturedObjects<object> $sent */
        $sent = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(static function (object $request) use ($storedOffset): object {
                if ($request instanceof QueryOffsetRequestV1) {
                    return QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => $storedOffset]);
                }
                return new stdClass();
            });
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(static function (object $request) use ($sent): void {
                $sent->add($request);
            });

        return [$connection, $sent];
    }

    public function testDeliverChunkWhileInactiveSendsNoCredit(): void
    {
        $deliverCallback = null;
        $sent = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(static function (object $request) use ($sent): void {
                $sent->add($request);
            });

        new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            singleActiveConsumer: true,
        );
        $this->assertIsCallable($deliverCallback);

        $deliverCallback($this->deliverOf($this->buildChunk(['m0', 'm1'], 0)));

        $creditRequests = array_filter(
            $sent->all(),
            static fn(object $request): bool => $request instanceof CreditRequestV1
        );
        $this->assertSame([], array_values($creditRequests), 'An inactive member must not send Credit');
    }

    public function testCreditHeldBackWhileInactiveIsSentAfterReactivation(): void
    {
        [$connection, $sent] = $this->connectionCapturingCreditAndQueryOffset(null);
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            maxBufferSize: 2,
            singleActiveConsumer: true,
        );
        $this->setActive($consumer, true);
        // A full buffer withheld one credit. The subscribe counted the initial credit
        // as in flight; the chunk that filled the buffer has returned its credit.
        $this->setBuffer($consumer, [new Message(4, 0, 'p1-m4'), new Message(5, 0, 'p1-m5')]);
        $this->setCreditsInFlight($consumer, 0);
        $this->setPendingCredits($consumer, 1);

        $this->invokeConsumerUpdate($consumer, false);
        $this->invokeConsumerUpdate($consumer, true);
        $this->assertSame([], array_values(array_filter(
            $sent->all(),
            static fn(object $request): bool => $request instanceof CreditRequestV1
        )), 'No credit is sent by the activation handler itself');

        // Nothing is buffered after the clear, so the read must release the held credit.
        $this->assertNull($consumer->readOne(timeout: 0.0));

        $credits = array_values(array_filter(
            $sent->all(),
            static fn(object $request): bool => $request instanceof CreditRequestV1
        ));
        $this->assertCount(1, $credits, 'The held credit must reach the broker after reactivation');
        $this->assertSame(0, $this->getPendingCredits($consumer));
    }

    public function testCloseAfterReactivationStoresNothingFromBeforeTheDemotion(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(static function (object $request): object {
                if ($request instanceof QueryOffsetRequestV1) {
                    return QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => 51]);
                }
                return new stdClass();
            });
        /** @var CapturedObjects<StoreOffsetRequestV1> $storedRequests */
        $storedRequests = new CapturedObjects();
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(static function (object $request) use ($storedRequests): void {
                if ($request instanceof StoreOffsetRequestV1) {
                    $storedRequests->add($request);
                }
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 5,
            singleActiveConsumer: true,
        );
        $this->setActive($consumer, true);
        $this->setBuffer($consumer, [new Message(3, 0, 'payload')]);
        $consumer->read(timeout: 0.0);

        $this->invokeConsumerUpdate($consumer, false);
        $this->invokeConsumerUpdate($consumer, true);
        $consumer->close();

        $this->assertSame(
            [],
            $this->storedOffsetValues($storedRequests),
            'Offset 3 is an old position: it must not overwrite the offset 51 of the successor'
        );
    }

    public function testCloseDoesNotStoreOffsetWhileInactive(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 5,
            singleActiveConsumer: true,
        );
        $this->setActive($consumer, true);
        $this->setBuffer($consumer, [new Message(100, 0, 'payload')]);
        $consumer->read(timeout: 0.0);
        $this->setActive($consumer, false);

        $consumer->close();

        $this->assertSame([], $this->storedOffsetValues($stored));
    }

    public function testAutoCommitDoesNotStoreWhileInactive(): void
    {
        [$connection, $stored] = $this->connectionCapturingStoredOffsets();
        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            name: 'my-consumer',
            autoCommit: 1,
            singleActiveConsumer: true,
        );
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, 7);
        (new ReflectionProperty($consumer, 'messagesProcessed'))->setValue($consumer, 1);

        (new ReflectionMethod($consumer, 'maybeAutoCommit'))->invoke($consumer);

        $this->assertSame([], $this->storedOffsetValues($stored));
    }

    public function testCloseIsIdempotent(): void
    {
        $unsubscribes = 0;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$unsubscribes): object {
                if ($request instanceof UnsubscribeRequestV1) {
                    $unsubscribes++;
                }
                return new stdClass();
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $consumer->close();
        $consumer->close();

        $this->assertSame(1, $unsubscribes, 'Unsubscribe must be sent once, however often close() is called');
        $this->assertTrue($consumer->isClosed());
    }

    public function testCloseInvokesTheOnCloseCallbackWithTheSubscriptionId(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());
        $released = [];

        $consumer = new Consumer(
            $connection,
            'test-stream',
            7,
            OffsetSpec::first(),
            onClose: function (int $id) use (&$released): void {
                $released[] = $id;
            },
        );
        $consumer->close();
        $consumer->close();

        $this->assertSame([7], $released, 'The id is released exactly once');
    }

    /**
     * @return array{StreamConnection, CapturedObjects<StoreOffsetRequestV1>}
     */
    private function connectionCapturingStoredOffsets(?int $storedOffset = null): array
    {
        /** @var CapturedObjects<StoreOffsetRequestV1> $stored */
        $stored = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(static function (object $request) use ($storedOffset): object {
                if ($request instanceof QueryOffsetRequestV1) {
                    return QueryOffsetResponseV1::fromArray(['correlationId' => 1, 'offset' => $storedOffset]);
                }
                return new stdClass();
            });
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use ($stored): void {
                if ($request instanceof StoreOffsetRequestV1) {
                    $stored->add($request);
                }
            });

        return [$connection, $stored];
    }

    /**
     * @param CapturedObjects<StoreOffsetRequestV1> $stored
     * @return list<int>
     */
    private function storedOffsetValues(CapturedObjects $stored): array
    {
        $offsets = [];
        foreach ($stored->all() as $request) {
            $offset = $request->toArray()['offset'];
            $this->assertIsInt($offset);
            $offsets[] = $offset;
        }

        return $offsets;
    }

    private function invokeConsumerUpdate(Consumer $consumer, bool $active): ?OffsetSpec
    {
        $method = new ReflectionMethod($consumer, 'defaultConsumerUpdateHandler');
        $result = $method->invoke($consumer, new ConsumerUpdateResponseV1(1, $active));

        return $result instanceof OffsetSpec ? $result : null;
    }

    /**
     * @return array{
     *     0: StreamConnection&\PHPUnit\Framework\MockObject\MockObject,
     *     1: CapturedClosures,
     *     2: CapturedObjects<object>
     * }
     */
    private function connectionCapturingMetadataHandler(): array
    {
        $handlers = new CapturedClosures();
        /** @var CapturedObjects<object> $requests */
        $requests = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(function (string $stream, string $id, Closure $h) use ($handlers): void {
                $this->assertSame('test-stream', $stream);
                $this->assertSame('subscription-1', $id);
                $handlers->add($h);
            });
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);
                return new stdClass();
            });
        return [$connection, $handlers, $requests];
    }

    public function testMetadataUpdateClearsUnreadBufferBeforeResubscribe(): void
    {
        [$connection, $consumer, $deliver, $metadataHandler] = $this->makeConsumerWithHandlers();
        $this->assertIsCallable($deliver);
        $this->assertIsCallable($metadataHandler);
        $connection->expects($this->any())->method('readLoop')->willReturn(0);

        $deliver($this->deliverOf($this->buildOneEntryChunk('first', 10)));
        $deliver($this->deliverOf($this->buildOneEntryChunk('second', 11)));
        $this->assertTrue($consumer->hasUnread());

        $metadataHandler();
        $this->assertTrue($consumer->isSubscriptionLost());
        $this->assertFalse($consumer->hasUnread());

        // With nothing drained, re-subscription uses the initial OffsetSpec;
        // any buffered copy must therefore be discarded before redelivery.
        $this->assertTrue($consumer->resubscribeIfLost());
        $deliver($this->deliverOf($this->buildOneEntryChunk('first', 10)));
        $deliver($this->deliverOf($this->buildOneEntryChunk('second', 11)));

        $messages = $consumer->read(timeout: 0);
        $this->assertSame([10, 11], array_map(static fn(Message $message): int => $message->getOffset(), $messages));
    }

    public function testMetadataUpdateClearsUnreadBufferAfterProcessedMessage(): void
    {
        [$connection, $consumer, $deliver, $metadataHandler] = $this->makeConsumerWithHandlers(committedOffset: 11);
        $this->assertIsCallable($deliver);
        $this->assertIsCallable($metadataHandler);
        $connection->expects($this->any())->method('readLoop')->willReturn(0);

        $deliver($this->deliverOf($this->buildOneEntryChunk('processed', 9)));
        $deliver($this->deliverOf($this->buildOneEntryChunk('buffered', 10)));
        $deliver($this->deliverOf($this->buildOneEntryChunk('buffered', 11)));
        $processed = $consumer->readOne(timeout: 0);
        $this->assertNotNull($processed);
        $this->assertSame(9, $processed->getOffset());

        $metadataHandler();
        $this->assertFalse($consumer->hasUnread());
        $this->assertTrue($consumer->resubscribeIfLost());

        // The existing resume position is lastOffset + 1 (10). Simulate broker
        // redelivery through the actual callback and ensure there are no old copies.
        $deliver($this->deliverOf($this->buildOneEntryChunk('buffered', 10)));
        $deliver($this->deliverOf($this->buildOneEntryChunk('buffered', 11)));
        $messages = $consumer->read(timeout: 0);
        $this->assertSame([10, 11], array_map(static fn(Message $message): int => $message->getOffset(), $messages));
    }

    public function testMetadataUpdateMarksSubscriptionLostAndReadResubscribes(): void
    {
        [$connection, $handlers, $requests] = $this->connectionCapturingMetadataHandler();
        // readLoop() reports "nothing dispatched" so read() returns on its deadline.
        $connection->expects($this->any())->method('readLoop')->willReturn(0);

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::next(), initialCredit: 7);
        $this->assertSame(1, $handlers->count(), 'Consumer must register a MetadataUpdate handler');
        $this->assertSame(1, $requests->count());

        $handlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );
        $this->assertTrue($consumer->isSubscriptionLost());

        $this->assertSame([], $consumer->read(0.05));

        $this->assertFalse($consumer->isSubscriptionLost());
        $this->assertSame(1, $consumer->getResubscribeCount());
        $this->assertSame(2, $requests->count());
        $resubscribe = $requests->at(1);
        $this->assertInstanceOf(SubscribeRequestV1::class, $resubscribe);
        $subscribe = $resubscribe->toArray();
        $this->assertIsArray($subscribe['offsetSpec']);
        $this->assertSame(
            OffsetSpec::next()->getType(),
            $subscribe['offsetSpec']['type'],
            'Nothing consumed yet: re-subscribe uses the original OffsetSpec'
        );
        $this->assertSame(7, $subscribe['credit']);
    }

    public function testChunkDeliveredAfterSubscriptionLostSendsNoCreditAndKeepsCreditsInFlightAtZero(): void
    {
        $deliverCallback = null;
        $metadataHandler = null;
        $sent = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $id, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(static function (object $request) use ($sent): void {
                $sent->add($request);
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            initialCredit: 1,
            creditWindowBytes: 0,
        );
        $this->assertIsCallable($deliverCallback);
        $this->assertIsCallable($metadataHandler);

        $deliverCallback($this->deliverOf($this->buildOneEntryChunk('before', 0)));
        $this->assertSame(1, $this->countCreditRequests($sent));
        $this->assertSame(1, $this->getCreditsInFlight($consumer), 'The replenished credit is in flight again');

        $metadataHandler();
        $this->assertTrue($consumer->isSubscriptionLost());
        $this->assertSame(0, $this->getCreditsInFlight($consumer));

        $deliverCallback($this->deliverOf($this->buildOneEntryChunk('after', 1)));
        $this->assertSame(1, $this->countCreditRequests($sent), 'A lost subscription must not receive Credit');
        $this->assertSame(0, $this->getCreditsInFlight($consumer), 'creditsInFlight must not go negative');

        $this->assertTrue($consumer->resubscribeIfLost());
        $this->assertSame(1, $this->getCreditsInFlight($consumer), 'Re-subscribe grants initialCredit again');

        $deliverCallback($this->deliverOf($this->buildOneEntryChunk('again', 2)));
        $this->assertSame(2, $this->countCreditRequests($sent), 'The re-subscribed consumer replenishes credit');
        $this->assertSame(1, $this->getCreditsInFlight($consumer));
    }

    public function testChunkDeliveredAfterSubscriptionLostBuffersNothingAndIsNotDuplicated(): void
    {
        [$consumer, $deliver] = $this->lostConsumerWithAdaptiveWindow();

        // A stale Deliver of the old subscription arrives after the MetadataUpdate.
        $deliver($this->deliverOf($this->buildChunk(['a', 'b', 'c'], 0)));
        $this->assertFalse($consumer->hasUnread());
        $this->assertSame([], $consumer->drain());

        $this->assertTrue($consumer->resubscribeIfLost());

        // The broker resumes at the same offsets and sends them again.
        $deliver($this->deliverOf($this->buildChunk(['a', 'b', 'c'], 0)));
        $this->assertSame([0, 1, 2], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->drain()
        ));
    }

    /** @return iterable<string, array{class-string}> */
    public static function requestsOfAResubscribe(): iterable
    {
        yield 'StreamStats of resumeOffset()' => [StreamStatsRequestV1::class];
        yield 'Subscribe' => [SubscribeRequestV1::class];
    }

    /**
     * @dataProvider requestsOfAResubscribe
     * @param class-string $staleDuring
     */
    public function testStaleChunkDuringResubscribeKeepsResumeOffsetFilter(string $staleDuring): void
    {
        $deliverCallback = null;
        $metadataHandler = null;
        $subscribes = 0;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $callback) use (&$metadataHandler): void {
                    $metadataHandler = $callback;
                }
            );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(
                function (object $request) use (&$subscribes, &$deliverCallback, $staleDuring): object {
                    if ($request instanceof SubscribeRequestV1) {
                        $subscribes++;
                    }
                    // The first Subscribe is the one of the constructor.
                    $resubscribing = !$request instanceof SubscribeRequestV1 || $subscribes === 2;
                    if ($request instanceof $staleDuring && $resubscribing && $deliverCallback !== null) {
                        // A stale Deliver of the old subscription arrives inside this request().
                        $deliverCallback($this->deliverOf($this->buildChunk(['m105', 'm106', 'm107'], 105)));
                    }
                    if ($request instanceof StreamStatsRequestV1) {
                        return new StreamStatsResponseV1([
                            new Statistic('committed_offset', 109),
                        ]);
                    }
                    return new stdClass();
                }
            );

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, 104);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
        $this->assertIsCallable($metadataHandler);
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());
        $this->assertSame(2, $subscribes);
        $this->assertFalse($consumer->hasUnread(), 'The stale chunk must not be buffered');

        // The first chunk of the new subscription starts before the resume offset (105).
        $this->assertIsCallable($deliverCallback);
        $deliverCallback($this->deliverOf($this->buildChunk(
            ['m103', 'm104', 'm105', 'm106', 'm107', 'm108'],
            103
        )));

        $this->assertSame([105, 106, 107, 108], array_map(
            static fn(Message $message): int => $message->getOffset(),
            $consumer->drain()
        ));
    }

    /**
     * @return array{0: Consumer, 1: callable, 2: callable, 3: CapturedObjects<object>}
     */
    private function lostConsumerWithAdaptiveWindow(): array
    {
        $deliverCallback = null;
        $metadataHandler = null;
        $sent = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $callback) use (&$deliverCallback): void {
                $deliverCallback = $callback;
            });
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $id, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())->method('request')->willReturn(new stdClass());
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(static function (object $request) use ($sent): void {
                $sent->add($request);
            });

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            creditWindowBytes: 1048576,
        );
        $this->assertIsCallable($deliverCallback);
        $this->assertIsCallable($metadataHandler);
        $metadataHandler();
        $this->assertTrue($consumer->isSubscriptionLost());

        return [$consumer, $deliverCallback, $metadataHandler, $sent];
    }

    public function testLostChunkDoesNotChangeAdaptiveCreditStateOrSendCreditOnDrain(): void
    {
        [$consumer, $deliver, , $sent] = $this->lostConsumerWithAdaptiveWindow();
        $targetBefore = $consumer->getCreditTarget();

        $deliver($this->deliverOf($this->buildOneEntryChunk('after', 0)));
        $this->assertSame($targetBefore, $consumer->getCreditTarget(), 'A lost chunk must not resize the window');
        $this->assertSame(0, $this->getPendingCredits($consumer), 'A lost chunk must not owe credit');

        $consumer->drain();
        $this->assertSame(0, $this->countCreditRequests($sent), 'A lost subscription must not receive Credit on drain');
    }

    public function testSendPendingCreditsSendsNothingWhileSubscriptionIsLost(): void
    {
        [$consumer, , , $sent] = $this->lostConsumerWithAdaptiveWindow();
        // Credit owed while lost (not reachable through a lost chunk after the fix): the guard alone must hold it.
        $this->setPendingCredits($consumer, 5);

        $consumer->drain();
        $consumer->readOne(timeout: 0.0);
        $this->assertSame(0, $this->countCreditRequests($sent), 'sendPendingCredits() must not send while lost');
        $this->assertSame(5, $this->getPendingCredits($consumer));
    }

    public function testResubscribeBacksOffWhileStreamIsMissing(): void
    {
        $handlers = new CapturedClosures();
        $subscribes = 0;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(function (string $stream, string $id, Closure $h) use ($handlers): void {
                $handlers->add($h);
            });
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$subscribes): object {
                $subscribes++;
                if ($subscribes > 1) {
                    throw new ProtocolException('gone', responseCode: ResponseCodeEnum::STREAM_NOT_EXIST);
                }
                return new stdClass();
            });
        $connection->expects($this->any())
            ->method('readLoop')
            ->willReturnCallback(function (?int $maxFrames, ?float $timeout): int {
                usleep((int) (($timeout ?? 0.0) * 1_000_000));
                return 0;
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $handlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        $this->assertSame([], $consumer->read(0.3));

        $this->assertTrue($consumer->isSubscriptionLost(), 'Stream still missing: subscription stays lost');
        // 0.3s with back-off 0.05, 0.1, 0.2: a handful of attempts, not a busy loop.
        $this->assertGreaterThanOrEqual(3, $subscribes);
        $this->assertLessThanOrEqual(6, $subscribes);
    }

    public function testResubscribeRethrowsNonRetryableErrors(): void
    {
        $handlers = new CapturedClosures();
        /** @var CapturedObjects<object> $requests */
        $requests = new CapturedObjects();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(function (string $stream, string $id, Closure $h) use ($handlers): void {
                $handlers->add($h);
            });
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);
                if ($requests->count() > 1) {
                    throw new ProtocolException('nope', responseCode: ResponseCodeEnum::ACCESS_REFUSED);
                }
                return new stdClass();
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $handlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        // Every attempt throws, and the subscription stays lost, so the next call tries again.
        foreach ([2, 3] as $expectedRequests) {
            try {
                $consumer->resubscribeIfLost();
                self::fail('A non-retryable error must be rethrown');
            } catch (ProtocolException $exception) {
                $this->assertSame(ResponseCodeEnum::ACCESS_REFUSED, $exception->getResponseCode());
            }
            $this->assertTrue($consumer->isSubscriptionLost());
            $this->assertSame($expectedRequests, $requests->count());
            $this->assertInstanceOf(SubscribeRequestV1::class, $requests->at($expectedRequests - 1));
        }
    }

    public function testCloseOnLostSubscriptionSkipsUnsubscribe(): void
    {
        [$connection, $handlers, $requests] = $this->connectionCapturingMetadataHandler();
        $connection->expects($this->once())->method('unregisterSubscriber')->with(1);
        $connection->expects($this->once())
            ->method('unregisterMetadataUpdateHandler')
            ->with('test-stream', 'subscription-1');

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        $handlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        $consumer->close();

        foreach ($requests->all() as $request) {
            $this->assertNotInstanceOf(
                UnsubscribeRequestV1::class,
                $request,
                'The broker already dropped the subscription'
            );
        }
    }

    public function testMaxDecodeDepthMustBePositive(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())->method('sendMessage');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maxDecodeDepth must be greater than 0');

        new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), maxDecodeDepth: 0);
    }

    public function testMaxDecodeDepthReachesTheLazyDecodeOfADeliveredMessage(): void
    {
        // #450: the AMQP depth limit is chosen on the Consumer but applied inside
        // Message, on the first accessor call — long after read() returned. The
        // limit therefore has to travel with each Message; this checks it arrives.
        // An AmqpValue body (0x76) nested 4 lists deep decodes under the default
        // limit of 32 and must be rejected by a consumer that allows only 2.
        $entry = AmqpFixtures::messageWithNestedBody(4);

        $shallow = $this->consumerReceiving($entry, maxDecodeDepth: 2);
        $message = $shallow->readOne(timeout: 0.5);
        $this->assertInstanceOf(Message::class, $message);
        try {
            $message->getBody();
            $this->fail('Expected the consumer maxDecodeDepth to reject a 4-deep body');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('recursion depth limit exceeded (max 2)', $e->getMessage());
        }

        // Same bytes, default limit: decodes.
        $deep = $this->consumerReceiving($entry);
        $decoded = $deep->readOne(timeout: 0.5);
        $this->assertInstanceOf(Message::class, $decoded);
        $this->assertSame([[[[null]]]], $decoded->getBody());
    }

    /**
     * A Consumer that has already been handed one chunk holding $entryData as its
     * single entry.
     */
    private function consumerReceiving(
        string $entryData,
        int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH
    ): Consumer {
        $registeredCallback = null;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())
            ->method('registerSubscriber')
            ->willReturnCallback(function (int $id, callable $cb) use (&$registeredCallback): void {
                $registeredCallback = $cb;
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage')->willReturn(new stdClass());

        $consumer = new Consumer(
            $connection,
            'test-stream',
            1,
            OffsetSpec::first(),
            maxDecodeDepth: $maxDecodeDepth
        );
        $this->assertIsCallable($registeredCallback);

        $chunkBytes = $this->buildOneEntryChunk($entryData);
        $registeredCallback(new DeliverResponseV1(1, $chunkBytes));

        return $consumer;
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\AmqpMessageEncoder;
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ClosedProducerException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Internal\ProducerDeclaration;
use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\DeletePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\PublishRequestV1;
use CrazyGoat\RabbitStream\Request\PublishRequestV2;
use CrazyGoat\RabbitStream\Request\QueryPublisherSequenceRequestV1;
use CrazyGoat\RabbitStream\Response\MetadataUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Support\CapturedClosures;
use CrazyGoat\RabbitStream\Tests\Support\CapturedObjects;
use CrazyGoat\RabbitStream\Tests\Util\RecordingLogger;
use CrazyGoat\RabbitStream\VO\PublishingError;
use PHPUnit\Framework\TestCase;

class ProducerTest extends TestCase
{
    public function testSendAcceptsOptionalWriteTimeout(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $capturedTimeout = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request, $timeout) use (&$capturedTimeout) {
                $capturedTimeout = $timeout;
                return null;
            });

        $producer = new Producer($connection, 'test-stream', 1);

        // Test method signature accepts optional timeout
        $reflection = new \ReflectionMethod($producer, 'send');
        $params = $reflection->getParameters();

        $this->assertCount(2, $params);
        $this->assertEquals('message', $params[0]->getName());
        $this->assertEquals('timeout', $params[1]->getName());
        $this->assertTrue($params[1]->isOptional());
        $this->assertNull($params[1]->getDefaultValue());

        // Test calling with timeout passes it to connection
        $producer->send('test', 0.5);
        $this->assertEquals(0.5, $capturedTimeout);
    }

    public function testSendEncodesMessageBodyAsAmqpDataSection(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $capturedRequest = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request, $timeout) use (&$capturedRequest) {
                if ($request instanceof PublishRequestV1) {
                    $capturedRequest = $request;
                }
                return null;
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('hello');

        $this->assertInstanceOf(PublishRequestV1::class, $capturedRequest);
        /** @var PublishRequestV1 $capturedRequest */
        $requestArray = $capturedRequest->toArray();
        $messages = is_array($requestArray['messages']) ? $requestArray['messages'] : [];
        $this->assertCount(1, $messages);

        // Guard the Producer -> AmqpMessageEncoder wiring on the single-message
        // path: send() must AMQP-encode the body, so a future refactor that
        // drops the encode call fails the unit suite (not only Docker-gated E2E).
        $this->assertIsArray($messages[0]);
        $this->assertArrayHasKey('data', $messages[0]);
        $this->assertSame(
            AmqpMessageEncoder::encodeDataSection('hello'),
            $messages[0]['data'],
            'send() must AMQP-encode the message body'
        );
    }

    public function testSendBatchAcceptsOptionalWriteTimeout(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $capturedTimeout = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request, $timeout) use (&$capturedTimeout) {
                $capturedTimeout = $timeout;
                return null;
            });

        $producer = new Producer($connection, 'test-stream', 1);

        // Test method signature accepts optional timeout
        $reflection = new \ReflectionMethod($producer, 'sendBatch');
        $params = $reflection->getParameters();

        $this->assertCount(2, $params);
        $this->assertEquals('messages', $params[0]->getName());
        $this->assertEquals('timeout', $params[1]->getName());
        $this->assertTrue($params[1]->isOptional());
        $this->assertNull($params[1]->getDefaultValue());

        // Test calling with timeout passes it to connection
        $producer->sendBatch(['test1', 'test2'], 1.0);
        $this->assertEquals(1.0, $capturedTimeout);
    }

    public function testWaitForConfirmsAcceptsFloatTimeout(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $capturedTimeout = null;
        $connection->expects($this->any())
            ->method('readLoop')
            ->willReturnCallback(function ($maxFrames, $timeout) use (&$capturedTimeout): int {
                $capturedTimeout = $timeout;
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1);

        // Test method signature accepts float timeout
        $reflection = new \ReflectionMethod($producer, 'waitForConfirms');
        $params = $reflection->getParameters();

        $this->assertCount(1, $params);
        $this->assertEquals('timeout', $params[0]->getName());
        $type = $params[0]->getType();
        $this->assertInstanceOf(\ReflectionNamedType::class, $type);
        $this->assertEquals('float', $type->getName());
        $this->assertEquals(5.0, $params[0]->getDefaultValue());

        // Test calling with float timeout passes it to connection
        $producer->send('test');
        try {
            $producer->waitForConfirms(timeout: 0.1);
        } catch (\RuntimeException) {
            // Expected - timeout
        }
        $this->assertNotNull($capturedTimeout);
        $this->assertLessThanOrEqual(0.1, $capturedTimeout);
    }

    public function testWaitForConfirmsResolvesWhenConfirmsArrive(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->with(1, $this->anything(), $this->anything())
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });

        $connection->expects($this->any())
            ->method('sendMessage');

        $connection->expects($this->any())
            ->method('readMessage')
            ->willReturn(new \stdClass());

        $connection->expects($this->once())
            ->method('readLoop')
            ->willReturnCallback(function () use (&$registeredCallbacks): int {
                $this->assertNotNull($registeredCallbacks, 'registerPublisher callback must have been called');
                ($registeredCallbacks['onConfirm'])([0]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('test message');

        $producer->waitForConfirms(timeout: 1);

        $this->addToAssertionCount(1);
    }

    /**
     * GitHub #979: the ConnectionException is the exception the caller
     * reconnects on. A lost-publish callback that throws must not replace it,
     * and every lost id must still reach the callback (GitHub #919).
     */
    public function testWaitForConfirmsThrowsConnectionExceptionWhenLostCallbackThrows(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $connectionException = new ConnectionException('connection lost');
        $connection->expects($this->any())->method('isConnected')->willReturn(false);
        $connection->expects($this->once())
            ->method('readLoop')
            ->willThrowException($connectionException);

        /** @var string[] $seen */
        $seen = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId() . ':' . ($status->isConfirmed() ? 'ok' : 'lost');
                if ($status->getPublishingId() === 1) {
                    throw new \RuntimeException('lost publish callback failed');
                }
            },
            logger: $logger,
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        try {
            $producer->waitForConfirms(timeout: 1.0);
            self::fail('The ConnectionException must reach the caller.');
        } catch (ConnectionException $exception) {
            self::assertSame(
                $connectionException,
                $exception,
                'the original ConnectionException must be rethrown, not the callback exception'
            );
        }

        self::assertSame(['0:lost', '1:lost', '2:lost'], $seen, 'every lost id must reach onConfirm');
        self::assertSame(0, $producer->getPendingConfirms());
        self::assertSame(3, $producer->getLostConfirmCount());
        $errorMessages = $logger->errorMessages();
        self::assertCount(1, $errorMessages);
        self::assertStringContainsString('Lost publish callback failed', $errorMessages[0]);
    }

    public function testSendBatchCreatesSingleRequestWithMultipleMessages(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $capturedRequest = null;

        // Only correlated exchanges use request(); publish batches are fire-and-forget.
        $connection->expects($this->once())
            ->method('sendMessage')
            ->with($this->callback(function ($request) use (&$capturedRequest): bool {
                if ($request instanceof PublishRequestV1) {
                    $capturedRequest = $request;
                }
                return true;
            }));

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendBatch(['msg1', 'msg2', 'msg3']);

        // Verify the request has 3 messages
        $this->assertNotNull($capturedRequest, 'PublishRequestV1 should have been captured');
        $this->assertInstanceOf(PublishRequestV1::class, $capturedRequest);
        /** @var PublishRequestV1 $capturedRequest */
        $requestArray = $capturedRequest->toArray();
        $messages = is_array($requestArray['messages']) ? $requestArray['messages'] : [];
        $this->assertSame(3, count($messages), 'Should have 3 messages');

        // Guard the Producer -> AmqpMessageEncoder wiring: each published body
        // must be the AMQP 1.0 Data-section-encoded form of the plain input, so
        // a future refactor that drops the encode call fails the unit suite
        // (not only the Docker-gated E2E suite).
        $this->assertIsArray($messages[0]);
        $this->assertArrayHasKey('data', $messages[0]);
        $this->assertSame(
            AmqpMessageEncoder::encodeDataSection('msg1'),
            $messages[0]['data'],
            'sendBatch() must AMQP-encode each message body'
        );
        $this->assertIsArray($messages[2]);
        $this->assertArrayHasKey('data', $messages[2]);
        $this->assertSame(
            AmqpMessageEncoder::encodeDataSection('msg3'),
            $messages[2]['data']
        );
    }

    public function testSendBuffersUntilBatchSizeIsReached(): void
    {
        // GitHub #1165: with a batch size set, send() buffers and one batch
        // frame goes out exactly when the buffer fills.
        $connection = $this->createProducerStreamConnectionMock();
        $frames = [];
        $connection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$frames): void {
                if ($request instanceof PublishRequestV1) {
                    $frames[] = $request;
                }
            });
        $producer = new Producer($connection, 'test-stream', 1, batchSize: 3);

        $producer->send('m1');
        $producer->send('m2');
        $this->assertCount(0, $frames);
        $this->assertSame(0, $producer->getPendingConfirms());

        $producer->send('m3');
        $this->assertCount(1, $frames);
        $this->assertSame(3, $producer->getPendingConfirms());
        $messages = $frames[0]->toArray()['messages'];
        $this->assertIsArray($messages);
        $this->assertIsArray($messages[0]);
        $this->assertIsArray($messages[2]);
        $this->assertSame(AmqpMessageEncoder::encodeDataSection('m1'), $messages[0]['data']);
        $this->assertSame(AmqpMessageEncoder::encodeDataSection('m3'), $messages[2]['data']);
    }

    public function testFlushSendsBufferedMessagesAndIsNoOpWhenEmpty(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $frames = [];
        $connection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$frames): void {
                if ($request instanceof PublishRequestV1) {
                    $frames[] = $request;
                }
            });
        $producer = new Producer($connection, 'test-stream', 1, batchSize: 10);

        $producer->flush();
        $this->assertCount(0, $frames);

        $producer->send('a');
        $producer->send('b');
        $producer->flush();
        $this->assertCount(1, $frames);
        $this->assertSame(2, $producer->getPendingConfirms());

        $producer->flush();
        $this->assertCount(1, $frames, 'second flush with an empty buffer sends nothing');
    }

    public function testSendBatchFlushesTheBufferFirstToPreserveOrder(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $frames = [];
        $connection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$frames): void {
                if ($request instanceof PublishRequestV1) {
                    $frames[] = $request;
                }
            });
        $producer = new Producer($connection, 'test-stream', 1, batchSize: 10);

        $producer->send('buffered');
        $producer->sendBatch(['direct']);

        $this->assertCount(2, $frames);
        $first = $frames[0]->toArray()['messages'];
        $second = $frames[1]->toArray()['messages'];
        $this->assertIsArray($first);
        $this->assertIsArray($second);
        $this->assertIsArray($first[0]);
        $this->assertIsArray($second[0]);
        $this->assertSame(AmqpMessageEncoder::encodeDataSection('buffered'), $first[0]['data']);
        $this->assertSame(AmqpMessageEncoder::encodeDataSection('direct'), $second[0]['data']);
    }

    public function testWaitForConfirmsFlushesBufferedSendsFirst(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $frames = [];
        $connection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$frames): void {
                if ($request instanceof PublishRequestV1) {
                    $frames[] = $request;
                }
            });
        $producer = new Producer($connection, 'test-stream', 1, batchSize: 10);
        $producer->send('x');

        try {
            $producer->waitForConfirms(timeout: 0.05);
            $this->fail('Expected TimeoutException: the flushed publish is never confirmed by the mock');
        } catch (TimeoutException) {
            // The flush reached the wire; only the confirm never arrives.
        }

        $this->assertCount(1, $frames, 'waitForConfirms must flush the buffer before waiting');
    }

    public function testCloseFlushesBufferedSendsBeforeDeletePublisher(): void
    {
        // GitHub #1165: close() publishes the buffer before releasing the
        // publisher, and the flush failure path keeps the producer open.
        $events = [];
        $connection = $this->createProducerStreamConnectionMock();
        $connection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$events): void {
                if ($request instanceof PublishRequestV1) {
                    $events[] = 'publish';
                }
            });
        $connection->method('request')
            ->willReturnCallback(function ($request) use (&$events): object {
                $events[] = 'request:' . $request::class;
                return new \stdClass();
            });

        $producer = new Producer($connection, 'test-stream', 1, closeConfirmDrainTimeout: 0.0, batchSize: 10);
        $producer->send('buffered');

        $producer->close();

        $publishAt = array_search('publish', $events, true);
        $deleteAt = null;
        foreach ($events as $index => $event) {
            if (str_contains($event, 'DeletePublisherRequestV1')) {
                $deleteAt = $index;
            }
        }
        $this->assertNotFalse($publishAt);
        $this->assertNotNull($deleteAt);
        $this->assertLessThan($deleteAt, $publishAt);
    }

    public function testFlushOnClosedProducerThrows(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $producer = new Producer($connection, 'test-stream', 1, closeConfirmDrainTimeout: 0.0, batchSize: 2);
        $producer->close();

        $this->expectException(ClosedProducerException::class);
        $producer->flush();
    }

    public function testFailedFlushKeepsBufferForRetry(): void
    {
        // GitHub #1165: a flush whose write fails keeps every buffered
        // message for a later retry, in order.
        $connection = $this->createProducerStreamConnectionMock();
        $frames = [];
        $attempts = 0;
        $connection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$frames, &$attempts): void {
                if ($request instanceof PublishRequestV1) {
                    $attempts++;
                    if ($attempts === 1) {
                        throw new ConnectionException('write failed');
                    }
                    $frames[] = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1, batchSize: 2);
        $producer->send('a');

        try {
            $producer->send('b');
            $this->fail('Expected ConnectionException from the triggering flush');
        } catch (ConnectionException) {
        }

        $this->assertSame(0, $producer->getPendingConfirms());
        $producer->flush();
        $this->assertCount(1, $frames);
        $messages = $frames[0]->toArray()['messages'];
        $this->assertIsArray($messages);
        $this->assertIsArray($messages[0]);
        $this->assertIsArray($messages[1]);
        $this->assertSame(AmqpMessageEncoder::encodeDataSection('a'), $messages[0]['data']);
        $this->assertSame(AmqpMessageEncoder::encodeDataSection('b'), $messages[1]['data']);
    }

    public function testBatchSizeBelowOneIsRejected(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('batchSize must be at least 1');
        new Producer($connection, 'test-stream', 1, batchSize: 0);
    }

    public function testBatchSizeAboveMaxPendingConfirmsIsRejected(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('batchSize 5 exceeds maxPendingConfirms limit 3');
        new Producer($connection, 'test-stream', 1, maxPendingConfirms: 3, batchSize: 5);
    }

    public function testLingerFlushesAgedBufferOnNextSend(): void
    {
        // GitHub #1154: when the buffer is older than the linger limit,
        // the next send() flushes it as its own batch first.
        $connection = $this->createProducerStreamConnectionMock();
        $frames = [];
        $connection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$frames): void {
                if ($request instanceof PublishRequestV1) {
                    $frames[] = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1, batchSize: 10, lingerSeconds: 60.0);
        $producer->send('m0');
        $this->assertCount(0, $frames);

        (new \ReflectionProperty($producer, 'bufferedSince'))
            ->setValue($producer, microtime(true) - 3600);
        $producer->send('m1');

        $this->assertCount(1, $frames, 'the aged buffer must flush on the next send');
        $this->assertSame(1, $producer->getPendingConfirms());
        $first = $frames[0]->toArray()['messages'];
        $this->assertIsArray($first);
        $this->assertIsArray($first[0]);
        $this->assertSame(AmqpMessageEncoder::encodeDataSection('m0'), $first[0]['data']);

        $producer->send('m2');
        $this->assertCount(1, $frames, 'the fresh buffer is not aged yet');
        $producer->flush();
        $this->assertCount(2, $frames);
        $second = $frames[1]->toArray()['messages'];
        $this->assertIsArray($second);
        $this->assertCount(2, $second);
    }

    public function testLingerRequiresBatchSize(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('lingerSeconds requires batchSize to be set');
        new Producer($connection, 'test-stream', 1, lingerSeconds: 1.0);
    }

    public function testLingerMustBePositive(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('lingerSeconds must be greater than 0');
        new Producer($connection, 'test-stream', 1, batchSize: 2, lingerSeconds: 0.0);
    }

    public function testMetricsCollectorReportsPublishedConfirmedAndFailed(): void
    {
        // GitHub #1156: published fires per accepted send, confirmed and
        // failed per resolved publishing id.
        [$connection, , $errorCallbacks, $confirmCallbacks] = $this->connectionCapturingHandlers();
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

        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            metricsCollector: $collector,
        );
        $producer->send('a');
        $producer->send('b');
        $this->assertSame([0, 1], $collector->published);

        $confirmCallbacks->at()([0]);
        $this->assertSame([0], $collector->confirmed);

        $code = ResponseCodeEnum::INTERNAL_ERROR->value;
        $errorCallbacks->at()([new PublishingError(1, $code)]);
        $this->assertCount(1, $collector->failed);
        $this->assertSame(1, $collector->failed[0][0]);
        $this->assertSame($code, $collector->failed[0][1]);
        $this->assertStringContainsString('publish error', $collector->failed[0][2]);
    }

    public function testThrowingMetricsCollectorDoesNotBreakPublishing(): void
    {
        [$connection, , , $confirmCallbacks] = $this->connectionCapturingHandlers();
        $collector = new class implements MetricsCollectorInterface {
            public function messagePublished(int $publishingId): void
            {
                throw new \RuntimeException('boom');
            }
            public function messageConfirmed(int $publishingId): void
            {
                throw new \RuntimeException('boom');
            }
            public function publishFailed(int $publishingId, int $errorCode, string $errorMessage): void
            {
                throw new \RuntimeException('boom');
            }
            public function messageDelivered(int $offset): void
            {
            }
            public function connectionLost(string $reason): void
            {
            }
            public function connectionReconnected(): void
            {
            }
        };

        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            metricsCollector: $collector,
        );
        $producer->send('a');
        $this->assertSame(1, $producer->getPendingConfirms());

        $confirmCallbacks->at()([0]);
        $this->assertSame(0, $producer->getPendingConfirms());
    }

    public function testSendBatchCompressedAcceptsOptionalWriteTimeout(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');

        $capturedTimeout = null;
        $connection->expects($this->once())
            ->method('sendMessage')
            ->willReturnCallback(function ($request, $timeout) use (&$capturedTimeout) {
                $capturedTimeout = $timeout;
                return null;
            });

        $producer = new Producer($connection, 'test-stream', 1);

        $reflection = new \ReflectionMethod($producer, 'sendBatchCompressed');
        $params = $reflection->getParameters();

        $this->assertCount(2, $params);
        $this->assertEquals('messages', $params[0]->getName());
        $this->assertEquals('timeout', $params[1]->getName());
        $this->assertTrue($params[1]->isOptional());
        $this->assertNull($params[1]->getDefaultValue());

        $producer->sendBatchCompressed(['test1', 'test2'], 1.0);
        $this->assertEquals(1.0, $capturedTimeout);
    }

    public function testSendBatchCompressedWithEmptyArrayDoesNotSend(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->never())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendBatchCompressed([]);
    }

    public function testSendBatchCompressedBuildsGzipSubBatchEntry(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');

        $capturedRequest = null;
        $connection->expects($this->once())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequest): void {
                if ($request instanceof PublishRequestV1) {
                    $capturedRequest = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendBatchCompressed(['alpha', 'beta', 'gamma']);

        $this->assertInstanceOf(PublishRequestV1::class, $capturedRequest);
        /** @var PublishRequestV1 $capturedRequest */
        $bytes = $capturedRequest->toStreamBuffer()->getContents();

        $header = unpack('nkey/nversion/Cpublisher/Nentries', substr($bytes, 0, 9));
        $this->assertIsArray($header);
        $this->assertSame(0x0002, $header['key']);
        $this->assertSame(1, $header['version']);
        $this->assertSame(1, $header['publisher']);
        $this->assertSame(1, $header['entries'], 'one sub-batch entry carries the whole batch');

        $offset = 9;
        $publishingId = unpack('J', substr($bytes, $offset, 8));
        $this->assertIsArray($publishingId);
        $this->assertSame(0, $publishingId[1], 'the sub-batch carries the first message id');
        $offset += 8;

        $entryType = ord($bytes[$offset]);
        $offset++;
        $this->assertSame(0x80, $entryType & 0x80, 'bit 7 marks a sub-batch entry');
        $this->assertSame(1, ($entryType >> 4) & 0x07, 'bits 6-4 carry the gzip codec');
        $this->assertSame(0, $entryType & 0x0F, 'reserved bits are zero');

        $messageCount = unpack('n', substr($bytes, $offset, 2));
        $this->assertIsArray($messageCount);
        $this->assertSame(3, $messageCount[1]);
        $offset += 2;
        $uncompressedSize = unpack('N', substr($bytes, $offset, 4));
        $this->assertIsArray($uncompressedSize);
        $offset += 4;
        $compressedSize = unpack('N', substr($bytes, $offset, 4));
        $this->assertIsArray($compressedSize);
        $offset += 4;

        $compressed = substr($bytes, $offset);
        $this->assertSame($compressedSize[1], strlen($compressed));
        $this->assertSame(strlen($bytes), $offset + strlen($compressed));

        $expectedInner = '';
        foreach (['alpha', 'beta', 'gamma'] as $message) {
            $encoded = AmqpMessageEncoder::encodeDataSection($message);
            $expectedInner .= pack('N', strlen($encoded)) . $encoded;
        }
        $this->assertSame(strlen($expectedInner), $uncompressedSize[1]);

        $inflated = gzdecode($compressed);
        $this->assertIsString($inflated);
        $this->assertSame($expectedInner, $inflated);

        $array = $capturedRequest->toArray();
        $messages = is_array($array['messages']) ? $array['messages'] : [];
        $this->assertCount(1, $messages);
        $this->assertIsArray($messages[0]);
        $this->assertSame(0, $messages[0]['publishingId']);
        $this->assertSame(3, $messages[0]['messageCount']);
        $this->assertSame(1, $messages[0]['codec']);
    }

    public function testSendBatchCompressedConfirmsEveryMessageWhenLeadIdIsConfirmed(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });
        $connection->expects($this->any())->method('sendMessage');

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
        );

        $producer->sendBatchCompressed(['a', 'b', 'c']);

        $this->assertSame(3, $producer->getPendingConfirms());
        $this->assertSame(2, $producer->getLastPublishingId());
        $this->assertNotNull($registeredCallbacks);

        $registeredCallbacks['onConfirm']([0]);

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame([0, 1, 2], array_map(
            static fn(ConfirmationStatus $status): ?int => $status->getPublishingId(),
            $statuses
        ));
        foreach ($statuses as $status) {
            $this->assertTrue($status->isConfirmed());
        }

        // A duplicate lead confirm after the group retired is ignored.
        $registeredCallbacks['onConfirm']([0]);
        $this->assertCount(3, $statuses);

        // The next publish continues after the whole batch id range.
        $producer->send('d');
        $this->assertSame(3, $producer->getLastPublishingId());
    }


    public function testSendBatchCompressedConfirmCallbackRunsForEveryIdWhenOneThrows(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var callable|null $onConfirm */
        $onConfirm = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $confirm) use (&$onConfirm): void {
                $onConfirm = $confirm;
            });
        $connection->expects($this->any())->method('sendMessage');

        /** @var int[] $seen */
        $seen = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $id = $status->getPublishingId();
                $seen[] = $id ?? -1;
                if ($id === 0) {
                    throw new \RuntimeException('user callback failed on the first confirm');
                }
            },
        );
        $producer->sendBatchCompressed(['m0', 'm1', 'm2']);

        $this->assertNotNull($onConfirm, 'registerPublisher callback must have been called');
        try {
            $onConfirm([0]);
            self::fail('The exception of the first callback must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('user callback failed on the first confirm', $exception->getMessage());
        }

        $this->assertSame([0, 1, 2], $seen, 'every id of the compressed batch must reach the callback');
        $this->assertSame(0, $producer->getPendingConfirms());
    }

    public function testSendBatchCompressedPublishErrorFansOutToEveryMessage(): void
    {
        [$connection, , $errorCallbacks] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('sendMessage');

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
        );
        $producer->sendBatchCompressed(['a', 'b', 'c']);

        $code = ResponseCodeEnum::PUBLISHER_NOT_EXIST->value;
        $errorCallbacks->at()([new PublishingError(0, $code)]);

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertCount(3, $statuses);
        foreach ($statuses as $index => $status) {
            $this->assertFalse($status->isConfirmed());
            $this->assertSame($index, $status->getPublishingId());
            $this->assertSame($code, $status->getErrorCode());
        }
        $this->assertTrue($producer->isStale(), 'the fatal publish error still marks the producer stale');
    }

    public function testSendBatchCompressedFrameSizeCheckUsesCompressedFrame(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('getOutgoingMaxFrameSize')->willReturn(40);
        $connection->expects($this->never())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1);

        try {
            $producer->sendBatchCompressed(['hello', 'world']);
            self::fail('An oversized compressed frame must be rejected before the send.');
        } catch (InvalidArgumentException $exception) {
            $this->assertMatchesRegularExpression(
                '/^Frame size \d+ exceeds negotiated maximum frame size of 40$/',
                $exception->getMessage()
            );
        }

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertNull($producer->getLastPublishingId());
    }

    public function testSendBatchCompressedFrameSizeCheckAcceptsCompressedFrameBelowLimit(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        // The compressed frame is tiny, while the uncompressed simple-entry
        // frame for this batch would be several hundred kilobytes.
        $connection->expects($this->any())->method('getOutgoingMaxFrameSize')->willReturn(4096);
        $connection->expects($this->once())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1);
        $messages = array_fill(0, 2000, str_repeat('A', 100));

        $producer->sendBatchCompressed($messages);

        $this->assertSame(2000, $producer->getPendingConfirms());
        $this->assertSame(1999, $producer->getLastPublishingId());
    }


    public function testCompressedBatchPendingIdsFailOnceOnBulkLossAndGroupsClear(): void
    {
        [$connection, $metadataHandlers, , $confirmCallbacks, $connectionLostHandlers] =
            $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('sendMessage');

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
        );
        $producer->sendBatchCompressed(['a', 'b', 'c']);
        $this->assertSame(3, $producer->getPendingConfirms());
        $linkedGroups = new \ReflectionProperty($producer, 'linkedConfirmGroups');
        $this->assertNotSame([], $linkedGroups->getValue($producer));

        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame(3, $producer->getLostConfirmCount());
        $this->assertTrue($producer->isStale());
        $this->assertSame([], $linkedGroups->getValue($producer));
        $this->assertCount(3, $statuses);
        foreach ($statuses as $index => $status) {
            $this->assertFalse($status->isConfirmed());
            $this->assertSame($index, $status->getPublishingId());
            $this->assertSame(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, $status->getErrorCode());
        }

        // A second bulk-failure path must not report any id again.
        $connectionLostHandlers->at()('Connection was closed');
        $this->assertCount(3, $statuses);
        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame(3, $producer->getLostConfirmCount());

        // The next compressed batch re-declares and starts a fresh group; its
        // lead confirm retires only its own ids.
        $producer->sendBatchCompressed(['d', 'e']);
        $this->assertSame(2, $producer->getPendingConfirms());
        $this->assertSame(4, $producer->getLastPublishingId());
        $confirmCallbacks->at()([3]);
        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertCount(5, $statuses);
        $this->assertTrue($statuses[3]->isConfirmed());
        $this->assertSame(3, $statuses[3]->getPublishingId());
        $this->assertTrue($statuses[4]->isConfirmed());
        $this->assertSame(4, $statuses[4]->getPublishingId());
    }

    public function testSendBatchCompressedRejectsMoreThanSubBatchRecordLimit(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->never())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 0);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Compressed batch size 65536 exceeds the sub-batch record limit of 65535');

        $producer->sendBatchCompressed(array_fill(0, 65536, ''));
    }


    public function testSendBatchCompressedRejectsNamedProducer(): void
    {
        // GitHub #1135 (decision 2026-12-15): the broker stores only the
        // sub-batch lead id, so compressed batches cannot honour named-
        // producer deduplication and are rejected before any frame.
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')
            ->willReturnCallback(function (object $request): object {
                if ($request instanceof \CrazyGoat\RabbitStream\Request\QueryPublisherSequenceRequestV1) {
                    return \CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 1,
                        'sequence' => 0,
                    ]);
                }
                return new \stdClass();
            });

        $producer = new Producer($connection, 'test-stream', 1, name: 'dedup-producer');
        $connection->expects($this->never())->method('sendMessage');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sendBatchCompressed() cannot be used on a named producer');
        $producer->sendBatchCompressed(['a', 'b']);
    }

    public function testSendBatchCompressedRejectsNamedProducerEvenWhenEmpty(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')
            ->willReturnCallback(function (object $request): object {
                if ($request instanceof \CrazyGoat\RabbitStream\Request\QueryPublisherSequenceRequestV1) {
                    return \CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 1,
                        'sequence' => 0,
                    ]);
                }
                return new \stdClass();
            });

        $producer = new Producer($connection, 'test-stream', 1, name: 'dedup-producer');

        $this->expectException(InvalidArgumentException::class);
        $producer->sendBatchCompressed([]);
    }

    public function testSendBatchCompressedAcceptsExactly65535Records(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');

        $capturedRequest = null;
        $connection->expects($this->once())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequest): void {
                if ($request instanceof PublishRequestV1) {
                    $capturedRequest = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 0);
        $producer->sendBatchCompressed(array_fill(0, 65535, ''));

        $this->assertInstanceOf(PublishRequestV1::class, $capturedRequest);
        /** @var PublishRequestV1 $capturedRequest */
        $bytes = $capturedRequest->toStreamBuffer()->getContents();
        $header = unpack('nkey/nversion/Cpublisher/Nentries', substr($bytes, 0, 9));
        $this->assertIsArray($header);
        $this->assertSame(1, $header['entries']);
        $this->assertSame(0x90, ord($bytes[17]), 'sub-batch entry with gzip codec');

        $messageCount = unpack('n', substr($bytes, 18, 2));
        $this->assertIsArray($messageCount);
        $this->assertSame(65535, $messageCount[1]);
        $this->assertSame(65535, $producer->getPendingConfirms());
        $this->assertSame(65534, $producer->getLastPublishingId());
    }

    public function testSendBatchCompressedRejectsMoreThanMaxPendingConfirmsBeforeRedeclare(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        $declares = 0;
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$declares): object {
                if ($request instanceof DeclarePublisherRequestV1) {
                    $declares++;
                }
                return new \stdClass();
            });
        $connection->expects($this->never())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 2);
        $declaresBefore = $declares;
        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        try {
            $producer->sendBatchCompressed(['a', 'b', 'c']);
            self::fail('The batch must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Batch size 3 exceeds maxPendingConfirms limit 2', $exception->getMessage());
        }
        $this->assertSame($declaresBefore, $declares, 'the stale producer must not re-declare');
    }

    public function testSendBatchCompressedRejectsUncompressedBatchOver32MiB(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->never())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceed the 33554432-byte limit (maxUncompressedBatchSize)');

        $producer->sendBatchCompressed([str_repeat('a', 32 * 1024 * 1024 + 1)]);
    }

    public function testMaxUncompressedBatchSizeLimitsTheEncodedRecords(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->once())->method('sendMessage');

        // 'abc' takes 4 (length prefix) + the Data section of 3 bytes.
        $size = 4 + strlen(AmqpMessageEncoder::encodeDataSection('abc'));
        (new Producer($connection, 'test-stream', 1, maxUncompressedBatchSize: $size))
            ->sendBatchCompressed(['abc']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'exceed the %d-byte limit (maxUncompressedBatchSize)',
            $size - 1
        ));
        (new Producer($connection, 'test-stream', 2, maxUncompressedBatchSize: $size - 1))
            ->sendBatchCompressed(['abc']);
    }

    public function testMaxUncompressedBatchSizeBelowOneIsRejectedBeforeDeclare(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->never())->method('request');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maxUncompressedBatchSize must be at least 1');

        new Producer($connection, 'test-stream', 1, maxUncompressedBatchSize: 0);
    }

    public function testFailedCompressedBatchSendDoesNotLeavePendingConfirmsBehind(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willThrowException(new ConnectionException('short write'));

        $producer = new Producer($connection, 'test-stream', 1);

        try {
            $producer->sendBatchCompressed(['a', 'b', 'c']);
            self::fail('The write failure must surface.');
        } catch (ConnectionException) {
            // expected
        }

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertNull($producer->getLastPublishingId());

        // A later successful send reuses the ids the failed write never sent.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->once())->method('sendMessage');
        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendBatchCompressed(['x', 'y']);
        $this->assertSame(2, $producer->getPendingConfirms());
        $this->assertSame(1, $producer->getLastPublishingId());
    }

    public function testWaitForConfirmsThrowsOnTimeout(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        $connection->expects($this->any())
            ->method('registerPublisher');

        $connection->expects($this->any())
            ->method('sendMessage');

        $connection->expects($this->any())
            ->method('readMessage')
            ->willReturn(new \stdClass());

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('test message');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Timed out waiting for 1 publish confirms');

        $producer->waitForConfirms(timeout: 0);
    }

    public function testGetLastPublishingIdReturnsCorrectValue(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage');

        $producer = new Producer($connection, 'test-stream', 1);

        // Before any sends
        $this->assertNull($producer->getLastPublishingId());

        $producer->send('msg1');
        $this->assertEquals(0, $producer->getLastPublishingId());

        $producer->send('msg2');
        $this->assertEquals(1, $producer->getLastPublishingId());
    }

    public function testSendIncrementsPendingConfirms(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });

        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $readLoopCalled = false;
        $connection->expects($this->once())
            ->method('readLoop')
            ->willReturnCallback(function () use (&$registeredCallbacks, &$readLoopCalled): int {
                $readLoopCalled = true;
                $this->assertNotNull($registeredCallbacks, 'registerPublisher callback must have been called');
                ($registeredCallbacks['onConfirm'])([0, 1, 2]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('msg1');
        $producer->send('msg2');
        $producer->send('msg3');

        $producer->waitForConfirms(timeout: 1);

        $this->assertTrue($readLoopCalled, 'readLoop should have been called to wait for confirms');
    }

    public function testSendBatchWithEmptyArrayDoesNotSend(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $connection->expects($this->never())
            ->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendBatch([]);
    }

    public function testWaitForConfirmsReturnsImmediatelyWhenNoPendingConfirms(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $connection->expects($this->never())->method('readLoop');

        $producer = new Producer($connection, 'test-stream', 1);

        // Call waitForConfirms without any prior send() - should return immediately
        $producer->waitForConfirms();

        $this->addToAssertionCount(1);
    }

    public function testWaitForConfirmsCallsReadLoopWithMaxFramesOneAndPositiveTimeout(): void
    {
        // Regression guard for #385: waitForConfirms() must pass maxFrames: 1
        // so readLoop() hands control back after each dispatched frame instead
        // of blocking for the whole timeout.
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });

        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $captured = ['maxFrames' => null, 'timeout' => null];
        $connection->expects($this->once())
            ->method('readLoop')
            ->willReturnCallback(function ($maxFrames, $timeout) use (&$registeredCallbacks, &$captured): int {
                $captured['maxFrames'] = $maxFrames;
                $captured['timeout'] = $timeout;
                $this->assertNotNull($registeredCallbacks, 'registerPublisher callback must have been called');
                ($registeredCallbacks['onConfirm'])([0]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('test message');

        $producer->waitForConfirms(timeout: 5);

        $this->assertSame(1, $captured['maxFrames'], 'readLoop() must be called with maxFrames === 1');
        $this->assertIsFloat($captured['timeout']);
        $this->assertGreaterThan(0.0, $captured['timeout'], 'readLoop() must be called with a positive timeout');
    }

    public function testWaitForConfirmsDrainsMultipleConfirmFramesOneAtATime(): void
    {
        // Guards the multi-confirm drain: with maxFrames: 1, readLoop() returns
        // after a single dispatched frame, so waitForConfirms() must loop and
        // call readLoop() again for each remaining pending confirm.
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });

        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $readLoopCallCount = 0;
        $connection->expects($this->exactly(3))
            ->method('readLoop')
            ->willReturnCallback(function () use (&$registeredCallbacks, &$readLoopCallCount): int {
                $readLoopCallCount++;
                $this->assertNotNull($registeredCallbacks, 'registerPublisher callback must have been called');
                // One confirm frame per readLoop() call, as with maxFrames: 1.
                ($registeredCallbacks['onConfirm'])([$readLoopCallCount - 1]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('msg1');
        $producer->send('msg2');
        $producer->send('msg3');

        $producer->waitForConfirms(timeout: 5);

        $this->assertSame(3, $readLoopCallCount, 'readLoop() must be called once per confirm frame');
    }

    public function testWaitForConfirmsThrowsTimeoutExceptionWhenNoConfirmEverArrives(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        // readLoop() never invokes onConfirm, simulating a broker that never confirms.
        $connection->expects($this->atLeastOnce())->method('readLoop');

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('test message');

        $this->expectException(TimeoutException::class);
        $this->expectExceptionMessage('Timed out waiting for 1 publish confirms');

        $producer->waitForConfirms(timeout: 0.01);
    }

    public function testQuerySequenceThrowsForUnnamedProducer(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage');

        $producer = new Producer($connection, 'test-stream', 1); // No name provided

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot query sequence for unnamed producer');

        $producer->querySequence();
    }

    public function testQuerySequenceThrowsForEmptyNameProducer(): void
    {
        // Regression guard for #415: initializePublishingId() treats '' as
        // anonymous (`name !== null && name !== ''`), so querySequence() must
        // reject it too instead of querying the broker with an empty name.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('readMessage');

        $producer = new Producer($connection, 'test-stream', 1, '');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot query sequence for unnamed producer');

        $producer->querySequence();
    }

    public function testGetPendingConfirmsReturnsCurrentCount(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $producer = new Producer($connection, 'test-stream', 1);

        $this->assertSame(0, $producer->getPendingConfirms());
        $producer->send('msg1');
        $this->assertSame(1, $producer->getPendingConfirms());
        $producer->send('msg2');
        $this->assertSame(2, $producer->getPendingConfirms());
    }

    public function testMaxPendingConfirmsZeroPreservesUnlimitedBehaviour(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        // Backpressure disabled (0 = unlimited), so readLoop() must never be
        // invoked to drain confirms, no matter how many sends pile up.
        $connection->expects($this->never())->method('readLoop');

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 0);

        for ($i = 0; $i < 50; $i++) {
            $producer->send('msg');
        }

        $this->assertSame(50, $producer->getPendingConfirms());
    }

    public function testSendDrainsConfirmsWhenMaxPendingConfirmsReached(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });

        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $readLoopCallCount = 0;
        $connection->expects($this->once())
            ->method('readLoop')
            ->willReturnCallback(function () use (&$registeredCallbacks, &$readLoopCallCount): int {
                $readLoopCallCount++;
                $this->assertNotNull($registeredCallbacks, 'registerPublisher callback must have been called');
                ($registeredCallbacks['onConfirm'])([0]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 2);

        // First two sends fill the window without draining.
        $producer->send('msg1');
        $producer->send('msg2');
        $this->assertSame(2, $producer->getPendingConfirms());

        // Third send hits the cap and must drain one confirm before publishing.
        $producer->send('msg3');

        $this->assertSame(1, $readLoopCallCount, 'readLoop() must be called exactly once to drain');
        $this->assertSame(2, $producer->getPendingConfirms());
    }

    public function testSendBatchNeverExceedsMaxPendingConfirms(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var callable|null $onConfirm */
        $onConfirm = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $confirm) use (&$onConfirm): void {
                $onConfirm = $confirm;
            });

        $inFlight = [];
        $maxObservedInFlight = 0;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$inFlight, &$maxObservedInFlight): void {
                if (!$request instanceof PublishRequestV1) {
                    return;
                }
                /** @var list<array{publishingId: int}> $messages */
                $messages = $request->toArray()['messages'];
                foreach ($messages as $message) {
                    $inFlight[] = $message['publishingId'];
                }
                $maxObservedInFlight = max($maxObservedInFlight, count($inFlight));
            });
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())
            ->method('readLoop')
            ->willReturnCallback(function () use (&$onConfirm, &$inFlight): int {
                if ($inFlight === [] || $onConfirm === null) {
                    return 0;
                }
                $onConfirm([array_shift($inFlight)]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 5);
        $producer->sendBatch(['a1', 'a2', 'a3']);
        $this->assertSame(3, $producer->getPendingConfirms());

        // Only two slots are free, so the next three-message batch must first
        // drain one confirm rather than growing the outstanding count to six.
        $producer->sendBatch(['b1', 'b2', 'b3']);

        $this->assertSame(5, $producer->getPendingConfirms());
        $this->assertSame(5, $maxObservedInFlight);
    }

    public function testSendBatchLargerThanMaxPendingConfirmsIsRejected(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->never())->method('readLoop');

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 5);
        $connection->expects($this->never())->method('sendMessage');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Batch size 6 exceeds maxPendingConfirms limit 5');
        $producer->sendBatch(['a', 'b', 'c', 'd', 'e', 'f']);
    }

    public function testSendBatchLargerThanMaxPendingConfirmsOnStaleProducerDoesNotRedeclare(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        $declareCalls = 0;
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$declareCalls): object {
                if ($request instanceof DeclarePublisherRequestV1) {
                    $declareCalls++;
                }
                if ($request instanceof QueryPublisherSequenceRequestV1) {
                    return \CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 1,
                        'sequence' => 0,
                    ]);
                }
                return new \stdClass();
            });

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 5);
        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );
        $this->assertTrue($producer->isStale());
        $declareCallsBeforeBatch = $declareCalls;

        $connection->expects($this->never())->method('sendMessage');
        $connection->expects($this->never())->method('readLoop');

        try {
            $producer->sendBatch(['a', 'b', 'c', 'd', 'e', 'f']);
            $this->fail('An oversized batch must throw InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Batch size 6 exceeds maxPendingConfirms limit 5', $e->getMessage());
        }

        $this->assertSame(
            $declareCallsBeforeBatch,
            $declareCalls,
            'An oversized batch must be rejected before ensureDeclared() re-declares the publisher'
        );
        $this->assertTrue($producer->isStale(), 'A rejected batch must leave the publisher stale');
    }

    public function testSendBatchDrainsConfirmsWhenMaxPendingConfirmsReached(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });

        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $connection->expects($this->once())
            ->method('readLoop')
            ->willReturnCallback(function () use (&$registeredCallbacks): int {
                $this->assertNotNull($registeredCallbacks, 'registerPublisher callback must have been called');
                ($registeredCallbacks['onConfirm'])([0, 1]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 2);

        $producer->sendBatch(['msg1', 'msg2']);
        $this->assertSame(2, $producer->getPendingConfirms());

        // This batch hits the cap and must drain before publishing again.
        $producer->sendBatch(['msg3']);

        $this->assertSame(1, $producer->getPendingConfirms());
    }

    public function testSendThrowsTimeoutExceptionWhenBackpressureNeverDrains(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        // readLoop() never invokes onConfirm, simulating a broker that never confirms.
        $connection->expects($this->atLeastOnce())->method('readLoop');

        $producer = new Producer($connection, 'test-stream', 1, maxPendingConfirms: 1);

        $producer->send('msg1');

        $this->expectException(TimeoutException::class);
        $this->expectExceptionMessage('Timed out waiting for pending confirms to drop below 1');

        $producer->send('msg2', 0.01);
    }

    public function testQuerySequenceReturnsSequenceForNamedProducer(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerPublisher');

        // Constructor and explicit querySequence() both use the same response.
        $connection->expects($this->exactly(3))
            ->method('request')
            ->willReturnCallback(function (object $request): object {
                if ($request instanceof QueryPublisherSequenceRequestV1) {
                    return QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 1,
                        'sequence' => 42,
                    ]);
                }
                return new \stdClass();
            });

        $producer = new Producer($connection, 'test-stream', 1, 'my-producer');

        $sequence = $producer->querySequence();
        $this->assertEquals(42, $sequence);
    }


    // ---------------------------------------------------------------------
    // A failed write must not leave pendingConfirms raised forever (#395).
    // ---------------------------------------------------------------------

    public function testFailedSendDoesNotLeavePendingConfirmsBehind(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request): void {
                if ($request instanceof PublishRequestV1) {
                    throw new ConnectionException('short write');
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);

        try {
            $producer->send('never-reaches-the-broker');
            $this->fail('The write failure must surface');
        } catch (ConnectionException) {
            // expected
        }

        $this->assertSame(0, $producer->getPendingConfirms(), 'A message the broker never saw is not pending');
        $this->assertNull($producer->getLastPublishingId(), 'No publishing id is consumed by a failed write');
        // Previously this blocked for the whole timeout and then threw, because
        // the counter had been raised before the write.
        $start = microtime(true);
        $producer->waitForConfirms(timeout: 1.0);
        $this->assertLessThan(0.5, microtime(true) - $start);
    }

    public function testFailedBatchSendDoesNotLeavePendingConfirmsBehind(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request): void {
                if ($request instanceof PublishRequestV1) {
                    throw new ConnectionException('short write');
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);

        try {
            $producer->sendBatch(['a', 'b', 'c']);
            $this->fail('The write failure must surface');
        } catch (ConnectionException) {
            // expected
        }

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertNull($producer->getLastPublishingId());
    }

    public function testSuccessfulSendStillCountsTowardsPendingConfirms(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('sendMessage');
        // Publish v2 was negotiated, so sendWithFilter() may carry a filter value.
        $connection->expects($this->any())->method('supportsCommandVersion')->willReturn(true);

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('one');
        $producer->sendBatch(['two', 'three']);
        $producer->sendWithFilter('four', 'f');

        $this->assertSame(4, $producer->getPendingConfirms());
        $this->assertSame(3, $producer->getLastPublishingId(), 'Publishing ids stay contiguous: 0..3');
    }

    /**
     * Publish-frame version selection from the negotiated command versions
     * (GitHub #381).
     */
    public function testSendWithFilterUsesV2WhenTheBrokerNegotiatedIt(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('supportsCommandVersion')->willReturn(true);

        $captured = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$captured): void {
                if ($request instanceof PublishRequestV2) {
                    $captured = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendWithFilter('hello', 'eu');

        $this->assertInstanceOf(PublishRequestV2::class, $captured);
    }

    public function testSendWithFilterUsesV1WhenTheFilterValueIsNullEvenIfV2IsNegotiated(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('supportsCommandVersion')->willReturn(true);

        $captured = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$captured): void {
                if ($request instanceof PublishRequestV1) {
                    $captured = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendWithFilter('hello', null);

        $this->assertInstanceOf(PublishRequestV1::class, $captured);
    }

    public function testSendWithFilterUsesV1WhenTheBrokerDidNotNegotiateV2(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('supportsCommandVersion')->willReturn(false);

        $captured = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$captured): void {
                if ($request instanceof PublishRequestV1) {
                    $captured = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->sendWithFilter('hello', null);

        $this->assertInstanceOf(PublishRequestV1::class, $captured);
    }

    public function testSendWithFilterRejectsANonNullFilterValueWhenV2IsNotNegotiated(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('supportsCommandVersion')->willReturn(false);

        $published = 0;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$published): void {
                if ($request instanceof PublishRequestV1 || $request instanceof PublishRequestV2) {
                    $published++;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);

        try {
            $producer->sendWithFilter('hello', 'eu');
            $this->fail('A filter value on a broker without Publish v2 must not be silently dropped');
        } catch (ProtocolException $e) {
            $this->assertStringContainsString('Publish v2', $e->getMessage());
        }

        // Nothing was written and no publishing id was consumed.
        $this->assertSame(0, $published);
        $this->assertNull($producer->getLastPublishingId());
    }

    public function testPlainSendStaysOnV1EvenWhenV2IsNegotiated(): void
    {
        // The protocol says to use v1 when there is no filter value.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('supportsCommandVersion')->willReturn(true);

        $captured = null;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$captured): void {
                if ($request instanceof PublishRequestV1) {
                    $captured = $request;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('hello');

        $this->assertInstanceOf(PublishRequestV1::class, $captured);
    }

    public function testCloseIsIdempotentAndReleasesThePublisherIdOnce(): void
    {
        $deletes = 0;
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$deletes): object {
                if ($request instanceof DeletePublisherRequestV1) {
                    $deletes++;
                }
                return new \stdClass();
            });

        $released = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            3,
            onClose: function (int $id) use (&$released): void {
                $released[] = $id;
            },
        );
        $producer->close();
        $producer->close();

        $this->assertSame(1, $deletes, 'DeletePublisher must be sent once, however often close() is called');
        $this->assertSame([3], $released, 'The id is released exactly once');
        $this->assertTrue($producer->isClosed());
    }

    public function testPublishMethodsThrowAfterCloseAndWriteNoFrame(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->never())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 3);
        $producer->close();

        foreach (
            [
            fn () => $producer->send('late'),
            fn () => $producer->sendWithFilter('late', 'filter'),
            fn () => $producer->sendBatch(['late']),
            fn () => $producer->sendBatch([]),
            fn () => $producer->sendBatchCompressed(['late']),
            fn () => $producer->sendBatchCompressed([]),
            ] as $publish
        ) {
            try {
                $publish();
                self::fail('Publishing on a closed producer must throw.');
            } catch (ClosedProducerException $exception) {
                self::assertStringContainsString('closed', $exception->getMessage());
            }
        }

        self::assertSame(0, $producer->getPendingConfirms());
    }

    public function testClosedProducerCannotPublishIntoANewProducerWithTheSameId(): void
    {
        [$connection] = $this->connectionCapturingHandlers();
        $sentFrames = 0;
        $connection->method('sendMessage')->willReturnCallback(
            function () use (&$sentFrames): void {
                $sentFrames++;
            }
        );

        $first = new Producer($connection, 'test-stream', 1);
        $first->close();
        $second = new Producer($connection, 'test-stream', 1);
        $second->send('ok');

        try {
            $first->send('late');
            self::fail('A closed producer must not publish under a reused publisher id.');
        } catch (ClosedProducerException) {
        }

        self::assertSame(1, $sentFrames, "Only the live producers frame may be written.");
        self::assertSame(0, $first->getPendingConfirms());
        self::assertSame(1, $second->getPendingConfirms());
    }
    public function testStalePublisherStillReleasesItsIdOnClose(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('sendMessage');
        $released = [];

        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onClose: function (int $id) use (&$released): void {
                $released[] = $id;
            },
        );
        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );
        $producer->close();

        $this->assertSame([1], $released, 'A stale publisher skips DeletePublisher but still frees its id');
    }

    /** @return StreamConnection&\PHPUnit\Framework\MockObject\MockObject */
    private function createProducerStreamConnectionMock(): StreamConnection
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')->willReturn(new \stdClass());

        return $connection;
    }

    /**
     * Producer wired to a mock connection that captures the per-stream
     * MetadataUpdate handler and the publisher confirm/error callbacks.
     *
     * @return array{
     *     0: StreamConnection&\PHPUnit\Framework\MockObject\MockObject,
     *     1: CapturedClosures,
     *     2: CapturedClosures,
     *     3: CapturedClosures,
     *     4: CapturedClosures
     * }
     */
    private function connectionCapturingHandlers(): array
    {
        $metadataHandlers = new CapturedClosures();
        $errorCallbacks = new CapturedClosures();
        $confirmCallbacks = new CapturedClosures();
        $connectionLostHandlers = new CapturedClosures();
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(function (string $stream, string $id, \Closure $h) use ($metadataHandlers): void {
                $this->assertSame('test-stream', $stream);
                $this->assertSame('publisher-1', $id);
                $metadataHandlers->add($h);
            });
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(
                function (
                    int $id,
                    \Closure $onConfirm,
                    \Closure $onError
                ) use (
                    $confirmCallbacks,
                    $errorCallbacks
                ): void {
                    $confirmCallbacks->add($onConfirm);
                    $errorCallbacks->add($onError);
                }
            );
        $connection->expects($this->any())
            ->method('registerConnectionLostHandler')
            ->willReturnCallback(function (int $id, \Closure $handler) use ($connectionLostHandlers): void {
                $connectionLostHandlers->add($handler);
            });
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request): object {
                if ($request instanceof QueryPublisherSequenceRequestV1) {
                    return \CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 1,
                        'sequence' => 0,
                    ]);
                }
                return new \stdClass();
            });
        return [$connection, $metadataHandlers, $errorCallbacks, $confirmCallbacks, $connectionLostHandlers];
    }

    public function testMetadataUpdateMarksProducerStaleAndNextSendRedeclares(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        /** @var CapturedObjects<object> $requests */
        $requests = new CapturedObjects();
        $declareCalls = 0;
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use ($requests, &$declareCalls): object {
                if ($request instanceof DeclarePublisherRequestV1 && ++$declareCalls > 1) {
                    $requests->add($request);
                }
                if ($request instanceof QueryPublisherSequenceRequestV1) {
                    return \CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 1,
                        'sequence' => 0,
                    ]);
                }
                return new \stdClass();
            });
        $published = 0;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$published): void {
                if ($request instanceof PublishRequestV1) {
                    $published++;
                }
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $this->assertSame(1, $metadataHandlers->count(), 'Producer must register a MetadataUpdate handler');
        $this->assertFalse($producer->isStale());

        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );
        $this->assertTrue($producer->isStale());
        $this->assertSame(0, $requests->count(), 'Re-declare must be lazy: nothing sent until the next publish');

        $producer->send('after');

        $this->assertFalse($producer->isStale());
        $this->assertSame(1, $producer->getRedeclareCount());
        $this->assertSame(1, $requests->count());
        $this->assertInstanceOf(DeclarePublisherRequestV1::class, $requests->at(0));
        $this->assertSame(1, $published);
    }

    public function testRedeclareAppliesTheMigrationSequenceFloor(): void
    {
        $metadataHandlers = new CapturedClosures();
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('registerConnectionLostHandler');
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $id, \Closure $handler) use ($metadataHandlers): void {
                    $metadataHandlers->add($handler);
                }
            );
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request): object {
                if ($request instanceof QueryPublisherSequenceRequestV1) {
                    return QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 1,
                        'sequence' => 0,
                    ]);
                }
                return new \stdClass();
            });
        $connection->expects($this->any())->method('sendMessage');

        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            'partition-producer',
            sequenceFloor: 41,
        );
        $producer->send('before');
        $this->assertSame(42, $producer->getLastPublishingId(), 'The constructor applies the floor');

        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );
        // The mock answers the plain-name query with 0 again, so only the floor
        // can keep the next id above it.
        $producer->send('after');

        $this->assertSame(1, $producer->getRedeclareCount());
        $this->assertSame(
            42,
            $producer->getLastPublishingId(),
            'The re-declare path applies the floor again when the plain sequence is 0'
        );
    }

    public function testMetadataUpdateReportsUnconfirmedMessagesAsFailed(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('sendMessage');

        /** @var CapturedObjects<ConfirmationStatus> $statuses */
        $statuses = new CapturedObjects();
        $onConfirm = function (ConfirmationStatus $s) use ($statuses): void {
            $statuses->add($s);
        };
        $producer = new Producer($connection, 'test-stream', 1, onConfirm: $onConfirm);
        $producer->send('a'); // publishingId 0
        $producer->send('b'); // publishingId 1
        $this->assertSame(2, $producer->getPendingConfirms());

        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        $this->assertSame(0, $producer->getPendingConfirms(), 'Lost messages must not count against back-pressure');
        $this->assertSame(2, $statuses->count());
        $this->assertFalse($statuses->at(0)->isConfirmed());
        $this->assertSame(0, $statuses->at(0)->getPublishingId());
        $this->assertSame(1, $statuses->at(1)->getPublishingId());
        $this->assertSame(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, $statuses->at(1)->getErrorCode());
        // waitForConfirms() has nothing left to wait for — no TimeoutException.
        $producer->waitForConfirms(0.01);
    }

    public function testPublishErrorPublisherNotExistMarksProducerStale(): void
    {
        [$connection, , $errorCallbacks] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('a');

        $errorCallbacks->at()([new PublishingError(0, ResponseCodeEnum::PUBLISHER_NOT_EXIST->value)]);

        $this->assertTrue($producer->isStale());
    }

    public function testRedeclareRetriesWhileStreamMissingThenGivesUpWithProtocolException(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        $attempts = 0;
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$attempts): object {
                if (!$request instanceof DeclarePublisherRequestV1 || $attempts++ === 0) {
                    return new \stdClass();
                }
                throw new ProtocolException('nope', responseCode: ResponseCodeEnum::STREAM_NOT_EXIST);
            });
        $connection->expects($this->any())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1, redeclareTimeout: 0.2);
        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        $start = microtime(true);
        try {
            $producer->send('x');
            $this->fail('Expected ProtocolException');
        } catch (ProtocolException $e) {
            $this->assertSame(ResponseCodeEnum::STREAM_NOT_EXIST, $e->getResponseCode());
            $this->assertStringContainsString('could not be re-declared', $e->getMessage());
        }
        $this->assertGreaterThan(1, $attempts, 'Should retry with back-off before giving up');
        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertTrue($producer->isStale(), 'Still stale: the next send() tries again');
    }

    public function testRedeclareDoesNotRetryNonRetryableErrors(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        $attempts = 0;
        $declarations = 0;
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function (object $request) use (&$attempts, &$declarations): object {
                if ($request instanceof DeclarePublisherRequestV1 && ++$declarations > 1) {
                    $attempts++;
                    throw new ProtocolException('denied', responseCode: ResponseCodeEnum::ACCESS_REFUSED);
                }
                return new \stdClass();
            });
        $connection->expects($this->any())->method('sendMessage');

        $producer = new Producer($connection, 'test-stream', 1, redeclareTimeout: 5.0);
        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        $this->expectException(ProtocolException::class);
        try {
            $producer->send('x');
        } finally {
            $this->assertSame(1, $attempts);
        }
    }

    public function testCloseOnStaleProducerSkipsDeletePublisher(): void
    {
        [$connection, $metadataHandlers] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $deletes = 0;
        $connection->expects($this->any())
            ->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$deletes): void {
                if ($request instanceof DeletePublisherRequestV1) {
                    $deletes++;
                }
            });
        $connection->expects($this->once())->method('unregisterPublisher')->with(1);
        $connection->expects($this->once())
            ->method('unregisterMetadataUpdateHandler')
            ->with('test-stream', 'publisher-1');

        $producer = new Producer($connection, 'test-stream', 1);
        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );
        $producer->close();

        $this->assertSame(0, $deletes, 'The broker already forgot the publisher');
    }

    public function testCloseDrainsInFlightConfirmsWhileCallbackIsStillRegistered(): void
    {
        // Regression guard for #474: close() used to unregister the confirm
        // callback before the DeletePublisher exchange, so PublishConfirm
        // frames for in-flight messages were dropped and pendingConfirms was
        // stuck at 1 forever.
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $readLoopCallCount = 0;
        $connection->expects($this->exactly(2))
            ->method('readLoop')
            ->willReturnCallback(function () use (&$registeredCallbacks, &$readLoopCallCount): int {
                $readLoopCallCount++;
                // The callback must still be registered while close() drains.
                $this->assertNotNull($registeredCallbacks, 'confirm callback must still be registered during close()');
                ($registeredCallbacks['onConfirm'])([$readLoopCallCount - 1]);
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('msg1');
        $producer->send('msg2');

        $producer->close();

        $this->assertSame(2, $readLoopCallCount, 'readLoop() must drain each in-flight confirm');
        $this->assertSame(0, $producer->getPendingConfirms(), 'pendingConfirms must reach 0 after close()');
    }

    public function testCloseReportsInFlightPublishesLostWhenTheDrainThrows(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $frameError = new DeserializationException('malformed PublishConfirm frame');
        $connection->expects($this->once())->method('readLoop')->willThrowException($frameError);

        /** @var ConfirmationStatus[] $results */
        $results = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$results): void {
                $results[] = $status;
            },
        );
        $producer->send('msg1');
        $producer->send('msg2');

        try {
            $producer->close();
            self::fail('close() must rethrow the drain exception.');
        } catch (DeserializationException $exception) {
            self::assertSame($frameError, $exception);
        }

        self::assertCount(2, $results);
        self::assertSame([0, 1], array_map(
            static fn (ConfirmationStatus $s): ?int => $s->getPublishingId(),
            $results
        ));
        foreach ($results as $status) {
            self::assertFalse($status->isConfirmed());
            self::assertSame(Producer::CLOSE_DRAIN_FAILED_ERROR_CODE, $status->getErrorCode());
        }
        self::assertSame(2, $producer->getLostConfirmCount());
        self::assertSame(0, $producer->getPendingConfirms());
    }

    public function testCloseReportsRemainingPublishesLostWhenTheConfirmCallbackThrowsDuringTheDrain(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $registeredCallbacks = null;
        $connection->expects($this->any())->method('registerPublisher')->willReturnCallback(
            function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            }
        );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->once())->method('readLoop')->willReturnCallback(
            function () use (&$registeredCallbacks): int {
                $this->assertNotNull($registeredCallbacks);
                ($registeredCallbacks['onConfirm'])([0]);
                return 1;
            }
        );

        /** @var ConfirmationStatus[] $results */
        $results = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$results): void {
                $results[] = $status;
                if ($status->isConfirmed()) {
                    throw new \RuntimeException('user callback failed');
                }
            },
        );
        $producer->send('msg1');
        $producer->send('msg2');

        try {
            $producer->close();
            self::fail('close() must rethrow the callback exception from the drain.');
        } catch (\RuntimeException $exception) {
            self::assertSame('user callback failed', $exception->getMessage());
        }

        self::assertCount(2, $results);
        self::assertTrue($results[0]->isConfirmed());
        self::assertFalse($results[1]->isConfirmed());
        self::assertSame(1, $results[1]->getPublishingId());
        self::assertSame(Producer::CLOSE_DRAIN_FAILED_ERROR_CODE, $results[1]->getErrorCode());
        self::assertSame(1, $producer->getLostConfirmCount());
        self::assertSame(0, $producer->getPendingConfirms());
    }
    public function testCloseConfirmsArrivingDuringDeletePublisherExchangeAreNotDropped(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });
        $connection->expects($this->any())->method('sendMessage');

        $unregisterOrder = [];
        $connection->expects($this->any())
            ->method('unregisterPublisher')
            ->willReturnCallback(function (int $id) use (&$unregisterOrder): void {
                $unregisterOrder[] = 'unregister';
            });
        // A confirm arrives interleaved with the correlated DeletePublisher response.
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function () use (&$registeredCallbacks, &$unregisterOrder): \stdClass {
                $this->assertNotContains(
                    'unregister',
                    $unregisterOrder,
                    'the callback must not be unregistered before the DeletePublisher response is read'
                );
                $this->assertNotNull(
                    $registeredCallbacks,
                    'confirm callback must be registered during the DeletePublisher exchange'
                );
                ($registeredCallbacks['onConfirm'])([0]);
                return new \stdClass();
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('msg1');

        $producer->close();

        $this->assertSame(0, $producer->getPendingConfirms(), 'the confirm that raced with close() must be counted');
    }

    public function testCloseReportsInFlightPublishesAsLostWhenDeletePublisherFails(): void
    {
        // GitHub #920: a failed DeletePublisher request skipped the drain and
        // the loss accounting, so in-flight publishes were dropped silently.
        $connection = $this->createProducerStreamConnectionMock();

        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->once())
            ->method('unregisterPublisher')
            ->with(1);
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function ($request): \stdClass {
                if ($request instanceof DeletePublisherRequestV1) {
                    throw new TimeoutException('Read timeout');
                }
                return new \stdClass();
            });
        // The broker never answers, so the drain must not run.
        $connection->expects($this->never())->method('readLoop');

        /** @var string[] $seen */
        $seen = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId() . ':' . ($status->isConfirmed() ? 'ok' : 'lost');
            },
            logger: $logger,
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        try {
            $producer->close();
            self::fail('The DeletePublisher exception must reach the caller.');
        } catch (TimeoutException $exception) {
            $this->assertSame('Read timeout', $exception->getMessage());
        }

        $this->assertSame(['0:lost', '1:lost', '2:lost'], $seen, 'every in-flight publish must get a result');
        $this->assertSame(0, $producer->getPendingConfirms(), 'no publish may stay pending after close()');
        $this->assertSame(3, $producer->getLostConfirmCount(), 'the failed publishes must be counted as lost');
        $warnings = $logger->warningMessages();
        $this->assertCount(1, $warnings, 'the lost publishes must be logged in one warning');
        $this->assertStringContainsString('lost 3 unconfirmed publish(es)', $warnings[0]);
        $this->assertStringContainsString('DeletePublisher failed in close(): Read timeout', $warnings[0]);
        $this->assertStringContainsString('test-stream', $warnings[0]);
        $this->assertTrue($producer->isClosed());
    }

    public function testCloseKeepsDeletePublisherExceptionWhenLostCallbackAlsoFails(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())
            ->method('request')
            ->willReturnCallback(function ($request): \stdClass {
                if ($request instanceof DeletePublisherRequestV1) {
                    throw new ConnectionException('socket write failed');
                }
                return new \stdClass();
            });

        $seen = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId();
                throw new \RuntimeException('user callback failed');
            },
            logger: $logger,
        );
        $producer->send('m0');
        $producer->send('m1');

        try {
            $producer->close();
            self::fail('The DeletePublisher exception must reach the caller, not the callback exception.');
        } catch (ConnectionException $exception) {
            $this->assertSame('socket write failed', $exception->getMessage());
        }

        $this->assertSame([0, 1], $seen, 'a throwing callback must not skip the other lost publishes');
        $this->assertSame(2, $producer->getLostConfirmCount());
        $errors = $logger->errorMessages();
        $this->assertCount(2, $errors, 'each failed callback must be logged');
    }

    public function testCloseUsesConfiguredConfirmDrainTimeout(): void
    {
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $capturedTimeout = null;
        $connection->expects($this->once())
            ->method('readLoop')
            ->willReturnCallback(function ($maxFrames, $timeout) use (&$capturedTimeout): int {
                $capturedTimeout = $timeout;
                usleep((int) ($timeout * 1_000_000) + 10_000);
                return 0;
            });

        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            closeConfirmDrainTimeout: 0.25,
        );
        $producer->send('msg1');

        $producer->close();

        $this->assertEqualsWithDelta(0.25, $capturedTimeout, 0.01);
        $this->assertSame(1, $producer->getLostConfirmCount());
    }

    public function testCloseConfirmDrainTimeoutMustNotBeNegative(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('closeConfirmDrainTimeout must be >= 0');

        new Producer($connection, 'test-stream', 1, closeConfirmDrainTimeout: -0.1);
    }

    public function testCloseGivesUpAfterDrainTimeoutWhenBrokerNeverConfirms(): void
    {
        // Review round 1 finding: the timeout path of the bounded drain was
        // untested — a broker that stops confirming must not hang close()
        // forever. GitHub #522 added the observability that turns the silent
        // loss into a warning log plus a counter.
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        // The broker never confirms: readLoop() simply times out each slot.
        $connection->expects($this->atLeastOnce())
            ->method('readLoop')
            ->willReturn(0);

        $logger = new RecordingLogger();
        $producer = new Producer($connection, 'test-stream', 1, logger: $logger);
        $producer->send('msg1');

        $this->assertSame(0, $producer->getLostConfirmCount(), 'nothing lost before close()');

        $start = microtime(true);
        $producer->close();
        $elapsed = microtime(true) - $start;

        $this->assertSame(1, $producer->getPendingConfirms(), 'the unconfirmed message stays pending');
        $this->assertLessThan(5.0, $elapsed, 'close() must not wait much longer than the default 2s drain timeout');

        // GitHub #522: the abandoned confirm is counted and logged.
        $this->assertSame(1, $producer->getLostConfirmCount(), 'the drained-out confirm must be recorded');
        $warnings = $logger->warningMessages();
        $this->assertCount(1, $warnings, 'the drain timeout must emit exactly one warning');
        $this->assertStringContainsString('drain timeout', $warnings[0]);
        $this->assertStringContainsString('unconfirmed', $warnings[0]);
        $this->assertStringContainsString('test-stream', $warnings[0]);
    }

    public function testCloseDrainTimeoutReportsEveryUnconfirmedPublishThroughOnConfirm(): void
    {
        // GitHub #989: the drain timeout counted and logged the stranded ids but
        // never called onConfirm, so an application that only listens to the
        // callback never learned that those publishes had no result.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        // The broker never answers: every readLoop() slot times out.
        $connection->expects($this->atLeastOnce())->method('readLoop')->willReturn(0);

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
            logger: $logger,
            closeConfirmDrainTimeout: 0.05,
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        $producer->close();

        $this->assertCount(3, $statuses, 'every stranded publish must get exactly one result');
        $seen = [];
        foreach ($statuses as $status) {
            $seen[] = $status->getPublishingId();
            $this->assertFalse($status->isConfirmed(), 'a stranded publish must be reported as failed');
            $this->assertSame(
                Producer::DRAIN_TIMEOUT_ERROR_CODE,
                $status->getErrorCode(),
                'the drain timeout needs its own client-side error code'
            );
        }
        $this->assertSame([0, 1, 2], $seen, 'each stranded id must be reported exactly once');
        $this->assertSame(3, $producer->getLostConfirmCount(), 'the stranded ids are counted once');
        $this->assertSame(
            3,
            $producer->getPendingConfirms(),
            'the stranded ids stay visible in getPendingConfirms() (#989)'
        );
        $this->assertCount(1, $logger->warningMessages(), 'the drain timeout still emits one warning');
    }

    public function testWaitForConfirmsAfterDrainTimeoutReturnsImmediatelyWithoutReportingTwice(): void
    {
        // GitHub #1101: the ids a close() drain timeout already reported stay in
        // pendingConfirms (#989) but can never be confirmed again (the publisher is
        // unregistered). waitForConfirms() must neither wait for them nor report
        // them a second time.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $readLoopCalls = 0;
        $connection->expects($this->any())->method('readLoop')->willReturnCallback(
            function () use (&$readLoopCalls): int {
                $readLoopCalls++;
                return 0;
            }
        );

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
            closeConfirmDrainTimeout: 0.05,
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);
        $producer->close();

        self::assertCount(3, $statuses);
        self::assertSame(3, $producer->getLostConfirmCount());
        $readLoopCallsAfterClose = $readLoopCalls;

        $producer->waitForConfirms(5.0);

        self::assertSame(
            $readLoopCallsAfterClose,
            $readLoopCalls,
            'waitForConfirms() must not wait for ids that can never arrive'
        );
        self::assertCount(3, $statuses, 'no id may be reported twice');
        self::assertSame(3, $producer->getLostConfirmCount(), 'the lost counter must not change');
        self::assertSame(3, $producer->getPendingConfirms(), 'the stranded ids stay visible (#989)');
    }

    public function testWaitForConfirmsAfterDrainTimeoutDoesNotReportTwiceWhenTheSocketIsLost(): void
    {
        // GitHub #1101: with the socket lost afterwards, the old code waited for
        // the stranded ids and then reported them again from the connection-loss
        // path with a different code. The ids are already reported, so nothing
        // may be reported or counted again.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->atLeastOnce())->method('readLoop')->willReturn(0);
        // Connected for close(), disconnected afterwards.
        $connection->method('isConnected')->willReturn(true, false);

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
            closeConfirmDrainTimeout: 0.05,
        );
        $producer->sendBatch(['m0', 'm1']);
        $producer->close();

        $producer->waitForConfirms(0.1);

        self::assertCount(2, $statuses, 'each id is reported exactly once');
        foreach ($statuses as $status) {
            self::assertSame(Producer::DRAIN_TIMEOUT_ERROR_CODE, $status->getErrorCode());
        }
        self::assertSame(2, $producer->getLostConfirmCount());
    }
    public function testCloseDrainTimeoutKeepsReportingAfterAThrowingCallback(): void
    {
        // #919: a throwing onConfirm must not skip the other ids. Unlike the
        // connection-loss paths, close() must not rethrow here, because the
        // drain timeout itself is not an error of the DeletePublisher exchange.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->atLeastOnce())->method('readLoop')->willReturn(0);

        /** @var list<int|null> $seen */
        $seen = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId();
                throw new \RuntimeException('user callback failed');
            },
            logger: $logger,
            closeConfirmDrainTimeout: 0.05,
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        $producer->close();

        $this->assertSame([0, 1, 2], $seen, 'a throwing callback must not skip the other stranded ids');
        $this->assertSame(3, $producer->getLostConfirmCount());
        $this->assertCount(3, $logger->errorMessages(), 'each failed callback must be logged');
    }

    public function testDrainTimeoutWarningContextIsBounded(): void
    {
        // F1 review round 1: in fire-and-forget mode (maxPendingConfirms: 0)
        // the pending set is unbounded, so the warning must log the count plus
        // only a bounded prefix of the stranded ids.
        $connection = $this->createProducerStreamConnectionMock();
        $connection->expects($this->any())->method('registerPublisher');
        $connection->expects($this->any())->method('registerMetadataUpdateHandler');
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->atLeastOnce())->method('readLoop')->willReturn(0);

        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            maxPendingConfirms: 0,
            logger: $logger,
        );

        $total = StreamConnection::MAX_LOGGED_PUBLISHING_IDS * 3;
        for ($i = 0; $i < $total; ++$i) {
            $producer->send('msg' . $i);
        }

        $producer->close();

        $this->assertSame($total, $producer->getLostConfirmCount());
        $contexts = $logger->warningContexts();
        $this->assertCount(1, $contexts);
        $this->assertSame($total, $contexts[0]['lostCount']);
        $ids = $contexts[0]['publishingIds'] ?? null;
        assert(is_array($ids));
        $this->assertCount(StreamConnection::MAX_LOGGED_PUBLISHING_IDS, $ids);
        $this->assertStringContainsString('only the first', $logger->warningMessages()[0]);
    }

    public function testDuplicateConfirmDoesNotLetWaitForConfirmsReturnEarly(): void
    {
        // Regression guard for #521: a duplicate confirm used to decrement the
        // bare pendingConfirms counter, so waitForConfirms() returned after a
        // single confirm frame even though another publish was still unconfirmed.
        $connection = $this->createProducerStreamConnectionMock();

        /** @var array{onConfirm: callable, onError: callable}|null $registeredCallbacks */
        $registeredCallbacks = null;
        $connection->expects($this->any())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $onConfirm, $onError) use (&$registeredCallbacks): void {
                $registeredCallbacks = ['onConfirm' => $onConfirm, 'onError' => $onError];
            });
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());

        $readLoopCallCount = 0;
        $connection->expects($this->exactly(2))
            ->method('readLoop')
            ->willReturnCallback(function () use (&$registeredCallbacks, &$readLoopCallCount): int {
                $readLoopCallCount++;
                $this->assertNotNull($registeredCallbacks, 'registerPublisher callback must have been called');
                if ($readLoopCallCount === 1) {
                    // Duplicate id 0 within one frame: only the first occurrence
                    // may retire the publish, the second must be ignored.
                    ($registeredCallbacks['onConfirm'])([0, 0]);
                } else {
                    ($registeredCallbacks['onConfirm'])([1]);
                }
                return 1;
            });

        $producer = new Producer($connection, 'test-stream', 1);
        $producer->send('msg1'); // publishingId 0
        $producer->send('msg2'); // publishingId 1

        $producer->waitForConfirms(timeout: 5);

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame(
            2,
            $readLoopCallCount,
            'waitForConfirms() must keep draining until the still-outstanding id 1 is confirmed'
        );
    }

    public function testRealConnectionLossFailsInflightPublishesWhileWaitingForConfirms(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$server, $client] = $pair;
        stream_set_blocking($client, false);

        $connection = new StreamConnection('127.0.0.1', 5552);
        (new \ReflectionProperty($connection, 'stream'))->setValue($connection, $client);
        (new \ReflectionProperty($connection, 'connected'))->setValue($connection, true);

        // DeclarePublisher response read synchronously by the Producer constructor.
        fwrite($server, pack('N', 10) . pack('nnNn', 0x8001, 1, 1, 0x0001));

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
            logger: $logger,
        );
        $producer->send('a');
        $producer->send('b');
        $producer->send('c');

        // Confirm publishing id 0, then close the peer before ids 1 and 2 resolve.
        fwrite($server, pack('N', 17) . pack('nnCNJ', 0x0003, 1, 1, 1, 0));
        fclose($server);

        try {
            $producer->waitForConfirms(2.0);
            $this->fail('waitForConfirms() must surface the lost connection');
        } catch (ConnectionException) {
            // Expected after the pending ids have been reported by the loss hook.
        }

        $confirmed = [];
        $failed = [];
        foreach ($statuses as $status) {
            if ($status->isConfirmed()) {
                $confirmed[] = $status->getPublishingId();
            } else {
                $failed[] = $status->getPublishingId();
                $this->assertSame(Producer::CONNECTION_LOST_ERROR_CODE, $status->getErrorCode());
            }
        }
        sort($failed);

        $this->assertSame([0], $confirmed);
        $this->assertSame([1, 2], $failed);
        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame(2, $producer->getLostConfirmCount());
        $this->assertCount(1, $logger->warningMessages());

        try {
            $producer->close();
        } catch (ConnectionException) {
            // DeletePublisher cannot be sent after the peer has closed.
        }

        $this->assertCount(3, $statuses, 'Closing after loss must not report ids twice');
    }

    /**
     * GitHub #979: over a real socket pair, a lost-publish callback that throws
     * must not hide the ConnectionException waitForConfirms() has to surface,
     * and the callback must still run for every lost id (GitHub #919).
     */
    public function testRealConnectionLossKeepsConnectionExceptionWhenLostCallbackThrows(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$server, $client] = $pair;
        stream_set_blocking($client, false);

        $connection = new StreamConnection('127.0.0.1', 5552);
        (new \ReflectionProperty($connection, 'stream'))->setValue($connection, $client);
        (new \ReflectionProperty($connection, 'connected'))->setValue($connection, true);

        // DeclarePublisher response read synchronously by the Producer constructor.
        fwrite($server, pack('N', 10) . pack('nnNn', 0x8001, 1, 1, 0x0001));

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
                throw new \RuntimeException('lost publish callback failed');
            },
            logger: $logger,
        );
        $producer->send('a');
        $producer->send('b');

        // The loss reaches readLoop() through the read path, which runs the
        // connection-lost handler; its exception must stay the callback's.
        fclose($server);

        try {
            $producer->waitForConfirms(2.0);
            self::fail('waitForConfirms() must surface the lost connection');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('connection closed by peer', $exception->getMessage());
            $previous = $exception->getPrevious();
            self::assertInstanceOf(\RuntimeException::class, $previous);
            self::assertSame('lost publish callback failed', $previous->getMessage());
        }

        self::assertCount(2, $statuses);
        foreach ($statuses as $status) {
            self::assertFalse($status->isConfirmed());
            self::assertSame(Producer::CONNECTION_LOST_ERROR_CODE, $status->getErrorCode());
        }
        self::assertSame(0, $producer->getPendingConfirms());
        self::assertSame(2, $producer->getLostConfirmCount());
        self::assertContains(
            'Lost publish callback failed',
            $logger->errorMessages(),
            'the callback exception must be logged'
        );

        try {
            $producer->close();
        } catch (ConnectionException) {
            // DeletePublisher cannot be sent after the peer has closed.
        }
    }

    public function testConnectionCloseNotifiesProducersAndRemovesOnlyTheirPendingIds(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$server, $client] = $pair;
        stream_set_blocking($client, false);

        $connection = new StreamConnection('127.0.0.1', 5552);
        (new \ReflectionProperty($connection, 'stream'))->setValue($connection, $client);
        (new \ReflectionProperty($connection, 'connected'))->setValue($connection, true);
        fwrite($server, pack('N', 10) . pack('nnNn', 0x8001, 1, 1, 0x0001));

        /** @var list<ConfirmationStatus> $statuses */
        $statuses = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: static function (ConfirmationStatus $status) use (&$statuses): void {
                $statuses[] = $status;
            },
        );
        $producer->send('unconfirmed');
        $connection->close();

        $this->assertFalse($connection->isConnected());
        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame(1, $producer->getLostConfirmCount());
        $this->assertCount(1, $statuses);
        $this->assertFalse($statuses[0]->isConfirmed());
        $this->assertSame(0, $statuses[0]->getPublishingId());

        fclose($server);
        try {
            $producer->close();
        } catch (ConnectionException) {
            // The connection has already been closed explicitly above.
        }
    }

    public function testConnectionLossReportsOnlyStillOutstandingIdsAndLogsBoundedSet(): void
    {
        [$connection, , , $confirmCallbacks, $connectionLostHandlers] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('sendMessage');

        /** @var CapturedObjects<ConfirmationStatus> $statuses */
        $statuses = new CapturedObjects();
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use ($statuses): void {
                $statuses->add($status);
            },
            logger: $logger,
        );

        for ($i = 0; $i < StreamConnection::MAX_LOGGED_PUBLISHING_IDS + 2; $i++) {
            $producer->send('message-' . $i);
        }
        $confirmCallbacks->at()([0]);
        $connectionLostHandlers->at()('peer closed connection');

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame(StreamConnection::MAX_LOGGED_PUBLISHING_IDS + 1, $producer->getLostConfirmCount());
        $this->assertCount(StreamConnection::MAX_LOGGED_PUBLISHING_IDS + 2, $statuses->all());
        $this->assertTrue($statuses->at(0)->isConfirmed());
        $this->assertFalse($statuses->at(1)->isConfirmed());
        $this->assertSame(Producer::CONNECTION_LOST_ERROR_CODE, $statuses->at(1)->getErrorCode());
        $this->assertSame(1, $statuses->at(1)->getPublishingId());
        $this->assertSame(StreamConnection::MAX_LOGGED_PUBLISHING_IDS + 1, $statuses->at(11)->getPublishingId());
        $this->assertSame(1, count($logger->warningMessages()));
        $warningContexts = $logger->warningContexts();
        $this->assertCount(1, $warningContexts);
        $this->assertArrayHasKey('publishingIds', $warningContexts[0]);
        $this->assertIsArray($warningContexts[0]['publishingIds']);
        $this->assertCount(
            StreamConnection::MAX_LOGGED_PUBLISHING_IDS,
            $warningContexts[0]['publishingIds']
        );
    }

    public function testMarkStaleReportsExactlyTheStillOutstandingIds(): void
    {
        // Regression guard for #521: markStale() synthesised the failed range
        // publishingId-pendingConfirms..publishingId-1. With out-of-order (or
        // duplicate) confirms that range reports already-confirmed ids as
        // failed and misses genuinely outstanding ones. It must report exactly
        // the ids still awaiting a confirm.
        [$connection, $metadataHandlers, , $confirmCallbacks] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('sendMessage');

        /** @var CapturedObjects<ConfirmationStatus> $statuses */
        $statuses = new CapturedObjects();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use ($statuses): void {
                $statuses->add($status);
            },
        );

        $producer->send('a'); // publishingId 0
        $producer->send('b'); // publishingId 1
        $producer->send('c'); // publishingId 2
        $producer->send('d'); // publishingId 3

        $confirm = $confirmCallbacks->at();
        $confirm([3]); // out-of-order confirm
        $confirm([0]); // another confirm
        $confirm([0]); // duplicate: must be ignored

        $this->assertSame(2, $producer->getPendingConfirms(), 'ids 1 and 2 are still outstanding');

        $metadataHandlers->at()(
            new MetadataUpdateResponseV1(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value, 'test-stream')
        );

        $confirmedIds = [];
        $failedIds = [];
        foreach ($statuses->all() as $status) {
            if ($status->isConfirmed()) {
                $confirmedIds[] = $status->getPublishingId();
            } else {
                $failedIds[] = $status->getPublishingId();
            }
        }
        sort($confirmedIds);
        sort($failedIds);

        $this->assertSame([0, 3], $confirmedIds, 'both real confirms reach the application, the duplicate only once');
        $this->assertSame([1, 2], $failedIds, 'markStale() must report exactly the still-outstanding ids as failed');
        $this->assertSame(0, $producer->getPendingConfirms());
    }

    public function testDuplicatePublishErrorIsReportedOnceAndLateErrorAfterConfirmIsIgnored(): void
    {
        // Regression guard for #521: the onError path retires ids through the
        // same per-id set as confirms. A duplicate PublishError must not report
        // the same id twice, and an error for an already-confirmed id must be
        // ignored (the application already saw that publish succeed).
        [$connection, , $errorCallbacks, $confirmCallbacks] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('sendMessage');

        /** @var CapturedObjects<ConfirmationStatus> $statuses */
        $statuses = new CapturedObjects();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use ($statuses): void {
                $statuses->add($status);
            },
        );

        $producer->send('a'); // publishingId 0
        $producer->send('b'); // publishingId 1

        $confirmCallbacks->at()([0]); // id 0 confirmed
        $errorCallbacks->at()([
            new PublishingError(1, ResponseCodeEnum::INTERNAL_ERROR->value),
            new PublishingError(1, ResponseCodeEnum::INTERNAL_ERROR->value), // duplicate
            new PublishingError(0, ResponseCodeEnum::INTERNAL_ERROR->value), // already confirmed
        ]);

        $this->assertSame(0, $producer->getPendingConfirms());
        $this->assertSame(2, $statuses->count(), 'each publish reported exactly once');
        $this->assertTrue($statuses->at(0)->isConfirmed());
        $this->assertSame(0, $statuses->at(0)->getPublishingId());
        $this->assertFalse($statuses->at(1)->isConfirmed());
        $this->assertSame(1, $statuses->at(1)->getPublishingId());
    }

    public function testBatchConfirmWithDuplicateIdRetiresEachIdOnce(): void
    {
        // Regression guard for #521: sendBatch() registers every id of the
        // batch; a confirm frame carrying a duplicate id must retire each id
        // exactly once and leave the genuinely unconfirmed ones outstanding.
        [$connection, , , $confirmCallbacks] = $this->connectionCapturingHandlers();
        $connection->expects($this->any())->method('request')->willReturn(new \stdClass());
        $connection->expects($this->any())->method('sendMessage');

        /** @var CapturedObjects<ConfirmationStatus> $statuses */
        $statuses = new CapturedObjects();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use ($statuses): void {
                $statuses->add($status);
            },
        );

        $producer->sendBatch(['a', 'b', 'c']); // publishingIds 0, 1, 2
        $this->assertSame(3, $producer->getPendingConfirms());

        $confirmCallbacks->at()([1, 2, 2]); // id 2 duplicated

        $this->assertSame(1, $producer->getPendingConfirms(), 'only id 0 stays outstanding');
        $confirmedIds = [];
        foreach ($statuses->all() as $status) {
            if ($status->isConfirmed()) {
                $confirmedIds[] = $status->getPublishingId();
            }
        }
        sort($confirmedIds);
        $this->assertSame([1, 2], $confirmedIds, 'each confirmed id reported exactly once');
    }

    public function testConfirmCallbackRunsForEveryIdWhenOneThrows(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var callable|null $onConfirm */
        $onConfirm = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $confirm) use (&$onConfirm): void {
                $onConfirm = $confirm;
            });
        $connection->expects($this->any())->method('sendMessage');

        /** @var int[] $seen */
        $seen = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId();
                if ($status->getPublishingId() === 0) {
                    throw new \RuntimeException('user callback failed on the first confirm');
                }
            },
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        $this->assertNotNull($onConfirm, 'registerPublisher callback must have been called');
        try {
            $onConfirm([0, 1, 2]);
            self::fail('The exception of the first callback must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('user callback failed on the first confirm', $exception->getMessage());
        }

        $this->assertSame([0, 1, 2], $seen, 'every confirmed id must reach the callback');
        $this->assertSame(0, $producer->getPendingConfirms());
    }

    public function testLostCallbackRunsForEveryIdAndWarnsWhenOneThrows(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var callable|null $connectionLost */
        $connectionLost = null;
        $connection->expects($this->once())
            ->method('registerConnectionLostHandler')
            ->willReturnCallback(function ($id, $handler) use (&$connectionLost): void {
                $connectionLost = $handler;
            });
        $connection->expects($this->any())->method('sendMessage');

        /** @var string[] $seen */
        $seen = [];
        $logger = new RecordingLogger();
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId() . ':' . ($status->isConfirmed() ? 'ok' : 'lost');
                if (!$status->isConfirmed() && $status->getPublishingId() === 0) {
                    throw new \RuntimeException('user callback failed on the first lost publish');
                }
            },
            logger: $logger,
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        $this->assertNotNull($connectionLost, 'registerConnectionLostHandler callback must have been called');
        try {
            $connectionLost('Connection was closed');
            self::fail('The exception of the first callback must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('user callback failed on the first lost publish', $exception->getMessage());
        }

        $this->assertSame(['0:lost', '1:lost', '2:lost'], $seen, 'every lost id must reach the callback');
        $this->assertSame(3, $producer->getLostConfirmCount());
        $this->assertCount(1, $logger->warningMessages(), 'the lost publishes must be logged');
    }

    public function testPublishErrorCallbackRunsForEveryIdAndMarksStaleWhenOneThrows(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var callable|null $onError */
        $onError = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $confirm, $error) use (&$onError): void {
                $onError = $error;
            });
        $connection->expects($this->any())->method('sendMessage');

        /** @var string[] $seen */
        $seen = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId() . ':' . $status->getErrorCode();
                if ($status->getPublishingId() === 0) {
                    throw new \RuntimeException('user callback failed on the first publish error');
                }
            },
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        $this->assertNotNull($onError, 'registerPublisher callback must have been called');
        $code = ResponseCodeEnum::PUBLISHER_NOT_EXIST->value;
        try {
            $onError([
                new PublishingError(0, $code),
                new PublishingError(1, $code),
                new PublishingError(2, $code),
            ]);
            self::fail('The exception of the first callback must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('user callback failed on the first publish error', $exception->getMessage());
        }

        $this->assertSame(["0:$code", "1:$code", "2:$code"], $seen, 'every failed id must reach the callback');
        $declaration = (new \ReflectionProperty($producer, 'declaration'))->getValue($producer);
        $this->assertInstanceOf(ProducerDeclaration::class, $declaration);
        $stale = new \ReflectionProperty($declaration, 'stale');
        $this->assertTrue(
            $stale->getValue($declaration),
            'a fatal error must mark the publisher stale before the rethrow'
        );
    }

    public function testFirstExceptionWinsWhenPublishErrorAndLostCallbacksBothThrow(): void
    {
        $connection = $this->createProducerStreamConnectionMock();

        /** @var callable|null $onError */
        $onError = null;
        $connection->expects($this->once())
            ->method('registerPublisher')
            ->willReturnCallback(function ($id, $confirm, $error) use (&$onError): void {
                $onError = $error;
            });
        $connection->expects($this->any())->method('sendMessage');

        /** @var string[] $seen */
        $seen = [];
        $producer = new Producer(
            $connection,
            'test-stream',
            1,
            onConfirm: function (ConfirmationStatus $status) use (&$seen): void {
                $seen[] = $status->getPublishingId() . ':' . $status->getErrorCode();
                if ($status->getPublishingId() === 0) {
                    throw new \RuntimeException('publish error callback failed');
                }
                if ($status->getPublishingId() === 1) {
                    throw new \LogicException('lost publish callback failed');
                }
            },
        );
        $producer->sendBatch(['m0', 'm1', 'm2']);

        $this->assertNotNull($onError, 'registerPublisher callback must have been called');
        $code = ResponseCodeEnum::PUBLISHER_NOT_EXIST->value;
        try {
            // Only id 0 is in the frame. Ids 1 and 2 are still pending, so
            // markStale() reports them as lost after the publish error.
            $onError([new PublishingError(0, $code)]);
            self::fail('The exception of the publish error callback must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('publish error callback failed', $exception->getMessage());
        }

        $this->assertSame(["0:$code", "1:$code", "2:$code"], $seen, 'every id must reach the callback');
        $declaration = (new \ReflectionProperty($producer, 'declaration'))->getValue($producer);
        $this->assertInstanceOf(ProducerDeclaration::class, $declaration);
        $stale = new \ReflectionProperty($declaration, 'stale');
        $this->assertTrue(
            $stale->getValue($declaration),
            'a fatal error must mark the publisher stale before the rethrow'
        );
    }
}

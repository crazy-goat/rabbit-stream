<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Client\Routing\RoutingStrategy;
use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Internal\ConsumerSubscription;
use CrazyGoat\RabbitStream\Internal\HandshakeNegotiation;
use CrazyGoat\RabbitStream\Request\CloseRequestV1;
use CrazyGoat\RabbitStream\Request\CreateRequestV1;
use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\DeletePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\DeleteStreamRequestV1;
use CrazyGoat\RabbitStream\Request\MetadataRequestV1;
use CrazyGoat\RabbitStream\Request\OpenRequestV1;
use CrazyGoat\RabbitStream\Request\PartitionsRequestV1;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\QueryPublisherSequenceRequestV1;
use CrazyGoat\RabbitStream\Request\ResolveOffsetSpecRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Request\UnsubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\CloseResponseV1;
use CrazyGoat\RabbitStream\Response\CreateResponseV1;
use CrazyGoat\RabbitStream\Response\DeclarePublisherResponseV1;
use CrazyGoat\RabbitStream\Response\DeleteStreamResponseV1;
use CrazyGoat\RabbitStream\Response\MetadataResponseV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Response\PartitionsResponseV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;
use CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1;
use CrazyGoat\RabbitStream\Response\ResolveOffsetSpecResponseV1;
use CrazyGoat\RabbitStream\Response\SaslAuthenticateResponseV1;
use CrazyGoat\RabbitStream\Response\SaslHandshakeResponseV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Util\RecordingLogger;
use CrazyGoat\RabbitStream\VO\Broker;
use CrazyGoat\RabbitStream\VO\CommandVersion;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\Statistic;
use CrazyGoat\RabbitStream\VO\StreamMetadata;
use InvalidArgumentException as NativeInvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;

class ConnectionTest extends TestCase
{
    public function testCreateAcceptsSaslChallengeResponse(): void
    {
        $authResponse = SaslAuthenticateResponseV1::fromStreamBuffer(new ReadBuffer(
            pack('n', 0x8013)
                . pack('n', 1)
                . pack('N', 1)
                . pack('n', ResponseCodeEnum::SASL_CHALLENGE->value)
                . pack('n', 0)
        ));
        $this->assertNotNull($authResponse);

        $responses = [
            new PeerPropertiesResponseV1(),
            new SaslHandshakeResponseV1(['PLAIN']),
            $authResponse,
            new TuneRequestV1(),
            new OpenResponseV1(),
            new CloseResponseV1(),
        ];
        $responseIndex = 0;
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$responseIndex, $responses): object {
                return $responses[$responseIndex++];
            });

        $sentRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$sentRequests): void {
                $sentRequests[] = $request;
            });
        $streamConnection->method('close');

        $connection = Connection::create(streamConnection: $streamConnection);

        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(OpenRequestV1::class, $sentRequests[4]);
        $connection->close();
    }

    public function testCreateStreamSendsCorrectRequest(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $callCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$callCount): CreateResponseV1|CloseResponseV1 {
                $callCount++;
                if ($callCount === 1) {
                    return new CreateResponseV1();
                }
                return new CloseResponseV1();
            });

        // Allow destructor to call close()
        $streamConnection->method('close');

        // Create Connection using reflection to inject mock
        $connection = $this->createConnectionWithMock($streamConnection);

        $connection->createStream('test-stream');

        // Verify the first request was CreateRequestV1
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(CreateRequestV1::class, $capturedRequests[0]);
        $this->assertEquals('test-stream', $capturedRequests[0]->toArray()['stream']);
    }

    public function testCloseSendsCloseRequestBeforeClosingSocket(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());

        $closeCalled = false;
        $streamConnection->method('close')
            ->willReturnCallback(function () use (&$closeCalled): void {
                $closeCalled = true;
            });

        $connection = $this->createConnectionWithMock($streamConnection);

        $connection->close();

        // Verify CloseRequestV1 was sent
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(CloseRequestV1::class, $capturedRequests[0]);
        $this->assertTrue($closeCalled, 'close() should have been called on StreamConnection');
    }

    public function testCloseKeepsCloseExchangeExceptionWhenSocketCloseThrows(): void
    {
        // GitHub #1115: a throwing connection-lost handler inside the socket
        // close in the finally block must not replace the Close exchange
        // exception, only be logged (#979 rule).
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willThrowException(new ProtocolException('close refused'));
        $streamConnection->method('close')
            ->willThrowException(new RuntimeException('handler exploded'));

        $logger = new RecordingLogger();
        $connection = $this->createConnectionWithMock($streamConnection, logger: $logger);

        try {
            $connection->close();
            $this->fail('Expected the Close exchange ProtocolException to reach the caller');
        } catch (ProtocolException $exception) {
            $this->assertSame('close refused', $exception->getMessage());
        }

        $this->assertCount(1, $logger->warningMessages());
        $this->assertStringContainsString(
            'Failed to close the underlying stream connection during connection close',
            $logger->warningMessages()[0]
        );
    }

    public function testCloseLogsSocketCloseFailureWhenExchangeSucceeds(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close')
            ->willThrowException(new RuntimeException('handler exploded'));

        $logger = new RecordingLogger();
        $connection = $this->createConnectionWithMock($streamConnection, logger: $logger);

        $connection->close();

        $this->assertCount(1, $logger->warningMessages());
    }

    public function testStreamExistsReturnsTrueWhenStreamExists(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $metadata = new MetadataResponseV1(
            brokers: [new Broker(1, 'localhost', 5552)],
            streamMetadata: [new StreamMetadata('existing-stream', 0x01, 1, [])]
        );

        $callCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$callCount, $metadata): MetadataResponseV1|CloseResponseV1 {
                $callCount++;
                if ($callCount === 1) {
                    return $metadata;
                }
                return new CloseResponseV1();
            });

        // Allow destructor to call close()
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->assertTrue($connection->streamExists('existing-stream'));

        // Verify the first request was MetadataRequestV1
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(MetadataRequestV1::class, $capturedRequests[0]);
        $this->assertEquals(['existing-stream'], $capturedRequests[0]->toArray()['streams']);
    }

    public function testStreamExistsReturnsFalseWhenStreamDoesNotExist(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $metadata = new MetadataResponseV1(
            brokers: [],
            streamMetadata: [new StreamMetadata('non-existing-stream', 0x02, 0, [])] // 0x02 = STREAM_NOT_EXIST
        );

        $callCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$callCount, $metadata): MetadataResponseV1|CloseResponseV1 {
                $callCount++;
                if ($callCount === 1) {
                    return $metadata;
                }
                return new CloseResponseV1();
            });

        // Allow destructor to call close()
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->assertFalse($connection->streamExists('non-existing-stream'));

        // Verify the first request was MetadataRequestV1
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(MetadataRequestV1::class, $capturedRequests[0]);
        $this->assertEquals(['non-existing-stream'], $capturedRequests[0]->toArray()['streams']);
    }

    /** @return iterable<string, array{ResponseCodeEnum, bool}> */
    public static function streamCodeProvider(): iterable
    {
        yield 'OK' => [ResponseCodeEnum::OK, true];
        yield 'STREAM_NOT_EXIST' => [ResponseCodeEnum::STREAM_NOT_EXIST, false];
        yield 'STREAM_NOT_AVAILABLE' => [ResponseCodeEnum::STREAM_NOT_AVAILABLE, false];
        yield 'ACCESS_REFUSED' => [ResponseCodeEnum::ACCESS_REFUSED, false];
    }

    #[DataProvider('streamCodeProvider')]
    public function testStreamStatusReturnsTheCodeAndStreamExistsOnlyTrueForOk(
        ResponseCodeEnum $code,
        bool $exists
    ): void {
        $connection = $this->createConnectionWithStreamMetadata(new StreamMetadata('orders', $code->value, 0, []));

        $this->assertSame($code, $connection->streamStatus('orders'));
        $this->assertSame($exists, $connection->streamExists('orders'));
    }

    public function testStreamStatusThrowsWhenTheReplyHasNoEntryForTheStream(): void
    {
        $connection = $this->createConnectionWithStreamMetadata(new StreamMetadata('other', 0x01, 1, []));

        $this->assertFalse($connection->streamExists('orders'));

        try {
            $connection->streamStatus('orders');
            $this->fail('Expected ProtocolException');
        } catch (ProtocolException $e) {
            $this->assertSame('Metadata response has no entry for stream "orders"', $e->getMessage());
            $this->assertNull($e->getResponseCode());
        }
    }

    public function testStreamStatusThrowsOnAnUnknownCode(): void
    {
        $connection = $this->createConnectionWithStreamMetadata(new StreamMetadata('orders', 0x7f, 0, []));

        $this->assertFalse($connection->streamExists('orders'));

        try {
            $connection->streamStatus('orders');
            $this->fail('Expected ProtocolException');
        } catch (ProtocolException $e) {
            $this->assertSame(
                'Unexpected response code for stream "orders": 0x007f (unknown)',
                $e->getMessage()
            );
            $this->assertNull($e->getResponseCode());
        }
    }

    /** A connection whose first two replies are a Metadata response with the given entry. */
    private function createConnectionWithStreamMetadata(StreamMetadata $entry): Connection
    {
        $streamConnection = $this->createMockStreamConnection();
        $metadata = new MetadataResponseV1([], [$entry]);
        $streamConnection->method('readMessage')
            ->willReturnOnConsecutiveCalls($metadata, $metadata, new CloseResponseV1());

        return $this->createConnectionWithMock($streamConnection);
    }

    public function testDeleteStreamSendsCorrectRequest(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $callCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$callCount): DeleteStreamResponseV1|CloseResponseV1 {
                $callCount++;
                if ($callCount === 1) {
                    return new DeleteStreamResponseV1();
                }
                return new CloseResponseV1();
            });

        // Allow destructor to call close()
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $connection->deleteStream('stream-to-delete');

        // Verify the first request was DeleteStreamRequestV1
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(DeleteStreamRequestV1::class, $capturedRequests[0]);
        $this->assertEquals('stream-to-delete', $capturedRequests[0]->toArray()['stream']);
    }

    public function testDestructorCallsCloseWhenNotAlreadyClosed(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $closeCalled = false;
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$closeCalled): void {
                if ($request instanceof CloseRequestV1) {
                    $closeCalled = true;
                }
            });

        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        // Trigger destructor by unsetting the connection
        unset($connection);

        // Verify close was called during destruction
        $this->assertTrue($closeCalled, 'Destructor should call close()');
    }

    public function testDestructorIsSafeWhenSocketIsBroken(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('sendMessage')
            ->willReturnCallback(function (): void {
                throw new RuntimeException('Socket is broken');
            });

        $streamConnection->method('readMessage')
            ->willReturnCallback(function (): void {
                throw new RuntimeException('Socket is broken');
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        // This should not throw - destructor catches all throwables
        unset($connection);

        // Test passes if we reach here without exception
        $this->addToAssertionCount(1);
    }

    public function testDestructorIsIdempotentWhenCloseAlreadyCalled(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $sendMessageCallCount = 0;
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$sendMessageCallCount): void {
                if ($request instanceof CloseRequestV1) {
                    $sendMessageCallCount++;
                }
            });

        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        // Explicitly close the connection
        $connection->close();

        // Verify close was called once
        $this->assertEquals(1, $sendMessageCallCount, 'close() should send CloseRequestV1 once');

        // Trigger destructor - should not send another close request
        unset($connection);

        // Verify close was still only called once (idempotent)
        $this->assertEquals(1, $sendMessageCallCount, 'Destructor should not send CloseRequestV1 again');
    }

    public function testDestructorLogsErrorWhenCloseFails(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        // Mock logger that expects error() to be called
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                $this->equalTo('Failed to close connection in destructor'),
                $this->callback(fn(array $context): bool => isset($context['exception'])
                    && $context['exception'] instanceof Throwable)
            );

        $streamConnection->method('sendMessage')
            ->willReturnCallback(function (): void {
                throw new RuntimeException('Socket is broken');
            });

        $streamConnection->method('readMessage')
            ->willReturnCallback(function (): void {
                throw new RuntimeException('Socket is broken');
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection, $logger);

        // Trigger destructor - should catch exception and log error
        unset($connection);
    }

    public function testStreamConnectionDestructorCallsClose(): void
    {
        // Create a real StreamConnection to test actual destructor behavior
        // We can't mock this effectively since PHPUnit doesn't track destructor calls
        $streamConnection = new StreamConnection('127.0.0.1', 5552);

        // Verify initial state
        $this->assertFalse($streamConnection->isConnected());

        // Trigger destructor by unsetting
        unset($streamConnection);

        // Test passes if no errors occur during destruction
        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider negotiatedMaxValueProvider
     */
    public function testNegotiatedMaxValue(int $clientValue, int $serverValue, int $expected): void
    {
        $this->assertSame($expected, $this->invokeNegotiatedMaxValue($clientValue, $serverValue));
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function negotiatedMaxValueProvider(): array
    {
        return [
            'BOTH_ZERO'                => [0, 0, 0],
            'CLIENT_ZERO_SERVER_1M'    => [0, 1048576, 1048576],
            'CLIENT_1M_SERVER_ZERO'    => [1048576, 0, 1048576],
            'CLIENT_512K_SERVER_1M'    => [524288, 1048576, 524288],
            'CLIENT_1M_SERVER_512K'    => [1048576, 524288, 524288],
            'BOTH_EQUAL_60'            => [60, 60, 60],
        ];
    }

    public function testCloseClosesAllTrackedProducers(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $producer1 = $this->createMock(Producer::class);
        $producer1->expects($this->once())->method('close');

        $producer2 = $this->createMock(Producer::class);
        $producer2->expects($this->once())->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);
        $this->injectProducers($connection, [0 => $producer1, 1 => $producer2]);

        $connection->close();
    }

    public function testCloseClosesAllTrackedConsumers(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $consumer1 = $this->createMock(Consumer::class);
        $consumer1->expects($this->once())->method('close');

        $consumer2 = $this->createMock(Consumer::class);
        $consumer2->expects($this->once())->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);
        $this->injectConsumers($connection, [0 => $consumer1, 1 => $consumer2]);

        $connection->close();
    }

    public function testCloseClosesConsumersBeforeProducers(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $order = [];

        $consumer = $this->createMock(Consumer::class);
        $consumer->expects($this->once())->method('close')
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'consumer';
            });

        $producer = $this->createMock(Producer::class);
        $producer->expects($this->once())->method('close')
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'producer';
            });

        $connection = $this->createConnectionWithMock($streamConnection);
        $this->injectConsumers($connection, [0 => $consumer]);
        $this->injectProducers($connection, [0 => $producer]);

        $connection->close();

        $this->assertSame(['consumer', 'producer'], $order);
    }

    public function testCloseContinuesWhenProducerCloseThrows(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $producer1 = $this->createMock(Producer::class);
        $producer1->method('close')
            ->willThrowException(new RuntimeException('Producer close failed'));

        $producer2 = $this->createMock(Producer::class);
        $producer2->expects($this->once())->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);
        $this->injectProducers($connection, [0 => $producer1, 1 => $producer2]);

        $connection->close();
    }

    public function testCloseContinuesWhenConsumerCloseThrows(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $consumer1 = $this->createMock(Consumer::class);
        $consumer1->method('close')
            ->willThrowException(new RuntimeException('Consumer close failed'));

        $consumer2 = $this->createMock(Consumer::class);
        $consumer2->expects($this->once())->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);
        $this->injectConsumers($connection, [0 => $consumer1, 1 => $consumer2]);

        $connection->close();
    }

    public function testCloseLogsWarningWhenProducerCloseThrows(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->equalTo('Failed to close producer during connection close'),
                $this->callback(fn(array $context): bool => isset($context['publisherId'], $context['exception'])
                    && $context['publisherId'] === 0
                    && $context['exception'] instanceof Throwable)
            );

        $producer = $this->createMock(Producer::class);
        $producer->method('close')
            ->willThrowException(new RuntimeException('Producer close failed'));

        $connection = $this->createConnectionWithMock($streamConnection, $logger);
        $this->injectProducers($connection, [0 => $producer]);

        $connection->close();
    }

    public function testCloseLogsWarningWhenConsumerCloseThrows(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->equalTo('Failed to close consumer during connection close'),
                $this->callback(fn(array $context): bool => isset($context['subscriptionId'], $context['exception'])
                    && $context['subscriptionId'] === 0
                    && $context['exception'] instanceof Throwable)
            );

        $consumer = $this->createMock(Consumer::class);
        $consumer->method('close')
            ->willThrowException(new RuntimeException('Consumer close failed'));

        $connection = $this->createConnectionWithMock($streamConnection, $logger);
        $this->injectConsumers($connection, [0 => $consumer]);

        $connection->close();
    }

    public function testMultipleCloseCallsAreIdempotent(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('close');

        $producer = $this->createMock(Producer::class);
        $producer->expects($this->once())->method('close');

        $consumer = $this->createMock(Consumer::class);
        $consumer->expects($this->once())->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);
        $this->injectProducers($connection, [0 => $producer]);
        $this->injectConsumers($connection, [0 => $consumer]);

        $connection->close();
        $connection->close();
    }

    public function testGetStreamStatsReturnsKeyValueArray(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $statsResponse = new StreamStatsResponseV1([
            new Statistic('publishers', 5),
            new Statistic('consumers', 3),
            new Statistic('messages', 1000),
        ]);

        $callCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$callCount, $statsResponse): StreamStatsResponseV1|CloseResponseV1 {
                $callCount++;
                if ($callCount === 1) {
                    return $statsResponse;
                }
                return new CloseResponseV1();
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $result = $connection->getStreamStats('test-stream');

        $this->assertEquals(['publishers' => 5, 'consumers' => 3, 'messages' => 1000], $result);
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(StreamStatsRequestV1::class, $capturedRequests[0]);
        $this->assertEquals('test-stream', $capturedRequests[0]->toArray()['stream']);
    }

    public function testGetStreamStatsThrowsOnWrongResponseType(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CreateResponseV1 => new CreateResponseV1());

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->expectException(UnexpectedResponseException::class);
        $this->expectExceptionMessage('Expected CrazyGoat\RabbitStream\Response\StreamStatsResponseV1');

        $connection->getStreamStats('test-stream');
    }

    public function testGetMetadataReturnsMetadataResponse(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $metadata = new MetadataResponseV1(
            brokers: [new Broker(1, 'localhost', 5552)],
            streamMetadata: [new StreamMetadata('stream1', 0x01, 1, [])]
        );

        $callCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$callCount, $metadata): MetadataResponseV1|CloseResponseV1 {
                $callCount++;
                if ($callCount === 1) {
                    return $metadata;
                }
                return new CloseResponseV1();
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $result = $connection->getMetadata(['stream1', 'stream2']);

        $this->assertInstanceOf(MetadataResponseV1::class, $result);
        $this->assertEquals(['stream1', 'stream2'], $capturedRequests[0]->toArray()['streams']);
    }

    public function testGetMetadataThrowsOnWrongResponseType(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CreateResponseV1 => new CreateResponseV1());

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->expectException(UnexpectedResponseException::class);
        $this->expectExceptionMessage('Expected CrazyGoat\RabbitStream\Response\MetadataResponseV1');

        $connection->getMetadata(['stream1']);
    }

    public function testQueryOffsetReturnsOffsetInteger(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $offsetResponse = QueryOffsetResponseV1::fromArray([
            'correlationId' => 1,
            'offset' => 12345,
        ]);

        $callCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$callCount, $offsetResponse): QueryOffsetResponseV1|CloseResponseV1 {
                $callCount++;
                if ($callCount === 1) {
                    return $offsetResponse;
                }
                return new CloseResponseV1();
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $result = $connection->queryOffset('my-reference', 'test-stream');

        $this->assertEquals(12345, $result);
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(QueryOffsetRequestV1::class, $capturedRequests[0]);
        $this->assertEquals('my-reference', $capturedRequests[0]->toArray()['reference']);
        $this->assertEquals('test-stream', $capturedRequests[0]->toArray()['stream']);
    }

    public function testQueryOffsetReturnsNullForNoOffset(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('sendMessage');

        $noOffsetResponse = QueryOffsetResponseV1::fromArray([
            'correlationId' => 1,
            'offset' => null,
        ]);

        $streamConnection->method('readMessage')->willReturn($noOffsetResponse);

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->assertNull($connection->queryOffset('my-reference', 'test-stream'));
    }

    public function testQueryOffsetThrowsOnWrongResponseType(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CreateResponseV1 => new CreateResponseV1());

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->expectException(UnexpectedResponseException::class);
        $this->expectExceptionMessage('Expected CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1');

        $connection->queryOffset('ref', 'stream');
    }

    public function testResolveOffsetSpecSendsRequestAndReturnsOffset(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $response = ResolveOffsetSpecResponseV1::fromArray([
            'correlationId' => 7,
            'offset' => 4242,
        ]);
        $streamConnection->method('readMessage')->willReturn($response);
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $result = $connection->resolveOffsetSpec('test-stream', OffsetSpec::last());

        $this->assertSame(4242, $result);
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(ResolveOffsetSpecRequestV1::class, $capturedRequests[0]);
        $this->assertSame('test-stream', $capturedRequests[0]->toArray()['stream']);
        $this->assertSame(OffsetSpec::last()->toArray(), $capturedRequests[0]->toArray()['offsetSpec']);
        $this->assertSame([], $capturedRequests[0]->toArray()['properties']);
    }

    public function testResolveOffsetSpecPassesPropertiesToTheRequest(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $response = ResolveOffsetSpecResponseV1::fromArray([
            'correlationId' => 8,
            'offset' => 100,
        ]);
        $streamConnection->method('readMessage')->willReturn($response);
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $properties = ['filter.0' => 'important', 'match-unfiltered' => 'true'];
        $result = $connection->resolveOffsetSpec(
            'test-stream',
            OffsetSpec::timestamp(1_700_000_000_000),
            $properties
        );

        $this->assertSame(100, $result);
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(ResolveOffsetSpecRequestV1::class, $capturedRequests[0]);
        $this->assertSame($properties, $capturedRequests[0]->toArray()['properties']);
    }

    public function testResolveOffsetSpecRejectsABrokerThatReportedNoSupport(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('getCommandVersions')->willReturn([
            KeyEnum::PUBLISH->value => new CommandVersion(KeyEnum::PUBLISH->value, 1, 2),
        ]);

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        try {
            $this->expectException(ProtocolException::class);
            $this->expectExceptionMessage('The broker does not support ResolveOffsetSpec');

            $connection->resolveOffsetSpec('test-stream', OffsetSpec::first());
        } finally {
            $this->assertSame([], $capturedRequests, 'No frame may be written to an old broker');
        }
    }

    public function testResolveOffsetSpecSendsWhenTheBrokerReportsV1Support(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('getCommandVersions')->willReturn([
            KeyEnum::RESOLVE_OFFSET_SPEC->value => new CommandVersion(
                KeyEnum::RESOLVE_OFFSET_SPEC->value,
                1,
                1
            ),
        ]);

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });
        $streamConnection->method('readMessage')->willReturn(
            ResolveOffsetSpecResponseV1::fromArray(['correlationId' => 10, 'offset' => 77])
        );
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->assertSame(77, $connection->resolveOffsetSpec('test-stream', OffsetSpec::last()));
        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(ResolveOffsetSpecRequestV1::class, $capturedRequests[0]);
    }

    public function testResolveOffsetSpecRejectsABrokerThatReportsNoV1Range(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('getCommandVersions')->willReturn([
            KeyEnum::RESOLVE_OFFSET_SPEC->value => new CommandVersion(
                KeyEnum::RESOLVE_OFFSET_SPEC->value,
                2,
                3
            ),
        ]);

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        try {
            $this->expectException(ProtocolException::class);
            $this->expectExceptionMessage('The broker does not support ResolveOffsetSpec v1');

            $connection->resolveOffsetSpec('test-stream', OffsetSpec::first());
        } finally {
            $this->assertSame([], $capturedRequests, 'No v1 frame may be written');
        }
    }

    public function testResolveOffsetSpecSendsWhenNegotiationReportedNothing(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('getCommandVersions')->willReturn([]);

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });
        $streamConnection->method('readMessage')->willReturn(
            ResolveOffsetSpecResponseV1::fromArray(['correlationId' => 9, 'offset' => 5])
        );
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->assertSame(5, $connection->resolveOffsetSpec('test-stream', OffsetSpec::first()));
        $this->assertInstanceOf(ResolveOffsetSpecRequestV1::class, $capturedRequests[0]);
    }

    public function testResolveOffsetSpecThrowsOnWrongResponseType(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CreateResponseV1 => new CreateResponseV1());

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $this->expectException(UnexpectedResponseException::class);
        $this->expectExceptionMessage(
            'Expected CrazyGoat\RabbitStream\Response\ResolveOffsetSpecResponseV1'
        );

        $connection->resolveOffsetSpec('test-stream', OffsetSpec::first());
    }

    public function testStoreOffsetSendsCorrectRequest(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedRequests = [];
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function ($request) use (&$capturedRequests): void {
                $capturedRequests[] = $request;
            });

        $readMessageCallCount = 0;
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$readMessageCallCount): CloseResponseV1 {
                $readMessageCallCount++;
                return new CloseResponseV1();
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $connection->storeOffset('my-reference', 'test-stream', 999);

        $this->assertGreaterThanOrEqual(1, count($capturedRequests));
        $this->assertInstanceOf(StoreOffsetRequestV1::class, $capturedRequests[0]);
        $this->assertEquals('my-reference', $capturedRequests[0]->toArray()['reference']);
        $this->assertEquals('test-stream', $capturedRequests[0]->toArray()['stream']);
        $this->assertEquals(999, $capturedRequests[0]->toArray()['offset']);
    }

    public function testCreateProducerIncrementsPublisherId(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerPublisher');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $producer1 = $connection->createProducer('stream1');
        $producer2 = $connection->createProducer('stream2');
        $producer3 = $connection->createProducer('stream3');

        $this->assertInstanceOf(Producer::class, $producer1);
        $this->assertInstanceOf(Producer::class, $producer2);
        $this->assertInstanceOf(Producer::class, $producer3);
    }

    public function testCreateProducerPassesCorrectParameters(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerPublisher');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        // Test without name to avoid sequence query
        $onConfirm = function (): void {
        };
        $producer = $connection->createProducer('my-stream', null, $onConfirm);

        $this->assertInstanceOf(Producer::class, $producer);
    }

    public function testCreateConsumerPassesPostFilter(): void
    {
        // GitHub #1155: createConsumer(postFilter:) reaches the Consumer.
        $connection = $this->createConnectionWithMock($this->mockForConsumers());

        $consumer = $connection->createConsumer(
            'stream',
            OffsetSpec::first(),
            postFilter: static fn(): bool => false,
        );

        $reflection = new ReflectionProperty(Consumer::class, 'postFilter');
        $predicate = $reflection->getValue($consumer);
        $this->assertInstanceOf(Closure::class, $predicate);
        $this->assertFalse($predicate(new Message(0, 0)));
    }

    public function testCreateConsumerPassesTheConnectionLogger(): void
    {
        // GitHub #1104: the consumer warns about a recreated stream on this logger.
        $logger = new RecordingLogger();
        $connection = $this->createConnectionWithMock($this->mockForConsumers(), logger: $logger);

        $consumer = $connection->createConsumer('stream', OffsetSpec::first());

        $subscription = (new ReflectionProperty(Consumer::class, 'subscription'))->getValue($consumer);
        $this->assertInstanceOf(ConsumerSubscription::class, $subscription);
        $this->assertSame($logger, (new ReflectionProperty($subscription, 'logger'))->getValue($subscription));
    }

    public function testCreateProducerPassesBatchSize(): void
    {
        // GitHub #1165: createProducer(batchSize:) reaches the Producer.
        $connection = $this->createConnectionWithMock($this->mockForProducers());

        $producer = $connection->createProducer('stream', batchSize: 3);

        $reflection = new ReflectionProperty(Producer::class, 'batchSize');
        $this->assertSame(3, $reflection->getValue($producer));
    }

    public function testSetMetricsCollectorPropagatesToProducers(): void
    {
        // GitHub #1156: the collector reaches producers created before
        // and after Connection::setMetricsCollector().
        $connection = $this->createConnectionWithMock($this->mockForProducers());
        $existing = $connection->createProducer('stream');

        $collector = new class implements MetricsCollectorInterface {
            public function messagePublished(int $publishingId): void
            {
            }
            public function messageConfirmed(int $publishingId): void
            {
            }
            public function publishFailed(int $publishingId, int $errorCode, string $errorMessage): void
            {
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
        $connection->setMetricsCollector($collector);

        $reflection = new ReflectionProperty(Producer::class, 'metricsCollector');
        $this->assertSame($collector, $reflection->getValue($existing));

        $later = $connection->createProducer('stream');
        $this->assertSame($collector, $reflection->getValue($later));

        $connection->setMetricsCollector(null);
        $this->assertNull($reflection->getValue($later));
    }

    public function testCreateProducerPassesCloseConfirmDrainTimeout(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerPublisher');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createProducer('test-stream', closeConfirmDrainTimeout: 0.75);

        $timeout = new ReflectionProperty(Producer::class, 'closeConfirmDrainTimeout');
        $this->assertSame(0.75, $timeout->getValue($producer));
    }

    public function testCreateSuperStreamProducerPassesCloseConfirmDrainTimeoutThrough(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerPublisher');
        $streamConnection->method('sendMessage');
        $responses = [
            new PartitionsResponseV1(['orders-0']),
            new DeclarePublisherResponseV1(),
        ];
        $responseIndex = 0;
        $streamConnection->method('readMessage')->willReturnCallback(
            function () use (&$responseIndex, $responses): object {
                return $responses[$responseIndex++];
            }
        );
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);
        $producer = $connection->createSuperStreamProducer(
            'orders',
            closeConfirmDrainTimeout: 0.75,
        );
        $producer->send('message', 'routing-key');

        $timeout = new ReflectionProperty(Producer::class, 'closeConfirmDrainTimeout');
        $this->assertSame(0.75, $timeout->getValue($this->producersOf($connection)[0]));
    }

    public function testCreateSuperStreamProducerUsesThePlainNameOnEveryPartition(): void
    {
        $requests = [];
        $streamConnection = $this->createSuperStreamMock($requests, ['orders-0']);
        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createSuperStreamProducer('orders', name: 'order-service');
        $producer->send('message', 'routing-key');

        $partitionProducer = $this->producersOf($connection)[0];
        $this->assertSame(
            'order-service',
            (new ReflectionProperty(Producer::class, 'name'))->getValue($partitionProducer)
        );
        $this->assertSame(
            ['order-service-orders-0', 'order-service'],
            $this->sequenceReferences($requests),
            'The legacy derived name is read once for the migration, then the plain name (#931)'
        );
    }

    public function testCreateSuperStreamProducerReadsTheLegacyNameOnEveryPartition(): void
    {
        $requests = [];
        $streamConnection = $this->createSuperStreamMock($requests, ['orders-0', 'orders-1']);
        $connection = $this->createConnectionWithMock($streamConnection);

        $secondPartitionStrategy = new class implements RoutingStrategy {
            /**
             * @param list<string> $partitions
             * @return list<string>
             */
            public function route(string $routingKey, array $partitions): array
            {
                return array_slice($partitions, -1);
            }

            public function reset(): void
            {
            }
        };

        $producer = $connection->createSuperStreamProducer(
            'orders',
            $secondPartitionStrategy,
            name: 'order-service',
        );
        $producer->send('message', 'routing-key');

        $this->assertSame(
            ['order-service-orders-1', 'order-service'],
            $this->sequenceReferences($requests),
            'A later partition reads its own derived name, not the first partition\'s'
        );
    }

    public function testCreateSuperStreamProducerReadsTheLegacyNameOnEveryCreation(): void
    {
        // GitHub #1113 (decision 2026-12-15): the 1.x derived-name sequence
        // is re-read on every partition-producer creation for the life of
        // 2.x - never gated on the plain sequence - so a still-running 1.x
        // writer under the derived name cannot collide with resumed ids.
        $requests = [];
        $streamConnection = $this->createSuperStreamMock(
            $requests,
            ['orders-0'],
            plainSequence: 7,
            legacySequence: 41,
        );
        $connection = $this->createConnectionWithMock($streamConnection);

        $first = $connection->createSuperStreamProducer('orders', name: 'order-service');
        $first->send('message', 'routing-key');

        $second = $connection->createSuperStreamProducer('orders', name: 'order-service');
        $second->send('message', 'routing-key');

        $this->assertSame(
            [
                'order-service-orders-0', 'order-service',
                'order-service-orders-0', 'order-service',
            ],
            $this->sequenceReferences($requests),
            'the legacy name is queried again on the second creation, not gated on the plain sequence being zero'
        );
    }

    public function testCreateSuperStreamProducerResumesAboveTheHigherLegacySequence(): void
    {
        $requests = [];
        $streamConnection = $this->createSuperStreamMock(
            $requests,
            ['orders-0'],
            plainSequence: 3,
            legacySequence: 41,
        );
        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createSuperStreamProducer('orders', name: 'order-service');
        $producer->send('message', 'routing-key');

        $partitionProducer = $this->producersOf($connection)[0];
        $this->assertSame(
            ['order-service-orders-0', 'order-service'],
            $this->sequenceReferences($requests)
        );
        $this->assertSame(42, $partitionProducer->getLastPublishingId());
    }

    public function testCreateSuperStreamProducerResumesAboveTheHigherPlainSequence(): void
    {
        $requests = [];
        $streamConnection = $this->createSuperStreamMock(
            $requests,
            ['orders-0'],
            plainSequence: 50,
            legacySequence: 10,
        );
        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createSuperStreamProducer('orders', name: 'order-service');
        $producer->send('message', 'routing-key');

        $partitionProducer = $this->producersOf($connection)[0];
        $this->assertSame(51, $partitionProducer->getLastPublishingId());
    }

    public function testCreateSuperStreamProducerWithoutNameUsesAnonymousPartitionProducers(): void
    {
        $requests = [];
        $streamConnection = $this->createSuperStreamMock($requests, ['orders-0']);
        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createSuperStreamProducer('orders');
        $producer->send('message', 'routing-key');

        $partitionProducer = $this->producersOf($connection)[0];
        $this->assertNull((new ReflectionProperty(Producer::class, 'name'))->getValue($partitionProducer));
        $this->assertSame([], $this->sequenceReferences($requests));
    }

    public function testCreateSuperStreamProducerTreatsAnEmptyNameAsAnonymous(): void
    {
        $requests = [];
        $streamConnection = $this->createSuperStreamMock($requests, ['orders-0']);
        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createSuperStreamProducer('orders', name: '');
        $producer->send('message', 'routing-key');

        $partitionProducer = $this->producersOf($connection)[0];
        $this->assertSame('', (new ReflectionProperty(Producer::class, 'name'))->getValue($partitionProducer));
        $this->assertSame([], $this->sequenceReferences($requests));
    }

    public function testCreateProducerStoresProducerInArray(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerPublisher');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createProducer('test-stream');

        $reflection = new ReflectionProperty(Connection::class, 'producers');
        /** @var array<int, Producer> $producers */
        $producers = $reflection->getValue($connection);

        $this->assertArrayHasKey(0, $producers);
        $this->assertSame($producer, $producers[0]);
    }

    public function testCreateConsumerIncrementsSubscriptionId(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerSubscriber');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $consumer1 = $connection->createConsumer('stream1', OffsetSpec::first());
        $consumer2 = $connection->createConsumer('stream2', OffsetSpec::last());
        $consumer3 = $connection->createConsumer('stream3', OffsetSpec::next());

        $this->assertInstanceOf(Consumer::class, $consumer1);
        $this->assertInstanceOf(Consumer::class, $consumer2);
        $this->assertInstanceOf(Consumer::class, $consumer3);
    }

    public function testCreateConsumerPassesCorrectParameters(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerSubscriber');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $offset = OffsetSpec::offset(100);
        $consumer = $connection->createConsumer('my-stream', $offset, 'consumer-name', 100, 20);

        $this->assertInstanceOf(Consumer::class, $consumer);
    }

    public function testCreateConsumerPassesMaxBufferSizeThrough(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForConsumers());

        $consumer = $connection->createConsumer('my-stream', OffsetSpec::first(), maxBufferSize: 42);

        $maxBufferSize = new ReflectionProperty(Consumer::class, 'maxBufferSize');
        $this->assertSame(42, $maxBufferSize->getValue($consumer));
    }

    public function testCreateConsumerRejectsNonPositiveMaxBufferSize(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForConsumers());

        $this->expectException(NativeInvalidArgumentException::class);
        $this->expectExceptionMessage('maxBufferSize must be greater than 0');

        $connection->createConsumer('my-stream', OffsetSpec::first(), maxBufferSize: 0);
    }

    public function testCreateSuperStreamConsumerPassesMaxBufferSizeThrough(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerSubscriber');
        $streamConnection->method('sendMessage');
        $streamConnection->method('request');
        $streamConnection->method('readMessage')->willReturn(new PartitionsResponseV1(['orders-0']));
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $consumer = $connection->createSuperStreamConsumer(
            'orders',
            OffsetSpec::first(),
            maxBufferSize: 77,
        );

        $partitions = $consumer->getConsumers();
        $this->assertArrayHasKey('orders-0', $partitions);
        $maxBufferSize = new ReflectionProperty(Consumer::class, 'maxBufferSize');
        $this->assertSame(77, $maxBufferSize->getValue($partitions['orders-0']));
    }

    public function testCreateConsumerStoresConsumerInArray(): void
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerSubscriber');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $consumer = $connection->createConsumer('test-stream', OffsetSpec::first());

        $reflection = new ReflectionProperty(Connection::class, 'consumers');
        /** @var array<int, Consumer> $consumers */
        $consumers = $reflection->getValue($connection);

        $this->assertArrayHasKey(0, $consumers);
        $this->assertSame($consumer, $consumers[0]);
    }

    public function testReadLoopDelegatesToStreamConnection(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedArgs = [];
        $streamConnection->method('readLoop')
            ->willReturnCallback(function (?int $maxFrames, ?float $timeout) use (&$capturedArgs): int {
                $capturedArgs = ['maxFrames' => $maxFrames, 'timeout' => $timeout];
                return 1;
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $connection->readLoop(10, 5.0);

        $this->assertEquals(['maxFrames' => 10, 'timeout' => 5.0], $capturedArgs);
    }

    public function testReadLoopWithNullParameters(): void
    {
        $streamConnection = $this->createMockStreamConnection();

        $capturedArgs = [];
        $streamConnection->method('readLoop')
            ->willReturnCallback(function (?int $maxFrames, ?float $timeout) use (&$capturedArgs): int {
                $capturedArgs = ['maxFrames' => $maxFrames, 'timeout' => $timeout];
                return 1;
            });

        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $connection->readLoop();

        $this->assertEquals(['maxFrames' => null, 'timeout' => null], $capturedArgs);
    }

    // ---------------------------------------------------------------------
    // Publisher/subscription ids are uint8 on the wire, so they must be
    // reclaimed when a producer/consumer is closed (#388).
    // ---------------------------------------------------------------------

    public function testClosingAProducerReleasesItsIdAndReference(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForProducers());

        $producer = $connection->createProducer('stream1');
        $this->assertArrayHasKey(0, $this->producersOf($connection));

        $producer->close();

        $this->assertSame([], $this->producersOf($connection), 'A closed producer must not be referenced any more');
    }

    public function testProducerIdsAreReusedSoALongLivedWorkerNeverRunsOut(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForProducers());

        // One producer alive at a time, far more than the 256 ids a uint8 can
        // hold: this used to die with "Value 256 is out of range for uint8".
        for ($i = 0; $i < 600; $i++) {
            $producer = $connection->createProducer('stream');
            $ids = array_keys($this->producersOf($connection));
            $this->assertCount(1, $ids);
            $this->assertGreaterThanOrEqual(0, $ids[0]);
            $this->assertLessThan(Connection::MAX_CONCURRENT_PUBLISHERS, $ids[0]);
            $producer->close();
        }

        $this->assertSame([], $this->producersOf($connection), 'No producer may be leaked');
    }

    public function testProducerIdsAreNotReusedImmediatelyAfterAClose(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForProducers());

        $first = $connection->createProducer('stream1');
        $first->close();
        $second = $connection->createProducer('stream2');

        // Allocation walks forward and wraps, so a late PublishConfirm for the
        // closed publisher cannot be delivered to the fresh one.
        $this->assertSame([1], array_keys($this->producersOf($connection)));
        $this->assertInstanceOf(Producer::class, $second);
    }

    public function testClosingAProducerTwiceReleasesItsIdOnlyOnce(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForProducers());

        $producer = $connection->createProducer('stream1');
        $producer->close();
        $producer->close();

        $a = $connection->createProducer('stream2');
        $b = $connection->createProducer('stream3');

        $this->assertCount(2, $this->producersOf($connection), 'Two live producers must hold two distinct ids');
        $this->assertNotSame($a, $b);
    }

    public function testCreateProducerFailsWhenEveryPublisherIdIsInUse(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForProducers());

        for ($i = 0; $i < Connection::MAX_CONCURRENT_PUBLISHERS; $i++) {
            $connection->createProducer('stream');
        }

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageMatches('/all 256 ids of this connection are in use/');
        $connection->createProducer('stream');
    }

    public function testCreateProducerFailsAtConfiguredMaxPublishers(): void
    {
        // GitHub #1160: with maxPublishers = 2 the third live producer fails
        // locally with InvalidArgumentException, before id-space exhaustion.
        $connection = $this->createConnectionWithMock($this->mockForProducers(), maxPublishers: 2);

        $connection->createProducer('stream');
        $connection->createProducer('stream');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/maxPublishers = 2/');
        $connection->createProducer('stream');
    }

    public function testCreateConsumerFailsAtConfiguredMaxSubscribers(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForConsumers(), maxSubscribers: 1);

        $connection->createConsumer('stream', OffsetSpec::first());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/maxSubscribers = 1/');
        $connection->createConsumer('stream', OffsetSpec::first());
    }

    public function testSuperStreamConsumerFailsBeforeSubscribingAnyPartition(): void
    {
        // The whole partition set must fit the cap before any partition subscribes,
        // so a rejected super-stream consumer leaves no live subscriptions behind.
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerSubscriber');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage')->willReturn(new PartitionsResponseV1(['p0', 'p1']));
        $streamConnection->method('close');
        $connection = $this->createConnectionWithMock($streamConnection, maxSubscribers: 1);

        try {
            $connection->createSuperStreamConsumer('orders', OffsetSpec::first());
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('maxSubscribers = 1', $exception->getMessage());
        }

        $this->assertSame([], $this->consumersOf($connection));
    }

    public function testFactoriesPassTheUncompressedSizeLimitsOn(): void
    {
        $consumer = $this->createConnectionWithMock($this->mockForConsumers())
            ->createConsumer('stream', OffsetSpec::first(), maxUncompressedChunkSize: 123);
        $this->assertSame(123, (new ReflectionProperty($consumer, 'maxUncompressedChunkSize'))->getValue($consumer));

        $producer = $this->createConnectionWithMock($this->mockForProducers())
            ->createProducer('stream', maxUncompressedBatchSize: 1);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceed the 1-byte limit (maxUncompressedBatchSize)');
        $producer->sendBatchCompressed(['message']);
    }

    public function testSuperStreamProducerPassesTheUncompressedBatchLimitToItsPartitions(): void
    {
        $requests = [];
        $producer = $this->createConnectionWithMock($this->createSuperStreamMock($requests, ['p0']))
            ->createSuperStreamProducer('orders', maxUncompressedBatchSize: 1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceed the 1-byte limit (maxUncompressedBatchSize)');
        $producer->sendBatchCompressed([['message', 'key']]);
    }

    public function testSuperStreamProducerRejectsALimitBelowOneBeforeThePartitionsRequest(): void
    {
        $requests = [];
        $connection = $this->createConnectionWithMock($this->createSuperStreamMock($requests, ['p0']));

        try {
            $connection->createSuperStreamProducer('orders', maxUncompressedBatchSize: 0);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('maxUncompressedBatchSize must be at least 1', $exception->getMessage());
        }

        $this->assertSame([], $requests);
    }

    public function testConsumerRejectsAnUncompressedChunkLimitBelowOne(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForConsumers());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maxUncompressedChunkSize must be at least 1');
        $connection->createConsumer('stream', OffsetSpec::first(), maxUncompressedChunkSize: 0);
    }

    public function testClosingAConsumerReleasesItsIdAndReference(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForConsumers());

        $consumer = $connection->createConsumer('stream1', OffsetSpec::first());
        $this->assertArrayHasKey(0, $this->consumersOf($connection));

        $consumer->close();

        $this->assertSame([], $this->consumersOf($connection), 'A closed consumer must not be referenced any more');
    }

    public function testSubscriptionIdsAreReusedSoALongLivedWorkerNeverRunsOut(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForConsumers());

        for ($i = 0; $i < 600; $i++) {
            $consumer = $connection->createConsumer('stream', OffsetSpec::first());
            $ids = array_keys($this->consumersOf($connection));
            $this->assertCount(1, $ids);
            $this->assertLessThan(Connection::MAX_CONCURRENT_SUBSCRIPTIONS, $ids[0]);
            $consumer->close();
        }

        $this->assertSame([], $this->consumersOf($connection), 'No consumer may be leaked');
    }

    public function testCreateConsumerFailsWhenEverySubscriptionIdIsInUse(): void
    {
        $connection = $this->createConnectionWithMock($this->mockForConsumers());

        for ($i = 0; $i < Connection::MAX_CONCURRENT_SUBSCRIPTIONS; $i++) {
            $connection->createConsumer('stream', OffsetSpec::first());
        }

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageMatches('/all 256 ids of this connection are in use/');
        $connection->createConsumer('stream', OffsetSpec::first());
    }

    // ---------------------------------------------------------------------
    // A handle the user closed must not be closed a second time by
    // Connection::close() (#463): the connection drops it from its map and the
    // handle itself is idempotent, so no second DeletePublisher/Unsubscribe is
    // ever put on the wire during an orderly shutdown.
    // ---------------------------------------------------------------------

    public function testConnectionCloseDoesNotReCloseAProducerTheUserAlreadyClosed(): void
    {
        $declares = 0;
        $deletes = 0;
        $closes = 0;

        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerPublisher');
        $streamConnection->method('registerMetadataUpdateHandler');
        $streamConnection->method('unregisterPublisher');
        $streamConnection->method('unregisterMetadataUpdateHandler');
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$declares, &$deletes, &$closes): void {
                if ($request instanceof DeclarePublisherRequestV1) {
                    $declares++;
                }
                if ($request instanceof DeletePublisherRequestV1) {
                    $deletes++;
                }
                if ($request instanceof CloseRequestV1) {
                    $closes++;
                }
            });
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $producer = $connection->createProducer('test-stream');
        $this->assertInstanceOf(Producer::class, $producer);
        $this->assertSame(1, $declares);

        $producer->close();
        $this->assertTrue($producer->isClosed());
        $this->assertSame(1, $deletes, 'Closing the handle sends exactly one DeletePublisher');
        $this->assertSame(
            [],
            $this->producersOf($connection),
            'A user-closed producer must be dropped from the connection map'
        );

        // The regression under test: closing the connection iterates its handle
        // map. If the map still held the closed producer, or the producer lacked
        // its idempotency guard, a second DeletePublisher would go out here.
        $connection->close();
        $this->assertSame(1, $deletes, 'Connection::close() must not re-close a user-closed producer');
        $this->assertSame(1, $closes, 'Connection::close() still performs its own Close exchange');

        // A double handle close stays a no-op, even after the connection closed.
        $producer->close();
        $this->assertSame(1, $deletes, 'A second producer close() must not send another DeletePublisher');
    }

    public function testConnectionCloseDoesNotReCloseAConsumerTheUserAlreadyClosed(): void
    {
        $subscribes = 0;
        $unsubscribes = 0;
        $closes = 0;

        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerSubscriber');
        $streamConnection->method('registerMetadataUpdateHandler');
        $streamConnection->method('unregisterSubscriber');
        $streamConnection->method('unregisterMetadataUpdateHandler');
        $streamConnection->method('readMessage')
            ->willReturnCallback(fn(): CloseResponseV1 => new CloseResponseV1());
        $streamConnection->method('request')
            ->willReturnCallback(function (object $request) use (&$subscribes, &$unsubscribes): CloseResponseV1 {
                if ($request instanceof SubscribeRequestV1) {
                    $subscribes++;
                }
                if ($request instanceof UnsubscribeRequestV1) {
                    $unsubscribes++;
                }
                return new CloseResponseV1();
            });
        $streamConnection->method('sendMessage')
            ->willReturnCallback(function (object $request) use (&$closes): void {
                if ($request instanceof CloseRequestV1) {
                    $closes++;
                }
            });
        $streamConnection->method('close');

        $connection = $this->createConnectionWithMock($streamConnection);

        $consumer = $connection->createConsumer('test-stream', OffsetSpec::first());
        $this->assertInstanceOf(Consumer::class, $consumer);
        $this->assertSame(1, $subscribes);

        $consumer->close();
        $this->assertTrue($consumer->isClosed());
        $this->assertSame(1, $unsubscribes, 'Closing the handle sends exactly one Unsubscribe');
        $this->assertSame(
            [],
            $this->consumersOf($connection),
            'A user-closed consumer must be dropped from the connection map'
        );

        // The regression under test: closing the connection iterates its handle
        // map. If the map still held the closed consumer, or the consumer lacked
        // its idempotency guard, a second Unsubscribe would go out here.
        $connection->close();
        $this->assertSame(1, $unsubscribes, 'Connection::close() must not re-close a user-closed consumer');
        $this->assertSame(1, $closes, 'Connection::close() still performs its own Close exchange');

        // A double handle close stays a no-op, even after the connection closed.
        $consumer->close();
        $this->assertSame(1, $unsubscribes, 'A second consumer close() must not send another Unsubscribe');
    }

    private function mockForProducers(): StreamConnection
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerPublisher');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('close');

        return $streamConnection;
    }

    private function mockForConsumers(): StreamConnection
    {
        $streamConnection = $this->createMockStreamConnection();
        $streamConnection->method('registerSubscriber');
        $streamConnection->method('sendMessage');
        $streamConnection->method('readMessage');
        $streamConnection->method('request');
        $streamConnection->method('close');

        return $streamConnection;
    }

    /**
     * A StreamConnection mock that answers request() by type and records every
     * request. A QueryPublisherSequence request for $producerName returns
     * $plainSequence; any other reference (the 1.x derived name) returns
     * $legacySequence.
     *
     * @param array<int, object> $requests
     * @param list<string> $partitions
     */
    private function createSuperStreamMock(
        array &$requests,
        array $partitions,
        int $plainSequence = 0,
        int $legacySequence = 0,
        string $producerName = 'order-service',
    ): StreamConnection {
        $mock = $this->createMock(StreamConnection::class);
        $mock->method('request')->willReturnCallback(
            function (object $request) use (
                &$requests,
                $partitions,
                $plainSequence,
                $legacySequence,
                $producerName
            ): object {
                $requests[] = $request;
                if ($request instanceof PartitionsRequestV1) {
                    return new PartitionsResponseV1($partitions);
                }
                if ($request instanceof QueryPublisherSequenceRequestV1) {
                    $reference = $request->toArray()['reference'];
                    return QueryPublisherSequenceResponseV1::fromArray([
                        'correlationId' => 0,
                        'sequence' => $reference === $producerName ? $plainSequence : $legacySequence,
                    ]);
                }
                return new CloseResponseV1();
            }
        );
        $mock->method('sendMessage');

        return $mock;
    }

    /**
     * @param array<int, object> $requests
     * @return list<string>
     */
    private function sequenceReferences(array $requests): array
    {
        $references = [];
        foreach ($requests as $request) {
            if ($request instanceof QueryPublisherSequenceRequestV1) {
                $references[] = $request->toArray()['reference'];
            }
        }

        return $references;
    }

    /** @return array<int, Producer> */
    private function producersOf(Connection $connection): array
    {
        $producers = (new ReflectionProperty(Connection::class, 'producers'))->getValue($connection);
        $this->assertIsArray($producers);
        /** @var array<int, Producer> $producers */
        return $producers;
    }

    /** @return array<int, Consumer> */
    private function consumersOf(Connection $connection): array
    {
        $consumers = (new ReflectionProperty(Connection::class, 'consumers'))->getValue($connection);
        $this->assertIsArray($consumers);
        /** @var array<int, Consumer> $consumers */
        return $consumers;
    }

    /** @param array<int, Producer> $producers */
    private function injectProducers(Connection $connection, array $producers): void
    {
        $reflection = new ReflectionProperty(Connection::class, 'producers');
        $reflection->setValue($connection, $producers);
    }

    /** @param array<int, Consumer> $consumers */
    private function injectConsumers(Connection $connection, array $consumers): void
    {
        $reflection = new ReflectionProperty(Connection::class, 'consumers');
        $reflection->setValue($connection, $consumers);
    }

    private function invokeNegotiatedMaxValue(int $clientValue, int $serverValue): int
    {
        $method = new ReflectionMethod(HandshakeNegotiation::class, 'negotiatedMaxValue');
        $result = $method->invoke(null, $clientValue, $serverValue);
        if (!is_int($result)) {
            throw new RuntimeException('Expected int from negotiatedMaxValue');
        }
        return $result;
    }

    /** @return StreamConnection&\PHPUnit\Framework\MockObject\MockObject */
    private function createMockStreamConnection(): StreamConnection
    {
        $mock = $this->createMock(StreamConnection::class);
        $mock->method('request')
            ->willReturnCallback(function (object $request) use ($mock): object {
                $mock->sendMessage($request);
                return $mock->readMessage();
            });

        return $mock;
    }

    private function createConnectionWithMock(
        StreamConnection $mock,
        ?LoggerInterface $logger = null,
        ?int $maxPublishers = null,
        ?int $maxSubscribers = null,
    ): Connection {
        $reflection = new ReflectionClass(Connection::class);
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor, 'Connection class must have a constructor');

        $connection = $reflection->newInstanceWithoutConstructor();
        $constructor->invoke(
            $connection,
            $mock,
            $logger ?? new NullLogger(),
            null,
            null,
            $maxPublishers ?? Connection::MAX_CONCURRENT_PUBLISHERS,
            $maxSubscribers ?? Connection::MAX_CONCURRENT_SUBSCRIPTIONS,
        );

        return $connection;
    }
}

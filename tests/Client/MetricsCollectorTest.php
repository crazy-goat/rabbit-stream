<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Client\SuperStreamConsumer;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Request\PartitionsRequestV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Response\PartitionsResponseV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\Response\SaslAuthenticateResponseV1;
use CrazyGoat\RabbitStream\Response\SaslHandshakeResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Support\CapturedClosures;
use CrazyGoat\RabbitStream\Tests\Support\RecordingMetricsCollector;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\PublishingError;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * When each MetricsCollectorInterface hook fires (#1156).
 */
final class MetricsCollectorTest extends TestCase
{
    private CapturedClosures $confirms;
    private CapturedClosures $errors;
    private CapturedClosures $losses;
    private CapturedClosures $deliveries;
    private ?\Throwable $writeFailure = null;
    /** @var \ArrayObject<int, object> */
    private \ArrayObject $sent;

    protected function setUp(): void
    {
        $this->confirms = new CapturedClosures();
        $this->errors = new CapturedClosures();
        $this->losses = new CapturedClosures();
        $this->deliveries = new CapturedClosures();
        $this->sent = new \ArrayObject();
    }

    public function testEveryMessageOfACompressedBatchIsReportedOnceAndConfirmedByTheLeadId(): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector);

        $producer->sendBatchCompressed(['a', 'b', 'c']);
        $this->confirms->at()([0]);
        $this->confirms->at()([0]);

        self::assertSame(
            ['published 0', 'published 1', 'published 2', 'confirmed 0', 'confirmed 1', 'confirmed 2'],
            $collector->events
        );
    }

    public function testAPublishErrorFailsEveryMessageOfACompressedBatchOnce(): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector);

        $producer->sendBatchCompressed(['a', 'b']);
        $this->errors->at()([new PublishingError(0, 0x11)]);
        $this->errors->at()([new PublishingError(0, 0x11)]);

        self::assertSame([
            'published 0',
            'published 1',
            'failed 0 0x11 broker publish error 0x0011',
            'failed 1 0x11 broker publish error 0x0011',
        ], $collector->events);
    }

    public function testABufferedMessageIsReportedWhenItsBatchIsFlushed(): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector, batchSize: 3);

        $producer->send('a');
        self::assertSame([], $collector->events);
        $producer->flush();

        self::assertSame(['published 0'], $collector->events);
    }

    public function testAMessageRejectedBeforeSendingIsNotReported(): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector, maxPendingConfirms: 1);

        try {
            $producer->sendBatch(['a', 'b']);
            self::fail('The batch is larger than maxPendingConfirms');
        } catch (InvalidArgumentException) {
        }

        self::assertSame([], $collector->events);
    }

    public function testAFailedWriteIsNotReported(): void
    {
        $collector = new RecordingMetricsCollector();
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')->willReturn(new \stdClass());
        $connection->method('sendMessage')->willThrowException(new ConnectionException('write failed'));
        $producer = new Producer($connection, 'stream', 1, metricsCollector: $collector);

        try {
            $producer->send('a');
            self::fail('The write fails');
        } catch (ConnectionException) {
        }

        self::assertSame([], $collector->events);
    }

    public function testALostConfirmFailsOnceAlsoAfterAReconnect(): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector);

        $producer->send('a');
        $this->losses->at()('socket gone');
        $producer->onConnectionReestablished();

        self::assertSame(['published 0', 'failed 0 0x10000 socket gone'], $collector->events);
    }

    public function testAThrowingCollectorIsLoggedAndPublishingGoesOn(): void
    {
        $logger = $this->recordingLogger();
        $producer = $this->producer(new RecordingMetricsCollector(true), logger: $logger);

        $producer->sendBatch(['a', 'b']);
        $this->confirms->at()([0]);
        $this->errors->at()([new PublishingError(1, 0x11)]);

        self::assertSame(0, $producer->getPendingConfirms());
        self::assertSame([
            'error Metrics collector failed on messagePublished',
            'error Metrics collector failed on messagePublished',
            'error Metrics collector failed on messageConfirmed',
            'error Metrics collector failed on publishFailed',
        ], $logger->records);
    }

    public function testDroppedAndFilteredMessagesAreNotReportedAsDelivered(): void
    {
        $collector = new RecordingMetricsCollector();
        $consumer = new Consumer(
            $this->connection(),
            'stream',
            1,
            OffsetSpec::offset(1),
            postFilter: static fn($message): bool => $message->getOffset() !== 2,
            metricsCollector: $collector,
        );

        $this->deliveries->at()($this->deliver(4, 0));
        self::assertSame(['delivered 1', 'delivered 3'], $collector->events);

        // A chunk of a lost subscription is dropped unparsed.
        $consumer->onConnectionReestablished();
        $this->deliveries->at()($this->deliver(2, 4));

        self::assertSame(['delivered 1', 'delivered 3'], $collector->events);
    }

    public function testAThrowingCollectorDoesNotChangeDelivery(): void
    {
        $logger = $this->recordingLogger();
        $consumer = new Consumer(
            $this->connection(),
            'stream',
            1,
            OffsetSpec::first(),
            logger: $logger,
            metricsCollector: new RecordingMetricsCollector(true),
        );

        $this->deliveries->at()($this->deliver(2, 0));

        self::assertCount(2, $consumer->read(0.0));
        self::assertSame(
            array_fill(0, 2, 'error Metrics collector failed on messageDelivered'),
            $logger->records
        );
    }

    public function testTheCollectorReachesOldAndNewClientsAndCanBeReplacedAndRemoved(): void
    {
        $connection = $this->createConnection($this->connection());
        $producer = $connection->createProducer('stream');
        $connection->createConsumer('stream', OffsetSpec::first());
        $superProducer = $connection->createSuperStreamProducer('super');
        $superProducer->send('x', 'key');

        $first = new RecordingMetricsCollector();
        $connection->setMetricsCollector($first);
        $superProducer->send('x', 'key');
        $producer->send('x');
        $this->deliveries->at(0)($this->deliver(1, 7));
        self::assertSame(['published 1', 'published 0', 'delivered 7'], $first->events);

        $superConsumer = $connection->createSuperStreamConsumer('super', OffsetSpec::first());
        self::assertInstanceOf(SuperStreamConsumer::class, $superConsumer);
        $this->deliveries->at(1)($this->deliver(1, 8));
        $connection->createProducer('stream')->send('x');
        self::assertSame(['delivered 8', 'published 0'], array_slice($first->events, 3));

        $second = new RecordingMetricsCollector();
        $connection->setMetricsCollector($second);
        $producer->send('x');
        $this->deliveries->at(1)($this->deliver(1, 9));
        self::assertSame(['published 1', 'delivered 9'], $second->events);

        $connection->setMetricsCollector(null);
        $producer->send('x');
        $superProducer->send('x', 'key');
        $this->deliveries->at(0)($this->deliver(1, 10));
        self::assertCount(5, $first->events);
        self::assertCount(2, $second->events);
    }

    public function testOnlyALostSessionAndASuccessfulReconnectAreReported(): void
    {
        $collector = new RecordingMetricsCollector();
        /** @var \Closure|null $reconnect */
        $reconnect = null;
        /** @var \Closure|null $observer */
        $observer = null;
        $connects = 0;
        $streamConnection = $this->createMock(StreamConnection::class);
        $responses = [];
        for ($set = 0; $set < 2; $set++) {
            $responses[] = new PeerPropertiesResponseV1();
            $responses[] = new SaslHandshakeResponseV1(['PLAIN']);
            $responses[] = new SaslAuthenticateResponseV1();
            $responses[] = new TuneRequestV1();
            $responses[] = new OpenResponseV1();
        }
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(...$responses);
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (\Closure $registered) use (&$reconnect): void {
                $reconnect = $registered;
            });
        $streamConnection->method('setConnectionLostObserver')
            ->willReturnCallback(function (\Closure $registered) use (&$observer): void {
                $observer = $registered;
            });
        $streamConnection->method('connect')->willReturnCallback(function () use (&$connects, &$observer): void {
            if (++$connects === 1) {
                // The socket of this attempt fails during its handshake.
                self::assertInstanceOf(\Closure::class, $observer);
                $observer('attempt socket failed');
                throw new ConnectionException('broker is down');
            }
        });
        $connection = Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(
                maxAttempts: 2,
                maxElapsedSeconds: 5.0,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.002,
            ),
        );
        $connection->setMetricsCollector($collector);
        self::assertInstanceOf(\Closure::class, $observer);
        self::assertInstanceOf(\Closure::class, $reconnect);

        $observer('socket gone');
        $reconnect();
        $observer('socket gone again');

        self::assertSame(['lost socket gone', 'reconnected', 'lost socket gone again'], $collector->events);
    }

    public function testAThrowingCollectorIsLoggedOnConnectionLoss(): void
    {
        $logger = $this->recordingLogger();
        $connection = $this->createConnection($this->connection(), $logger);
        $connection->setMetricsCollector(new RecordingMetricsCollector(true));

        (new \ReflectionMethod($connection, 'notifyMetricsConnectionLost'))->invoke($connection, 'gone');
        (new \ReflectionMethod($connection, 'notifyMetricsReconnected'))->invoke($connection);

        self::assertSame([
            'error Metrics collector failed on connectionLost',
            'error Metrics collector failed on connectionReconnected',
        ], $logger->records);
    }

    /** @return iterable<string, array{\Closure(Producer): void}> */
    public static function sendPaths(): iterable
    {
        yield 'send' => [static fn(Producer $p) => $p->send('a')];
        yield 'sendWithFilter' => [static fn(Producer $p) => $p->sendWithFilter('a', null)];
        yield 'sendBatch' => [static fn(Producer $p) => $p->sendBatch(['a', 'b'])];
        yield 'compressed' => [static fn(Producer $p) => $p->sendBatchCompressed(['a', 'b'])];
    }

    /** @param \Closure(Producer): void $send */
    #[DataProvider('sendPaths')]
    public function testAPublishInsideMessagePublishedUsesTheNextIds(\Closure $send): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector);
        $collector->onEvent = static function () use ($collector, $producer, $send): void {
            $collector->onEvent = null;
            $send($producer);
        };

        $send($producer);

        $published = array_values(array_unique($collector->events));
        self::assertSame($collector->events, $published, 'no id is used twice');
        self::assertCount($producer->getPendingConfirms(), $published);
    }

    public function testAPublishInsideMessagePublishedDoesNotSendTheBufferAgain(): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector, batchSize: 2);
        $collector->onEvent = static function () use ($collector, $producer): void {
            $collector->onEvent = null;
            $producer->send('c');
            $producer->flush();
        };

        $producer->send('a');
        $producer->send('b');

        self::assertCount(2, $this->sent);
        self::assertSame(3, $producer->getPendingConfirms());
    }

    public function testAConfirmReadInsideMessagePublishedResolvesTheWholeCompressedBatch(): void
    {
        $collector = new RecordingMetricsCollector();
        $producer = $this->producer($collector);
        $collector->onEvent = function (string $event): void {
            if ($event === 'published 0') {
                $this->confirms->at()([0]);
            }
        };

        $producer->sendBatchCompressed(['a', 'b', 'c']);

        self::assertSame(0, $producer->getPendingConfirms());
    }

    public function testAPublishInsideMessagePublishedOfASuperStreamUsesTheNextId(): void
    {
        $connection = $this->createConnection($this->connection());
        $producer = $connection->createSuperStreamProducer('super');
        $collector = new RecordingMetricsCollector();
        $connection->setMetricsCollector($collector);
        $collector->onEvent = static function () use ($collector, $producer): void {
            $collector->onEvent = null;
            $producer->send('inner', 'key');
        };

        $producer->send('outer', 'key');

        self::assertSame(['published 0', 'published 1'], $collector->events);
    }

    /** @return iterable<string, array{string}> */
    public static function lateOutcomes(): iterable
    {
        yield 'late confirm' => ['confirm'];
        yield 'late error' => ['error'];
    }

    #[DataProvider('lateOutcomes')]
    public function testAnOutcomeAfterTheDrainTimeoutIsNotReportedAgain(string $kind): void
    {
        $collector = new RecordingMetricsCollector();
        $outcomes = 0;
        $producer = new Producer(
            $this->connection(),
            'stream',
            1,
            onConfirm: function () use (&$outcomes, $kind): void {
                // The publisher is still registered while close() reports the drain timeout.
                if (++$outcomes === 1) {
                    $kind === 'confirm'
                        ? $this->confirms->at()([0])
                        : $this->errors->at()([new PublishingError(0, 0x11)]);
                }
            },
            closeConfirmDrainTimeout: 0.0,
            metricsCollector: $collector,
        );

        $producer->send('a');
        $producer->close();

        self::assertSame(1, $outcomes);
        self::assertSame(['published 0', 'failed 0 0x10001 close confirm drain timeout'], $collector->events);
        self::assertSame(1, $producer->getPendingConfirms());
    }

    public function testFramesReadInsideMessageDeliveredDoNotReorderTheBuffer(): void
    {
        $collector = new RecordingMetricsCollector();
        $consumer = new Consumer(
            $this->connection(),
            'stream',
            1,
            OffsetSpec::first(),
            metricsCollector: $collector,
        );
        $collector->onEvent = function () use ($collector): void {
            $collector->onEvent = null;
            $this->deliveries->at()($this->deliver(2, 3));
        };

        $this->deliveries->at()($this->deliver(3, 0));

        self::assertSame(
            [0, 1, 2, 3, 4],
            array_map(static fn(Message $message): int => $message->getOffset(), $consumer->read(0.0))
        );
    }

    public function testCloseInsideMessageDeliveredLeavesNothingBufferedAndSendsNoMoreCredit(): void
    {
        $collector = new RecordingMetricsCollector();
        $consumer = new Consumer(
            $this->connection(),
            'stream',
            1,
            OffsetSpec::first(),
            metricsCollector: $collector,
        );
        $sentAtClose = 0;
        $collector->onEvent = function () use ($collector, $consumer, &$sentAtClose): void {
            $collector->onEvent = null;
            $consumer->close();
            $sentAtClose = $this->sent->count();
        };

        $this->deliveries->at()($this->deliver(3, 0));

        self::assertFalse($consumer->hasUnread());
        self::assertSame([], $consumer->read(0.0));
        self::assertCount($sentAtClose, $this->sent);
    }

    public function testAReconnectFromALossHandlerIsReportedAfterTheLoss(): void
    {
        $unreported = true;
        /** @var \Closure|null $reconnect */
        $reconnect = null;
        /** @var \Closure|null $observer */
        $observer = null;
        $stream = $this->createMock(StreamConnection::class);
        $responses = [];
        for ($set = 0; $set < 2; $set++) {
            array_push(
                $responses,
                new PeerPropertiesResponseV1(),
                new SaslHandshakeResponseV1(['PLAIN']),
                new SaslAuthenticateResponseV1(),
                new TuneRequestV1(),
                new OpenResponseV1()
            );
        }
        $stream->method('readMessage')->willReturnOnConsecutiveCalls(...$responses);
        $stream->method('getSocketTimeout')->willReturn(30.0);
        $stream->method('isLossUnreported')->willReturnCallback(static function () use (&$unreported): bool {
            return $unreported;
        });
        $stream->method('setReconnectHandler')->willReturnCallback(
            function (\Closure $registered) use (&$reconnect): void {
                $reconnect = $registered;
            }
        );
        $stream->method('setConnectionLostObserver')->willReturnCallback(
            function (\Closure $registered) use (&$observer): void {
                $observer = $registered;
            }
        );
        $connection = Connection::create(streamConnection: $stream, reconnect: new ReconnectSettings());
        $collector = new RecordingMetricsCollector();
        $connection->setMetricsCollector($collector);
        self::assertInstanceOf(\Closure::class, $reconnect);
        self::assertInstanceOf(\Closure::class, $observer);

        $reconnect();
        self::assertSame([], $collector->events);
        $unreported = false;
        $observer('socket gone');
        $observer('gone again');

        self::assertSame(['lost socket gone', 'reconnected', 'lost gone again'], $collector->events);
    }

    public function testAFailureNestedInALossHandlerDoesNotReportTheReconnectEarly(): void
    {
        $stream = new StreamConnection('127.0.0.1');
        $connection = $this->createConnection($stream);
        $collector = new RecordingMetricsCollector();
        $connection->setMetricsCollector($collector);

        // What create() and a successful reconnect() do.
        $lost = new \ReflectionMethod(Connection::class, 'notifyMetricsConnectionLost');
        $reconnected = new \ReflectionMethod(Connection::class, 'notifyMetricsReconnected');
        $stream->setConnectionLostObserver(static function (string $reason) use ($connection, $lost): void {
            $lost->invoke($connection, $reason);
        });

        /** @var list<resource> $peers */
        $peers = [];
        $dial = static function () use ($stream, &$peers): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertNotFalse($pair);
            (new \ReflectionProperty(StreamConnection::class, 'stream'))->setValue($stream, $pair[0]);
            (new \ReflectionProperty(StreamConnection::class, 'connected'))->setValue($stream, true);
            $peers[] = $pair[1];
        };
        $fail = static function () use ($stream, &$peers): void {
            fclose($peers[count($peers) - 1]);
            try {
                $stream->readMessage(1.0);
                self::fail('The closed peer must fail the read');
            } catch (ConnectionException) {
            }
        };

        $dial();
        $stream->registerConnectionLostHandler(1, static function () use (
            $stream,
            $connection,
            $reconnected,
            $collector,
            $dial,
            $fail
        ): void {
            // A redial that fails, then one that succeeds.
            $dialing = new \ReflectionProperty(Connection::class, 'dialing');
            $dialing->setValue($connection, true);
            $dial();
            $fail();
            // The deliberate close() of the next attempt keeps the flag too.
            $dial();
            $stream->close();
            self::assertTrue($stream->isLossUnreported());
            $dial();
            $dialing->setValue($connection, false);
            $reconnected->invoke($connection);
            self::assertTrue($stream->isLossUnreported());
            self::assertSame([], $collector->events);
        });

        $fail();

        self::assertSame(['lost Connection closed by peer', 'reconnected'], $collector->events);
        self::assertFalse($stream->isLossUnreported());
    }

    public function testAChunkIsReportedWhenTheCreditWriteFails(): void
    {
        $collector = new RecordingMetricsCollector();
        $consumer = new Consumer(
            $this->connection(),
            'stream',
            1,
            OffsetSpec::first(),
            metricsCollector: $collector,
        );
        $this->writeFailure = new ConnectionException('credit write failed');

        try {
            $this->deliveries->at()($this->deliver(3, 0));
            self::fail('The credit write failure must reach the caller');
        } catch (ConnectionException $exception) {
            self::assertSame($this->writeFailure, $exception);
        }

        self::assertSame(['delivered 0', 'delivered 1', 'delivered 2'], $collector->events);
        $this->writeFailure = null;
        self::assertCount(3, $consumer->read(0.0));
    }

    private function connection(): StreamConnection
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')->willReturnCallback(
            static fn(object $request): object => $request instanceof PartitionsRequestV1
                ? new PartitionsResponseV1(['super-0'])
                : new \stdClass()
        );
        $connection->method('sendMessage')->willReturnCallback(function (object $request): void {
            if ($this->writeFailure instanceof \Throwable) {
                throw $this->writeFailure;
            }
            $this->sent->append($request);
        });
        $connection->method('registerPublisher')->willReturnCallback(
            function (int $id, \Closure $onConfirm, \Closure $onError): void {
                $this->confirms->add($onConfirm);
                $this->errors->add($onError);
            }
        );
        $connection->method('registerConnectionLostHandler')->willReturnCallback(
            function (int $id, \Closure $handler): void {
                $this->losses->add($handler);
            }
        );
        $connection->method('registerSubscriber')->willReturnCallback(
            function (int $id, \Closure $callback): void {
                $this->deliveries->add($callback);
            }
        );

        return $connection;
    }

    private function createConnection(StreamConnection $stream, ?AbstractLogger $logger = null): Connection
    {
        $reflection = new \ReflectionClass(Connection::class);
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        $connection = $reflection->newInstanceWithoutConstructor();
        $constructor->invoke(
            $connection,
            $stream,
            $logger ?? $this->recordingLogger(),
            null,
            null,
            Connection::MAX_CONCURRENT_PUBLISHERS,
            Connection::MAX_CONCURRENT_SUBSCRIPTIONS,
        );

        return $connection;
    }

    private function producer(
        RecordingMetricsCollector $collector,
        ?AbstractLogger $logger = null,
        ?int $batchSize = null,
        int $maxPendingConfirms = Producer::DEFAULT_MAX_PENDING_CONFIRMS,
    ): Producer {
        return new Producer(
            $this->connection(),
            'stream',
            1,
            maxPendingConfirms: $maxPendingConfirms,
            logger: $logger,
            batchSize: $batchSize,
            metricsCollector: $collector,
        );
    }

    /** @return AbstractLogger&object{records: list<string>} */
    private function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, mixed $message, array $context = []): void
            {
                if ($level === 'error' && is_string($message)) {
                    $this->records[] = "error {$message}";
                }
            }
        };
    }

    /** A Deliver frame with one user-data chunk of $count entries. */
    private function deliver(int $count, int $firstOffset): object
    {
        $data = '';
        for ($i = 0; $i < $count; $i++) {
            $data .= pack('N', 1) . 'm';
        }
        $chunk = pack('CCnN', 0x50, 0, $count, $count) . pack('JJJ', 1000, 1, $firstOffset)
            . pack('NNN', crc32($data), strlen($data), 0) . "\x00\x00\x00\x00" . $data;

        return new class ($chunk) {
            public function __construct(private readonly string $chunk)
            {
            }

            /** @return array{0: string, 1: int, 2: int} */
            public function getChunkView(): array
            {
                return [$this->chunk, 0, strlen($this->chunk)];
            }
        };
    }
}

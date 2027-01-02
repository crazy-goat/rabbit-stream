<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Client\SuperStreamConsumer;
use CrazyGoat\RabbitStream\Client\SuperStreamProducer;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Request\DeletePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\PartitionsRequestV1;
use CrazyGoat\RabbitStream\Request\PublishRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Request\UnsubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\CloseResponseV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Response\PartitionsResponseV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\Response\SaslAuthenticateResponseV1;
use CrazyGoat\RabbitStream\Response\SaslHandshakeResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Support\CapturedClosures;
use CrazyGoat\RabbitStream\Tests\Support\CapturedObjects;
use CrazyGoat\RabbitStream\Tests\Util\RecordingLogger;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * Opt-in automatic reconnect after socket loss (GitHub #916).
 *
 * The default is unchanged: no handler is installed and a lost socket is
 * reported as a ConnectionException. With ReconnectSettings the owning
 * Connection redials and replays the handshake, then marks every producer
 * stale and every consumer subscription lost so the existing lazy recovery
 * re-declares and re-subscribes. Publishes that were in flight are reported
 * once with Producer::CONNECTION_LOST_ERROR_CODE and are never resent.
 */
final class ReconnectTest extends TestCase
{
    public function testCreateWithoutSettingsInstallsNoReconnectHandler(): void
    {
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturn(new CloseResponseV1());
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses()
        );
        $streamConnection->expects($this->never())->method('setReconnectHandler');

        $connection = Connection::create(streamConnection: $streamConnection);
        $connection->close();
    }

    public function testReconnectAttemptsAreBoundedAndSurfaceAConnectionException(): void
    {
        /** @var Closure|null $handler */
        $handler = null;
        $socketTimeouts = [];
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturn(new CloseResponseV1());
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses()
        );
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setSocketTimeout')
            ->willReturnCallback(function (float $timeout) use (&$socketTimeouts): void {
                $socketTimeouts[] = $timeout;
            });
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (Closure $registered) use (&$handler): void {
                $handler = $registered;
            });
        $streamConnection->method('close');
        $streamConnection->expects($this->exactly(3))
            ->method('connect')
            ->willThrowException(new ConnectionException('broker is down'));
        // A recovery that gives up must not leave a throwaway attempt's close
        // state behind (#916 round 2).
        $streamConnection->expects($this->once())->method('resetServerClose');

        Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(
                maxAttempts: 3,
                maxElapsedSeconds: 5.0,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.002,
            ),
        );

        self::assertInstanceOf(Closure::class, $handler, 'Settings must install a reconnect handler');

        try {
            $handler();
            self::fail('Every attempt failed, so the reconnect must surface a ConnectionException');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('Could not reconnect after 3 attempt(s)', $exception->getMessage());
            self::assertInstanceOf(ConnectionException::class, $exception->getPrevious());
            self::assertSame('broker is down', $exception->getPrevious()->getMessage());
        }

        self::assertNotEmpty($socketTimeouts);
        self::assertSame(30.0, end($socketTimeouts), 'The socket timeout is restored');
    }

    public function testExhaustedRecoveryAfterACloseFrameCanDialAgain(): void
    {
        /** @var Closure|null $handler */
        $handler = null;
        $connectCalls = 0;
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturn(new CloseResponseV1());
        // The initial handshake plus the handshake of the second handler call.
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses(2)
        );
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setSocketTimeout');
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (Closure $registered) use (&$handler): void {
                $handler = $registered;
            });
        $streamConnection->method('close');
        $streamConnection->expects($this->exactly(3))
            ->method('connect')
            ->willReturnCallback(function () use (&$connectCalls): void {
                $connectCalls++;
                if ($connectCalls <= 2) {
                    // A broker shutting down accepts the dial and answers it
                    // with a Close frame; that close belongs to this attempt.
                    throw ConnectionException::serverClosed(320, 'simulated close during recovery');
                }
            });
        // Exactly one reset: the give-up of the first handler call. The second
        // call succeeds and must not clear anything.
        $streamConnection->expects($this->once())->method('resetServerClose');

        Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(
                maxAttempts: 2,
                maxElapsedSeconds: 5.0,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.002,
            ),
        );

        self::assertInstanceOf(Closure::class, $handler);

        try {
            $handler();
            self::fail('Both attempts ended with a Close frame, so the recovery must fail');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('Could not reconnect after 2 attempt(s)', $exception->getMessage());
            $previous = $exception->getPrevious();
            self::assertInstanceOf(ConnectionException::class, $previous);
            self::assertSame(320, $previous->getServerCloseCode());
        }

        // The failure above did not poison the connection object: a later
        // operation must be able to dial again.
        $handler();
        self::assertSame(3, $connectCalls, 'A later operation dials again after an exhausted recovery');
    }

    public function testRecoveryBudgetBoundsTheHandshakeAndRestoresTheSocketTimeout(): void
    {
        /** @var Closure|null $handler */
        $handler = null;
        $socketTimeouts = [];
        $readTimeouts = [];
        $handshake = $this->handshakeResponses();
        $index = 0;

        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturn(new CloseResponseV1());
        $streamConnection->method('readMessage')
            ->willReturnCallback(function (float $timeout = 30.0) use (&$readTimeouts, &$index, $handshake): object {
                $index++;
                if ($index <= count($handshake)) {
                    // The initial handshake completes normally.
                    return $handshake[$index - 1];
                }

                // A broker that accepts TCP and then never answers: the read
                // spends exactly the timeout it was given and fails.
                $readTimeouts[] = $timeout;
                usleep((int) round($timeout * 1_000_000));

                throw new TimeoutException('Read timeout');
            });
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setSocketTimeout')
            ->willReturnCallback(function (float $timeout) use (&$socketTimeouts): void {
                $socketTimeouts[] = $timeout;
            });
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (Closure $registered) use (&$handler): void {
                $handler = $registered;
            });
        $streamConnection->method('close');
        $streamConnection->method('connect');

        Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(
                maxAttempts: 10,
                maxElapsedSeconds: 0.05,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.002,
            ),
        );

        self::assertInstanceOf(Closure::class, $handler);

        $startedAt = microtime(true);
        try {
            $handler();
            self::fail('The budget is shorter than one handshake, so the recovery must give up');
        } catch (ConnectionException $exception) {
            self::assertMatchesRegularExpression(
                '/Could not reconnect after [0-9]+ attempt\(s\) in 0\.[0-9]+ second\(s\)/',
                $exception->getMessage(),
                'The message reports the measured elapsed time, not the configured budget'
            );
        }
        $elapsed = microtime(true) - $startedAt;

        self::assertLessThan(0.5, $elapsed, 'The wall-clock budget bounds the attempt, not only its start');
        foreach ($readTimeouts as $readTimeout) {
            self::assertLessThanOrEqual(0.06, $readTimeout, 'Every recovery read is capped by the remaining budget');
        }
        self::assertNotEmpty($socketTimeouts);
        self::assertSame(30.0, end($socketTimeouts), 'The socket timeout is restored');
    }

    /** @return iterable<string, array{int}> */
    public static function slowHandshakeReplies(): iterable
    {
        yield 'PeerProperties reply, before Tune' => [0];
        yield 'Open reply, after Tune' => [4];
    }

    #[DataProvider('slowHandshakeReplies')]
    public function testSlowHandshakeReplyCannotOutlastTheRecoveryBudget(int $slowReply): void
    {
        // The interval of the lost session (60 s) is still set during the redial, and
        // Tune sets it again. One byte each 0.1 s: the 18-byte frame needs 1.8 s, and
        // the budget of 1.0 s ends in its body, after the length prefix was complete.
        $replies = self::handshakeFrames();
        $chunks = [
            ...array_slice($replies, 0, $slowReply),
            ...str_split($replies[$slowReply]),
        ];
        $gaps = [...array_fill(0, $slowReply, 0.0), ...array_fill(0, strlen($replies[$slowReply]), 0.1)];

        $this->withReconnectingPeer(
            [[$chunks, $gaps]],
            new ReconnectSettings(maxAttempts: 1, maxElapsedSeconds: 1.0),
            function (StreamConnection $streamConnection, Closure $handler): void {
                $startedAt = microtime(true);
                try {
                    $handler();
                    self::fail('The reply takes longer than the recovery budget');
                } catch (ConnectionException $exception) {
                    self::assertStringContainsString('Could not reconnect', $exception->getMessage());
                    self::assertStringContainsString(
                        'incomplete frame',
                        $exception->getPrevious()?->getMessage() ?? ''
                    );
                }
                $elapsed = microtime(true) - $startedAt;

                self::assertGreaterThan(0.9, $elapsed);
                self::assertLessThan(1.25, $elapsed, 'Received bytes must not extend the recovery budget');
                self::assertNull(
                    (new ReflectionProperty($streamConnection, 'readDeadline'))->getValue($streamConnection),
                    'A failed handshake must clear the recovery deadline'
                );
            }
        );
    }

    public function testSlowFrameAfterAReconnectIsNotBoundByTheRecoveryBudget(): void
    {
        // The first redial is rejected mid-handshake, the second one succeeds. Then a
        // frame arrives in 10 chunks, 0.2 s apart: 1.8 s in total, longer than the
        // recovery budget (1.5 s) and the socket timeout (1.0 s).
        $slowFrame = self::frame(0x0003, str_repeat('a', 32));
        $slowChunks = str_split($slowFrame, 4);
        $replies = self::handshakeFrames();

        $this->withReconnectingPeer(
            [
                [[$replies[0]], [0.0], true],
                [[...$replies, ...$slowChunks], [...array_fill(0, 5, 0.0), ...array_fill(0, count($slowChunks), 0.2)]],
            ],
            new ReconnectSettings(maxAttempts: 2, maxElapsedSeconds: 1.5, initialBackoffSeconds: 0.01),
            function (StreamConnection $streamConnection, Closure $handler) use ($slowFrame): void {
                $handler();

                $frame = $streamConnection->readFrame(5.0);
                self::assertInstanceOf(ReadBuffer::class, $frame);
                self::assertSame(substr($slowFrame, 4), $frame->getRemainingBytes());
                self::assertTrue($streamConnection->isConnected());
            },
            socketTimeout: 1.0
        );
    }

    /**
     * Run $test against a real TCP peer. The peer completes the first handshake at
     * once, then serves one entry of $redials to each redial.
     *
     * @param list<array{0: list<string>, 1: list<float>, 2?: bool}> $redials Chunks, the wait
     *        before each chunk, and whether the peer closes the socket afterwards
     * @param Closure(StreamConnection, Closure): void $test Gets the reconnect handler
     */
    private function withReconnectingPeer(
        array $redials,
        ReconnectSettings $settings,
        Closure $test,
        float $socketTimeout = 30.0
    ): void {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl and posix extensions required');
        }

        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($server, (string) $errorMessage);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        $pid = pcntl_fork();
        if ($pid === -1) {
            self::fail('pcntl_fork() failed');
        }
        if ($pid === 0) {
            $this->serveHandshakes($server, [[self::handshakeFrames(), array_fill(0, 5, 0.0)], ...$redials]);
        }

        try {
            fclose($server);
            $streamConnection = new StreamConnection('127.0.0.1', $port, socketTimeout: $socketTimeout);
            $streamConnection->connect();
            $connection = Connection::create(streamConnection: $streamConnection, reconnect: $settings);
            self::assertSame(60, $streamConnection->getHeartbeatInterval());

            $handler = (new ReflectionProperty($streamConnection, 'reconnectHandler'))->getValue($streamConnection);
            self::assertInstanceOf(Closure::class, $handler);
            $test($streamConnection, $handler);
        } finally {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            if (isset($streamConnection)) {
                $streamConnection->close();
            }
            unset($connection);
        }
    }

    /**
     * The peer side of {@see withReconnectingPeer()}. Runs in the forked child, which
     * the parent kills, so it never returns to PHPUnit.
     *
     * @param resource $server
     * @param list<array{0: list<string>, 1: list<float>, 2?: bool}> $sessions
     */
    private function serveHandshakes($server, array $sessions): never
    {
        $open = [];
        foreach ($sessions as $session) {
            $client = @stream_socket_accept($server, 10.0);
            if ($client === false) {
                break;
            }
            foreach ($session[0] as $index => $chunk) {
                usleep((int) ($session[1][$index] * 1_000_000));
                if (@fwrite($client, $chunk) === false) {
                    break;
                }
            }
            if ($session[2] ?? false) {
                fclose($client);
                continue;
            }
            $open[] = $client;
        }
        sleep(30);
        // Skip PHP shutdown: with xdebug loaded, a forked child can hang in exit().
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    /**
     * The five handshake replies as wire frames: PeerProperties (no broker version, so no
     * version exchange), SaslHandshake, SaslAuthenticate, Tune (heartbeat 60 s) and Open.
     *
     * @return list<string>
     */
    private static function handshakeFrames(): array
    {
        return [
            self::frame(0x8011, pack('NnN', 1, 1, 0)),
            self::frame(0x8012, pack('NnNn', 2, 1, 1, 5) . 'PLAIN'),
            self::frame(0x8013, pack('Nn', 3, 1)),
            self::frame(0x0014, pack('NN', 1_048_576, 60)),
            self::frame(0x8015, pack('NnN', 4, 1, 0)),
        ];
    }

    private static function frame(int $key, string $content): string
    {
        return pack('Nnn', 4 + strlen($content), $key, 1) . $content;
    }

    public function testRepairCallbacksDoNotInheritTheRecoveryLimits(): void
    {
        /** @var Closure|null $handler */
        $handler = null;
        $socketTimeout = 30.0;
        $readDeadline = null;
        $deadlinesSet = [];
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturn(new stdClass());
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses(2)
        );
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setSocketTimeout')
            ->willReturnCallback(function (float $timeout) use (&$socketTimeout): void {
                $socketTimeout = $timeout;
            });
        $streamConnection->method('setReadDeadline')
            ->willReturnCallback(function (?float $deadline) use (&$readDeadline, &$deadlinesSet): void {
                $readDeadline = $deadline;
                $deadlinesSet[] = $deadline;
            });
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (Closure $registered) use (&$handler): void {
                $handler = $registered;
            });

        $connection = Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(maxAttempts: 1, maxElapsedSeconds: 1.0),
        );

        // The loss handler never runs here, so the repair loop reports the pending
        // publish. The producer catches what the callback throws, so record the
        // limits in the callback and assert on them afterwards.
        $observed = [];
        $producer = $connection->createProducer(
            'orders',
            onConfirm: function () use (&$observed, &$socketTimeout, &$readDeadline): void {
                $observed[] = ['socketTimeout' => $socketTimeout, 'readDeadline' => $readDeadline];
            },
        );
        $producer->send('in-flight');

        self::assertInstanceOf(Closure::class, $handler);
        $handler();

        self::assertIsFloat($deadlinesSet[0] ?? null, 'The recovery sets a read deadline');
        self::assertSame(
            [['socketTimeout' => 30.0, 'readDeadline' => null]],
            $observed,
            'Application code in the repair loop must not run with the recovery limits'
        );
    }

    public function testReconnectMarksProducersStaleAndConsumersLost(): void
    {
        /** @var Closure|null $handler */
        $handler = null;
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturn(new stdClass());
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses(2)
        );
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setSocketTimeout');
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (Closure $registered) use (&$handler): void {
                $handler = $registered;
            });
        $streamConnection->expects($this->once())->method('connect');
        // Armed at declare and re-armed after the reconnect.
        $streamConnection->expects($this->exactly(2))->method('registerConnectionLostHandler');

        $connection = Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(
                maxAttempts: 2,
                maxElapsedSeconds: 1.0,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.002,
            ),
        );
        $producer = $connection->createProducer('orders');
        $consumer = $connection->createConsumer('orders', OffsetSpec::first());

        self::assertFalse($producer->isStale());
        self::assertFalse($consumer->isSubscriptionLost());

        self::assertInstanceOf(Closure::class, $handler);
        $handler();

        self::assertTrue($producer->isStale(), 'The next publish must re-declare on the new socket');
        self::assertTrue(
            $consumer->isSubscriptionLost(),
            'The next read must re-subscribe from the last processed offset'
        );
    }

    public function testConnectionCloseDropsTheReconnectHandler(): void
    {
        /** @var list<callable|null> $handlers */
        $handlers = [];
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturn(new CloseResponseV1());
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses()
        );
        $streamConnection->method('isReconnectEnabled')->willReturn(true);
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (?callable $registered) use (&$handlers): void {
                $handlers[] = $registered;
            });

        $connection = Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(),
        );
        self::assertCount(1, $handlers);
        self::assertInstanceOf(Closure::class, $handlers[0], 'create() installs the handler');

        $connection->close();

        self::assertCount(2, $handlers);
        self::assertNull(
            $handlers[1],
            'close() must drop the handler so it cannot redial and no reference cycle remains'
        );
    }

    public function testConsumerReadRetriesOnTheNewSocketWhenReconnectIsEnabled(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')->willReturn(new stdClass());
        $connection->method('isReconnectEnabled')->willReturn(true);
        $connection->method('isConnected')->willReturn(true);
        // Once before the first wait and once after the loss was detected.
        $connection->expects($this->exactly(2))->method('ensureConnected');
        $reads = 0;
        $connection->expects($this->exactly(2))
            ->method('readLoop')
            ->willReturnCallback(function () use (&$reads): int {
                $reads++;
                if ($reads === 1) {
                    throw new ConnectionException('Failed to read from socket: connection closed by peer');
                }

                return 0;
            });

        $consumer = new Consumer($connection, 'orders', 1, OffsetSpec::first());

        self::assertSame([], $consumer->read(0.05), 'The read recovered on the new socket');
    }

    public function testConsumerReadRethrowsWhenReconnectIsDisabled(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')->willReturn(new stdClass());
        $connection->method('isReconnectEnabled')->willReturn(false);
        $connection->expects($this->once())->method('ensureConnected');
        $connection->expects($this->once())
            ->method('readLoop')
            ->willThrowException(new ConnectionException('connection closed by peer'));

        $consumer = new Consumer($connection, 'orders', 1, OffsetSpec::first());

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('connection closed by peer');
        $consumer->read(0.05);
    }

    public function testInFlightPublishIsReportedOncePerLossAndNotResent(): void
    {
        /** @var CapturedObjects<ConfirmationStatus> $statuses */
        $statuses = new CapturedObjects();
        $lostHandlers = new CapturedClosures();
        /** @var CapturedObjects<PublishRequestV1> $publishes */
        $publishes = new CapturedObjects();
        $logger = new RecordingLogger();

        $connection = $this->createMock(StreamConnection::class);
        $connection->method('request')->willReturn(new stdClass());
        $connection->method('isReconnectEnabled')->willReturn(true);
        $connection->method('registerConnectionLostHandler')
            ->willReturnCallback(function (int $publisherId, Closure $registered) use ($lostHandlers): void {
                $lostHandlers->add($registered);
            });
        $connection->method('sendMessage')
            ->willReturnCallback(function (object $request) use ($publishes): void {
                if ($request instanceof PublishRequestV1) {
                    $publishes->add($request);
                }
            });

        $producer = new Producer(
            $connection,
            'orders',
            1,
            onConfirm: function (ConfirmationStatus $status) use ($statuses): void {
                $statuses->add($status);
            },
            logger: $logger,
        );

        $producer->send('in-flight');
        self::assertSame(1, $producer->getPendingConfirms());

        self::assertSame(1, $lostHandlers->count());
        $lostHandlers->at()('peer closed the connection');

        self::assertSame(0, $producer->getPendingConfirms());
        self::assertCount(1, $statuses->all());
        self::assertFalse($statuses->at(0)->isConfirmed());
        self::assertSame(Producer::CONNECTION_LOST_ERROR_CODE, $statuses->at(0)->getErrorCode());
        self::assertSame(0, $statuses->at(0)->getPublishingId());
        self::assertSame(
            'the connection was lost: peer closed the connection',
            $logger->warningContexts()[0]['reason']
        );
        self::assertTrue($producer->isStale(), 'The publisher lived on the lost socket');

        $producer->onConnectionReestablished();
        $producer->send('after-reconnect');
        self::assertSame(1, $producer->getPendingConfirms(), 'Only the new message waits for a confirm');

        // The re-armed handler must report the second loss exactly once too.
        self::assertSame(2, $lostHandlers->count(), 'The loss handler is re-armed after the reconnect');
        $lostHandlers->at(1)('peer closed the connection again');

        self::assertCount(2, $statuses->all(), 'One report per loss, never twice for the same publish');
        self::assertSame(1, $statuses->at(1)->getPublishingId());
        self::assertSame(Producer::CONNECTION_LOST_ERROR_CODE, $statuses->at(1)->getErrorCode());
        self::assertSame(0, $producer->getPendingConfirms());
        self::assertCount(
            2,
            $publishes->all(),
            'Only the two messages the application sent are written; nothing is resent'
        );
        self::assertSame(1, $producer->getLastPublishingId(), 'The publishing id keeps moving forward');
        self::assertSame(2, $producer->getLostConfirmCount());
    }

    public function testConsumerCloseDoesNotRedialAfterALoss(): void
    {
        $requests = new CapturedObjects();
        $released = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->method('isReconnectEnabled')->willReturn(true);
        $connection->method('isConnected')->willReturn(false);
        $connection->expects($this->never())->method('ensureConnected');
        $connection->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);

                return new stdClass();
            });

        $consumer = new Consumer(
            $connection,
            'orders',
            3,
            OffsetSpec::first(),
            onClose: function (int $id) use (&$released): void {
                $released[] = $id;
            },
        );
        $before = $requests->count();

        $consumer->close();

        self::assertSame(
            [],
            array_values(array_filter(
                array_slice($requests->all(), $before),
                static fn (object $request): bool => $request instanceof UnsubscribeRequestV1
            )),
            'close() must not redial just to say goodbye'
        );
        self::assertSame([3], $released, 'The subscription id is still released');
    }

    public function testProducerCloseDoesNotRedialAfterALoss(): void
    {
        $requests = new CapturedObjects();
        $released = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->method('isReconnectEnabled')->willReturn(true);
        $connection->method('isConnected')->willReturn(false);
        $connection->expects($this->never())->method('ensureConnected');
        $connection->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);

                return new stdClass();
            });

        $producer = new Producer(
            $connection,
            'orders',
            1,
            onClose: function (int $id) use (&$released): void {
                $released[] = $id;
            },
        );
        $before = $requests->count();

        $producer->close();

        self::assertSame(
            [],
            array_values(array_filter(
                array_slice($requests->all(), $before),
                static fn (object $request): bool => $request instanceof DeletePublisherRequestV1
            )),
            'close() must not redial just to delete a publisher the broker forgot'
        );
        self::assertSame([1], $released, 'The publisher id is still released');
    }

    public function testCloseStillReleasesOnADisconnectedSocketWithoutReconnect(): void
    {
        $requests = new CapturedObjects();

        $connection = $this->createMock(StreamConnection::class);
        $connection->method('isReconnectEnabled')->willReturn(false);
        $connection->method('isConnected')->willReturn(false);
        $connection->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);

                return new stdClass();
            });

        $consumer = new Consumer($connection, 'orders', 2, OffsetSpec::first());
        $before = $requests->count();
        $consumer->close();

        self::assertCount(
            1,
            array_filter(
                array_slice($requests->all(), $before),
                static fn (object $request): bool => $request instanceof UnsubscribeRequestV1
            ),
            'Without automatic reconnect close() keeps its previous release attempt'
        );
    }

    public function testConsumerCloseDoesNotRedialTheAutoCommitStoreAfterALoss(): void
    {
        $requests = new CapturedObjects();
        $sent = new CapturedObjects();
        $released = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->method('isReconnectEnabled')->willReturn(true);
        $connection->method('isConnected')->willReturn(false);
        $connection->expects($this->never())->method('ensureConnected');
        $connection->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);

                return new stdClass();
            });
        $connection->method('sendMessage')
            ->willReturnCallback(function (object $request) use ($sent): void {
                $sent->add($request);
            });

        $consumer = new Consumer(
            $connection,
            'orders',
            4,
            OffsetSpec::first(),
            name: 'worker',
            autoCommit: 1,
            onClose: function (int $id) use (&$released): void {
                $released[] = $id;
            },
        );
        $this->markProcessed($consumer, 42);
        $before = $requests->count();

        $consumer->close();

        self::assertSame(
            [],
            array_values(array_filter(
                $sent->all(),
                static fn (object $request): bool => $request instanceof StoreOffsetRequestV1
            )),
            'close() must not redial to persist the final auto-commit offset'
        );
        self::assertSame(
            [],
            array_values(array_filter(
                array_slice($requests->all(), $before),
                static fn (object $request): bool => $request instanceof UnsubscribeRequestV1
            )),
            'close() must not redial to unsubscribe either'
        );
        self::assertSame([4], $released, 'The subscription id is still released');
        self::assertTrue($consumer->isClosed());
    }

    public function testConsumerCloseStillStoresTheAutoCommitOffsetWithoutReconnect(): void
    {
        $requests = new CapturedObjects();
        $sent = new CapturedObjects();

        $connection = $this->createMock(StreamConnection::class);
        $connection->method('isReconnectEnabled')->willReturn(false);
        $connection->method('isConnected')->willReturn(false);
        $connection->method('request')
            ->willReturnCallback(function (object $request) use ($requests): object {
                $requests->add($request);

                return new stdClass();
            });
        $connection->method('sendMessage')
            ->willReturnCallback(function (object $request) use ($sent): void {
                $sent->add($request);
            });

        $consumer = new Consumer(
            $connection,
            'orders',
            5,
            OffsetSpec::first(),
            name: 'worker',
            autoCommit: 1,
        );
        $this->markProcessed($consumer, 77);
        $before = $requests->count();

        $consumer->close();

        $storeOffsets = array_values(array_filter(
            $sent->all(),
            static fn (object $request): bool => $request instanceof StoreOffsetRequestV1
        ));
        self::assertCount(1, $storeOffsets, 'Without reconnect close() keeps its previous store attempt');
        /** @var StoreOffsetRequestV1 $store */
        $store = $storeOffsets[0];
        self::assertSame(77, $store->toArray()['offset'] ?? null);
        self::assertCount(
            1,
            array_filter(
                array_slice($requests->all(), $before),
                static fn (object $request): bool => $request instanceof UnsubscribeRequestV1
            )
        );
    }

    public function testConsumerCloseReleasesTheIdWhenTheAutoCommitStoreFails(): void
    {
        $released = [];

        $connection = $this->createMock(StreamConnection::class);
        $connection->method('isReconnectEnabled')->willReturn(false);
        $connection->method('isConnected')->willReturn(false);
        $connection->method('sendMessage')
            ->willThrowException(new ConnectionException('store failed'));

        $consumer = new Consumer(
            $connection,
            'orders',
            6,
            OffsetSpec::first(),
            name: 'worker',
            autoCommit: 1,
            onClose: function (int $id) use (&$released): void {
                $released[] = $id;
            },
        );
        $this->markProcessed($consumer, 9);

        try {
            $consumer->close();
            self::fail('A failing store on a non-reconnecting connection still propagates');
        } catch (ConnectionException $exception) {
            self::assertSame('store failed', $exception->getMessage());
        }

        self::assertSame([6], $released, 'The id is released even when the store throws');
        self::assertTrue($consumer->isClosed());
    }

    /**
     * Fake a consumer that already read a message, so close() would auto-commit.
     */
    private function markProcessed(Consumer $consumer, int $lastOffset): void
    {
        (new ReflectionProperty(Consumer::class, 'messagesProcessed'))->setValue($consumer, 1);
        (new ReflectionProperty(Consumer::class, 'lastOffset'))->setValue($consumer, $lastOffset);
        (new ReflectionProperty(Consumer::class, 'hasProcessedMessage'))->setValue($consumer, true);
    }

    public function testSuperStreamConsumerReadRecoversThroughTheSharedConnection(): void
    {
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses()
        );
        $streamConnection->method('request')->willReturnCallback(
            static function (object $request): object {
                if ($request instanceof PartitionsRequestV1) {
                    return new PartitionsResponseV1(['orders-0', 'orders-1']);
                }

                return new stdClass();
            }
        );
        $streamConnection->method('isReconnectEnabled')->willReturn(true);
        $streamConnection->method('isConnected')->willReturn(true);
        $streamConnection->expects($this->once())->method('ensureConnected');
        $reads = 0;
        $streamConnection->expects($this->exactly(2))
            ->method('readLoop')
            ->willReturnCallback(function () use (&$reads): int {
                $reads++;
                if ($reads === 1) {
                    throw new ConnectionException('Failed to read from socket: connection closed by peer');
                }

                return 0;
            });

        $connection = Connection::create(streamConnection: $streamConnection);
        $consumer = $connection->createSuperStreamConsumer('orders', OffsetSpec::first());

        self::assertSame([], $consumer->read(0.2), 'The shared read loop recovered and resumed');
    }

    public function testSuperStreamConsumerRethrowsWhenTheConnectionCannotBeRecovered(): void
    {
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses()
        );
        $streamConnection->method('request')->willReturnCallback(
            static function (object $request): object {
                if ($request instanceof PartitionsRequestV1) {
                    return new PartitionsResponseV1(['orders-0']);
                }

                return new stdClass();
            }
        );
        $streamConnection->method('isReconnectEnabled')->willReturn(true);
        $streamConnection->method('isConnected')->willReturn(false);
        $streamConnection->expects($this->once())->method('ensureConnected');
        $streamConnection->expects($this->once())
            ->method('readLoop')
            ->willThrowException(new ConnectionException('connection closed by peer'));

        $connection = Connection::create(streamConnection: $streamConnection);
        $consumer = $connection->createSuperStreamConsumer('orders', OffsetSpec::first());

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('connection closed by peer');
        $consumer->read(0.2);
    }

    public function testReconnectMarksSuperStreamProducerPartitionsStale(): void
    {
        // GitHub #1131: the partition list resolved at creation is stale after a
        // reconnect if the super stream changed during the outage.
        /** @var Closure|null $handler */
        $handler = null;
        $partitionsCalls = 0;
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturnCallback(
            static function (object $request) use (&$partitionsCalls): object {
                if ($request instanceof PartitionsRequestV1) {
                    $partitionsCalls++;
                    return new PartitionsResponseV1(
                        $partitionsCalls === 1 ? ['orders-0', 'orders-1'] : ['orders-0', 'orders-2']
                    );
                }

                return new stdClass();
            }
        );
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses(2)
        );
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setSocketTimeout');
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (Closure $registered) use (&$handler): void {
                $handler = $registered;
            });
        $streamConnection->method('connect');

        $connection = Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(
                maxAttempts: 2,
                maxElapsedSeconds: 1.0,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.002,
            ),
        );
        $producer = $connection->createSuperStreamProducer('orders');
        self::assertInstanceOf(SuperStreamProducer::class, $producer);
        self::assertSame(['orders-0', 'orders-1'], $producer->getPartitions());

        self::assertInstanceOf(Closure::class, $handler);
        $handler();

        self::assertTrue($producer->isPartitionsStale(), 'the reconnect must mark the partition list stale');
        $producer->refreshPartitions();
        self::assertSame(['orders-0', 'orders-2'], $producer->getPartitions());
    }

    public function testReconnectRefreshesSuperStreamConsumerPartitionsOnNextRead(): void
    {
        /** @var Closure|null $handler */
        $handler = null;
        $partitionsCalls = 0;
        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('request')->willReturnCallback(
            static function (object $request) use (&$partitionsCalls): object {
                if ($request instanceof PartitionsRequestV1) {
                    $partitionsCalls++;
                    return new PartitionsResponseV1(
                        $partitionsCalls === 1 ? ['orders-0', 'orders-1'] : ['orders-0', 'orders-2']
                    );
                }

                return new stdClass();
            }
        );
        $streamConnection->method('readMessage')->willReturnOnConsecutiveCalls(
            ...$this->handshakeResponses(2)
        );
        $streamConnection->method('getSocketTimeout')->willReturn(30.0);
        $streamConnection->method('setSocketTimeout');
        $streamConnection->method('setReconnectHandler')
            ->willReturnCallback(function (Closure $registered) use (&$handler): void {
                $handler = $registered;
            });
        $streamConnection->method('connect');

        $connection = Connection::create(
            streamConnection: $streamConnection,
            reconnect: new ReconnectSettings(
                maxAttempts: 2,
                maxElapsedSeconds: 1.0,
                initialBackoffSeconds: 0.001,
                maxBackoffSeconds: 0.002,
            ),
        );
        $consumer = $connection->createSuperStreamConsumer('orders', OffsetSpec::first());
        self::assertInstanceOf(SuperStreamConsumer::class, $consumer);
        self::assertSame(['orders-0', 'orders-1'], $consumer->getPartitions());

        self::assertInstanceOf(Closure::class, $handler);
        $handler();

        self::assertTrue($consumer->isPartitionsStale(), 'the reconnect must mark the partition list stale');
        $consumer->read(0.0);
        self::assertSame(['orders-0', 'orders-2'], $consumer->getPartitions());
        self::assertSame(['orders-0', 'orders-2'], array_keys($consumer->getConsumers()));
    }
    /**
     * The five responses Connection::create() and Connection::handshake() expect, per set.
     *
     * @return list<object>
     */
    private function handshakeResponses(int $sets = 1): array
    {
        $responses = [];
        for ($set = 0; $set < $sets; $set++) {
            $responses[] = new PeerPropertiesResponseV1();
            $responses[] = new SaslHandshakeResponseV1(['PLAIN']);
            $responses[] = new SaslAuthenticateResponseV1();
            $responses[] = new TuneRequestV1();
            $responses[] = new OpenResponseV1();
        }

        return $responses;
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Repro;

use Closure;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Internal\PollingSocket;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Support\FakeSocket;
use CrazyGoat\RabbitStream\Tests\Support\PollingScenario;
use CrazyGoat\RabbitStream\Tests\Support\RunsHighDescriptorProbe;
use CrazyGoat\RabbitStream\VO\TlsConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * GitHub #1061: a socket that stream_select() cannot wait on is polled. Most tests force the
 * polling mode on an ordinary socket; one holds more than 1024 descriptors for real.
 */
final class Issue1061Test extends TestCase
{
    use RunsHighDescriptorProbe;

    /** @var resource[] */
    private array $sockets = [];

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
        $this->sockets = [];
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function transports(): array
    {
        return ['tcp' => [false], 'tls' => [true]];
    }

    #[DataProvider('transports')]
    public function testForcedPollingReadsAndWritesAsSelectDoes(bool $tls): void
    {
        $this->requireProcessSupport($tls);

        $results = PollingScenario::run($tls, static function (StreamConnection $connection) use ($tls): void {
            (new ReflectionProperty($connection, 'polling'))->setValue($connection, new PollingSocket($tls));
        });

        self::assertSame(PollingScenario::EXPECTED, $results);
    }

    // The TCP case with a real high descriptor is in Issue938Test.
    public function testTlsSocketWithADescriptorAboveFdSetsizeReadsAndWrites(): void
    {
        $this->requireProcessSupport(true);

        [$stdout] = $this->runHighDescriptorProbe(__DIR__ . '/../Support/HighDescriptorProbe.php', ['tls']);

        self::assertSame(PollingScenario::EXPECTED, json_decode($stdout, true));
    }

    public function testSwitchWorksWithAThrowingErrorHandlerAndHtmlErrors(): void
    {
        [$stdout] = $this->runHighDescriptorProbe(__DIR__ . '/../Support/HighDescriptorSwitchProbe.php');

        self::assertSame(
            ['frame' => 'ab', 'levels' => ['notice'], 'htmlWarning' => true],
            json_decode($stdout, true),
            $stdout
        );
    }

    public function testWriteTimeoutWithNothingSentIsATimeoutException(): void
    {
        [$connection, $socket] = $this->pollingConnection();
        stream_set_blocking($socket, false);
        while ((int) fwrite($socket, str_repeat('x', 65536)) > 0) {
            // Fill the send buffer.
        }

        $start = microtime(true);
        try {
            $connection->sendFrame("\x00\x00\x00\x02ab", 0.2);
            self::fail('The full socket cannot accept the frame');
        } catch (TimeoutException $exception) {
            self::assertSame('Write timeout: connection not ready for writing', $exception->getMessage());
        }

        self::assertEqualsWithDelta(0.2, microtime(true) - $start, 0.15);
        self::assertTrue($connection->isConnected());
    }

    public function testWriteToAClosedPeerFails(): void
    {
        [$connection, , $peer] = $this->pollingConnection();
        fclose($peer);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Failed to write to socket');

        $connection->sendFrame("\x00\x00\x00\x02ab");
    }

    public function testSignalsDoNotLengthenAReadTimeout(): void
    {
        [$connection] = $this->pollingConnection();
        $signals = 0;

        $elapsed = $this->withSignalDuring(
            static function () use (&$signals): void {
                $signals++;
            },
            static function () use ($connection): void {
                self::assertNull($connection->readFrame(0.3));
            }
        );

        self::assertEqualsWithDelta(0.3, $elapsed, 0.15);
        self::assertSame(1, $signals);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function waitingReads(): array
    {
        return ['readFrame' => ['readFrame'], 'readLoop' => ['readLoop']];
    }

    // The signal arrives well inside the one-second slice of a wait, so only the abort ends it early.
    #[DataProvider('waitingReads')]
    public function testStopFromASignalHandlerEndsAPolledWait(string $method): void
    {
        [$connection] = $this->pollingConnection();

        $elapsed = $this->withSignalDuring(
            static function () use ($connection): void {
                $connection->stop();
            },
            static function () use ($connection, $method): void {
                $method === 'readFrame' ? $connection->readFrame(5.0) : $connection->readLoop(timeout: 5.0);
            }
        );

        self::assertLessThan(0.6, $elapsed);
    }

    public function testCloseFromASignalHandlerDuringAReadReportsNotConnected(): void
    {
        [$connection, , $peer] = $this->pollingConnection();
        fwrite($peer, "\x00\x00\x00\x08ab");

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');

        $this->withSignalDuring(
            static function () use ($connection): void {
                $connection->close();
            },
            static function () use ($connection): void {
                $connection->readFrame(2.0);
            }
        );
    }

    public function testCloseFromASignalHandlerDuringAWriteReportsNotConnected(): void
    {
        [$connection] = $this->pollingConnection();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');

        $this->withSignalDuring(
            static function () use ($connection): void {
                $connection->close();
            },
            static function () use ($connection): void {
                // More than the socket buffers hold, and the peer does not read.
                $connection->sendFrame(str_repeat('a', 16 * 1024 * 1024));
            }
        );
    }

    public function testReconnectAfterATransportFailureDropsThePollingState(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $this->sockets[] = $server;
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $connection = new StreamConnection('127.0.0.1', $port);
        (new ReflectionProperty($connection, 'polling'))->setValue($connection, new PollingSocket(false));

        // As after a transport failure: not connected, and close() was not called.
        $connection->connect();

        self::assertNull((new ReflectionProperty($connection, 'polling'))->getValue($connection));
        $connection->close();
    }

    /**
     * @return array<string, array{float|null}>
     */
    public static function writeTimeouts(): array
    {
        return ['sendFrame timeout' => [0.1], 'socketTimeout only' => [null]];
    }

    #[DataProvider('writeTimeouts')]
    public function testPolledTlsWriteTimeoutClosesTheConnection(?float $timeout): void
    {
        $connection = $this->stalledConnection(new TlsConfig(), socketTimeout: $timeout === null ? 0.1 : 1.0);

        try {
            $connection->sendFrame("\x00\x00\x00\x02ab", $timeout);
            self::fail('Nothing is accepted');
        } catch (ConnectionException $exception) {
            self::assertNotInstanceOf(TimeoutException::class, $exception);
            self::assertStringStartsWith(
                'Write timed out after 0.1s with a TLS record still pending (0 of 6 bytes accepted)',
                $exception->getMessage()
            );
        }

        self::assertFalse($connection->isConnected());
    }

    public function testPolledPlainWriteTimeoutKeepsTheConnection(): void
    {
        $connection = $this->stalledConnection(null, socketTimeout: 0.1);

        try {
            $connection->sendFrame("\x00\x00\x00\x02ab");
            self::fail('Nothing is accepted');
        } catch (TimeoutException $exception) {
            self::assertStringStartsWith('Write timed out after 0.1s: no bytes', $exception->getMessage());
        }

        self::assertTrue($connection->isConnected());
    }

    public function testSocketTimeoutStartsAtTheFirstAcceptedByte(): void
    {
        [$connection] = $this->pollingConnection();
        $connection->setSocketTimeout(0.3);

        $start = microtime(true);
        try {
            $connection->sendFrame(str_repeat('x', 8 * 1024 * 1024), 0.1);
            self::fail('The peer does not read');
        } catch (ConnectionException $exception) {
            self::assertStringStartsWith(
                'Write timed out after 0.3s with a partial frame',
                $exception->getMessage()
            );
        }

        self::assertGreaterThan(0.25, microtime(true) - $start);
    }

    public function testTlsAlertSeenByAReadAttemptIsReported(): void
    {
        $connection = $this->stalledConnection(new TlsConfig(), socketTimeout: 1.0, alert: true);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageMatches('/^TLS peer rejected the connection: .*certificate required/');

        $connection->readFrame(1.0);
    }

    public function testCloseDropsThePollingState(): void
    {
        [$connection, , $peer] = $this->pollingConnection();
        fwrite($peer, "\x00\x00\x00\x02ab");
        self::assertNotNull($connection->readFrame(1.0));

        $connection->close();

        self::assertNull((new ReflectionProperty($connection, 'polling'))->getValue($connection));
    }

    /**
     * A connection in polling mode over one end of a socket pair.
     *
     * @return array{StreamConnection, resource, resource} The connection, its socket and the peer
     */
    private function pollingConnection(): array
    {
        $domain = DIRECTORY_SEPARATOR === '\\' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($pair);
        [$socket, $peer] = $pair;
        stream_set_blocking($socket, false);
        $this->sockets = [$socket, $peer];

        $connection = new StreamConnection();
        (new ReflectionProperty($connection, 'stream'))->setValue($connection, $socket);
        (new ReflectionProperty($connection, 'connected'))->setValue($connection, true);
        (new ReflectionProperty($connection, 'polling'))->setValue($connection, new PollingSocket(false));

        return [$connection, $socket, $peer];
    }

    /**
     * A polling connection over a {@see FakeSocket}, which accepts no byte.
     */
    private function stalledConnection(?TlsConfig $tls, float $socketTimeout, bool $alert = false): StreamConnection
    {
        $stream = FakeSocket::open($alert ? FakeSocket::ALERT : FakeSocket::STALLED);
        $this->sockets[] = $stream;
        $connection = new StreamConnection(socketTimeout: $socketTimeout, tls: $tls);
        (new ReflectionProperty($connection, 'stream'))->setValue($connection, $stream);
        (new ReflectionProperty($connection, 'connected'))->setValue($connection, true);
        $polling = new PollingSocket($tls instanceof TlsConfig);
        (new ReflectionProperty($connection, 'polling'))->setValue($connection, $polling);

        return $connection;
    }

    /**
     * Run $action while SIGALRM arrives 0.1 s after its start.
     *
     * @return float The seconds that $action took
     */
    private function withSignalDuring(Closure $handler, Closure $action): float
    {
        if (!function_exists('pcntl_signal') || !function_exists('proc_open')) {
            self::markTestSkipped('ext-pcntl and proc_open() are required');
        }
        $async = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, $handler, false);
        $sender = proc_open(['/bin/sh', '-c', 'sleep 0.1; kill -ALRM ' . getmypid()], [], $pipes);
        self::assertNotFalse($sender);
        try {
            $start = microtime(true);
            $action();

            return microtime(true) - $start;
        } finally {
            proc_close($sender);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }
    }

    private function requireProcessSupport(bool $tls): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open() is required to run the peer process.');
        }
        if ($tls && !extension_loaded('openssl')) {
            self::markTestSkipped('ext-openssl is required for TLS.');
        }
    }
}

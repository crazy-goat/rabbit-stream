<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Repro;

use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Internal\PollingSocket;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Support\PollingScenario;
use CrazyGoat\RabbitStream\Tests\Support\RunsHighDescriptorProbe;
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

    #[DataProvider('transports')]
    public function testSocketWithADescriptorAboveFdSetsizeReadsAndWrites(bool $tls): void
    {
        $this->requireProcessSupport($tls);

        [$stdout] = $this->runHighDescriptorProbe(
            __DIR__ . '/../Support/HighDescriptorProbe.php',
            [$tls ? 'tls' : 'tcp']
        );

        self::assertSame(PollingScenario::EXPECTED, json_decode($stdout, true));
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

    public function testSignalsDoNotLengthenAReadTimeoutAndStopEndsIt(): void
    {
        if (!function_exists('pcntl_alarm')) {
            self::markTestSkipped('ext-pcntl is required');
        }
        [$connection] = $this->pollingConnection();
        $async = pcntl_async_signals(true);
        $signals = 0;
        try {
            pcntl_signal(SIGALRM, static function () use (&$signals): void {
                $signals++;
            }, false);
            pcntl_alarm(1);
            $start = microtime(true);
            self::assertNull($connection->readFrame(1.3));
            self::assertEqualsWithDelta(1.3, microtime(true) - $start, 0.2);
            self::assertSame(1, $signals);

            pcntl_signal(SIGALRM, static function () use ($connection): void {
                $connection->stop();
            }, false);
            foreach (['readFrame', 'readLoop'] as $method) {
                pcntl_alarm(1);
                $start = microtime(true);
                $method === 'readFrame' ? $connection->readFrame(5.0) : $connection->readLoop(timeout: 5.0);
                self::assertLessThan(1.5, microtime(true) - $start, $method);
            }
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }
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

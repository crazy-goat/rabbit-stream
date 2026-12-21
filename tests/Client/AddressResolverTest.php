<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Contract\AddressResolverInterface;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Response\CloseResponseV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\Response\SaslAuthenticateResponseV1;
use CrazyGoat\RabbitStream\Response\SaslHandshakeResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Util\RecordingLogger;
use CrazyGoat\RabbitStream\VO\KeyValue;
use CrazyGoat\RabbitStream\VO\TlsConfig;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * The address resolver of Connection::create() (GitHub #914, part 2).
 *
 * The resolver maps the address the caller names to the address the initial
 * connection dials. It runs once, before the socket opens; a null resolver
 * keeps the caller's address, and an injected StreamConnection bypasses it
 * like the other construction options.
 */
final class AddressResolverTest extends TestCase
{
    private string $serverScript = '';

    /** @var resource|null */
    private $serverProcess;

    /** @var array<int, resource> */
    private array $serverPipes = [];

    protected function tearDown(): void
    {
        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->serverPipes = [];

        if (is_resource($this->serverProcess)) {
            proc_terminate($this->serverProcess);
            proc_close($this->serverProcess);
        }
        $this->serverProcess = null;

        if ($this->serverScript !== '' && is_file($this->serverScript)) {
            unlink($this->serverScript);
        }
        $this->serverScript = '';
    }

    public function testResolverMapsTheAddressTheClientDials(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the fake broker');
        }

        $port = $this->startFakeBroker();
        $resolver = new class ($port) implements AddressResolverInterface {
            /** @var list<array{string, int}> */
            public array $calls = [];

            public function __construct(private readonly int $port)
            {
            }

            public function resolve(string $host, int $port): array
            {
                $this->calls[] = [$host, $port];

                return ['127.0.0.1', $this->port];
            }
        };

        try {
            Connection::create(
                host: 'broker.invalid',
                port: 6552,
                socketTimeout: 2.0,
                addressResolver: $resolver,
            );
            self::fail('Expected ConnectionException: the fake broker closes after the first frame');
        } catch (ConnectionException) {
            // Expected: the fake broker is not a stream broker.
        }

        self::assertSame(
            [['broker.invalid', 6552]],
            $resolver->calls,
            'the resolver runs once with the address the caller named'
        );
        self::assertSame(
            "accepted\n",
            $this->serverLine(),
            'the dial reached the resolved address, not the name the caller passed'
        );
    }

    public function testChangedMappingIsLoggedOnceWithBothAddresses(): void
    {
        $logger = new RecordingLogger();
        $resolver = new class implements AddressResolverInterface {
            public function resolve(string $host, int $port): array
            {
                return ['10.1.2.3', 5553];
            }
        };

        $result = $this->resolveDialAddress($resolver, 'streams.example.com', 5552, $logger);

        self::assertSame(['10.1.2.3', 5553], $result);
        self::assertSame(['Address resolver mapped the connection target'], $logger->debugMessages());
        self::assertSame(
            [[
                'host' => 'streams.example.com',
                'port' => 5552,
                'dialHost' => '10.1.2.3',
                'dialPort' => 5553,
            ]],
            $logger->debugContexts()
        );
        self::assertSame([], $logger->warningMessages());
    }

    public function testIdentityMappingIsNotLogged(): void
    {
        $logger = new RecordingLogger();
        $resolver = new class implements AddressResolverInterface {
            public function resolve(string $host, int $port): array
            {
                return [$host, $port];
            }
        };

        $result = $this->resolveDialAddress($resolver, 'streams.example.com', 5552, $logger);

        self::assertSame(['streams.example.com', 5552], $result);
        self::assertSame([], $logger->debugMessages());
    }

    public function testResolverExceptionPropagatesUnchanged(): void
    {
        $failure = new RuntimeException('resolver failed');
        $resolver = new class ($failure) implements AddressResolverInterface {
            public function __construct(private readonly RuntimeException $failure)
            {
            }

            public function resolve(string $host, int $port): array
            {
                throw $this->failure;
            }
        };

        try {
            Connection::create(host: 'broker.invalid', addressResolver: $resolver);
            self::fail('Expected the resolver exception to escape create()');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e, 'the resolver exception must escape unchanged');
        }
    }

    public function testResolverIsIgnoredWhenAStreamConnectionIsInjected(): void
    {
        $resolver = new class implements AddressResolverInterface {
            public bool $called = false;

            public function resolve(string $host, int $port): array
            {
                $this->called = true;

                return ['127.0.0.1', 1];
            }
        };

        $connection = $this->createFromHandshake(new OpenResponseV1(), $resolver);

        self::assertFalse($resolver->called, 'an injected StreamConnection owns its own address');
        $connection->close();
    }

    public function testCreateExposesTheAdvertisedAddress(): void
    {
        $openResponse = new OpenResponseV1(
            new KeyValue('advertised_host', 'broker-1.example'),
            new KeyValue('advertised_port', '5553'),
        );

        $connection = $this->createFromHandshake($openResponse);

        self::assertSame('broker-1.example', $connection->getAdvertisedHost());
        self::assertSame(5553, $connection->getAdvertisedPort());
        $connection->close();
    }

    public function testAdvertisedAddressIsNullWhenTheBrokerSendsNone(): void
    {
        $connection = $this->createFromHandshake(new OpenResponseV1());

        self::assertNull($connection->getAdvertisedHost());
        self::assertNull($connection->getAdvertisedPort());
        $connection->close();
    }

    /**
     * The interface return type is only a promise: a resolver is application
     * code, so a value that does not hold a host and a port must be rejected
     * before the socket opens, as a library InvalidArgumentException.
     *
     * @dataProvider invalidResolutions
     * @param array<int, mixed> $resolution
     */
    public function testInvalidResolutionIsRejectedBeforeTheSocketOpens(
        array $resolution,
        string $expectedMessage
    ): void {
        $resolver = new class ($resolution) implements AddressResolverInterface {
            /** @param array<int, mixed> $resolution */
            public function __construct(private readonly array $resolution)
            {
            }

            /** @return array{string, int} */
            public function resolve(string $host, int $port): array
            {
                /** @var array{string, int} $invalid */
                $invalid = $this->resolution;

                return $invalid;
            }
        };

        try {
            Connection::create(addressResolver: $resolver);
            self::fail('Expected the resolver result to be rejected');
        } catch (InvalidArgumentException $e) {
            self::assertSame($expectedMessage, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{array<int, mixed>, string}>
     */
    public static function invalidResolutions(): array
    {
        $hostMessage = 'The address resolver must return a non-empty host as the first element';
        $portMessage = 'The address resolver must return a port between 1 and 65535 as the second element';

        return [
            'missing port' => [['127.0.0.1'], $portMessage],
            'empty host' => [['', 5552], $hostMessage],
            'non-string host' => [[5552, 5552], $hostMessage],
            'port zero' => [['127.0.0.1', 0], $portMessage],
            'port above 65535' => [['127.0.0.1', 65536], $portMessage],
            'string port' => [['127.0.0.1', '5552'], $portMessage],
        ];
    }

    /**
     * A resolver changes the address that is dialed, not the name the
     * certificate must be issued for: the caller's host stays the TLS peer
     * name unless TlsConfig::$peerName names another one.
     */
    public function testTlsPeerNameStaysTheCallersHost(): void
    {
        self::assertNull($this->dialTlsConfig(null, 'broker.example', '10.0.0.5'));

        $unchanged = new TlsConfig(peerName: 'broker.example');
        self::assertSame($unchanged, $this->dialTlsConfig($unchanged, 'broker.example', '10.0.0.5'));

        $explicit = new TlsConfig();
        self::assertSame($explicit, $this->dialTlsConfig($explicit, 'broker.example', 'broker.example'));

        $tls = new TlsConfig(
            cafile: '/ca.pem',
            localCert: '/client.pem',
            localPk: '/client-key.pem',
            passphrase: 'secret-pass',
            verifyPeer: false,
            verifyPeerName: false,
        );
        $resolved = $this->dialTlsConfig($tls, 'broker.example', '10.0.0.5');

        self::assertInstanceOf(TlsConfig::class, $resolved);
        self::assertNotSame($tls, $resolved);
        self::assertSame('broker.example', $resolved->peerName);
        self::assertSame('/ca.pem', $resolved->cafile);
        self::assertSame('/client.pem', $resolved->localCert);
        self::assertSame('/client-key.pem', $resolved->localPk);
        self::assertSame('secret-pass', $resolved->getPassphrase());
        self::assertFalse($resolved->verifyPeer);
        self::assertFalse($resolved->verifyPeerName);
    }

    /**
     * Build a Connection from a mocked StreamConnection that answers the
     * handshake, so create() returns normally without a socket.
     */
    private function createFromHandshake(
        OpenResponseV1 $openResponse,
        ?AddressResolverInterface $addressResolver = null
    ): Connection {
        $responses = [
            new PeerPropertiesResponseV1(),
            new SaslHandshakeResponseV1(['PLAIN']),
            new SaslAuthenticateResponseV1(),
            new TuneRequestV1(),
            $openResponse,
            new CloseResponseV1(),
        ];
        $index = 0;

        $streamConnection = $this->createMock(StreamConnection::class);
        $streamConnection->method('sendMessage');
        $streamConnection->method('close');
        $streamConnection->method('request')->willReturn(new CloseResponseV1());
        $streamConnection->method('readMessage')
            ->willReturnCallback(function () use (&$responses, &$index): object {
                return $responses[$index++];
            });

        return Connection::create(
            streamConnection: $streamConnection,
            addressResolver: $addressResolver,
        );
    }

    /**
     * Run the private dial-address step directly, so the debug record and the
     * resolver call can be asserted without opening a socket.
     *
     * @return array{string, int}
     */
    private function resolveDialAddress(
        ?AddressResolverInterface $addressResolver,
        string $host,
        int $port,
        RecordingLogger $logger
    ): array {
        $method = new ReflectionMethod(Connection::class, 'resolveDialAddress');
        $result = $method->invoke(null, $addressResolver, $host, $port, $logger);
        if (!is_array($result)) {
            throw new RuntimeException('Expected array from resolveDialAddress()');
        }
        /** @var array{string, int} $result */
        return $result;
    }

    private function dialTlsConfig(?TlsConfig $tls, string $host, string $dialHost): ?TlsConfig
    {
        $method = new ReflectionMethod(Connection::class, 'dialTlsConfig');
        $result = $method->invoke(null, $tls, $host, $dialHost);
        self::assertTrue($result === null || $result instanceof TlsConfig);

        return $result;
    }

    /**
     * Start a plain TCP listener in a child process that accepts one connection,
     * reads the first frame and closes. It writes "ready" once it listens and
     * "accepted" once a client reaches it. Return its port.
     */
    private function startFakeBroker(): int
    {
        $this->serverScript = sys_get_temp_dir() . '/rs-914-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($this->serverScript, <<<'PHP'
            <?php
            [, $port] = $argv;
            $server = stream_socket_server('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage);
            if ($server === false) {
                exit(1);
            }
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $client = @stream_socket_accept($server, 5.0);
            if ($client !== false) {
                fwrite(STDOUT, "accepted\n");
                fflush(STDOUT);
                fread($client, 1024);
                fclose($client);
            }
            fclose($server);
            PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($probe, "Cannot listen: {$errorMessage} ({$errorCode})");
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $this->serverScript, (string) $port],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process, 'Cannot start the fake broker');
        $this->serverProcess = $process;
        $this->serverPipes = $pipes;

        self::assertSame("ready\n", $this->serverLine(), 'The fake broker did not start');

        return $port;
    }

    /** Read one line from the fake broker's standard output. */
    private function serverLine(): string
    {
        $stdout = $this->serverPipes[1] ?? null;
        self::assertIsResource($stdout, 'The fake broker has no output pipe');
        stream_set_timeout($stdout, 5);
        $line = fgets($stdout);
        self::assertIsString($line, 'The fake broker did not answer in time');

        return $line;
    }
}

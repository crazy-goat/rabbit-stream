<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Enum\SaslMechanismEnum;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Internal\ResponseListeners;
use CrazyGoat\RabbitStream\Request\SaslAuthenticateRequestV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Response\CloseResponseV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\Response\SaslAuthenticateResponseV1;
use CrazyGoat\RabbitStream\Response\SaslHandshakeResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\KeyValue;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;

/** Renewal of the credentials of an open connection, and the credentials provider (#1157). */
final class CredentialRenewalTest extends TestCase
{
    /** @var list<string> SASL responses sent, by handshake and by renewal */
    private array $sent = [];

    /** @var (Closure(SaslAuthenticateRequestV1, float): object)|null */
    private ?Closure $reply = null;

    private ?Closure $reconnectHandler = null;

    private bool $connected = true;

    private int $closes = 0;

    private ?string $brokerVersion = '4.1.0';

    private bool $thrownByHandler = false;

    private ?ProtocolException $handshakeFailure = null;

    /** Stands for an application callback that runs at the end of a reconnect. */
    private ?Closure $afterReconnect = null;

    public function testRenewalSendsPlainWithTheOriginalUsername(): void
    {
        $connection = $this->connect(user: 'app', password: 'first');

        $connection->renewCredentials('second');

        self::assertSame(["\0app\0first", "\0app\0second"], $this->sent);
        self::assertSame(0, $this->closes);
    }

    public function testReconnectUsesTheRenewedPassword(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $connection->renewCredentials('second');

        $this->reconnect();

        self::assertSame("\0guest\0second", $this->sent[2]);
    }

    public function testProviderIsAskedForEveryConnectAndReconnect(): void
    {
        $tokens = ['one', 'two', 'three'];
        $connection = $this->connect(
            provider: function () use (&$tokens): string {
                return (string) array_shift($tokens);
            },
            reconnect: true
        );
        $connection->renewCredentials('renewed');

        $this->reconnect();
        $this->reconnect();

        self::assertSame(["\0guest\0one", "\0guest\0renewed", "\0guest\0two", "\0guest\0three"], $this->sent);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidProviderResults(): iterable
    {
        yield 'empty string' => [''];
        yield 'null' => [null];
        yield 'not a string' => [42];
    }

    #[DataProvider('invalidProviderResults')]
    public function testInvalidProviderResultIsRejectedBeforeAnythingIsSent(mixed $result): void
    {
        try {
            $this->connect(provider: fn (): mixed => $result);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('non-empty password string', $exception->getMessage());
        }
        self::assertSame([], $this->sent);
    }

    public function testProviderExceptionPropagatesUnchanged(): void
    {
        $failure = new RuntimeException('token endpoint is down');

        $this->expectExceptionObject($failure);
        $this->connect(provider: function () use ($failure): never {
            throw $failure;
        });
    }

    public function testProviderFailureDuringReconnectPropagatesAndClosesTheSocket(): void
    {
        $calls = 0;
        $this->connect(
            provider: function () use (&$calls): string {
                if (++$calls > 1) {
                    throw new RuntimeException('token endpoint is down');
                }

                return 'token';
            },
            reconnect: true
        );
        $closes = $this->closes;

        try {
            $this->reconnect();
            self::fail('Expected the provider exception');
        } catch (RuntimeException $exception) {
            self::assertSame('token endpoint is down', $exception->getMessage());
        }
        self::assertGreaterThan($closes + 1, $this->closes);
    }

    public function testPasswordTogetherWithProviderIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not both');

        $this->connect(password: 'secret', provider: fn (): string => 'token');
    }

    public function testProviderWithAMechanismWithoutPasswordIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PLAIN');

        $this->connect(provider: fn (): string => 'token', mechanism: SaslMechanismEnum::ANONYMOUS);
    }

    /** @return iterable<string, array{SaslMechanismEnum}> */
    public static function mechanismsWithoutPassword(): iterable
    {
        yield 'EXTERNAL' => [SaslMechanismEnum::EXTERNAL];
        yield 'ANONYMOUS' => [SaslMechanismEnum::ANONYMOUS];
    }

    #[DataProvider('mechanismsWithoutPassword')]
    public function testMechanismWithoutPasswordIsRefusedBeforeSending(SaslMechanismEnum $mechanism): void
    {
        $connection = $this->connect(mechanism: $mechanism);

        try {
            $connection->renewCredentials('token');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString($mechanism->value, $exception->getMessage());
        }
        self::assertCount(1, $this->sent);
    }

    public function testEmptyPasswordAndZeroTimeoutAreRefused(): void
    {
        $connection = $this->connect();

        foreach ([['', 1.0], ['x', 0.0]] as [$password, $timeout]) {
            try {
                $connection->renewCredentials($password, $timeout);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }
        }
        self::assertCount(1, $this->sent);
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function brokerVersions(): iterable
    {
        yield '3.12' => ['3.12.14', false];
        yield '3.13' => ['3.13.0', true];
        yield '4.0 pre-release' => ['4.0.0-rc.1', true];
        yield 'not reported' => [null, true];
        yield 'unparseable' => ['unknown', true];
    }

    #[DataProvider('brokerVersions')]
    public function testBrokerVersionGate(?string $version, bool $supported): void
    {
        $this->brokerVersion = $version;
        $connection = $this->connect();

        try {
            $connection->renewCredentials('new');
            self::assertTrue($supported);
        } catch (ProtocolException $exception) {
            self::assertFalse($supported);
            self::assertStringContainsString('3.13.0', $exception->getMessage());
        }
        self::assertCount($supported ? 2 : 1, $this->sent);
        self::assertSame(0, $this->closes);
    }

    public function testRejectedPasswordClosesTheSocketAndIsNotStored(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $this->reply = static function (SaslAuthenticateRequestV1 $request): never {
            $rejection = new ProtocolException(
                'Unexpected response code: 0x0008',
                responseCode: ResponseCodeEnum::AUTHENTICATION_FAILURE
            );
            (ResponseListeners::of($request) ?? self::fail('No listener'))($rejection);

            throw $rejection;
        };

        try {
            $connection->renewCredentials('pw-S3cr3t');
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException $exception) {
            self::assertSame(ResponseCodeEnum::AUTHENTICATION_FAILURE, $exception->getResponseCode());
            self::assertStringNotContainsString('pw-S3cr3t', (string) $exception);
        }
        self::assertSame(1, $this->closes);

        $this->reconnect();
        self::assertSame("\0guest\0first", $this->sent[2]);
    }

    /** @return iterable<string, array{ConnectionException}> */
    public static function lostReplies(): iterable
    {
        yield 'timeout' => [new TimeoutException('Read timeout')];
        yield 'socket closed' => [new ConnectionException('Connection closed')];
    }

    #[DataProvider('lostReplies')]
    public function testUnknownVerdictClosesTheSocket(ConnectionException $failure): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $this->reply = static function () use ($failure): never {
            throw $failure;
        };

        try {
            $connection->renewCredentials('second', 0.5);
            self::fail('Expected the transport failure');
        } catch (ConnectionException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertSame(1, $this->closes);

        $this->reconnect();
        self::assertSame("\0guest\0first", $this->sent[2]);
    }

    public function testHandlerExceptionAfterTheOkKeepsTheConnectionAndStoresThePassword(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $this->reply = static function (SaslAuthenticateRequestV1 $request): never {
            (ResponseListeners::of($request) ?? self::fail('No listener'))(new SaslAuthenticateResponseV1());

            throw new LogicException('handler failed');
        };

        try {
            $connection->renewCredentials('second');
            self::fail('Expected the handler exception');
        } catch (LogicException) {
        }
        self::assertSame(0, $this->closes);

        $this->reconnect();
        self::assertSame("\0guest\0second", $this->sent[2]);
    }

    public function testRenewalOnALostConnectionReconnectsWithTheNewPassword(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $this->connected = false;

        $connection->renewCredentials('second');

        self::assertSame(["\0guest\0first", "\0guest\0second"], $this->sent);
    }

    public function testRenewalAfterCloseIsRefused(): void
    {
        $connection = $this->connect();
        $connection->close();

        $this->expectException(ConnectionException::class);
        $connection->renewCredentials('new');
    }

    public function testDumpsOfTheConnectionDoNotShowThePassword(): void
    {
        $connection = $this->connect(password: 'pw-S3cr3t', reconnect: true);
        $connection->renewCredentials('pw-S3cr3t-2');
        $this->sent = []; // the mock holds this test case, and so the recorded frames

        ob_start();
        var_dump($connection, $this->reconnectHandler);
        $dump = ob_get_clean() . print_r($connection, true);

        self::assertStringNotContainsString('pw-S3cr3t', $dump);
    }

    public function testDumpsDuringARenewalDoNotShowThePassword(): void
    {
        $connection = $this->connect(reconnect: true);
        $dump = '';
        $this->reply = function (SaslAuthenticateRequestV1 $request) use (&$dump, $connection): object {
            $this->sent = []; // the mock holds this test case, and so the recorded frames
            $listener = ResponseListeners::of($request);
            self::assertNotNull($listener);
            ob_start();
            // StreamConnection holds the listener until the reply is read; here it is a mock.
            var_dump($connection, $request, $listener);
            $dump = ob_get_clean() . print_r([$connection, $request, $listener], true);

            return $this->ok($request);
        };

        $connection->renewCredentials('pw-S3cr3t');

        self::assertNotSame('', $dump);
        self::assertStringNotContainsString('pw-S3cr3t', $dump);
    }

    public function testRenewalPasswordIsASensitiveParameter(): void
    {
        foreach ([[Connection::class, 'renewCredentials', 0], [Connection::class, 'create', 20]] as [$c, $m, $i]) {
            $parameter = (new ReflectionMethod($c, $m))->getParameters()[$i];
            self::assertNotEmpty($parameter->getAttributes(SensitiveParameter::class), $parameter->getName());
        }
    }

    public function testNestedRenewalWinsOverTheOuterOne(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $outer = null;
        $this->reply = function (SaslAuthenticateRequestV1 $request) use (&$outer, &$connection): object {
            if (!$outer instanceof SaslAuthenticateRequestV1) {
                $outer = $request;
                // A push handler that runs while the outer call waits.
                $connection->renewCredentials('inner');

                return new SaslAuthenticateResponseV1();
            }
            // The wire order: the outer OK is read before the inner one.
            $this->ok($outer);

            return $this->ok($request);
        };

        $connection->renewCredentials('outer');
        $this->reconnect();

        self::assertSame("\0guest\0inner", $this->sent[3]);
    }

    public function testRenewalByACallbackOfTheReconnectWins(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $this->connected = false;
        $this->afterReconnect = function () use (&$connection): void {
            $connection->renewCredentials('newest');
            // Lost again while the outer call is still reconnecting.
            $this->reconnect();
        };

        $connection->renewCredentials('second');

        self::assertSame(
            ["\0guest\0first", "\0guest\0second", "\0guest\0newest", "\0guest\0newest"],
            $this->sent
        );
    }

    public function testRenewalByReconnectStoresThePasswordEvenIfACallbackThrows(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $this->connected = false;
        $this->afterReconnect = static function (): never {
            throw new LogicException('callback failed');
        };

        try {
            $connection->renewCredentials('second');
            self::fail('Expected the callback exception');
        } catch (LogicException) {
        }
        $this->reconnect();

        self::assertSame("\0guest\0second", $this->sent[2]);
    }

    public function testRejectedRenewalByReconnectStoresNothing(): void
    {
        $connection = $this->connect(password: 'first', reconnect: true);
        $this->connected = false;
        $this->handshakeFailure = new ProtocolException(
            'Unexpected response code: 0x0008',
            responseCode: ResponseCodeEnum::AUTHENTICATION_FAILURE
        );

        try {
            $connection->renewCredentials('wrong');
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException $exception) {
            self::assertSame(ResponseCodeEnum::AUTHENTICATION_FAILURE, $exception->getResponseCode());
        }
        $this->reconnect();

        self::assertSame("\0guest\0first", $this->sent[2]);
    }

    public function testOtherProtocolFailureOfARenewalByReconnectIsNotWrapped(): void
    {
        $connection = $this->connect(reconnect: true);
        $this->connected = false;
        $this->handshakeFailure = $failure = new ProtocolException(
            'No access to the virtual host',
            responseCode: ResponseCodeEnum::VIRTUAL_HOST_ACCESS_FAILURE
        );

        $this->expectExceptionObject($failure);
        $connection->renewCredentials('second');
    }

    public function testUnreadableReplyClosesTheSocket(): void
    {
        $connection = $this->connect();
        $this->reply = static function (SaslAuthenticateRequestV1 $request): never {
            $failure = new DeserializationException('broken reply');
            (ResponseListeners::of($request) ?? self::fail('No listener'))($failure);

            throw $failure;
        };

        try {
            $connection->renewCredentials('second');
            self::fail('Expected DeserializationException');
        } catch (DeserializationException) {
        }
        self::assertSame(1, $this->closes);
    }

    #[DataProvider('lostReplies')]
    public function testHandlerExceptionOfAnyClassLeavesTheConnectionOpen(ConnectionException $failure): void
    {
        $connection = $this->connect();
        $this->thrownByHandler = true;
        $this->reply = static function () use ($failure): never {
            throw $failure;
        };

        try {
            $connection->renewCredentials('second');
            self::fail('Expected the handler exception');
        } catch (ConnectionException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertSame(0, $this->closes);
    }

    private function ok(SaslAuthenticateRequestV1 $request): SaslAuthenticateResponseV1
    {
        $response = new SaslAuthenticateResponseV1();
        (ResponseListeners::of($request) ?? self::fail('No listener'))($response);

        return $response;
    }

    private function reconnect(): void
    {
        self::assertNotNull($this->reconnectHandler);
        ($this->reconnectHandler)();
    }

    private function connect(
        string $user = 'guest',
        string $password = 'guest',
        ?Closure $provider = null,
        ?SaslMechanismEnum $mechanism = null,
        bool $reconnect = false,
    ): Connection {
        /** @var StreamConnection&MockObject $stream */
        $stream = $this->createMock(StreamConnection::class);
        $step = 0;
        $handshake = fn (): array => [
            new PeerPropertiesResponseV1(
                ...($this->brokerVersion === null ? [] : [new KeyValue('version', $this->brokerVersion)])
            ),
            new SaslHandshakeResponseV1(['PLAIN', 'EXTERNAL', 'ANONYMOUS']),
            new SaslAuthenticateResponseV1(),
            new TuneRequestV1(),
            new OpenResponseV1(),
        ];
        $stream->method('readMessage')->willReturnCallback(function () use (&$step, $handshake): object {
            if ($step % 5 === 2 && $this->handshakeFailure instanceof ProtocolException) {
                $failure = $this->handshakeFailure;
                $this->handshakeFailure = null;
                $step = 0;

                throw $failure;
            }

            return $handshake()[$step++ % 5];
        });
        $stream->method('sendMessage')->willReturnCallback(function (object $request): void {
            if ($request instanceof SaslAuthenticateRequestV1) {
                $this->sent[] = $this->saslResponse($request);
            }
        });
        $stream->method('request')->willReturnCallback(function (object $request, float $timeout = 30.0): object {
            if (!$request instanceof SaslAuthenticateRequestV1) {
                return new CloseResponseV1();
            }
            $this->sent[] = $this->saslResponse($request);

            if ($this->reply instanceof Closure) {
                return ($this->reply)($request, $timeout);
            }

            return $this->ok($request);
        });
        $stream->method('closeAsFailed')->willReturnCallback(function (): void {
            $this->closes++;
        });
        $stream->method('wasThrownByHandler')->willReturnCallback(fn (): bool => $this->thrownByHandler);
        $stream->method('getSocketTimeout')->willReturn(30.0);
        $stream->method('isConnected')->willReturnCallback(fn (): bool => $this->connected);
        $stream->method('isReconnectEnabled')->willReturn($reconnect);
        $stream->method('ensureConnected')->willReturnCallback(function (): void {
            $this->reconnect();
            $this->connected = true;
            if ($this->afterReconnect instanceof Closure) {
                ($this->afterReconnect)();
            }
        });
        $stream->method('close')->willReturnCallback(function (): void {
            $this->closes++;
        });
        $stream->method('setReconnectHandler')->willReturnCallback(function (?Closure $handler): void {
            $this->reconnectHandler = $handler;
        });

        return Connection::create(
            user: $user,
            password: $password,
            streamConnection: $stream,
            reconnect: $reconnect ? new ReconnectSettings(maxAttempts: 1) : null,
            saslMechanism: $mechanism,
            credentialsProvider: $provider,
        );
    }

    /** The SASL response bytes of the request, as they go on the wire. */
    private function saslResponse(SaslAuthenticateRequestV1 $request): string
    {
        $frame = $request->toStreamBuffer()->getContents();
        $mechanismLength = strlen($request->toArray()['mechanism']);

        // key, version, correlation id, mechanism string, response length
        return substr($frame, 2 + 2 + 4 + 2 + $mechanismLength + 4);
    }
}

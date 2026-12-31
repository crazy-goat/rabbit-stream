<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests;

use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Buffer\ToStreamBufferInterface;
use CrazyGoat\RabbitStream\Buffer\WriteBuffer;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\RabbitStreamExceptionInterface;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Internal\StreamTransport;
use CrazyGoat\RabbitStream\Request\CreateRequestV1;
use CrazyGoat\RabbitStream\Request\CreditRequestV1;
use CrazyGoat\RabbitStream\Request\PublishRequestV1;
use CrazyGoat\RabbitStream\Request\SaslAuthenticateRequestV1;
use CrazyGoat\RabbitStream\Request\SaslHandshakeRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Response\ConsumerUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\CreateResponseV1;
use CrazyGoat\RabbitStream\Response\CreditResponseV1;
use CrazyGoat\RabbitStream\Response\DeliverResponseV1;
use CrazyGoat\RabbitStream\Response\MetadataUpdateResponseV1;
use CrazyGoat\RabbitStream\Serializer\BinarySerializerInterface;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Util\RecordingLogger;
use CrazyGoat\RabbitStream\VO\CommandVersion;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\PublishedMessage;
use CrazyGoat\RabbitStream\VO\TlsConfig;
use InvalidArgumentException as NativeInvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;
use Socket;
use Stringable;
use Throwable;

class StreamConnectionTest extends TestCase
{
    /** Number of SIGALRM deliveries seen by the handler armed in armAlarm(). */
    private int $alarms = 0;

    /** Whether armAlarm() installed a handler that tearDown() has to remove. */
    private bool $alarmArmed = false;

    /** pcntl_async_signals() state to put back, since it is process-global. */
    private bool $asyncSignalsWereEnabled = false;

    /**
     * Inert for every test that never armed SIGALRM (GitHub #602 tests only).
     */
    protected function tearDown(): void
    {
        if ($this->alarmArmed) {
            $this->disarmAlarm();

            // pcntl_async_signals() is process-global too: leaving it on would
            // make every later test in this process take signals asynchronously.
            // Restored from inside the guarded branch on purpose — this method
            // runs for every test in the class, composer.json does not require
            // ext-pcntl, and an unguarded call here would error on a build
            // without it. Reaching this line implies armAlarm() succeeded, which
            // already proved the functions exist.
            pcntl_async_signals($this->asyncSignalsWereEnabled);
        }
    }

    public function testConnectUsesTcpSchemeWithoutTlsConfig(): void
    {
        // Nothing listens on this port, so stream_socket_client() fails
        // immediately and the error message reveals the chosen scheme.
        $connection = new StreamConnection('127.0.0.1', 59999, socketTimeout: 0.5);

        try {
            $connection->connect();
            self::fail('Expected ConnectionException');
        } catch (ConnectionException $e) {
            self::assertStringContainsString('tcp://127.0.0.1:59999', $e->getMessage());
        }
    }

    public function testConnectUsesSslSchemeWithTlsConfig(): void
    {
        $connection = new StreamConnection(
            '127.0.0.1',
            59999,
            socketTimeout: 0.5,
            tls: new TlsConfig()
        );

        try {
            $connection->connect();
            self::fail('Expected ConnectionException');
        } catch (ConnectionException $e) {
            self::assertStringContainsString('ssl://127.0.0.1:59999', $e->getMessage());
        }
    }

    public function testTlsConnectFailsWithinSocketTimeoutWhenPeerNeverAnswersHandshake(): void
    {
        // A peer that accepts TCP and never speaks TLS: the kernel completes the TCP
        // connect, so the client waits for the server hello (GitHub #402, #906).
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($server, "Cannot listen: {$errorMessage} ({$errorCode})");
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        $connection = new StreamConnection(
            '127.0.0.1',
            $port,
            socketTimeout: 1.0,
            tls: new TlsConfig(verifyPeer: false, verifyPeerName: false)
        );

        $start = microtime(true);
        try {
            $connection->connect();
            self::fail('Expected ConnectionException');
        } catch (ConnectionException $e) {
            self::assertStringContainsString('ssl://127.0.0.1:' . $port, $e->getMessage());
        } finally {
            fclose($server);
        }

        self::assertLessThan(3.0, microtime(true) - $start);
        self::assertFalse($connection->isConnected());
    }

    public function testUsesNullLoggerByDefault(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        // NullLogger should be used by default - no errors should occur
        $this->assertInstanceOf(StreamConnection::class, $connection);
    }

    public function testAcceptsCustomLogger(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $connection = new StreamConnection('127.0.0.1', 5552, $logger);

        $this->assertInstanceOf(StreamConnection::class, $connection);
    }

    public function testAcceptsNullLoggerExplicitly(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552, new NullLogger());

        $this->assertInstanceOf(StreamConnection::class, $connection);
    }

    public function testServerCloseDebugLogIsGatedWhenUsingNullLogger(): void
    {
        $logger = new class extends NullLogger {
            /** @var list<string> */
            public array $debugMessages = [];

            public function debug(mixed $message, array $context = []): void
            {
                $this->debugMessages[] = is_string($message) || $message instanceof Stringable
                    ? (string) $message
                    : '';
            }
        };
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $frame = new ReadBuffer(
            pack('nnNn', KeyEnum::CLOSE->value, 1, 7, 0x0001) . pack('n', 3) . 'bye'
        );
        $handler = new ReflectionMethod($connection, 'handleServerClose');
        $handler->invoke($connection, $frame);

        self::assertSame([], $logger->debugMessages);
        self::assertSame(
            pack('nnNn', KeyEnum::CLOSE_RESPONSE->value, 1, 7, 0x0001),
            $this->readResponse($serverSocket)
        );
        fclose($serverSocket);
    }

    public function testServerCloseDebugLogIsEmittedWithCustomLogger(): void
    {
        $logger = new RecordingLogger();
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $frame = new ReadBuffer(
            pack('nnNn', KeyEnum::CLOSE->value, 1, 8, 0x0001) . pack('n', 3) . 'bye'
        );
        $handler = new ReflectionMethod($connection, 'handleServerClose');
        $handler->invoke($connection, $frame);

        self::assertSame('Server-initiated close: code=1, reason=bye', $logger->debugMessages()[0]);
        self::assertSame(
            pack('nnNn', KeyEnum::CLOSE_RESPONSE->value, 1, 8, 0x0001),
            $this->readResponse($serverSocket)
        );
        fclose($serverSocket);
    }

    public function testServerCloseCodeAndReasonAreKeptOnTheException(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // Close frame from the broker: key, version, correlation id, code 320, reason.
        $closeFrame = pack('nnNn', KeyEnum::CLOSE->value, 1, 7, 320) . pack('n', 8) . 'bye fast';
        fwrite($serverSocket, pack('N', strlen($closeFrame)) . $closeFrame);

        try {
            $connection->request(new CreateRequestV1('close-reason'), 2.0);
            self::fail('Expected ConnectionException after a server-initiated close');
        } catch (ConnectionException $exception) {
            self::assertSame('Connection closed by server: code=320, reason=bye fast', $exception->getMessage());
            self::assertSame(320, $exception->getServerCloseCode());
            self::assertSame('bye fast', $exception->getServerCloseReason());
        }

        self::assertFalse($connection->isConnected());
        fclose($serverSocket);
    }

    public function testServerCloseCodeAndReasonAreKeptForNextCallAfterReadLoop(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $closeFrame = pack('nnNn', KeyEnum::CLOSE->value, 1, 7, 320) . pack('n', 8) . 'bye fast';
        fwrite($serverSocket, pack('N', strlen($closeFrame)) . $closeFrame);

        // readLoop() returns after the Close frame without an exception.
        self::assertSame(1, $connection->readLoop(maxFrames: 1, timeout: 2.0));
        self::assertFalse($connection->isConnected());

        try {
            $connection->readLoop(maxFrames: 1, timeout: 0.5);
            self::fail('Expected ConnectionException on the call after a server-initiated close');
        } catch (ConnectionException $exception) {
            self::assertSame('Connection closed by server: code=320, reason=bye fast', $exception->getMessage());
            self::assertSame(320, $exception->getServerCloseCode());
            self::assertSame('bye fast', $exception->getServerCloseReason());
        }

        fclose($serverSocket);
    }

    public function testCloseResponseIsWrittenBeforeTheCloseValuesAreUsedByLaterCalls(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $closeFrame = pack('nnNn', KeyEnum::CLOSE->value, 1, 7, 320) . pack('n', 3) . 'bye';
        fwrite($serverSocket, pack('N', strlen($closeFrame)) . $closeFrame);

        self::assertSame(1, $connection->readLoop(maxFrames: 1, timeout: 2.0));

        // handleServerClose() wrote its CloseResponse while the connection was still open.
        self::assertSame(
            pack('nnNn', KeyEnum::CLOSE_RESPONSE->value, 1, 7, 0x0001),
            $this->readResponse($serverSocket)
        );

        try {
            $connection->sendMessage(new CreateRequestV1('after-close'));
            self::fail('Expected ConnectionException after the server-initiated close');
        } catch (ConnectionException $exception) {
            self::assertSame(320, $exception->getServerCloseCode());
        }

        fclose($serverSocket);
    }

    public function testPlainMessageIsKeptWhileTheConnectionIsOpen(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        (new ReflectionProperty($connection, 'serverCloseCode'))->setValue($connection, 320);
        (new ReflectionProperty($connection, 'serverCloseReason'))->setValue($connection, 'bye');
        (new ReflectionProperty($connection, 'stream'))->setValue($connection, null);

        try {
            $connection->sendMessage(new CreateRequestV1('open'));
            self::fail('Expected ConnectionException on an open connection without a stream');
        } catch (ConnectionException $exception) {
            self::assertSame('Cannot use socket: socket is not connected', $exception->getMessage());
            self::assertNull($exception->getServerCloseCode());
        }

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testConnectClearsServerCloseValuesFromAnEarlierConnection(): void
    {
        $connection = new StreamConnection('127.0.0.1', 1, socketTimeout: 0.5);
        (new ReflectionProperty($connection, 'serverCloseCode'))->setValue($connection, 320);
        (new ReflectionProperty($connection, 'serverCloseReason'))->setValue($connection, 'old');

        try {
            $connection->connect();
            self::fail('Expected ConnectionException: nothing listens on port 1');
        } catch (ConnectionException) {
        }

        self::assertNull((new ReflectionProperty($connection, 'serverCloseCode'))->getValue($connection));
        self::assertNull((new ReflectionProperty($connection, 'serverCloseReason'))->getValue($connection));
    }

    public function testConnectThrowsWhenAlreadyConnectedAndKeepsTheOpenStream(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        try {
            $connection->connect();
            self::fail('connect() on an already connected instance must throw.');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('already connected', $exception->getMessage());
        }

        self::assertTrue($connection->isConnected());
        $streamProp = new ReflectionProperty($connection, 'stream');
        self::assertSame($clientSocket, $streamProp->getValue($connection));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadFrameAcceptsFloatTimeout(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        // Test that float timeout is accepted (method signature)
        $reflection = new ReflectionMethod($connection, 'readFrame');
        $params = $reflection->getParameters();

        $this->assertCount(1, $params);
        $this->assertEquals('timeout', $params[0]->getName());
        $type = $params[0]->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertEquals('float', $type->getName());
        $this->assertEquals(30.0, $params[0]->getDefaultValue());
    }

    public function testReadMessageAcceptsFloatTimeout(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $reflection = new ReflectionMethod($connection, 'readMessage');
        $params = $reflection->getParameters();

        $this->assertCount(1, $params);
        $this->assertEquals('timeout', $params[0]->getName());
        $type = $params[0]->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertEquals('float', $type->getName());
        $this->assertEquals(30.0, $params[0]->getDefaultValue());
    }

    public function testReadLoopAcceptsFloatTimeout(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $reflection = new ReflectionMethod($connection, 'readLoop');
        $params = $reflection->getParameters();

        // maxFrames and timeout
        $this->assertCount(2, $params);
        $this->assertEquals('timeout', $params[1]->getName());
        $type = $params[1]->getType();
        $this->assertInstanceOf(ReflectionNamedType::class, $type);
        $this->assertEquals('float', $type->getName());
        $this->assertNull($params[1]->getDefaultValue());
    }

    public function testSendFrameAcceptsOptionalWriteTimeout(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $reflection = new ReflectionMethod($connection, 'sendFrame');
        $params = $reflection->getParameters();

        // frame and optional timeout
        $this->assertCount(2, $params);
        $this->assertEquals('timeout', $params[1]->getName());
        $this->assertTrue($params[1]->isOptional());
        $this->assertNull($params[1]->getDefaultValue());
    }

    public function testSendMessageAcceptsOptionalWriteTimeout(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $reflection = new ReflectionMethod($connection, 'sendMessage');
        $params = $reflection->getParameters();

        // request and optional timeout
        $this->assertCount(2, $params);
        $this->assertEquals('timeout', $params[1]->getName());
        $this->assertTrue($params[1]->isOptional());
        $this->assertNull($params[1]->getDefaultValue());
    }

    public function testDefaultMaxFrameSizeIs8MB(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->assertEquals(8 * 1024 * 1024, $connection->getMaxFrameSize());
    }

    public function testMaxFrameSizeCanBeChanged(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $connection->setMaxFrameSize(1024 * 1024); // 1MB

        $this->assertEquals(1024 * 1024, $connection->getMaxFrameSize());
    }

    public function testMaxFrameSizeCanBeSetToZero(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $connection->setMaxFrameSize(0); // 0 = no limit

        $this->assertEquals(0, $connection->getMaxFrameSize());
    }

    public function testSetMaxFrameSizeRejectsNegativeValues(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(NativeInvalidArgumentException::class);
        $this->expectExceptionMessage('Max frame size must be >= 0');

        $connection->setMaxFrameSize(-1);
    }

    public function testReadFrameThrowsWhenFrameSizeExceedsLimit(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setMaxFrameSize(1024);

        $frameSize = 2048;
        // The size is followed by the 2-byte key (0x0014, an arbitrary non-Deliver
        // key) since readFrame() now reads size + key before deciding which cap
        // (maxFrameSize vs maxDeliverFrameSize) applies.
        fwrite($serverSocket, pack('N', $frameSize) . pack('n', 0x0014));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Frame size \d+ exceeds maximum allowed \d+/');

        $connection->readFrame();

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadFrameClosesConnectionWhenFrameSizeExceedsLimit(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setMaxFrameSize(1024);

        fwrite($serverSocket, pack('N', 2048) . pack('n', 0x0014));

        try {
            $connection->readFrame();
        } catch (RuntimeException) {
        }

        $this->assertFalse($connection->isConnected());

        fclose($serverSocket);
    }

    public function testReadFrameWithZeroMaxFrameSizeAllowsAnyFrame(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setMaxFrameSize(0);

        $payload = str_repeat('x', 100);
        fwrite($serverSocket, pack('N', strlen($payload)) . $payload);

        $buffer = $connection->readFrame();

        $this->assertNotNull($buffer);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    // ---- Deliver frame cap tests (broker does not enforce frame_max on Deliver) ----

    public function testDefaultMaxDeliverFrameSizeIs64MB(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->assertEquals(64 * 1024 * 1024, $connection->getMaxDeliverFrameSize());
    }

    public function testMaxDeliverFrameSizeCanBeChanged(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $connection->setMaxDeliverFrameSize(128 * 1024 * 1024);

        $this->assertEquals(128 * 1024 * 1024, $connection->getMaxDeliverFrameSize());
    }

    public function testMaxDeliverFrameSizeCanBeSetToZero(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $connection->setMaxDeliverFrameSize(0);

        $this->assertEquals(0, $connection->getMaxDeliverFrameSize());
    }

    public function testSetMaxDeliverFrameSizeRejectsNegativeValues(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(NativeInvalidArgumentException::class);
        $this->expectExceptionMessage('Max deliver frame size must be >= 0');

        $connection->setMaxDeliverFrameSize(-1);
    }

    public function testReadFrameAllowsDeliverFrameLargerThanMaxFrameSize(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // A control-frame cap far smaller than the Deliver frame we send below.
        // Sizes are kept well under the AF_UNIX socketpair's small kernel buffer
        // (a real write of >1MB would block here since nothing reads
        // concurrently) — the point is only that the Deliver cap, not
        // maxFrameSize, governs Deliver frames.
        $connection->setMaxFrameSize(200);
        $connection->setMaxDeliverFrameSize(4000);

        // Deliver frame (key 0x0008) bigger than maxFrameSize but within
        // maxDeliverFrameSize: must NOT be rejected, reproducing a broker
        // sending an oversized coalesced chunk despite a smaller negotiated
        // frame_max.
        $content = str_repeat('x', 1000);
        $frame = $this->buildFrame(0x0008, 1, $content);
        fwrite($serverSocket, $frame);

        $buffer = $connection->readFrame();

        $this->assertNotNull($buffer);
        $this->assertEquals(0x0008, $buffer->peekUint16());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadFrameRejectsDeliverFrameExceedingMaxDeliverFrameSize(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setMaxDeliverFrameSize(1024);

        // size (2048) + key (0x0008 = Deliver); no further payload needed since
        // the cap is enforced right after the key is read.
        fwrite($serverSocket, pack('N', 2048) . pack('n', 0x0008));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Frame size \d+ exceeds maximum allowed 1024/');

        $connection->readFrame();

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadFrameNonDeliverFrameStillUsesMaxFrameSize(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setMaxFrameSize(1024);
        $connection->setMaxDeliverFrameSize(2 * 1024 * 1024);

        // A non-Deliver frame (0x0014) exceeding maxFrameSize must still be
        // rejected, even though maxDeliverFrameSize is much larger.
        fwrite($serverSocket, pack('N', 2048) . pack('n', 0x0014));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Frame size \d+ exceeds maximum allowed 1024/');

        $connection->readFrame();

        fclose($serverSocket);
        fclose($clientSocket);
    }

    // ---- Outgoing frame cap tests (fail fast on oversized outgoing frames) ----

    public function testDefaultOutgoingMaxFrameSizeIsUnlimited(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->assertEquals(0, $connection->getOutgoingMaxFrameSize());
        // A bare StreamConnection applies no pre-Open check until Connection::create()
        // seeds it (#379, finding #8).
        $this->assertEquals(0, $connection->getPreOpenMaxFrameSize());
    }

    public function testOutgoingMaxFrameSizeCanBeChanged(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $connection->setOutgoingMaxFrameSize(1024 * 1024);

        $this->assertEquals(1024 * 1024, $connection->getOutgoingMaxFrameSize());
    }

    public function testSetOutgoingMaxFrameSizeRejectsNegativeValues(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(NativeInvalidArgumentException::class);
        $this->expectExceptionMessage('Outgoing max frame size must be >= 0');

        $connection->setOutgoingMaxFrameSize(-1);
    }

    public function testPreOpenMaxFrameSizeCanBeChanged(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $connection->setPreOpenMaxFrameSize(4096);

        $this->assertEquals(4096, $connection->getPreOpenMaxFrameSize());
    }

    public function testSetPreOpenMaxFrameSizeRejectsNegativeValues(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(NativeInvalidArgumentException::class);
        $this->expectExceptionMessage('Pre-Open max frame size must be >= 0');

        $connection->setPreOpenMaxFrameSize(-1);
    }

    public function testSetOutgoingMaxFrameSizeDoesNotClearPreOpenCeiling(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $connection->setPreOpenMaxFrameSize(4096);
        $this->assertSame(4096, $connection->getPreOpenMaxFrameSize());

        // Pure setters: only setPreOpenMaxFrameSize() ends the pre-Open window.
        $connection->setOutgoingMaxFrameSize(1024 * 1024);

        $this->assertSame(4096, $connection->getPreOpenMaxFrameSize());
    }

    public function testSendFrameThrowsInvalidArgumentExceptionWhenFrameExceedsOutgoingMaxFrameSize(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setOutgoingMaxFrameSize(1024);

        $frame = $this->buildFrame(0x0014, 1, str_repeat('x', 2048));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Frame size \d+ exceeds negotiated maximum frame size of 1024/');

        try {
            $connection->sendFrame($frame);
        } finally {
            // Nothing must have been written to the socket, and the connection
            // must stay connected/usable — this is a fail-fast validation error,
            // not a socket failure.
            $this->assertTrue($connection->isConnected());
            stream_set_blocking($serverSocket, false);
            $chunk = @fread($serverSocket, 1);
            $this->assertTrue(
                $chunk === false || $chunk === '',
                'no bytes should have been written to the socket'
            );
            // Always release both ends, even when the assertion above throws.
            fclose($serverSocket);
            fclose($clientSocket);
        }
    }

    public function testSendFrameAllowsFrameWithinOutgoingMaxFrameSize(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setOutgoingMaxFrameSize(1024);

        $frame = $this->buildFrame(0x0014, 1, str_repeat('x', 100));

        $written = $connection->sendFrame($frame);

        $this->assertEquals(strlen($frame), $written);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testSendFrameAllowsAnyFrameWhenOutgoingMaxFrameSizeIsZero(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setOutgoingMaxFrameSize(0);

        // Kept well under the AF_UNIX socketpair's small kernel send buffer —
        // nothing reads concurrently here, so a bigger write would block.
        $frame = $this->buildFrame(0x0014, 1, str_repeat('x', 4000));

        $written = $connection->sendFrame($frame);

        $this->assertEquals(strlen($frame), $written);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testSendMessageRejectsOversizedPreOpenRequestBeforeWriting(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setPreOpenMaxFrameSize(StreamConnection::DEFAULT_INITIAL_FRAME_SIZE);

        // A SASL PLAIN payload carrying a large token is exactly the pre-Open
        // frame the broker's 8192-byte ceiling rejects (#379); the client must
        // fail fast and name the command instead of letting the broker drop
        // the connection with an opaque "Frame too large".
        $request = new SaslAuthenticateRequestV1('PLAIN', 'user', str_repeat('x', 20000));

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageMatches(
            '/SaslAuthenticateRequestV1 payload of \d+ bytes exceeds the pre-Open '
            . 'maximum frame size of 8192 bytes/'
        );

        try {
            $connection->sendMessage($request);
        } finally {
            // Nothing must have been written, and the connection stays usable:
            // this is a fail-fast validation error, not a socket failure.
            $this->assertTrue($connection->isConnected());
            stream_set_blocking($serverSocket, false);
            $chunk = @fread($serverSocket, 1);
            $this->assertTrue(
                $chunk === false || $chunk === '',
                'no bytes should have been written to the socket'
            );
            fclose($serverSocket);
            fclose($clientSocket);
        }
    }

    public function testSendMessageAllowsPreOpenPayloadExactlyAtTheCeiling(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $this->enlargeSocketPairBuffers($serverSocket, $clientSocket);

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setPreOpenMaxFrameSize(StreamConnection::DEFAULT_INITIAL_FRAME_SIZE);

        try {
            // Exactly at the ceiling is allowed: the guard is strict (payload > cap).
            $request = $this->fixedSizeRequest(StreamConnection::DEFAULT_INITIAL_FRAME_SIZE);

            $connection->sendMessage($request);

            // The frame actually reached the socket: length prefix + payload.
            $payload = $this->readResponse($serverSocket);
            $this->assertNotNull($payload);
            $this->assertSame(
                StreamConnection::DEFAULT_INITIAL_FRAME_SIZE,
                strlen($payload)
            );
        } finally {
            fclose($serverSocket);
            fclose($clientSocket);
        }
    }

    public function testSendMessageRejectsPreOpenPayloadOneByteOverTheCeiling(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setPreOpenMaxFrameSize(StreamConnection::DEFAULT_INITIAL_FRAME_SIZE);

        $request = $this->fixedSizeRequest(StreamConnection::DEFAULT_INITIAL_FRAME_SIZE + 1);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessageMatches('/exceeds the pre-Open maximum frame size of 8192 bytes/');

        try {
            $connection->sendMessage($request);
        } finally {
            $this->assertTrue($connection->isConnected());
            stream_set_blocking($serverSocket, false);
            $chunk = @fread($serverSocket, 1);
            $this->assertTrue(
                $chunk === false || $chunk === '',
                'no bytes should have been written to the socket'
            );
            fclose($serverSocket);
            fclose($clientSocket);
        }
    }

    public function testSendMessagePostOpenOversizeThrowsInvalidArgumentExceptionFromSendFrame(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // Post-Open: only the negotiated cap is set and the pre-Open ceiling is
        // 0, so the command-aware ProtocolException guard must NOT fire. The
        // oversized frame is rejected by sendFrame()'s InvalidArgumentException
        // instead — the BC contract for post-Open traffic (#379).
        $connection->setOutgoingMaxFrameSize(1024);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches(
            '/Frame size \d+ exceeds negotiated maximum frame size of 1024/'
        );

        try {
            $connection->sendMessage($this->fixedSizeRequest(2048));
        } finally {
            $this->assertTrue($connection->isConnected());
            stream_set_blocking($serverSocket, false);
            $chunk = @fread($serverSocket, 1);
            $this->assertTrue(
                $chunk === false || $chunk === '',
                'no bytes should have been written to the socket'
            );
            fclose($serverSocket);
            fclose($clientSocket);
        }
    }

    public function testSendMessageAllowsRequestWithinOutgoingMaxFrameSize(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->setOutgoingMaxFrameSize(StreamConnection::DEFAULT_INITIAL_FRAME_SIZE);

        $connection->sendMessage(new SaslHandshakeRequestV1());

        $payload = $this->readResponse($serverSocket);
        $this->assertNotNull($payload);
        $key = unpack('n', substr($payload, 0, 2));
        $this->assertNotFalse($key);
        $this->assertSame(KeyEnum::SASL_HANDSHAKE->value, $key[1]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testSendMessageDoesNotIncrementCorrelationIdForNonCorrelatedRequests(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // Get initial correlationId via reflection
        $reflection = new ReflectionProperty($connection, 'correlationId');
        $initialId = $reflection->getValue($connection);
        assert(is_int($initialId));

        // Send non-correlated requests - correlationId should NOT change
        $nonCorrelatedRequests = [
            new PublishRequestV1(1, new PublishedMessage(0, 'test')),
            new CreditRequestV1(1, 10),
            new StoreOffsetRequestV1('ref', 'stream', 0),
            new TuneRequestV1(0, 0),
        ];

        foreach ($nonCorrelatedRequests as $request) {
            $connection->sendMessage($request);
            $this->assertEquals(
                $initialId,
                $reflection->getValue($connection),
                $request::class . ' should not increment correlationId'
            );
        }

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testSendMessageIncrementsCorrelationIdForCorrelatedRequests(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // Get initial correlationId via reflection
        $reflection = new ReflectionProperty($connection, 'correlationId');
        $initialId = $reflection->getValue($connection);
        assert(is_int($initialId));

        // Send correlated request - correlationId SHOULD increment
        $correlatedRequest = new CreateRequestV1('test-stream');
        $connection->sendMessage($correlatedRequest);

        $this->assertEquals(
            $initialId + 1,
            $reflection->getValue($connection),
            'Correlated request should increment correlationId'
        );

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testCorrelationIdWrapsToOneAfterTheMaximumValue(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        (new ReflectionProperty($connection, 'correlationId'))->setValue($connection, 4294967295);

        $connection->sendMessage(new CreateRequestV1('wrapped'));

        // The request is written with id 1, not with the out-of-range id 4294967296.
        $payload = $this->readResponse($serverSocket);
        $this->assertIsString($payload);
        $unpacked = unpack('N', $payload, 4);
        $this->assertIsArray($unpacked);
        $this->assertSame(1, $unpacked[1]);
        $this->assertSame(1, (new ReflectionProperty($connection, 'correlationId'))->getValue($connection));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testCorrelationIdSkipsAbandonedIdAfterWrap(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        (new ReflectionProperty($connection, 'correlationId'))->setValue($connection, 4294967295);
        $this->abandonCorrelation($connection, 1);

        // A late reply for id 1 must not match the next request, so id 2 is used.
        $connection->sendMessage(new CreateRequestV1('after-wrap'));

        $payload = $this->readResponse($serverSocket);
        $this->assertIsString($payload);
        $unpacked = unpack('N', $payload, 4);
        $this->assertIsArray($unpacked);
        $this->assertSame(2, $unpacked[1]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNestedRequestDoesNotReuseTheInFlightIdAfterWrap(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // The outer request() holds id 1 while it waits. A ConsumerUpdate handler
        // then moves the counter to its maximum, so the nested request() wraps to
        // 1. It must skip 1, which is still in flight, and use 2.
        fwrite($serverSocket, $this->buildFrame(0x001a, 1, pack('N', 9) . pack('C', 1) . pack('C', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));

        $inner = null;
        $connection->registerConsumerUpdateHandler(1, function () use ($connection, &$inner): OffsetSpec {
            (new ReflectionProperty($connection, 'correlationId'))->setValue($connection, 4294967295);
            $inner = $connection->request(new CreateRequestV1('inner'), 1.0);
            return OffsetSpec::offset(42);
        });

        $outer = $connection->request(new CreateRequestV1('outer'), 1.0);

        $this->assertInstanceOf(CreateResponseV1::class, $outer);
        $this->assertSame(1, $outer->getCorrelationId());
        $this->assertInstanceOf(CreateResponseV1::class, $inner);
        $this->assertSame(2, $inner->getCorrelationId());

        // Both requests have finished, so no id is left marked as in flight.
        $this->assertSame([], (new ReflectionProperty($connection, 'inFlightCorrelationIds'))->getValue($connection));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testRequestDropsRepliesThatNoRequestWaitsFor(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // Server answers out of order: correlation 2, which no request holds, first,
        // then correlation 1 (the one request() below is waiting for).
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));

        $response = $connection->request(new CreateRequestV1('a'), 1.0);
        $this->assertInstanceOf(CreateResponseV1::class, $response);
        $this->assertSame(1, $response->getCorrelationId());

        // The reply for correlation 2 is dropped, not parked: a readMessage() caller
        // gets no response, and nothing stays in pendingResponses.
        try {
            $connection->readMessage(0.05);
            $this->fail('Expected readMessage() to find no response.');
        } catch (TimeoutException) {
            // Expected.
        }
        $pendingResponses = new ReflectionProperty($connection, 'pendingResponses');
        $this->assertSame([], $pendingResponses->getValue($connection));

        // Id 2 is free again, so the next request uses it and gets its own reply.
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));
        $next = $connection->request(new CreateRequestV1('b'), 1.0);
        $this->assertInstanceOf(CreateResponseV1::class, $next);
        $this->assertSame(2, $next->getCorrelationId());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testRequestSkipsUnsolicitedCreditErrorResponse(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // A Credit error (0x8009: response code + subscription id, no correlation
        // ID) arrives while request() waits for correlation 1: it is not our
        // reply and must be skipped, not returned as the response.
        fwrite($serverSocket, $this->buildFrame(0x8009, 1, pack('n', 0x04) . pack('C', 3)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));

        $response = $connection->request(new CreateRequestV1('a'), 1.0);
        $this->assertInstanceOf(CreateResponseV1::class, $response);
        $this->assertSame(1, $response->getCorrelationId());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testRequestSkipsResponseWithUnreadableCorrelationId(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        // PhpBinarySerializer rejects a payload under 8 bytes, so only a custom
        // serializer that returns an object for it reaches the branch (#1029).
        $shortResponse = new class {
        };
        $serializer = new class ($shortResponse) implements BinarySerializerInterface {
            private readonly PhpBinarySerializer $inner;

            public function __construct(private readonly object $shortResponse)
            {
                $this->inner = new PhpBinarySerializer();
            }

            public function serialize(object $request): string
            {
                return $this->inner->serialize($request);
            }

            public function deserialize(string $frame): object
            {
                return strlen($frame) < 8 ? $this->shortResponse : $this->inner->deserialize($frame);
            }
        };

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger, $serializer);
        $this->injectSocket($connection, $clientSocket);

        fwrite($serverSocket, $this->buildFrame(0x800d, 1));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));

        $response = $connection->request(new CreateRequestV1('a'), 1.0);

        $this->assertInstanceOf(CreateResponseV1::class, $response);
        $this->assertSame(1, $response->getCorrelationId());
        $this->assertSame(
            ['Unsolicited response received while awaiting correlated reply'],
            $logger->warningMessages()
        );
        $this->assertSame([['response' => $shortResponse::class]], $logger->warningContexts());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testRequestThrowsOnShortResponseWithDefaultSerializer(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        fwrite($serverSocket, $this->buildFrame(0x800d, 1));

        try {
            $this->expectException(DeserializationException::class);
            $connection->request(new CreateRequestV1('a'), 1.0);
        } finally {
            fclose($serverSocket);
            fclose($clientSocket);
        }
    }

    public function testReadMessageDispatchesCreditErrorBeforeReturningCorrelatedReply(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);
        $received = null;
        $connection->registerCreditErrorHandler(3, function (CreditResponseV1 $response) use (&$received): void {
            $received = $response;
        });

        fwrite($serverSocket, $this->buildFrame(0x8009, 1, pack('n', 0x04) . pack('C', 3)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));

        $connection->sendMessage(new CreateRequestV1('a'));
        $response = $connection->readMessage(1.0);

        $this->assertInstanceOf(CreateResponseV1::class, $response);
        $this->assertInstanceOf(CreditResponseV1::class, $received);
        $this->assertSame(3, $received->getSubscriptionId());
        $this->assertSame(0x04, $received->getResponseCode());
        $this->assertSame('Credit request rejected by server', $logger->warningMessages()[0]);
        $this->assertSame(3, $logger->warningContexts()[0]['subscriptionId']);
        $this->assertSame('0x0004', $logger->warningContexts()[0]['responseCode']);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testRequestDispatchesCreditErrorBeforeReturningCorrelatedReply(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $received = null;
        $connection->registerCreditErrorHandler(3, function (CreditResponseV1 $response) use (&$received): void {
            $received = $response;
        });

        fwrite($serverSocket, $this->buildFrame(0x8009, 1, pack('n', 0x04) . pack('C', 3)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));

        $response = $connection->request(new CreateRequestV1('a'), 1.0);

        $this->assertInstanceOf(CreateResponseV1::class, $response);
        $this->assertInstanceOf(CreditResponseV1::class, $received);
        $this->assertSame(3, $received->getSubscriptionId());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testCreditErrorIgnoredByHandlerIsLoggedAtDebugLevel(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);
        $connection->registerCreditErrorHandler(7, static fn(CreditResponseV1 $response): bool => false);

        fwrite($serverSocket, $this->buildFrame(0x8009, 1, pack('n', 0x04) . pack('C', 7)));
        $this->assertSame(1, $connection->readLoop(maxFrames: 1, timeout: 1.0));

        $this->assertSame([], $logger->warningMessages());
        $this->assertContains('Credit response ignored by handler', $logger->debugMessages());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadLoopDispatchesCreditErrorToRegisteredSubscription(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);
        $received = null;
        $connection->registerCreditErrorHandler(7, function (CreditResponseV1 $response) use (&$received): void {
            $received = $response;
        });

        fwrite($serverSocket, $this->buildFrame(0x8009, 1, pack('n', 0x04) . pack('C', 7)));
        $this->assertSame(1, $connection->readLoop(maxFrames: 1, timeout: 1.0));

        $this->assertInstanceOf(CreditResponseV1::class, $received);
        $this->assertNotContains(
            'readLoop() received unexpected non-server-push frame, discarding',
            $logger->warningMessages()
        );

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testCreditErrorForUnregisteredSubscriptionIsLoggedAtDebugLevel(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        fwrite($serverSocket, $this->buildFrame(0x8009, 1, pack('n', 0x04) . pack('C', 7)));
        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertSame([], $logger->warningMessages());
        $index = array_search(
            'Credit request rejected for unregistered subscription',
            $logger->debugMessages(),
            true
        );
        $this->assertIsInt($index);
        $this->assertSame(7, $logger->debugContexts()[$index]['subscriptionId']);
        $this->assertSame('0x0004', $logger->debugContexts()[$index]['responseCode']);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNestedRequestFromConsumerUpdateHandlerDoesNotStealOuterResponse(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // Single-active-consumer scenario (#496): while the outer request() waits
        // for its SubscribeResponse (correlation 1), the broker pushes a
        // ConsumerUpdate for another subscription, whose handler issues its own
        // request() (correlation 2).
        // The server then answers 1 before 2.
        fwrite($serverSocket, $this->buildFrame(0x001a, 1, pack('N', 9) . pack('C', 1) . pack('C', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));

        $inner = null;
        $connection->registerConsumerUpdateHandler(1, function () use ($connection, &$inner): OffsetSpec {
            $inner = $connection->request(new CreateRequestV1('inner'), 1.0);
            return OffsetSpec::offset(42);
        });

        $outer = $connection->request(new CreateRequestV1('outer'), 1.0);

        $this->assertInstanceOf(CreateResponseV1::class, $outer);
        $this->assertSame(1, $outer->getCorrelationId());
        $this->assertInstanceOf(CreateResponseV1::class, $inner);
        $this->assertSame(2, $inner->getCorrelationId());

        // Nothing left parked.
        $this->expectException(TimeoutException::class);
        $connection->readMessage(0.05);
    }

    public function testDispatchHeartbeatEchoesBackAndInvokesCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $heartbeatReceived = false;
        $connection->onHeartbeat(function () use (&$heartbeatReceived): void {
            $heartbeatReceived = true;
        });

        $frame = $this->buildFrame(0x0017, 1);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertTrue($heartbeatReceived);

        $response = $this->readResponse($serverSocket);
        $this->assertNotNull($response);
        $unpacked = unpack('n', substr($response, 0, 2));
        $this->assertIsArray($unpacked);
        $this->assertEquals(0x0017, $unpacked[1]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchHeartbeatWithoutCallbackDoesNotCrash(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $frame = $this->buildFrame(0x0017, 1);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $response = $this->readResponse($serverSocket);
        $this->assertNotNull($response);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchPublishConfirmInvokesRegisteredCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $receivedIds = [];
        $connection->registerPublisher(
            5,
            function (array $ids) use (&$receivedIds): void {
                $receivedIds = $ids;
            },
            function (): void {
            }
        );

        $content = pack('C', 5)
            . pack('N', 2)
            . pack('J', 100)
            . pack('J', 200);
        $frame = $this->buildFrame(0x0003, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertEquals([100, 200], $receivedIds);
        $this->assertSame(
            [],
            $logger->warningMessages(),
            'a confirm for a registered publisher must not warn (#522 regression guard)'
        );

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNestedReadLoopDoesNotEndOuterReadLoop(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $receivedIds = [];
        $nested = false;
        $connection->registerPublisher(
            1,
            function (array $ids) use (&$receivedIds, &$nested, $connection): void {
                $receivedIds[] = $ids[0];
                if (!$nested) {
                    $nested = true;
                    $connection->readLoop(maxFrames: 1, timeout: 1.0);
                }
            },
            function (): void {
            }
        );

        foreach ([1, 2, 3] as $publishingId) {
            fwrite(
                $serverSocket,
                $this->buildFrame(
                    KeyEnum::PUBLISH_CONFIRM->value,
                    1,
                    pack('C', 1) . pack('N', 1) . pack('J', $publishingId)
                )
            );
        }

        $connection->readLoop(timeout: 2.0);

        self::assertSame([1, 2, 3], $receivedIds);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testStopInsideNestedReadLoopStopsOuterReadLoop(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $receivedIds = [];
        $nested = false;
        $connection->registerPublisher(
            1,
            function (array $ids) use (&$receivedIds, &$nested, $connection): void {
                $receivedIds[] = $ids[0];
                if (!$nested) {
                    $nested = true;
                    $connection->readLoop(maxFrames: 1, timeout: 1.0);
                    return;
                }

                $connection->stop();
            },
            function (): void {
            }
        );

        foreach ([1, 2, 3] as $publishingId) {
            fwrite(
                $serverSocket,
                $this->buildFrame(
                    KeyEnum::PUBLISH_CONFIRM->value,
                    1,
                    pack('C', 1) . pack('N', 1) . pack('J', $publishingId)
                )
            );
        }

        $connection->readLoop(timeout: 2.0);

        self::assertSame([1, 2], $receivedIds);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNestedReadLoopRestoresRunningStateWhenCallbackThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $nestedException = null;
        $runningAfterNestedException = null;
        $connection->registerPublisher(
            1,
            function (array $ids) use ($connection, &$nestedException, &$runningAfterNestedException): void {
                if ($ids[0] === 1) {
                    try {
                        $connection->readLoop(maxFrames: 1, timeout: 1.0);
                    } catch (RuntimeException $exception) {
                        $nestedException = $exception;
                        $runningAfterNestedException = (new ReflectionProperty($connection, 'running'))
                            ->getValue($connection);
                        $connection->stop();
                    }

                    return;
                }

                throw new RuntimeException('confirm callback failed');
            },
            function (): void {
            }
        );

        foreach ([1, 2] as $publishingId) {
            fwrite(
                $serverSocket,
                $this->buildFrame(
                    KeyEnum::PUBLISH_CONFIRM->value,
                    1,
                    pack('C', 1) . pack('N', 1) . pack('J', $publishingId)
                )
            );
        }

        $connection->readLoop(timeout: 2.0);

        self::assertInstanceOf(RuntimeException::class, $nestedException);
        self::assertTrue($runningAfterNestedException);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchPublishConfirmIgnoresUnregisteredPublisher(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $invokedCount = 0;
        $connection->registerPublisher(
            1,
            function () use (&$invokedCount): void {
                ++$invokedCount;
            },
            function (): void {
            }
        );

        $content = pack('C', 99)
            . pack('N', 1)
            . pack('J', 100);
        $frame = $this->buildFrame(0x0003, 1, $content);
        fwrite($serverSocket, $frame);

        // The tombstone guard still drops the frame (no crash, no callback)...
        $dispatched = $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertSame(1, $dispatched, 'the frame must still be counted as dispatched');
        $this->assertEquals(0, $invokedCount);

        // ...but GitHub #522 makes the drop observable instead of silent.
        $warnings = $logger->warningMessages();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('unregistered publisher id', $warnings[0]);
        $this->assertStringContainsString('PublishConfirm', $warnings[0]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testUnregisteredPublishConfirmWarningContextIsBounded(): void
    {
        // F1 review round 1: a late PublishConfirm can be huge (8 bytes per id
        // against an 8 MiB frame cap). The warning must carry the count plus a
        // bounded prefix, never the whole list.
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $total = StreamConnection::MAX_LOGGED_PUBLISHING_IDS * 4;
        $content = pack('C', 99) . pack('N', $total);
        for ($i = 0; $i < $total; ++$i) {
            $content .= pack('J', 1000 + $i);
        }
        $frame = $this->buildFrame(0x0003, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $contexts = $logger->warningContexts();
        $this->assertCount(1, $contexts);
        $this->assertSame($total, $contexts[0]['publishingIdCount']);
        $ids = $contexts[0]['publishingIds'] ?? null;
        assert(is_array($ids));
        $this->assertCount(StreamConnection::MAX_LOGGED_PUBLISHING_IDS, $ids);
        $this->assertSame(
            range(1000, 1000 + StreamConnection::MAX_LOGGED_PUBLISHING_IDS - 1),
            $ids
        );
        $this->assertStringContainsString('only the first', $logger->warningMessages()[0]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchPublishErrorInvokesRegisteredCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $receivedErrors = null;
        $connection->registerPublisher(
            3,
            function (): void {
            },
            function (array $errors) use (&$receivedErrors): void {
                $receivedErrors = $errors;
            }
        );

        $content = pack('C', 3)
            . pack('N', 1)
            . pack('J', 50)
            . pack('n', 0x0002);
        $frame = $this->buildFrame(0x0004, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertNotNull($receivedErrors);
        $this->assertCount(1, $receivedErrors);
        $this->assertEquals(50, $receivedErrors[0]->getPublishingId());
        $this->assertEquals(0x0002, $receivedErrors[0]->getCode());
        $this->assertSame(
            [],
            $logger->warningMessages(),
            'an error for a registered publisher must not warn (#522 regression guard)'
        );

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchPublishErrorIgnoresUnregisteredPublisher(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $callbackInvoked = false;
        $connection->registerPublisher(
            1,
            function (): void {
            },
            function () use (&$callbackInvoked): void {
                $callbackInvoked = true;
            }
        );

        $content = pack('C', 99)
            . pack('N', 1)
            . pack('J', 50)
            . pack('n', 0x0002);
        $frame = $this->buildFrame(0x0004, 1, $content);
        fwrite($serverSocket, $frame);

        $dispatched = $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertSame(1, $dispatched, 'the frame must still be counted as dispatched');
        $this->assertFalse($callbackInvoked);

        // GitHub #522: the tombstone drop is now logged, not silent.
        $warnings = $logger->warningMessages();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('unregistered publisher id', $warnings[0]);
        $this->assertStringContainsString('PublishError', $warnings[0]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testUnregisteredPublishErrorWarningContextIsBounded(): void
    {
        // F1 review round 1: same bound for the PublishError tombstone warning.
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $total = StreamConnection::MAX_LOGGED_PUBLISHING_IDS * 4;
        $content = pack('C', 99) . pack('N', $total);
        for ($i = 0; $i < $total; ++$i) {
            $content .= pack('J', 2000 + $i) . pack('n', 0x0002);
        }
        $frame = $this->buildFrame(0x0004, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $contexts = $logger->warningContexts();
        $this->assertCount(1, $contexts);
        $this->assertSame($total, $contexts[0]['publishingIdCount']);
        $ids = $contexts[0]['publishingIds'] ?? null;
        assert(is_array($ids));
        $this->assertCount(StreamConnection::MAX_LOGGED_PUBLISHING_IDS, $ids);
        $this->assertSame(
            range(2000, 2000 + StreamConnection::MAX_LOGGED_PUBLISHING_IDS - 1),
            $ids
        );
        $this->assertStringContainsString('only the first', $logger->warningMessages()[0]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchDeliverInvokesRegisteredSubscriberCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $receivedDeliver = null;
        $connection->registerSubscriber(7, function (DeliverResponseV1 $deliver) use (&$receivedDeliver): void {
            $receivedDeliver = $deliver;
        });

        $chunkData = 'test-chunk-data';
        $content = pack('C', 7) . $chunkData;
        $frame = $this->buildFrame(0x0008, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertNotNull($receivedDeliver);
        $this->assertEquals(7, $receivedDeliver->getSubscriptionId());
        $this->assertEquals($chunkData, $receivedDeliver->getChunkBytes());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadLoopDiscardsNonServerPushFrameAndCountsTowardMaxFrames(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // Feed a CreditResponse (0x8009, non-server-push frame)
        $content = pack('N', 1) . pack('n', 0x0001);
        $frame = $this->buildFrame(0x8009, 1, $content);
        fwrite($serverSocket, $frame);

        $start = microtime(true);
        $dispatched = $connection->readLoop(maxFrames: 1, timeout: 5.0);
        $elapsed = microtime(true) - $start;

        $this->assertEquals(1, $dispatched);
        $this->assertLessThan(2.0, $elapsed);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchDeliverIgnoresUnregisteredSubscription(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $callbackInvoked = false;
        $connection->registerSubscriber(1, function () use (&$callbackInvoked): void {
            $callbackInvoked = true;
        });

        $chunkData = 'test-chunk-data';
        $content = pack('C', 99) . $chunkData;
        $frame = $this->buildFrame(0x0008, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertFalse($callbackInvoked);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchServerCloseSendsResponseAndClosesConnection(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $correlationId = 42;
        $code = 0x0002;
        $reason = 'Server shutting down';
        $content = pack('N', $correlationId)
            . pack('n', $code)
            . pack('n', strlen($reason))
            . $reason;
        $frame = $this->buildFrame(0x0016, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertFalse($connection->isConnected());

        $response = $this->readResponse($serverSocket);
        $this->assertNotNull($response);
        $unpacked = unpack('n', substr($response, 0, 2));
        $this->assertIsArray($unpacked);
        $this->assertEquals(0x8016, $unpacked[1]);

        fclose($serverSocket);
    }

    public function testServerCloseStillClosesConnectionWhenTheAcknowledgementWriteTimesOut(): void
    {
        // GitHub #1132: a zero-byte write timeout while acknowledging the server
        // Close does not close the transport inside writeAll(), so the cleanup
        // must run anyway - otherwise the connection stays marked connected and
        // the next operation reports a plain peer close instead of the server one.
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new class ('127.0.0.1', 5552) extends StreamConnection {
            public function sendFrame(string $frame, ?float $timeout = null): int
            {
                throw new TimeoutException('write timed out with zero bytes written');
            }
        };
        $this->injectSocket($connection, $clientSocket);

        $reason = 'Server shutting down';
        $content = pack('N', 42)
            . pack('n', 0x0002)
            . pack('n', strlen($reason))
            . $reason;
        fwrite($serverSocket, $this->buildFrame(0x0016, 1, $content));

        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
            self::fail('The acknowledgement write timeout must reach the caller.');
        } catch (TimeoutException $exception) {
            self::assertStringContainsString('zero bytes', $exception->getMessage());
        }

        self::assertFalse($connection->isConnected());

        try {
            $connection->readLoop(maxFrames: 1, timeout: 0.1);
            self::fail('The next operation must report the server close.');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString(
                'Connection closed by server: code=2, reason=Server shutting down',
                $exception->getMessage()
            );
        }

        fclose($serverSocket);
    }
    public function testDispatchMetadataUpdateInvokesRegisteredCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $receivedUpdate = null;
        $connection->onMetadataUpdate(function (MetadataUpdateResponseV1 $update) use (&$receivedUpdate): void {
            $receivedUpdate = $update;
        });

        $content = pack('n', 0x0002)
            . pack('n', 11)
            . 'test-stream';
        $frame = $this->buildFrame(0x0010, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertNotNull($receivedUpdate);
        $this->assertEquals(0x0002, $receivedUpdate->getCode());
        $this->assertEquals('test-stream', $receivedUpdate->getStream());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchMetadataUpdateWithoutCallbackDoesNotCrash(): void
    {
        $this->expectNotToPerformAssertions();
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $content = pack('n', 0x0002)
            . pack('n', 11)
            . 'test-stream';
        $frame = $this->buildFrame(0x0010, 1, $content);
        fwrite($serverSocket, $frame);

        // Should not throw or crash
        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchConsumerUpdateInvokesCallbackAndSendsReply(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $receivedQuery = null;
        $connection->onConsumerUpdate(function (ConsumerUpdateResponseV1 $query) use (&$receivedQuery): array {
            $receivedQuery = $query;
            return [OffsetSpec::TYPE_OFFSET, 1000];
        });

        $correlationId = 55;
        $subscriptionId = 3;
        $active = 1;
        $content = pack('N', $correlationId)
            . pack('C', $subscriptionId)
            . pack('C', $active);
        $frame = $this->buildFrame(0x001a, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertNotNull($receivedQuery);
        $this->assertEquals($correlationId, $receivedQuery->getCorrelationId());
        $this->assertEquals($subscriptionId, $receivedQuery->getSubscriptionId());
        $this->assertTrue($receivedQuery->isActive());

        $response = $this->readResponse($serverSocket);
        $this->assertNotNull($response);
        $unpackedKey = unpack('n', substr($response, 0, 2));
        $this->assertIsArray($unpackedKey);
        $this->assertEquals(0x801a, $unpackedKey[1]);
        $unpackedCorr = unpack('N', substr($response, 4, 4));
        $this->assertIsArray($unpackedCorr);
        $this->assertEquals($correlationId, $unpackedCorr[1]);

        $unpackedOffsetType = unpack('n', substr($response, 10, 2));
        $this->assertIsArray($unpackedOffsetType);
        $this->assertSame(OffsetSpec::TYPE_OFFSET, $unpackedOffsetType[1]);

        $unpackedOffset = unpack('J', substr($response, 12, 8));
        $this->assertIsArray($unpackedOffset);
        $this->assertSame(1000, $unpackedOffset[1]);
        $this->assertSame(20, strlen($response));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchConsumerUpdateWithoutCallbackSendsDefaultReply(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $correlationId = 1;
        $subscriptionId = 1;
        $active = 0;
        $content = pack('N', $correlationId)
            . pack('C', $subscriptionId)
            . pack('C', $active);
        $frame = $this->buildFrame(0x001a, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $response = $this->readResponse($serverSocket);
        $this->assertNotNull($response);
        $unpacked = unpack('n', substr($response, 0, 2));
        $this->assertIsArray($unpacked);
        $this->assertEquals(0x801a, $unpacked[1]);

        // GitHub #460: with no callback registered the reply must default to
        // offsetType 0 (none / keep current position) + offset 0, not "first".
        $unpackedCorr = unpack('N', substr($response, 4, 4));
        $this->assertIsArray($unpackedCorr);
        $this->assertEquals($correlationId, $unpackedCorr[1]);

        $unpackedResponseCode = unpack('n', substr($response, 8, 2));
        $this->assertIsArray($unpackedResponseCode);
        $this->assertEquals(1, $unpackedResponseCode[1]);

        $unpackedOffsetType = unpack('n', substr($response, 10, 2));
        $this->assertIsArray($unpackedOffsetType);
        $this->assertEquals(0, $unpackedOffsetType[1]);

        // Offset type 0 (none) carries no offset value — the frame must end
        // right after the 2-byte offsetType field.
        $this->assertSame(12, strlen($response));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchConsumerUpdateRejectsInvalidOffsetTypeFromCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $logger = new RecordingLogger();

        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);
        $connection->onConsumerUpdate(fn(ConsumerUpdateResponseV1 $query): array => [6, 0]);

        $correlationId = 1;
        fwrite($serverSocket, $this->buildFrame(
            0x001a,
            1,
            pack('N', $correlationId) . pack('C', 1) . pack('C', 1)
        ));

        $caught = null;
        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(InvalidArgumentException::class, $caught);
        $this->assertConsumerUpdateNoneReply($serverSocket, $correlationId);
        $errorContexts = $logger->errorContexts();
        $this->assertCount(1, $errorContexts);
        $this->assertSame($caught, $errorContexts[0]['exception']);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchConsumerUpdateRepliesAndRethrowsWhenPerSubscriptionHandlerThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);
        $connection->registerConsumerUpdateHandler(1, static function (): never {
            throw new RuntimeException('handler failed');
        });

        $correlationId = 77;
        fwrite($serverSocket, $this->buildFrame(
            0x001a,
            1,
            pack('N', $correlationId) . pack('C', 1) . pack('C', 1)
        ));

        $caught = null;
        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('handler failed', $caught->getMessage());
        $this->assertConsumerUpdateNoneReply($serverSocket, $correlationId);
        $errorContexts = $logger->errorContexts();
        $this->assertCount(1, $errorContexts);
        $this->assertSame($caught, $errorContexts[0]['exception']);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchConsumerUpdateRejectsInvalidPerSubscriptionReturnWithReply(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->registerConsumerUpdateHandler(1, static fn(): array => ['nope']);

        $correlationId = 78;
        fwrite($serverSocket, $this->buildFrame(
            0x001a,
            1,
            pack('N', $correlationId) . pack('C', 1) . pack('C', 1)
        ));

        $caught = null;
        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(InvalidArgumentException::class, $caught);
        $this->assertStringContainsString('got array', $caught->getMessage());
        $this->assertConsumerUpdateNoneReply($serverSocket, $correlationId);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    /**
     * Assert that the broker received the fallback ConsumerUpdate response.
     *
     * @param resource $serverSocket
     */
    private function assertConsumerUpdateNoneReply($serverSocket, int $correlationId): void
    {
        $response = $this->readResponse($serverSocket);
        if ($response === null) {
            self::fail('A ConsumerUpdate fallback reply must be sent');
        }
        $key = unpack('n', substr($response, 0, 2));
        $correlation = unpack('N', substr($response, 4, 4));
        $responseCode = unpack('n', substr($response, 8, 2));
        $offsetType = unpack('n', substr($response, 10, 2));
        $this->assertIsArray($key);
        $this->assertIsArray($correlation);
        $this->assertIsArray($responseCode);
        $this->assertIsArray($offsetType);
        $this->assertSame(0x801a, $key[1]);
        $this->assertSame($correlationId, $correlation[1]);
        $this->assertSame(1, $responseCode[1]);
        $this->assertSame(OffsetSpec::TYPE_NONE, $offsetType[1]);
        $this->assertSame(12, strlen($response));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function malformedConsumerUpdateRepliesProvider(): array
    {
        return [
            'empty array' => [[], 'array of 0 element(s)'],
            'one element' => [[1], 'array of 1 element(s)'],
            'string keys' => [['type' => 1, 'offset' => 0], 'array{int, int}'],
            'non-int values' => [['1', 'abc'], 'array{string, string}'],
            'null' => [null, 'null'],
            'not an array' => [5, 'int'],
        ];
    }

    /**
     * GitHub #529: onConsumerUpdate() is typed only as `callable`, so a
     * malformed return value used to raise "Undefined array key" warnings and
     * then a raw TypeError from ConsumerUpdateReplyV1 instead of a clear error.
     *
     * @dataProvider malformedConsumerUpdateRepliesProvider
     */
    public function testDispatchConsumerUpdateRejectsMalformedGlobalCallbackReturn(
        mixed $returned,
        string $expectedDescription
    ): void {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->onConsumerUpdate(
            fn(ConsumerUpdateResponseV1 $query): mixed => $returned
        );

        $content = pack('N', 1)  // correlationId
            . pack('C', 1)       // subscriptionId
            . pack('C', 1);      // active
        fwrite($serverSocket, $this->buildFrame(0x001a, 1, $content));

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });

        $caught = null;
        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
        } catch (Throwable $e) {
            $caught = $e;
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings, 'PHP raised warnings for a malformed callback return');
        $this->assertInstanceOf(
            InvalidArgumentException::class,
            $caught,
            'Expected a clear library exception for a malformed callback return'
        );
        $this->assertSame(
            'The onConsumerUpdate() callback must return [int $offsetType, int $offset], got '
            . $expectedDescription,
            $caught->getMessage()
        );

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testDispatchConsumerUpdateRejectsNonZeroOffsetForValuelessTypeFromCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->onConsumerUpdate(
            fn(ConsumerUpdateResponseV1 $query): array => [OffsetSpec::TYPE_LAST, 1000]
        );

        $correlationId = 1;
        fwrite($serverSocket, $this->buildFrame(
            0x001a,
            1,
            pack('N', $correlationId) . pack('C', 1) . pack('C', 1)
        ));

        $caught = null;
        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(InvalidArgumentException::class, $caught);
        $this->assertSame('Offset type 2 does not accept a non-zero offset', $caught->getMessage());
        $this->assertConsumerUpdateNoneReply($serverSocket, $correlationId);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testPerSubscriptionConsumerUpdateHandlerTakesPriorityOverGlobalCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $globalInvoked = false;
        $connection->onConsumerUpdate(function () use (&$globalInvoked): array {
            $globalInvoked = true;
            return [1, 0];
        });

        $subscriptionInvoked = false;
        $connection->registerConsumerUpdateHandler(
            3,
            function (ConsumerUpdateResponseV1 $query) use (&$subscriptionInvoked): OffsetSpec {
                $subscriptionInvoked = true;
                return OffsetSpec::offset(777);
            }
        );

        $correlationId = 9;
        $subscriptionId = 3;
        $active = 1;
        $content = pack('N', $correlationId)
            . pack('C', $subscriptionId)
            . pack('C', $active);
        $frame = $this->buildFrame(0x001a, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertTrue($subscriptionInvoked);
        $this->assertFalse($globalInvoked);

        $response = $this->readResponse($serverSocket);
        $this->assertNotNull($response);
        $unpackedOffsetType = unpack('n', substr($response, 10, 2));
        $this->assertIsArray($unpackedOffsetType);
        $this->assertEquals(OffsetSpec::TYPE_OFFSET, $unpackedOffsetType[1]);
        $unpackedOffset = unpack('J', substr($response, 12, 8));
        $this->assertIsArray($unpackedOffset);
        $this->assertEquals(777, $unpackedOffset[1]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testUnregisterSubscriberDropsConsumerUpdateHandler(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $subscriptionInvoked = false;
        $connection->registerConsumerUpdateHandler(
            3,
            function () use (&$subscriptionInvoked): OffsetSpec {
                $subscriptionInvoked = true;
                return OffsetSpec::offset(777);
            }
        );
        $connection->unregisterSubscriber(3);

        $correlationId = 9;
        $subscriptionId = 3;
        $active = 1;
        $content = pack('N', $correlationId)
            . pack('C', $subscriptionId)
            . pack('C', $active);
        $frame = $this->buildFrame(0x001a, 1, $content);
        fwrite($serverSocket, $frame);

        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertFalse($subscriptionInvoked);

        $response = $this->readResponse($serverSocket);
        $this->assertNotNull($response);
        $unpackedOffsetType = unpack('n', substr($response, 10, 2));
        $this->assertIsArray($unpackedOffsetType);
        $this->assertEquals(OffsetSpec::TYPE_NONE, $unpackedOffsetType[1]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadLoopHandlesTimeoutLongerThanOneSecond(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $start = microtime(true);
        // No frame is sent: readLoop must poll with stream_select until the
        // deadline. Regression for #382: the seconds were clamped to 1 while
        // the microseconds were derived from the UNCLAMPED remainder
        // (2.5s -> sec = 1, usec = 1_500_000), which select(2) rejects with
        // EINVAL on Linux -> ConnectionException.
        $connection->readLoop(maxFrames: 1, timeout: 2.5);
        $elapsed = microtime(true) - $start;

        $this->assertGreaterThan(2.3, $elapsed, 'readLoop should block for approximately the timeout duration');
        $this->assertLessThan(3.5, $elapsed, 'readLoop should not block significantly longer than the timeout');
        $this->assertTrue($connection->isConnected(), 'connection should remain usable after the timeout');

        fclose($serverSocket);
        fclose($clientSocket);
    }

    /**
     * #478: every stream_select() timeout is split by
     * StreamConnection::splitSelectTimeout(), which must keep tv_usec below
     * 1_000_000 for any non-negative input — select(2) rejects the whole call
     * with EINVAL otherwise. macOS/BSD silently clamp tv_usec instead of
     * failing, so the timing regression test above can be green on macOS while
     * Linux CI is broken; this arithmetic assertion is the cross-platform
     * guard. It pins the exact #382 failure mode (sec capped, usec derived from
     * the unclamped value).
     */
    public function testSplitSelectTimeoutKeepsMicrosecondsBelowOneMillion(): void
    {
        $method = new ReflectionMethod(StreamTransport::class, 'splitSelectTimeout');

        // Aggregate violations and assert once: 500k individual assertions
        // made this the suite's dominant cost without adding discrimination.
        /** @var list<string> $violations */
        $violations = [];
        $checked = 0;

        $check = function (float $seconds) use ($method, &$violations, &$checked): void {
            $checked++;
            /** @var array{int, int} $split */
            $split = $method->invoke(null, $seconds);
            [$sec, $usec] = $split;

            if ($sec < 0 || $usec < 0 || $usec >= 1_000_000) {
                $violations[] = sprintf(
                    'splitSelectTimeout(%s) = (%d, %d)',
                    var_export($seconds, true),
                    $sec,
                    $usec
                );
            }
        };

        foreach ([0.0, PHP_FLOAT_EPSILON, 0.999999, 1.0, 2.5, 30.0] as $seconds) {
            $check($seconds);
        }

        // Sweep whole seconds 0..999 combined with deterministic fractions in
        // [0, 1). crc32() keeps replay reproducible without touching the
        // process-global MT RNG (which would leak into later tests).
        for ($i = 0; $i < 5_000; $i++) {
            $check(($i % 1000) + crc32((string) $i) / 4_294_967_296.0);
        }

        // Fractions a hair below 1.0, where tv_usec sits closest to the
        // EINVAL boundary and float rounding could in principle overflow.
        for ($i = 1; $i <= 90; $i++) {
            $check(($i % 7) + 1.0 - PHP_FLOAT_EPSILON * $i);
        }

        $this->assertSame([], $violations, "splitSelectTimeout() violated 0 <= usec < 1_000_000:\n"
            . implode("\n", array_slice($violations, 0, 20)));
        $this->assertSame(5096, $checked, 'Sweep must exercise every seeded input');
    }

    /**
     * #478 low-1: splitSelectTimeout() is the single place that splits a
     * timeout into (tv_sec, tv_usec). A future stream_select() call site that
     * re-inlines the `* 1_000_000` arithmetic would pass every behavioural
     * test — macOS/BSD silently clamp tv_usec, so only Linux would fail with
     * EINVAL (the #382 shape) — and reintroduce exactly the duplication this
     * issue removed. This static gate fails if the conversion appears outside
     * the helper. Comments are stripped so documentation mentioning the value
     * cannot trip it, and the regex tolerates underscore/spelled-out literals.
     */
    public function testOnlySplitSelectTimeoutConvertsSecondsToMicroseconds(): void
    {
        $helper = new ReflectionMethod(StreamTransport::class, 'splitSelectTimeout');
        $helperStart = $helper->getStartLine();
        $helperEnd = $helper->getEndLine();
        self::assertIsInt($helperStart);
        self::assertIsInt($helperEnd);

        // Multiplication/division by one million, tolerance for `1_000_000`,
        // `1000000` and `1e6` (case-insensitive). Requiring a `*` or `/`
        // immediately before the literal keeps prose and hex masks out of the
        // net, so the pattern does not flag unrelated code.
        $pattern = '~[*/]\s*(?:1_000_000|1000000|1e6)(?![0-9_])~i';

        // The conversion lives in StreamTransport (moved in #917 stage 6);
        // both it and StreamConnection must convert nowhere else.
        $files = [
            'src/StreamConnection.php' => [
                __DIR__ . '/../src/StreamConnection.php',
                null,
                null,
            ],
            'src/Internal/StreamTransport.php' => [
                __DIR__ . '/../src/Internal/StreamTransport.php',
                $helperStart,
                $helperEnd,
            ],
        ];

        $offenders = [];
        $helperMatches = 0;
        foreach ($files as $label => [$path, $rangeStart, $rangeEnd]) {
            $source = (string) file_get_contents($path);
            foreach (
                explode("
", $this->codeWithoutComments($source)) as $index => $line
            ) {
                $found = preg_match_all($pattern, $line);
                if ($found === false || $found === 0) {
                    continue;
                }

                $lineNumber = $index + 1;
                if ($rangeStart !== null && $lineNumber >= $rangeStart && $lineNumber <= $rangeEnd) {
                    $helperMatches += $found;
                    continue;
                }

                $offenders[] = sprintf('%s:%d: %s', $label, $lineNumber, trim($line));
            }
        }

        // A broken regex must not turn this gate into a no-op: the helper's own
        // conversion has to be found.
        self::assertGreaterThanOrEqual(
            1,
            $helperMatches,
            'scan regex must find the conversion inside splitSelectTimeout()'
        );
        self::assertSame(
            [],
            $offenders,
            "Route the timeout through splitSelectTimeout() instead of re-inlining the (sec, usec) split:
"
                . implode("
", $offenders)
        );
    }

    /**
     * Source with comments blanked out, preserving line numbers so reported
     * locations still line up with the file on disk.
     */
    private function codeWithoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                $code .= $token;
                continue;
            }

            [$id, $text] = $token;
            if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                $code .= str_repeat("\n", substr_count($text, "\n"));
                continue;
            }

            $code .= $text;
        }

        return $code;
    }

    // ---------------------------------------------------------------------
    // Socket timeouts (#402), mid-frame desync (#390), partial writes (#389),
    // sticky socket errors (#391).
    // ---------------------------------------------------------------------

    public function testSocketTimeoutDefaultsToTheDocumentedValue(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->assertSame(StreamConnection::DEFAULT_SOCKET_TIMEOUT, $connection->getSocketTimeout());
    }

    public function testSocketTimeoutMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new StreamConnection('127.0.0.1', 5552, socketTimeout: 0.0);
    }

    public function testSetSocketTimeoutRejectsNonPositiveValues(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(InvalidArgumentException::class);
        $connection->setSocketTimeout(-1.0);
    }

    public function testReadFrameGivesUpWhenThePeerStopsMidFrame(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setSocketTimeout(0.2);

        // A frame that announces 64 bytes and then delivers 2: without a receive
        // timeout readBytes() blocks here forever (#402), and the version that
        // returned null dropped the 6 bytes already consumed and desynchronised
        // the connection for good (#390).
        fwrite($serverSocket, pack('N', 64) . pack('n', 0x0003));

        $start = microtime(true);
        try {
            $connection->readFrame(2.0);
            $this->fail('An incomplete frame must not be reported as a successful or empty read');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('incomplete frame', $e->getMessage());
            // How many of the 64 payload bytes were consumed before the timeout
            // is platform-dependent: with MSG_WAITALL, Linux hands back the
            // partial read while BSD/macOS leaves the bytes queued and reports
            // EAGAIN. Either way the 4-byte length prefix is already gone, so
            // the frame cannot be reassembled.
            $this->assertMatchesRegularExpression('/\d+ of 64 bytes/', $e->getMessage());
        }

        $this->assertLessThan(2.0, microtime(true) - $start, 'The read must be bounded by the socket timeout');
        $this->assertFalse(
            $connection->isConnected(),
            'A connection stuck mid-frame must be closed, not offered for a retry that would read payload as framing'
        );

        fclose($serverSocket);
    }

    public function testStalledMidFrameReadClosesAfterTwoHeartbeatIntervals(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);
        $connection->setSocketTimeout(6.0);
        $now = microtime(true);
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, $now);
        (new ReflectionProperty($connection, 'lastWriteAt'))->setValue($connection, $now);

        // Half a frame arrives after one second, then the peer is silent. The
        // silence window starts at that byte, so the close must come about two
        // seconds after it (about 3 s from the start). A read that ignored the
        // byte would close about 2 s from the start, which the lower bound rejects.
        $partial = pack('N', 64) . pack('n', 0x0003);
        $pid = $this->forkSlowWriter($serverSocket, [$partial], 0.0, initialDelay: 1.0);

        $start = microtime(true);
        try {
            $connection->readFrame(8.0);
            self::fail('A peer that stops mid-frame must be detected by the heartbeat');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('missing inbound frames', $exception->getMessage());
        } finally {
            pcntl_waitpid($pid, $status);
        }

        $elapsed = microtime(true) - $start;
        self::assertGreaterThanOrEqual(2.8, $elapsed);
        self::assertLessThan(4.0, $elapsed);
        self::assertFalse($connection->isConnected());

        fclose($serverSocket);
    }

    public function testHeartbeatWriteTimeoutMidFrameClosesWithConnectionException(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);
        $connection->setSocketTimeout(1.5);
        $now = microtime(true);
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, $now);
        // The last write is one interval old, so a heartbeat is due at once.
        (new ReflectionProperty($connection, 'lastWriteAt'))->setValue($connection, $now - 1.0);

        // The peer does not read, so the client's send buffer stays full and the
        // heartbeat write cannot make progress.
        $this->fillSendBuffer($clientSocket);

        // Ten bytes of a 68-byte frame: the read is mid-frame when the heartbeat runs.
        fwrite($serverSocket, pack('N', 68) . pack('n', 0x0003) . str_repeat("\0", 4));

        $start = microtime(true);
        try {
            $connection->readFrame(5.0);
            self::fail('A heartbeat write that times out mid-frame must close the connection');
        } catch (TimeoutException) {
            // A TimeoutException tells the caller to retry on a usable connection,
            // but the consumed frame bytes are lost. This must not happen.
            self::fail('A mid-frame heartbeat timeout must not surface as a retryable TimeoutException');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('Heartbeat write timed out', $exception->getMessage());
            self::assertInstanceOf(TimeoutException::class, $exception->getPrevious());
        }

        self::assertLessThan(4.0, microtime(true) - $start);
        self::assertFalse($connection->isConnected());

        fclose($serverSocket);
    }

    public function testSlowFrameWithinHeartbeatBudgetKeepsConnectionOpen(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);
        $connection->setSocketTimeout(10.0);
        $now = microtime(true);
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, $now);
        (new ReflectionProperty($connection, 'lastWriteAt'))->setValue($connection, $now);

        // Five chunks, 0.7 s apart: 2.8 s in total, longer than two intervals.
        // No silence reaches two intervals, so the connection must stay open.
        $frame = $this->buildFrame(0x0003, 1, str_repeat('a', 32));
        $pid = $this->forkSlowWriter($serverSocket, str_split($frame, 8), 0.7);

        try {
            $read = $connection->readFrame(6.0);
        } finally {
            pcntl_waitpid($pid, $status);
        }

        self::assertInstanceOf(ReadBuffer::class, $read);
        self::assertTrue($connection->isConnected());

        fclose($serverSocket);
    }

    public function testSlowFrameLongerThanSocketTimeoutIsReadWithHeartbeatsOn(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(5);
        $connection->setSocketTimeout(1.0);
        $now = microtime(true);
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, $now);
        (new ReflectionProperty($connection, 'lastWriteAt'))->setValue($connection, $now);

        // 14 chunks, 0.2 s apart: 2.6 s in total, but each gap is far below the
        // socket timeout. The first gap splits the 4-byte length prefix.
        $frame = $this->buildFrame(0x0003, 1, str_repeat('a', 32));
        $pid = $this->forkSlowWriter($serverSocket, str_split($frame, 3), 0.2);

        $start = microtime(true);
        try {
            $read = $connection->readFrame(6.0);
        } finally {
            pcntl_waitpid($pid, $status);
        }

        self::assertInstanceOf(ReadBuffer::class, $read);
        self::assertSame(substr($frame, 4), $read->getRemainingBytes());
        self::assertGreaterThan(2.0, microtime(true) - $start);
        self::assertTrue($connection->isConnected());

        fclose($serverSocket);
    }

    public function testSocketTimeoutBoundsSilenceMidFrameWithHeartbeatsOn(): void
    {
        // The last byte arrives at 0.8 s, so 1.0 s of silence ends at 1.8 s, long
        // before two heartbeat intervals (10 s).
        [$elapsed, $message] = $this->readFrameThatStopsAfterThreeChunks(heartbeatInterval: 5);

        self::assertStringContainsString('1.0s without inbound data', $message);
        self::assertGreaterThanOrEqual(1.7, $elapsed);
        self::assertLessThan(4.0, $elapsed);
    }

    public function testSocketTimeoutBoundsTheWholeReadWithHeartbeatsOff(): void
    {
        // The chunks at 0.4 s and 0.8 s do not extend the 1.0 s budget.
        [$elapsed, $message] = $this->readFrameThatStopsAfterThreeChunks(heartbeatInterval: 0);

        self::assertStringContainsString('Read timed out after 1.0s with an incomplete frame', $message);
        self::assertGreaterThanOrEqual(0.9, $elapsed);
        self::assertLessThan(1.6, $elapsed);
    }

    /**
     * Read a 64-byte frame with a socket timeout of 1.0 s from a peer that sends
     * chunks at 0 s, 0.4 s and 0.8 s and then stops. The read must close the connection.
     *
     * @return array{float, string} Elapsed seconds and the exception message
     */
    private function readFrameThatStopsAfterThreeChunks(int $heartbeatInterval): array
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval($heartbeatInterval);
        $connection->setSocketTimeout(1.0);
        $now = microtime(true);
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, $now);
        (new ReflectionProperty($connection, 'lastWriteAt'))->setValue($connection, $now);

        $chunks = [pack('N', 64) . pack('n', 0x0003), 'aaaa', 'aaaa'];
        $pid = $this->forkSlowWriter($serverSocket, $chunks, 0.4);

        $start = microtime(true);
        try {
            $connection->readFrame(8.0);
            self::fail('A peer that stops mid-frame must close the connection');
        } catch (ConnectionException $exception) {
            $elapsed = microtime(true) - $start;
        } finally {
            pcntl_waitpid($pid, $status);
        }

        self::assertStringContainsString('incomplete frame (10 of 64 bytes)', $exception->getMessage());
        self::assertFalse($connection->isConnected());

        fclose($serverSocket);

        return [$elapsed, $exception->getMessage()];
    }

    public function testOutboundHeartbeatIsSentDuringSlowMidFrameRead(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);
        $connection->setSocketTimeout(10.0);
        $now = microtime(true);
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, $now);
        (new ReflectionProperty($connection, 'lastWriteAt'))->setValue($connection, $now);

        // The read runs for 2.8 s. The client's heartbeat is due after one
        // interval, so it must go out during the read, not after the frame.
        $frame = $this->buildFrame(0x0003, 1, str_repeat('a', 32));
        $pid = $this->forkSlowWriter($serverSocket, str_split($frame, 8), 0.7);

        try {
            $connection->readFrame(6.0);
        } finally {
            pcntl_waitpid($pid, $status);
        }

        stream_set_blocking($serverSocket, false);
        $sent = stream_get_contents($serverSocket);
        self::assertIsString($sent);
        self::assertGreaterThanOrEqual(8, strlen($sent));
        $key = unpack('n', substr($sent, 4, 2));
        self::assertIsArray($key);
        self::assertSame(KeyEnum::HEARTBEAT->value, $key[1]);

        fclose($serverSocket);
    }

    public function testReadFrameReturnsNullAtAFrameBoundaryWithNoData(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setSocketTimeout(0.2);

        $this->assertNull($connection->readFrame(0.05));
        $this->assertTrue($connection->isConnected(), 'No data yet is not a broken connection');

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testTransientSocketErrorDoesNotMarkTheConnectionDead(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setSocketTimeout(0.05);

        // A read that comes back empty-handed (no data within the timeout) is
        // benign: it must not mark a healthy connection as dead. On the stream
        // transport there is no sticky socket error state to clear (the old
        // #391 hazard), but the invariant — timeouts never kill the connection —
        // is still enforced.
        $this->assertNull($connection->readFrame(0.05));

        $this->assertTrue($connection->isConnected());

        // Still usable: a real frame arriving afterwards is read normally.
        fwrite($serverSocket, $this->buildFrame(0x0011, 1));
        $frame = $connection->readFrame(1.0);

        $this->assertNotNull($frame);
        $this->assertSame(0x0011, $frame->peekUint16());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testFatalSocketErrorStillMarksTheConnectionDead(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        fclose($serverSocket);
        fclose($clientSocket);

        $this->assertFalse($connection->isConnected());
    }

    public function testFrameThatCannotBeFullyWrittenClosesTheConnection(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setSocketTimeout(0.2);
        // Small send buffer + a peer that never reads: the kernel accepts part
        // of the frame and then stalls, which is exactly the short write the
        // single unchecked write used to ignore (#389).
        if (function_exists('socket_import_stream')) {
            $imported = socket_import_stream($clientSocket);
            if ($imported instanceof Socket) {
                socket_set_option($imported, SOL_SOCKET, SO_SNDBUF, 4096);
            }
        }

        $frame = pack('N', 1_048_576) . str_repeat("\x00", 1_048_576);

        $start = microtime(true);
        try {
            $connection->sendFrame($frame);
            $this->fail('A frame that could not be fully written must not be reported as sent');
        } catch (TimeoutException $e) {
            // The kernel took nothing at all: the frame never started, so the
            // caller may retry it and the connection stays usable. (TimeoutException
            // extends ConnectionException, hence this catch comes first.)
            $this->assertStringContainsString('no bytes', $e->getMessage());
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('partial frame', $e->getMessage());
            $this->assertFalse(
                $connection->isConnected(),
                'The broker cannot resynchronise mid-frame, so the connection must be closed'
            );
        }

        $this->assertLessThan(3.0, microtime(true) - $start, 'The write must be bounded by the socket timeout');

        fclose($serverSocket);
    }

    public function testSendFrameReportsEveryByteWritten(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setSocketTimeout(1.0);

        $frame = $this->buildFrame(0x0003, 1, str_repeat('x', 2048));
        $written = $connection->sendFrame($frame);

        $this->assertSame(strlen($frame), $written);
        $this->assertSame(strlen($frame), strlen((string) $this->readBytesFromSocket($serverSocket, strlen($frame))));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    /**
     * GitHub #602 turned readFrame()'s single select into a deadline loop, so pin
     * the non-blocking poll that used to live in the `$timeout > 0` / else
     * branch: a non-positive timeout must still select exactly once and return
     * immediately, never spin and never raise.
     */
    public function testReadFrameWithNonPositiveTimeoutStillPolls(): void
    {
        [$peer, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 2.0);
        $this->injectSocket($connection, $clientSocket);

        $start = microtime(true);
        $this->assertNull($connection->readFrame(0), 'A zero timeout is a poll on an idle socket');
        $this->assertLessThan(0.5, microtime(true) - $start, 'The poll must not block');

        $payload = pack('nn', 0x0002, 1) . 'hi';
        fwrite($peer, pack('N', strlen($payload)) . $payload);

        $frame = $connection->readFrame(0);
        $this->assertInstanceOf(ReadBuffer::class, $frame, 'A poll returns data that is already waiting');
        $this->assertSame(0x0002, $frame->getUint16());

        fclose($peer);
    }

    /**
     * GitHub #602: readFrame() must survive a stream_select() interrupted by a
     * signal (EINTR) instead of throwing a fake "stream_select failed"
     * ConnectionException on a perfectly healthy connection.
     *
     * A worker running pcntl_async_signals(true) with a SIGTERM/SIGALRM handler
     * (graceful shutdown, watchdog, supervisor) gets EINTR whenever the signal
     * lands inside the select. The call must behave like a spurious wakeup: keep
     * waiting out the original timeout and report the normal timeout result.
     */
    public function testStopInterruptsAnActiveReadFrameWithinOneSecond(): void
    {
        [$peer, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 5.0);
        $this->injectSocket($connection, $clientSocket);
        $this->armAlarm(1, function () use ($connection): void {
            $connection->stop();
        });

        // The one-second alarm lands inside the first capped select (which is
        // why this would take five seconds if readFrame still used the full budget).
        usleep(100000);
        $start = microtime(true);
        $frame = $connection->readFrame(5.0);
        $elapsed = microtime(true) - $start;

        $this->assertSame(1, $this->alarms);
        $this->assertNull($frame, 'stop() ends an idle read without fabricating a frame');
        $this->assertGreaterThanOrEqual(0.7, $elapsed, 'the wait should end when stop() fires');
        $this->assertLessThan(1.5, $elapsed, 'stop() must be observed within one polling interval');

        fclose($peer);
        fclose($clientSocket);
    }

    public function testReadFrameSurvivesEintr(): void
    {
        [$peer, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 2.0);
        $this->injectSocket($connection, $clientSocket);
        $this->armAlarm(1);

        // readFrame() caps each select at one second. Starting just after the
        // alarm is armed places SIGALRM inside that select instead of on the
        // boundary between consecutive selects.
        usleep(100000);
        $frame = $connection->readFrame(2.0);

        $this->assertSame(1, $this->alarms, 'The signal must have interrupted the select');
        $this->assertNull($frame, 'An idle connection times out with null, not an exception');
        // Avoid elapsed-time bounds: wall-clock adjustments and process suspension
        // make them unreliable, and the timeout loop uses the wall clock itself.

        // The connection must still be usable, not just un-excepted: a frame
        // that arrives after the interruption is read back byte for byte.
        $late = $this->buildFrame(0x0002, 1, 'late');
        fwrite($peer, $late);
        $frame = $connection->readFrame(2.0);

        $this->assertInstanceOf(ReadBuffer::class, $frame);
        $this->assertSame(0x0002, $frame->getUint16());
        $this->assertSame(1, $frame->getUint16());
        $this->assertSame('late', $frame->getRemainingBytes(), 'The post-EINTR frame must be readable');

        fclose($peer);
    }

    /**
     * A real select syscall failure must still throw ConnectionException when
     * the application's error handler swallows PHP warnings. Use a descriptor
     * beyond the platform's select fd_set limit to provoke that failure without
     * closing the PHP stream resource (which would instead raise a TypeError).
     */
    public function testReadFrameThrowsOnSelectFailureWithSwallowingErrorHandler(): void
    {
        if (
            !function_exists('posix_getrlimit')
            || !function_exists('posix_setrlimit')
            || !defined('POSIX_RLIMIT_NOFILE')
        ) {
            $this->markTestSkipped('Raising the descriptor limit requires ext-posix');
        }

        $limits = posix_getrlimit();
        if ($limits === false) {
            $this->markTestSkipped('Could not inspect the descriptor limit');
        }

        $originalSoftLimit = $limits['soft openfiles'] ?? null;
        $hardLimit = $limits['hard openfiles'] ?? null;
        if (!is_int($originalSoftLimit)) {
            $this->markTestSkipped('Could not inspect the descriptor limit');
        }

        $hardLimitForSetter = is_int($hardLimit) ? $hardLimit : PHP_INT_MAX;
        if (!posix_setrlimit(POSIX_RLIMIT_NOFILE, 4096, $hardLimitForSetter)) {
            $this->markTestSkipped('Could not raise the descriptor limit past select fd_set size');
        }

        $selectedStream = null;
        $streams = [];
        $probeFailed = false;
        set_error_handler(static fn (): bool => true);

        try {
            // Keep every descriptor open while probing: closing one endpoint
            // would let the OS reuse its descriptor number instead of reaching
            // the select fd_set limit.
            for ($attempt = 0; $attempt < 4096; $attempt++) {
                $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    break;
                }

                $streams[] = $pair[0];
                $streams[] = $pair[1];
                $read = [$pair[0]];
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 0) === false) {
                    // A socket there is polled instead (#1061), so a select failure
                    // needs a stream that is not a socket; it gets a higher number.
                    $file = fopen('/dev/null', 'r');
                    if ($file !== false) {
                        $streams[] = $file;
                        $selectedStream = $file;
                        $probeFailed = true;
                    }
                    break;
                }
            }
        } finally {
            restore_error_handler();
            foreach ($streams as $stream) {
                if ($stream !== $selectedStream && is_resource($stream)) {
                    fclose($stream);
                }
            }
            $streams = $selectedStream === null ? [] : [$selectedStream];
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $originalSoftLimit, $hardLimitForSetter);
        }

        // The finally block already closed every probed stream and set
        // $streams to [] when no descriptor was selected; $selectedStream
        // is set only together with $probeFailed.
        if (!$probeFailed) {
            $this->markTestSkipped('Could not create a descriptor beyond this PHP build\'s select fd_set limit');
        }

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $selectedStream);
        $warnings = 0;
        set_error_handler(static function () use (&$warnings): bool {
            $warnings++;

            return true;
        });

        try {
            try {
                $connection->readFrame(1.0);
                self::fail('A genuine stream_select failure must not be treated as a timeout');
            } catch (ConnectionException $exception) {
                $this->assertStringContainsString('stream_select failed', $exception->getMessage());
            }
        } finally {
            restore_error_handler();
            foreach ($streams as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $this->assertGreaterThan(0, $warnings, 'The swallowing error handler must observe the select failure');
    }

    /**
     * GitHub #602: readFrame() must recognize a signal-interrupted select even
     * when the application's error handler swallows its warning, then retry the
     * wait and return the normal timeout result instead of a fake failure.
     */
    public function testReadFrameSurvivesEintrWithSwallowingErrorHandler(): void
    {
        [$peer, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 2.0);
        $this->injectSocket($connection, $clientSocket);

        $selectWarnings = 0;
        set_error_handler(static function (int $severity, string $message) use (&$selectWarnings): bool {
            if ($severity === E_WARNING && str_starts_with($message, 'stream_select():')) {
                $selectWarnings++;
            }

            return true;
        });
        $this->armAlarm(1);

        // Keep SIGALRM away from the boundary between select calls. Some PHP/OS
        // combinations restart select after the signal and emit no warning.
        usleep(100000);

        try {
            $frame = $connection->readFrame(2.0);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(1, $this->alarms, 'The signal must have been delivered during the read');
        $this->assertNull($frame, 'A swallowed EINTR warning must still be recognized and retried');

        fclose($peer);
        fclose($clientSocket);

        if ($selectWarnings === 0) {
            $this->markTestSkipped('This PHP/platform combination did not emit a stream_select warning for EINTR');
        }
    }

    /**
     * GitHub #602: the readLoop() select must retry on EINTR. The loop already
     * recomputes its remaining budget and re-checks running/connected on every
     * iteration, so a `continue` lets a signal handler that calls stop() end the
     * loop cleanly instead of crashing the worker.
     */
    public function testReadLoopSurvivesEintr(): void
    {
        [$peer, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 2.0);
        $this->injectSocket($connection, $clientSocket);
        $this->armAlarm(1);

        // readLoop() caps every select at exactly 1s, so an alarm armed at t=0
        // would fire at t=1.0 — right on the first select's boundary, where the
        // signal can land in the PHP-level gap between selects instead of inside
        // one. No select is then interrupted and this test passes even with the
        // fix reverted. Starting the loop half a second late puts the signal at
        // t=1.0 in the middle of the first select, which spans t=0.5..1.5, so the
        // interruption is guaranteed rather than probable.
        usleep(500000);

        $start = microtime(true);
        $handled = $connection->readLoop(null, 1.5);
        $elapsed = microtime(true) - $start;

        $this->assertSame(1, $this->alarms, 'The signal must have been delivered');
        $this->assertSame(0, $handled, 'An idle loop ends on its deadline having dispatched nothing');
        $this->assertGreaterThanOrEqual(
            1.4,
            $elapsed,
            'The interrupted loop must keep running to its own 1.5s deadline, not return at the signal'
        );
        // Same arithmetic as testReadFrameSurvivesEintr, scaled to this test's
        // 0.5s start offset: normal 1.5s, restart-the-timeout mutant 0.5 + 1.5
        // = 2.0s, so the usable window is only 1.5..2.0 and 1.8 is the midpoint.
        $this->assertLessThan(1.8, $elapsed, 'The interruption must not extend the deadline');

        // Still usable: the same connection dispatches a real server-push frame
        // (a heartbeat, 0x0017) that arrives after the interruption.
        fwrite($peer, $this->buildFrame(KeyEnum::HEARTBEAT->value, 1));

        $this->assertSame(1, $connection->readLoop(1, 2.0));

        fclose($peer);
    }

    /**
     * GitHub #602: the sendFrame($frame, $timeout) write-wait must retry on
     * EINTR and end with a TimeoutException once its deadline expires — not
     * with a ConnectionException the caller would reconnect on.
     */
    public function testSendFrameWriteWaitSurvivesEintr(): void
    {
        [$peer, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 2.0);
        $this->injectSocket($connection, $clientSocket);
        $this->fillSendBuffer($clientSocket);
        $this->armAlarm(1);

        $start = microtime(true);

        try {
            $connection->sendFrame($this->buildFrame(0x0001, 1, 'ping'), 2.0);
            self::fail('sendFrame should not succeed with a full send buffer');
        } catch (TimeoutException) {
            $this->assertSame(1, $this->alarms, 'The signal must have interrupted the select');
            $elapsed = microtime(true) - $start;
            $this->assertGreaterThanOrEqual(
                1.9,
                $elapsed,
                'The interrupted write-wait must keep waiting out its original 2s deadline'
            );
            $this->assertLessThan(2.6, $elapsed, 'The interruption must not extend the deadline');
        }

        // Still usable: once the peer drains the socket the very same connection
        // writes the frame instead of staying broken.
        $this->drainPeer($peer);
        $frame = $this->buildFrame(0x0001, 1, 'after');

        $this->assertSame(strlen($frame), $connection->sendFrame($frame, 2.0));

        fclose($peer);
    }

    /**
     * Control for #602: writeAll() — the sendFrame() path without a $timeout —
     * already retries an EINTR select, so it must keep ending with a
     * TimeoutException. This pins the reference behaviour the three sites above
     * are being brought in line with.
     */
    public function testControlWriteAllAlreadyRetriesEintr(): void
    {
        [$peer, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 2.0);
        $this->injectSocket($connection, $clientSocket);
        $this->fillSendBuffer($clientSocket);
        $this->armAlarm(1);

        try {
            $connection->sendFrame($this->buildFrame(0x0001, 1, 'ping'));
            self::fail('sendFrame should not succeed with a full send buffer');
        } catch (TimeoutException) {
            $this->assertSame(1, $this->alarms, 'The signal must have interrupted the select');
        } catch (ConnectionException $e) {
            self::fail('writeAll() should retry EINTR, got: ' . $e->getMessage());
        }

        fclose($peer);
    }

    /**
     * Arm SIGALRM to land inside the next stream_select() and count it.
     *
     * pcntl_async_signals(true) delivers the signal as soon as it arrives, which
     * is what makes select(2) fail with EINTR inside the PHP stream layer.
     *
     * pcntl_alarm() has one-second granularity only, so a caller that needs the
     * signal strictly inside a *shorter* select has to start its wait a little
     * after arming; see testReadLoopSurvivesEintr().
     */
    private function armAlarm(int $seconds, ?callable $callback = null): void
    {
        // Check every function the arm/disarm pair below actually calls: a
        // partial disable_functions that removed only one of them would still
        // fatal here rather than skip.
        if (
            !function_exists('pcntl_alarm')
            || !function_exists('pcntl_async_signals')
            || !function_exists('pcntl_signal')
        ) {
            self::markTestSkipped('pcntl extension required');
        }

        $this->alarms = 0;
        $this->alarmArmed = true;
        $this->asyncSignalsWereEnabled = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () use ($callback): void {
            $this->alarms++;
            if ($callback !== null) {
                $callback();
            }
        });
        pcntl_alarm($seconds);
    }

    /**
     * Cancel the alarm and restore the default SIGALRM disposition so a failing
     * test cannot leave a stray handler behind for the rest of the suite.
     */
    private function disarmAlarm(): void
    {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, SIG_DFL);
        $this->alarmArmed = false;
    }

    /**
     * Fill the client's send buffer so stream_select() for write blocks.
     *
     * @param resource $stream
     */
    private function fillSendBuffer($stream): void
    {
        $chunk = str_repeat('x', 65536);

        while (true) {
            $written = @fwrite($stream, $chunk);
            if ($written === false || $written === 0) {
                break;
            }
        }

        $read = null;
        $write = [$stream];
        $except = null;
        $this->assertSame(0, stream_select($read, $write, $except, 0, 0), 'send buffer must be full');
    }

    /**
     * Read everything the client has queued so its send buffer has room again.
     *
     * @param resource $peer
     */
    private function drainPeer($peer): void
    {
        stream_set_blocking($peer, false);

        while (true) {
            $chunk = @fread($peer, 65536);
            if ($chunk === false || $chunk === '') {
                return;
            }
        }
    }

    /**
     * Open descriptors until select(2) refuses one at or above FD_SETSIZE.
     *
     * select(2) cannot wait on such a descriptor: PHP warns and stream_select()
     * returns false, which makes a transport path fail deterministically. All
     * opened streams are returned for the caller to close, and they must stay
     * open while the connection uses the selected one, or the OS would reuse
     * the descriptor number.
     *
     * @return array{0: resource, 1: resource[]}
     */
    private function openStreamsUpToSelectLimit(): array
    {
        $streams = [];
        $selected = null;
        set_error_handler(static fn (): bool => true);
        try {
            for ($attempt = 0; $attempt < 4096; $attempt++) {
                $stream = @fopen('/dev/null', 'r');
                if (!is_resource($stream)) {
                    break;
                }
                $streams[] = $stream;
                $read = [$stream];
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 0) === false) {
                    $selected = $stream;
                    break;
                }
            }
        } finally {
            restore_error_handler();
        }

        if ($selected === null) {
            foreach ($streams as $stream) {
                fclose($stream);
            }
            self::markTestSkipped('Could not reach the descriptor limit of select(2)');
        }

        return [$selected, $streams];
    }

    /**
     * @return array{resource, resource}
     */
    private function createSocketPair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            self::fail('stream_socket_pair() failed');
        }
        return [$pair[0], $pair[1]];
    }

    /**
     * @param resource $stream
     */
    /** Reflection over a private StreamConnection property, also for test subclasses. */
    private function streamProperty(object $connection, string $name = 'stream'): ReflectionProperty
    {
        try {
            return new ReflectionProperty($connection, $name);
        } catch (ReflectionException) {
            return new ReflectionProperty(StreamConnection::class, $name);
        }
    }

    /** Call the private abandonCorrelation() to set up abandoned-id scenarios (#1198). */
    private function abandonCorrelation(StreamConnection $connection, int $correlationId): void
    {
        (new ReflectionMethod($connection, 'abandonCorrelation'))->invoke($connection, $correlationId);
    }

    /** @param resource $stream */
    private function injectSocket(StreamConnection $connection, $stream): void
    {
        // connect() would normally do this; an injected socket pair bypasses it.
        stream_set_blocking($stream, false);

        $reflection = $this->streamProperty($connection);
        $reflection->setValue($connection, $stream);

        $connectedProp = $this->streamProperty($connection, 'connected');
        $connectedProp->setValue($connection, true);
    }

    /**
     * Raise both ends' kernel buffers so a pre-Open boundary frame (8196 bytes)
     * fits without a concurrent reader. macOS defaults an AF_UNIX socketpair to
     * an 8192-byte send buffer, which would otherwise make the write of the
     * 4-byte length prefix stall.
     *
     * @param resource $serverSocket
     * @param resource $clientSocket
     */
    private function enlargeSocketPairBuffers($serverSocket, $clientSocket): void
    {
        if (!function_exists('socket_import_stream')) {
            // ext-sockets is optional; without it the (smaller) default buffers
            // still carry the boundary frames on platforms with a large enough
            // AF_UNIX default, so this is best-effort.
            return;
        }

        $importedServer = socket_import_stream($serverSocket);
        if ($importedServer instanceof Socket) {
            socket_set_option($importedServer, SOL_SOCKET, SO_RCVBUF, 1 << 20);
        }
        $importedClient = socket_import_stream($clientSocket);
        if ($importedClient instanceof Socket) {
            socket_set_option($importedClient, SOL_SOCKET, SO_SNDBUF, 1 << 20);
        }
    }

    public function testConnectionLostObserverRunsWithoutHandlersAndNeverPropagates(): void
    {
        // GitHub #1156: the metrics observer runs once per failed connection,
        // even with no per-id handlers, and a throwing observer is logged,
        // not propagated into the transport failure.
        $reasons = [];
        $observer = static function (string $reason) use (&$reasons): void {
            $reasons[] = $reason;
            throw new RuntimeException('observer boom');
        };
        foreach (['markDisconnected', 'closeAfterFailure'] as $failurePath) {
            [$client, $server] = $this->socketPair();
            $connection = new StreamConnection('127.0.0.1', 5552);
            $this->injectSocket($connection, $client);
            $connection->setConnectionLostObserver($observer);

            $method = new ReflectionMethod($connection, $failurePath);
            $this->assertNull($method->invoke($connection, "{$failurePath}: socket gone"));
            $method->invoke($connection, 'again');
            $connection->close();

            fclose($server);
        }

        $this->assertSame(['markDisconnected: socket gone', 'closeAfterFailure: socket gone'], $reasons);
    }

    public function testDeliberateCloseIsNotReportedAsALostConnection(): void
    {
        [$client, $server] = $this->socketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        $reasons = [];
        $connection->setConnectionLostObserver(
            static function (string $reason) use (&$reasons): void {
                $reasons[] = $reason;
            }
        );

        $connection->close();

        $this->assertSame([], $reasons);
        fclose($server);
    }

    public function testConnectionLostObserverRunsAfterTheLossHandlersAlsoWhenOneThrows(): void
    {
        [$client, $server] = $this->socketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        $events = [];
        $connection->registerConnectionLostHandler(1, function (string $reason) use (&$events, $connection): void {
            $events[] = "handler {$reason} " . ($connection->isLossUnreported() ? 'unreported' : 'reported');
            throw new RuntimeException('handler boom');
        });
        $connection->setConnectionLostObserver(function (string $reason) use (&$events, $connection): void {
            $events[] = "observer {$reason} " . ($connection->isLossUnreported() ? 'unreported' : 'reported');
        });

        (new ReflectionMethod($connection, 'closeAfterFailure'))->invoke($connection, 'cause');

        // The handlers keep the text of close(); only the observer gets the cause.
        $this->assertSame(['handler Connection was closed unreported', 'observer cause reported'], $events);
        fclose($server);
    }

    public function testIsConnectedIsTrueWhenTheObserverReconnected(): void
    {
        [$client, $server] = $this->socketPair();
        [$second, $secondServer] = $this->socketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        $connection->setConnectionLostObserver(function () use ($connection, $second): void {
            $this->injectSocket($connection, $second);
        });
        fclose($client);

        // A false answer would make ensureConnected() drop the new socket and dial again.
        $this->assertTrue($connection->isConnected());

        fclose($server);
        fclose($secondServer);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failedConnections(): iterable
    {
        yield 'peer closes' => ['', 'Connection closed by peer'];
        yield 'short frame' => [pack('N', 1) . 'x', 'Received a frame with an invalid size'];
        yield 'huge frame' => [pack('Nn', 0x7fffffff, 1), 'Received a frame over the maximum frame size'];
        yield 'stalled frame' => [pack('N', 20), 'Read timed out inside a frame'];
        yield 'broker close' => [
            pack('N', 17) . pack('nnNn', 0x0016, 1, 7, 320) . pack('n', 5) . 'bye!!',
            'Broker closed the connection: code 320, bye!!',
        ];
    }

    #[DataProvider('failedConnections')]
    public function testConnectionLostObserverGetsTheCause(string $bytes, string $cause): void
    {
        [$client, $server] = $this->socketPair();
        $connection = new StreamConnection('127.0.0.1', 5552, socketTimeout: 0.1);
        $this->injectSocket($connection, $client);
        $reasons = [];
        $connection->setConnectionLostObserver(
            static function (string $reason) use (&$reasons): void {
                $reasons[] = $reason;
            }
        );
        fwrite($server, $bytes);
        if ($bytes === '') {
            fclose($server);
        }

        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
        } catch (RabbitStreamExceptionInterface) {
            // Every case except the broker Close also fails the read.
        }

        $this->assertSame([$cause], $reasons);
    }

    public function testConnectionLostObserverGetsTheHeartbeatTimeout(): void
    {
        [$client, $server] = $this->socketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        $connection->setHeartbeatInterval(1);
        // Set after the interval, which restarts the clock: the peer is long silent.
        $this->streamProperty($connection, 'lastReadAt')->setValue($connection, 0.0);
        $reasons = [];
        $connection->setConnectionLostObserver(
            static function (string $reason) use (&$reasons): void {
                $reasons[] = $reason;
            }
        );

        try {
            (new ReflectionMethod($connection, 'maintainHeartbeat'))->invoke($connection);
        } catch (RabbitStreamExceptionInterface) {
        }

        $this->assertSame(['Heartbeat timeout: no data from the broker'], $reasons);
        fclose($server);
    }

    /** @return array{resource, resource} */
    private function socketPair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);

        return [$pair[0], $pair[1]];
    }

    private function buildFrame(int $key, int $version, string $content = ''): string
    {
        $payload = pack('nn', $key, $version) . $content;
        return pack('N', strlen($payload)) . $payload;
    }

    /**
     * Fork a child that waits $initialDelay seconds, then writes $chunks to
     * $serverSocket with $gap seconds between them. The parent must
     * pcntl_waitpid() the returned pid.
     *
     * @param resource $serverSocket
     * @param string[] $chunks
     */
    private function forkSlowWriter($serverSocket, array $chunks, float $gap, float $initialDelay = 0.0): int
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::markTestSkipped('pcntl and posix extensions required');
        }

        $pid = pcntl_fork();
        if ($pid === -1) {
            self::fail('pcntl_fork() failed');
        }
        if ($pid === 0) {
            if ($initialDelay > 0) {
                usleep((int) ($initialDelay * 1_000_000));
            }
            foreach ($chunks as $index => $chunk) {
                if ($index > 0) {
                    usleep((int) ($gap * 1_000_000));
                }
                fwrite($serverSocket, $chunk);
            }
            // Skip PHP shutdown: with xdebug loaded, a forked child can hang in
            // exit(). The parent only needs the child to be gone.
            posix_kill(posix_getpid(), SIGKILL);
            exit(1);
        }

        return $pid;
    }

    /**
     * A ToStreamBufferInterface request whose serialized payload is exactly
     * $size bytes, so the pre-Open frame-size boundary can be hit precisely.
     */
    private function fixedSizeRequest(int $size): ToStreamBufferInterface
    {
        return new class ($size) implements ToStreamBufferInterface {
            public function __construct(private readonly int $size)
            {
            }

            public function toStreamBuffer(): WriteBuffer
            {
                return new WriteBuffer(str_repeat('x', $this->size));
            }
        };
    }

    /**
     * @param resource $socket
     */
    private function readResponse($socket): ?string
    {
        $sizeData = $this->readBytesFromSocket($socket, 4);
        if ($sizeData === null) {
            return null;
        }
        $unpacked = unpack('N', $sizeData);
        if ($unpacked === false) {
            return null;
        }
        $size = $unpacked[1];
        return $this->readBytesFromSocket($socket, $size);
    }

    /**
     * @param resource $socket
     */
    private function readBytesFromSocket($socket, int $length): ?string
    {
        $data = '';
        $remaining = $length;

        while ($remaining > 0) {
            $chunk = fread($socket, $remaining);
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $data .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $data;
    }

    public function testReadLoopAndReadFrameThrowAfterPeerEof(): void
    {
        [$peer, $client] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        stream_socket_shutdown($peer, STREAM_SHUT_WR);

        try {
            $connection->readLoop(maxFrames: 1, timeout: 0.5);
            self::fail('Expected ConnectionException on peer EOF');
        } catch (ConnectionException) {
        }

        self::assertFalse($connection->isConnected());
        self::assertNotTrue(is_resource((new ReflectionProperty($connection, 'stream'))->getValue($connection)));

        try {
            $connection->readLoop(maxFrames: 1, timeout: 0.5);
            self::fail('Expected a later readLoop() call to throw');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('not connected', $exception->getMessage());
        }

        $reflection = new ReflectionMethod($connection, 'readFrame');
        try {
            $reflection->invoke($connection);
            self::fail('Expected a later readFrame() call to throw');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('not connected', $exception->getMessage());
        }

        fclose($peer);
        $connection->close();
    }

    public function testConsumerReadThrowsAfterPeerEofInsteadOfReturningEmptyForever(): void
    {
        [$peer, $client] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        $payload = pack('nnNn', 0x8007, 1, 1, 1);
        fwrite($peer, pack('N', strlen($payload)) . $payload);

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        stream_socket_shutdown($peer, STREAM_SHUT_WR);

        try {
            $consumer->read(0.5);
            self::fail('Expected ConnectionException on peer EOF');
        } catch (ConnectionException) {
        }

        for ($i = 0; $i < 3; $i++) {
            try {
                $consumer->read(0.2);
                self::fail('Consumer::read() must throw after the connection is disconnected');
            } catch (ConnectionException $exception) {
                self::assertStringContainsString('not connected', $exception->getMessage());
            }
        }

        fclose($peer);
    }

    public function testSendFrameThrowsWithoutWritingAfterPeerEof(): void
    {
        [$peer, $client] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        stream_socket_shutdown($peer, STREAM_SHUT_WR);

        try {
            $connection->readLoop(maxFrames: 1, timeout: 0.5);
            self::fail('Expected ConnectionException on peer EOF');
        } catch (ConnectionException) {
        }

        try {
            $connection->sendMessage(new TuneRequestV1(1024, 100));
            self::fail('Expected ConnectionException on a disconnected connection');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('not connected', $exception->getMessage());
        }

        stream_set_blocking($peer, false);
        self::assertSame('', fread($peer, 1), 'The disconnected connection must not send bytes to the peer');
        fclose($peer);
    }

    public function testFailedWriteClosesStreamAndPreventsFurtherWrites(): void
    {
        [$peer, $client] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);
        fclose($peer);

        try {
            $connection->sendMessage(new TuneRequestV1(1024, 100));
            self::fail('Expected ConnectionException when writing to a closed peer');
        } catch (ConnectionException) {
        }

        self::assertFalse($connection->isConnected());
        self::assertNotTrue(is_resource((new ReflectionProperty($connection, 'stream'))->getValue($connection)));
        $this->expectException(ConnectionException::class);
        $connection->sendMessage(new TuneRequestV1(1024, 100));
    }

    public function testSendFrameThrowsWhenSocketIsNull(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');

        $connection->sendMessage(new TuneRequestV1(1024, 100));
    }

    public function testReadFrameThrowsWhenSocketIsNull(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');

        $reflection = new ReflectionMethod($connection, 'readFrame');
        $reflection->invoke($connection);
    }

    public function testReadLoopThrowsWhenSocketIsNull(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');

        $reflection = new ReflectionMethod($connection, 'readLoop');
        $reflection->invoke($connection, 1, 0.1);
    }

    public function testSendFrameThrowsAfterClose(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->close();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');
        $connection->sendMessage(new TuneRequestV1(1024, 100));

        fclose($serverSocket);
    }

    public function testReadFrameThrowsAfterClose(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->close();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');

        $reflection = new ReflectionMethod($connection, 'readFrame');
        $reflection->invoke($connection);

        fclose($serverSocket);
    }

    public function testReadLoopThrowsAfterClose(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->close();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('socket is not connected');

        $reflection = new ReflectionMethod($connection, 'readLoop');
        $reflection->invoke($connection, 1, 0.1);

        fclose($serverSocket);
    }

    // ---- Frame logging redaction tests (#401) ----

    public function testNullLoggerProducesNoDebugOutputOnSendFrame(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        // NullLogger — debug logging is disabled, bin2hex must not run
        $connection = new StreamConnection('127.0.0.1', 5552, new NullLogger());
        $this->injectSocket($connection, $clientSocket);

        // Should not throw and should not produce any debug output.
        // The gate ($debugLogging === false) ensures bin2hex is never called.
        $written = $connection->sendFrame($this->buildFrame(0x0014, 1));
        $this->assertGreaterThan(0, $written);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testSaslAuthenticateFrameIsRedactedWhenDebugLoggingEnabled(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $username = 'secret-user';
        $password = 's3cr3t-p4ss';
        $connection->sendMessage(
            new SaslAuthenticateRequestV1('PLAIN', $username, $password)
        );

        $debugMessages = $logger->debugMessages();
        $this->assertCount(1, $debugMessages, 'exactly one debug message expected for sendFrame');

        $msg = $debugMessages[0];
        $this->assertStringContainsString('redacted', $msg);
        $this->assertStringContainsString('SASL_AUTHENTICATE', $msg);

        // The credential bytes must NOT appear in the log — neither as raw text
        // nor as hex.
        $this->assertStringNotContainsString($username, $msg);
        $this->assertStringNotContainsString($password, $msg);
        $this->assertStringNotContainsString(bin2hex($username), $msg);
        $this->assertStringNotContainsString(bin2hex($password), $msg);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNonSaslFrameProducesNormalHexDebugLineWhenDebugLoggingEnabled(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        // TuneRequestV1 is not SASL_AUTHENTICATE, so metadata is logged normally.
        $connection->sendMessage(new TuneRequestV1(1024, 100));

        $debugMessages = $logger->debugMessages();
        $this->assertCount(1, $debugMessages);
        $this->assertSame('Socket -> TUNE v1, 16 bytes', $debugMessages[0]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    /**
     * Synthetic test: drive debugFrame()'s redaction branch through readFrame()
     * with the SASL_AUTHENTICATE request key. The server never sends this request
     * key on the read path; this only proves that debugFrame() redacts it on both
     * entry points.
     */
    public function testDebugFrameRedactsFrameWithSaslAuthenticateRequestKeyOnReadPath(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        // Fabricated frame with the SASL_AUTHENTICATE REQUEST key (0x0013) and
        // credential-like bytes in the body. Written from the server side purely
        // to drive debugFrame() through readFrame(); never occurs on the wire.
        $username = 'secret-user';
        $password = 's3cr3t-p4ss';
        $payload = pack('nn', 0x0013, 1)
            . pack('N', 1)        // correlationId
            . pack('n', 0x0001)   // responseCode OK
            . "\0" . $username . "\0" . $password;
        fwrite($serverSocket, pack('N', strlen($payload)) . $payload);

        $connection->readFrame(timeout: 1.0);

        $debugMessages = $logger->debugMessages();
        $this->assertCount(1, $debugMessages, 'exactly one debug message expected for readFrame');

        $msg = $debugMessages[0];
        $this->assertStringContainsString('redacted', $msg);
        $this->assertStringContainsString('SASL_AUTHENTICATE', $msg);
        $this->assertStringNotContainsString($username, $msg);
        $this->assertStringNotContainsString($password, $msg);
        $this->assertStringNotContainsString(bin2hex($username), $msg);
        $this->assertStringNotContainsString(bin2hex($password), $msg);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    /**
     * A real SASL_AUTHENTICATE *response* (key 0x8013) carries no client
     * credentials, so it is logged as metadata without a redaction marker.
     */
    public function testSaslAuthenticateResponseReadFrameLogsMetadata(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        // Real SASL_AUTHENTICATE_RESPONSE frame (key 0x8013, version 1):
        // correlationId + responseCode OK. No credential body.
        $payload = pack('nn', 0x8013, 1) . pack('N', 1) . pack('n', 0x0001);
        fwrite($serverSocket, pack('N', strlen($payload)) . $payload);

        $connection->readFrame(timeout: 1.0);

        $debugMessages = $logger->debugMessages();
        $this->assertCount(1, $debugMessages);
        $this->assertSame('Socket <- SASL_AUTHENTICATE_RESPONSE v1, 14 bytes', $debugMessages[0]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNonSaslReadFrameLogsMetadataWhenDebugLoggingEnabled(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        $payload = pack('nn', 0x0014, 1) . pack('N', 1) . pack('n', 0x0001);
        fwrite($serverSocket, pack('N', strlen($payload)) . $payload);

        $connection->readFrame(timeout: 1.0);

        $debugMessages = $logger->debugMessages();
        $this->assertCount(1, $debugMessages);
        $this->assertSame('Socket <- TUNE v1, 14 bytes', $debugMessages[0]);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testLargePublishFrameLogsOnlyBoundedMetadata(): void
    {
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $sink = tmpfile();
        self::assertIsResource($sink);
        $this->injectSocket($connection, $sink);
        (new ReflectionProperty($connection, 'preOpenMaxFrameSize'))->setValue($connection, 0);

        $secret = 'CARD-4111111111111111-';
        $payload = $secret . str_repeat('A', 4 * 1024 * 1024 - strlen($secret));
        $connection->sendMessage(new PublishRequestV1(1, new PublishedMessage(1, $payload)));

        $debugMessages = $logger->debugMessages();
        self::assertCount(1, $debugMessages);
        self::assertLessThanOrEqual(4096, strlen($debugMessages[0]));
        self::assertStringContainsString('PUBLISH v1', $debugMessages[0]);
        self::assertStringNotContainsString(bin2hex($secret), $debugMessages[0]);

        fclose($sink);
    }

    public function testLargeDeliverFrameLogsOnlyBoundedMetadata(): void
    {
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $secret = 'PII-jane.doe@example.com-';
        $body = $secret . str_repeat('B', 4 * 1024 * 1024 - strlen($secret));
        $content = pack('nn', KeyEnum::DELIVER->value, 1) . pack('C', 1) . $body;
        $frame = pack('N', strlen($content)) . $content;

        $source = tmpfile();
        self::assertIsResource($source);
        fwrite($source, $frame);
        rewind($source);
        $this->injectSocket($connection, $source);

        $connection->readFrame();

        $debugMessages = $logger->debugMessages();
        self::assertCount(1, $debugMessages);
        self::assertLessThanOrEqual(4096, strlen($debugMessages[0]));
        self::assertStringContainsString('DELIVER v1', $debugMessages[0]);
        self::assertStringNotContainsString(bin2hex($secret), $debugMessages[0]);

        fclose($source);
    }

    public function testDispatchMetadataUpdateInvokesPerStreamHandlersThenGlobalCallback(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $order = [];
        $connection->registerMetadataUpdateHandler(
            's1',
            'publisher-1',
            function (MetadataUpdateResponseV1 $u) use (&$order): void {
                $order[] = 'publisher-1:' . $u->getStream();
            }
        );
        $connection->registerMetadataUpdateHandler('s1', 'subscription-2', function () use (&$order): void {
            $order[] = 'subscription-2';
        });
        $connection->registerMetadataUpdateHandler('other', 'publisher-9', function () use (&$order): void {
            $order[] = 'other-stream-must-not-fire';
        });
        $connection->onMetadataUpdate(function () use (&$order): void {
            $order[] = 'global';
        });

        fwrite($serverSocket, $this->buildFrame(0x0010, 1, pack('n', 0x0006) . pack('n', 2) . 's1'));
        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertSame(['publisher-1:s1', 'subscription-2', 'global'], $order);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testUnregisteredMetadataUpdateHandlerIsNotInvoked(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $fired = 0;
        $connection->registerMetadataUpdateHandler('s1', 'publisher-1', function () use (&$fired): void {
            $fired++;
        });
        $connection->unregisterMetadataUpdateHandler('s1', 'publisher-1');

        fwrite($serverSocket, $this->buildFrame(0x0010, 1, pack('n', 0x0006) . pack('n', 2) . 's1'));
        $connection->readLoop(maxFrames: 1, timeout: 1.0);

        $this->assertSame(0, $fired);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testHeartbeatIntervalIsStoredAndZeroDisablesIt(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        self::assertSame(0, $connection->getHeartbeatInterval());

        $connection->setHeartbeatInterval(5);
        self::assertSame(5, $connection->getHeartbeatInterval());

        $connection->setHeartbeatInterval(0);
        self::assertSame(0, $connection->getHeartbeatInterval());
    }

    public function testReadLoopSendsCorrelationFreeHeartbeatAndClosesSilentConnection(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);

        $start = microtime(true);
        try {
            $connection->readLoop(timeout: 4.0);
            self::fail('Expected ConnectionException after missed heartbeats');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('missing inbound frames', $exception->getMessage());
        }

        $elapsed = microtime(true) - $start;
        self::assertLessThan(3.5, $elapsed);
        self::assertFalse($connection->isConnected());

        stream_set_blocking($serverSocket, false);
        $frame = stream_get_contents($serverSocket);
        self::assertIsString($frame);
        self::assertGreaterThanOrEqual(8, strlen($frame));
        $size = unpack('N', substr($frame, 0, 4));
        $key = unpack('n', substr($frame, 4, 2));
        $version = unpack('n', substr($frame, 6, 2));
        self::assertIsArray($size);
        self::assertIsArray($key);
        self::assertIsArray($version);
        self::assertSame(4, $size[1]);
        self::assertSame(KeyEnum::HEARTBEAT->value, $key[1]);
        self::assertSame(1, $version[1]);

        fclose($serverSocket);
    }

    public function testReadLoopDoesNotCloseConnectionWhenInboundFrameWaitsUnread(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);

        // The application has not read for longer than two heartbeat intervals,
        // while the broker sent a frame that still waits unread in the socket.
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, microtime(true) - 5.0);
        fwrite($serverSocket, $this->buildFrame(0x0017, 1));

        self::assertSame(1, $connection->readLoop(maxFrames: 1, timeout: 1.0));
        self::assertTrue($connection->isConnected());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadLoopReportsPeerCloseWhenSilenceCheckFindsReadableSocket(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);

        // The peer closed the socket. The readable end-of-file is a read error,
        // not a silent peer, so the read path must report it.
        (new ReflectionProperty($connection, 'lastReadAt'))->setValue($connection, microtime(true) - 5.0);
        fclose($serverSocket);

        try {
            $connection->readLoop(timeout: 1.0);
            self::fail('Expected ConnectionException after the peer closed the socket');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('closed by peer', $exception->getMessage());
        }
        self::assertFalse($connection->isConnected());
    }

    public function testZeroHeartbeatIntervalKeepsIdleConnectionOpenWithoutSendingFrames(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(0);

        self::assertSame(0, $connection->readLoop(timeout: 0.1));
        self::assertTrue($connection->isConnected());

        stream_set_blocking($serverSocket, false);
        self::assertSame('', stream_get_contents($serverSocket));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadMessageSendsHeartbeatAndDetectsSilentPeer(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $connection->setHeartbeatInterval(1);

        $start = microtime(true);
        try {
            $connection->readMessage(3.5);
            self::fail('Expected ConnectionException after missed heartbeats');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('missing inbound frames', $exception->getMessage());
        }
        self::assertLessThan(3.0, microtime(true) - $start);
        self::assertFalse($connection->isConnected());

        stream_set_blocking($serverSocket, false);
        $frame = stream_get_contents($serverSocket);
        self::assertIsString($frame);
        self::assertGreaterThanOrEqual(8, strlen($frame));
        $key = unpack('n', substr($frame, 4, 2));
        self::assertIsArray($key);
        self::assertSame(KeyEnum::HEARTBEAT->value, $key[1]);

        fclose($serverSocket);
    }

    // ---------------------------------------------------------------------
    // ExchangeCommandVersions negotiation state (GitHub #381).
    // ---------------------------------------------------------------------

    public function testSupportsCommandVersionDefaultsToV1WhenNothingWasNegotiated(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        // Empty map is the "broker did not negotiate" state: v1 is the baseline
        // every broker speaks, anything higher must be treated as unsupported.
        $this->assertTrue($connection->supportsCommandVersion(KeyEnum::PUBLISH, 1));
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::PUBLISH, 2));
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::CREATE, 2));
    }

    public function testSupportsCommandVersionUsesTheReportedRangeInclusively(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        $connection->setCommandVersions([
            KeyEnum::PUBLISH->value => new CommandVersion(KeyEnum::PUBLISH->value, 1, 2),
            KeyEnum::CREATE->value => new CommandVersion(KeyEnum::CREATE->value, 2, 3),
        ]);

        $this->assertTrue($connection->supportsCommandVersion(KeyEnum::PUBLISH, 1));
        $this->assertTrue($connection->supportsCommandVersion(KeyEnum::PUBLISH, 2));
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::PUBLISH, 3));

        // The lower bound is inclusive too: a range that starts at 2 does not
        // support v1.
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::CREATE, 1));
        $this->assertTrue($connection->supportsCommandVersion(KeyEnum::CREATE, 2));
        $this->assertTrue($connection->supportsCommandVersion(KeyEnum::CREATE, 3));
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::CREATE, 4));

        // An unrelated command keeps the v1-only default.
        $this->assertTrue($connection->supportsCommandVersion(KeyEnum::SUBSCRIBE, 1));
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::SUBSCRIBE, 2));
    }

    public function testGetCommandVersionsReturnsWhatWasSet(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        $range = new CommandVersion(KeyEnum::PUBLISH->value, 1, 2);
        $connection->setCommandVersions([KeyEnum::PUBLISH->value => $range]);

        $this->assertSame([KeyEnum::PUBLISH->value => $range], $connection->getCommandVersions());
    }

    public function testSupportsCommandVersionReturnsFalseForAMalformedRange(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        // min > max is not a valid range; the containment check naturally
        // reports "not supported" for every version. Pinned so the behaviour is
        // deliberate rather than accidental.
        $connection->setCommandVersions([
            KeyEnum::PUBLISH->value => new CommandVersion(KeyEnum::PUBLISH->value, 3, 1),
        ]);

        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::PUBLISH, 1));
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::PUBLISH, 2));
        $this->assertFalse($connection->supportsCommandVersion(KeyEnum::PUBLISH, 3));
    }

    public function testLateReplyForAnAbandonedCorrelationIdIsDiscarded(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // No reply: the request times out and its correlation id (1) is abandoned.
        try {
            $connection->request(new CreateRequestV1('a'), 0.05);
            $this->fail('Expected TimeoutException');
        } catch (TimeoutException) {
            // expected
        }
        $this->abandonCorrelation($connection, 1);

        // The broker's late reply for correlation 1 must not be handed to the
        // next caller as if it were theirs; the reply for correlation 2 is.
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));

        $response = $connection->request(new CreateRequestV1('b'), 1.0);
        $this->assertInstanceOf(CreateResponseV1::class, $response);
        $this->assertSame(2, $response->getCorrelationId());

        // The stale frame was discarded, not parked for a later readMessage().
        $this->expectException(TimeoutException::class);
        $connection->readMessage(0.05);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testLateErrorReplyForAnAbandonedCorrelationIdIsDiscarded(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, $logger);
        $this->injectSocket($connection, $clientSocket);

        try {
            $connection->request(new CreateRequestV1('a'), 0.05);
            self::fail('Expected TimeoutException');
        } catch (TimeoutException) {
            // Expected: the id is then marked abandoned by the client layer.
        }
        $this->abandonCorrelation($connection, 1);

        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 0x0005)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));

        $response = $connection->request(new CreateRequestV1('b'), 1.0);

        self::assertInstanceOf(CreateResponseV1::class, $response);
        self::assertSame(2, $response->getCorrelationId());
        self::assertCount(1, $logger->warningContexts());
        self::assertSame(1, $logger->warningContexts()[0]['correlationId']);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNestedRequestParksOuterErrorUntilItsRequestOwnerReadsIt(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // The ConsumerUpdate handler issues correlation 2 while the outer
        // request (correlation 1) is waiting. Its error arrives first.
        fwrite($serverSocket, $this->buildFrame(0x001a, 1, pack('N', 9) . pack('C', 1) . pack('C', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 0x0005)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));

        $nested = null;
        $connection->registerConsumerUpdateHandler(
            1,
            function () use ($connection, &$nested): OffsetSpec {
                $nested = $connection->request(new CreateRequestV1('nested'), 1.0);
                return OffsetSpec::offset(42);
            }
        );

        try {
            $connection->request(new CreateRequestV1('outer'), 1.0);
            self::fail('Expected the outer request to receive its protocol error');
        } catch (ProtocolException $exception) {
            self::assertSame(0x0005, $exception->getResponseCode()?->value);
        }

        self::assertInstanceOf(CreateResponseV1::class, $nested);
        self::assertSame(2, $nested->getCorrelationId());

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testNestedRequestParksMalformedOuterReplyUntilItsOwnerReadsIt(): void
    {
        // GitHub #1060: the nested request (correlation 2) must not fail on the
        // malformed reply of the outer request (correlation 1); the error is
        // parked for the outer request, which is the caller that receives it.
        [$serverSocket, $clientSocket] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        fwrite($serverSocket, $this->buildFrame(0x001a, 1, pack('N', 9) . pack('C', 1) . pack('C', 1)));
        // Malformed outer reply: correlation id 1 with no response code after it.
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));

        $nested = null;
        $connection->registerConsumerUpdateHandler(
            1,
            function () use ($connection, &$nested): OffsetSpec {
                $nested = $connection->request(new CreateRequestV1('nested'), 1.0);
                return OffsetSpec::offset(42);
            }
        );

        try {
            $connection->request(new CreateRequestV1('outer'), 1.0);
            self::fail('Expected the outer request to receive the deserialization error');
        } catch (DeserializationException) {
            // Expected: the malformed reply belongs to the outer request.
        }

        self::assertInstanceOf(CreateResponseV1::class, $nested);
        self::assertSame(2, $nested->getCorrelationId());

        fclose($serverSocket);
        fclose($clientSocket);
    }
    public function testAbandonedCorrelationIdsAreClearedByClose(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        $property = new ReflectionProperty($connection, 'abandonedCorrelationIds');

        $this->abandonCorrelation($connection, 1);
        $this->assertSame([1 => true], $property->getValue($connection));

        // A closed connection can never read the late reply, so the id has no
        // further use and must not be carried by a reused instance (R2-3).
        $connection->close();
        $this->assertSame([], $property->getValue($connection));
    }

    public function testAbandonedCorrelationIdsAreBounded(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        $property = new ReflectionProperty($connection, 'abandonedCorrelationIds');

        for ($id = 1; $id <= 500; $id++) {
            $this->abandonCorrelation($connection, $id);
        }

        $abandoned = $property->getValue($connection);
        $this->assertIsArray($abandoned);
        $this->assertLessThanOrEqual(64, count($abandoned));
        // Oldest-first eviction keeps the most recently abandoned id tracked.
        $this->assertArrayHasKey(500, $abandoned);
    }

    public function testConnectionLostHandlersAllRunWhenOneThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $reasons = [];
        $connection->registerConnectionLostHandler(1, function (string $reason) use (&$reasons): void {
            $reasons[] = 'first:' . $reason;
            throw new RuntimeException('first connection-lost handler failed');
        });
        $connection->registerConnectionLostHandler(2, function (string $reason) use (&$reasons): void {
            $reasons[] = 'second:' . $reason;
        });

        try {
            $connection->close();
            $this->fail('The exception of the first handler must reach the caller of close().');
        } catch (RuntimeException $exception) {
            $this->assertSame('first connection-lost handler failed', $exception->getMessage());
        }

        $this->assertSame(['first:Connection was closed', 'second:Connection was closed'], $reasons);

        fclose($serverSocket);
    }

    public function testMetadataUpdateHandlersAllRunWhenOneThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $calls = [];
        $connection->registerMetadataUpdateHandler(
            's1',
            'publisher-1',
            function () use (&$calls): void {
                $calls[] = 'publisher-1';
                throw new RuntimeException('first metadata handler failed');
            }
        );
        $connection->registerMetadataUpdateHandler('s1', 'subscription-2', function () use (&$calls): void {
            $calls[] = 'subscription-2';
        });
        $connection->onMetadataUpdate(function () use (&$calls): void {
            $calls[] = 'global';
        });

        fwrite($serverSocket, $this->buildFrame(0x0010, 1, pack('n', 0x0006) . pack('n', 2) . 's1'));

        try {
            $connection->readLoop(maxFrames: 1, timeout: 1.0);
            $this->fail('The exception of the first handler must reach the caller of readLoop().');
        } catch (RuntimeException $exception) {
            $this->assertSame('first metadata handler failed', $exception->getMessage());
        }

        $this->assertSame(['publisher-1', 'subscription-2', 'global'], $calls);

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testRequestDropsItsReplyWhenMetadataUpdateHandlerThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        $connection->onMetadataUpdate(function (): void {
            throw new RuntimeException('user metadata callback failed');
        });

        // The MetadataUpdate push arrives first, then the reply to the first request (correlation 1).
        fwrite($serverSocket, $this->buildFrame(0x0010, 1, pack('n', 0x0006) . pack('n', 2) . 's1'));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));

        try {
            $connection->request(new CreateRequestV1('a'), 1.0);
            $this->fail('The exception of the handler must reach the caller of request().');
        } catch (RuntimeException $exception) {
            $this->assertSame('user metadata callback failed', $exception->getMessage());
        }

        // The reply to correlation 1 is still in the socket, so only the abandoned set shows the fix.
        $abandoned = new ReflectionProperty($connection, 'abandonedCorrelationIds');
        $abandonedIds = $abandoned->getValue($connection);
        $this->assertIsArray($abandonedIds);
        $this->assertArrayHasKey(1, $abandonedIds);

        // The late reply for correlation 1 is discarded. Correlation 2 gets its own reply.
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));
        $response = $connection->request(new CreateRequestV1('b'), 1.0);

        $this->assertInstanceOf(CreateResponseV1::class, $response);
        $this->assertSame(2, $response->getCorrelationId());
        $pendingResponses = new ReflectionProperty($connection, 'pendingResponses');
        $this->assertSame([], $pendingResponses->getValue($connection));
        $this->assertSame([], $abandoned->getValue($connection));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testReadResponseKeepsParkedReplyWhenMetadataUpdateHandlerThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);

        // The nested request (correlation 2) reads the reply of the outer request (correlation 1)
        // first and parks it. The outer request then gets the exception, not that reply.
        $connection->onMetadataUpdate(function () use ($connection): void {
            $connection->request(new CreateRequestV1('nested'), 1.0);
            throw new RuntimeException('user metadata callback failed');
        });

        fwrite($serverSocket, $this->buildFrame(0x0010, 1, pack('n', 0x0006) . pack('n', 2) . 's1'));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 1) . pack('n', 1)));
        fwrite($serverSocket, $this->buildFrame(0x800d, 1, pack('N', 2) . pack('n', 1)));

        try {
            $connection->request(new CreateRequestV1('outer'), 1.0);
            $this->fail('The exception of the handler must reach the caller of request().');
        } catch (RuntimeException $exception) {
            $this->assertSame('user metadata callback failed', $exception->getMessage());
        }

        // The parked reply is dropped, and its id is not abandoned: the reply is already here.
        $pendingResponses = new ReflectionProperty($connection, 'pendingResponses');
        $abandoned = new ReflectionProperty($connection, 'abandonedCorrelationIds');
        $this->assertSame([], $pendingResponses->getValue($connection));
        $this->assertSame([], $abandoned->getValue($connection));

        fclose($serverSocket);
        fclose($clientSocket);
    }

    public function testCloseClearsAbandonedIdsBeforeConnectionLostHandlerThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $clientSocket);
        $this->abandonCorrelation($connection, 7);
        $connection->registerConnectionLostHandler(1, function (): void {
            throw new RuntimeException('connection-lost handler failed');
        });

        try {
            $connection->close();
            $this->fail('The exception of the handler must reach the caller of close().');
        } catch (RuntimeException $exception) {
            $this->assertSame('connection-lost handler failed', $exception->getMessage());
        }

        // close() finished its cleanup although a handler threw.
        $abandoned = new ReflectionProperty($connection, 'abandonedCorrelationIds');
        $this->assertSame([], $abandoned->getValue($connection));

        fclose($serverSocket);
    }

    public function testDestructorLogsConnectionLostHandlerExceptionInsteadOfThrowing(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, logger: $logger);
        $this->injectSocket($connection, $clientSocket);
        $connection->registerConnectionLostHandler(1, function (): void {
            throw new RuntimeException('connection-lost handler failed');
        });

        // The destructor calls close(). The exception must not leave the destructor.
        unset($connection);

        $this->assertContains('Failed to close connection in destructor', $logger->errorMessages());

        fclose($serverSocket);
    }

    public function testIsConnectedReturnsFalseWhenConnectionLostHandlerThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, logger: $logger);
        $this->injectSocket($connection, $clientSocket);

        $reasons = [];
        $connection->registerConnectionLostHandler(1, function (string $reason) use (&$reasons): void {
            $reasons[] = 'first:' . $reason;
            throw new RuntimeException('lost-publish callback failed');
        });
        $connection->registerConnectionLostHandler(2, function (string $reason) use (&$reasons): void {
            $reasons[] = 'second:' . $reason;
        });

        // The transport lost the stream without the connection object being closed.
        fclose($clientSocket);

        self::assertFalse($connection->isConnected(), 'a query must answer false, not throw a callback exception');
        self::assertSame(
            [
                'first:Connection stream is no longer available',
                'second:Connection stream is no longer available',
            ],
            $reasons,
            'every connection-lost handler must still run (GitHub #919)'
        );
        $errors = $logger->errorMessages();
        self::assertCount(1, $errors);
        self::assertStringContainsString('Connection-lost handler failed', $errors[0]);

        // The handlers were consumed; a second query does not run them again.
        self::assertFalse($connection->isConnected());

        fclose($serverSocket);
    }

    public function testRequireStreamKeepsConnectionExceptionWhenHandlerThrows(): void
    {
        [$serverSocket, $clientSocket] = $this->createSocketPair();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, logger: $logger);
        $this->injectSocket($connection, $clientSocket);

        $failure = new RuntimeException('lost-publish callback failed');
        $reasons = [];
        $connection->registerConnectionLostHandler(1, function (string $reason) use (&$reasons, $failure): void {
            $reasons[] = $reason;
            throw $failure;
        });

        fclose($clientSocket);

        try {
            $connection->readFrame(0.1);
            self::fail('A gone stream must fail in requireStream() before any select');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('Cannot use socket', $exception->getMessage());
            self::assertSame(
                $failure,
                $exception->getPrevious(),
                'the handler exception must be chained, not replace the ConnectionException'
            );
        }

        self::assertSame(['Connection stream is not available'], $reasons);
        self::assertFalse($connection->isConnected());
        self::assertCount(1, $logger->errorMessages());

        fclose($serverSocket);
    }

    public function testSelectFailureKeepsConnectionExceptionWhenHandlerThrows(): void
    {
        [$selected, $streams] = $this->openStreamsUpToSelectLimit();

        $logger = new RecordingLogger();
        $connection = new StreamConnection('127.0.0.1', 5552, logger: $logger);
        $this->injectSocket($connection, $selected);

        $failure = new RuntimeException('lost-publish callback failed');
        $reasons = [];
        $connection->registerConnectionLostHandler(1, function (string $reason) use (&$reasons, $failure): void {
            $reasons[] = 'first:' . $reason;
            throw $failure;
        });
        $connection->registerConnectionLostHandler(2, function (string $reason) use (&$reasons): void {
            $reasons[] = 'second:' . $reason;
        });

        try {
            $connection->readFrame(1.0);
            self::fail('A stream_select() failure must not be treated as a timeout');
        } catch (ConnectionException $exception) {
            self::assertStringContainsString('stream_select failed', $exception->getMessage());
            self::assertStringContainsString('FD_SETSIZE', $exception->getMessage());
            self::assertSame($failure, $exception->getPrevious());
        }

        self::assertSame(
            [
                'first:stream_select failed while waiting for frame data',
                'second:stream_select failed while waiting for frame data',
            ],
            $reasons,
            'every handler must run before the ConnectionException is thrown'
        );
        self::assertFalse($connection->isConnected());
        self::assertCount(1, $logger->errorMessages());

        foreach ($streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    // ---------------------------------------------------------------------
    // Opt-in automatic reconnect seam (#916). The StreamConnection only owns
    // the hook; Connection supplies the redial-and-handshake closure.
    // ---------------------------------------------------------------------

    public function testEnsureConnectedDoesNothingWhenReconnectIsNotConfigured(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);

        self::assertFalse($connection->isReconnectEnabled());
        // The no-op leaves the previous contract in place: the next operation
        // reports the lost socket.
        $connection->ensureConnected();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Connection closed');
        $connection->readMessage(0.0);
    }

    public function testEnsureConnectedRunsTheConfiguredHandlerWhenTheSocketIsGone(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        $calls = 0;
        $connection->setReconnectHandler(function () use (&$calls): void {
            $calls++;
        });

        self::assertTrue($connection->isReconnectEnabled());
        $connection->ensureConnected();

        self::assertSame(1, $calls, 'A known-dead socket must trigger the handler');
    }

    public function testEnsureConnectedDoesNotRunTheHandlerWhileConnected(): void
    {
        [$client, $server] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);

        $calls = 0;
        $connection->setReconnectHandler(function () use (&$calls): void {
            $calls++;
        });
        $connection->ensureConnected();

        self::assertSame(0, $calls, 'A live socket must not be redialled');
        fclose($server);
    }

    public function testEnsureConnectedNeverReconnectsAfterAServerInitiatedClose(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        (new ReflectionProperty(StreamConnection::class, 'serverCloseCode'))->setValue($connection, 320);

        $calls = 0;
        $connection->setReconnectHandler(function () use (&$calls): void {
            $calls++;
        });
        $connection->ensureConnected();

        self::assertSame(0, $calls, 'The broker ended the session on purpose');
    }

    public function testSetReconnectHandlerNullDisablesReconnectAgain(): void
    {
        $connection = new StreamConnection('127.0.0.1', 5552);
        $connection->setReconnectHandler(static function (): void {
        });
        self::assertTrue($connection->isReconnectEnabled());

        $connection->setReconnectHandler(null);
        self::assertFalse($connection->isReconnectEnabled());
    }

    public function testResetServerCloseForgetsACloseOfAThrowawayRecoveryAttempt(): void
    {
        [$client, $server] = $this->createSocketPair();
        $connection = new StreamConnection('127.0.0.1', 5552);
        $this->injectSocket($connection, $client);

        // The state handleServerClose() leaves behind: the socket is gone and
        // the close code is stored.
        (new ReflectionProperty(StreamConnection::class, 'connected'))->setValue($connection, false);
        (new ReflectionProperty(StreamConnection::class, 'serverCloseCode'))->setValue($connection, 320);
        (new ReflectionProperty(StreamConnection::class, 'serverCloseReason'))
            ->setValue($connection, 'simulated close during recovery');

        $calls = 0;
        $connection->setReconnectHandler(function () use (&$calls): void {
            $calls++;
        });

        // #941: a deliberate Close on the application's socket is final.
        $connection->ensureConnected();
        self::assertSame(0, $calls);
        try {
            $connection->readMessage(0.0);
            self::fail('The stored close must be reported');
        } catch (ConnectionException $exception) {
            self::assertSame(320, $exception->getServerCloseCode());
        }

        // A close that arrived on a socket opened by a recovery attempt is not
        // the application's session close: forgetting it must allow a new dial
        // and must not label the next failure as a server close.
        $connection->resetServerClose();
        $connection->ensureConnected();
        self::assertSame(1, $calls, 'A later operation must be able to dial again');

        try {
            $connection->readMessage(0.0);
            self::fail('The connection is still gone, but not because of that close');
        } catch (ConnectionException $exception) {
            self::assertNull($exception->getServerCloseCode());
            self::assertSame('Connection closed', $exception->getMessage());
        }

        fclose($server);
    }
}

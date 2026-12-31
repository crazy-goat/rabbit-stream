<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Util;

use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Internal\StreamTransport;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * What the transport calls pass on to the error handler of the application (#1065).
 */
class TransportErrorHandlerTest extends TestCase
{
    public function testSelectRecordsItsWarningAndForwardsIt(): void
    {
        $seen = [];
        $handler = static function (int $number, string $message) use (&$seen): bool {
            $seen[] = $message;
            return true;
        };
        set_error_handler($handler);
        try {
            [$recorded, $ready] = $this->selectWithUnselectableStream();
            $this->assertSame($handler, $this->currentHandler());
        } finally {
            restore_error_handler();
        }

        $this->assertSame(1, $ready);
        $this->assertNotNull($recorded);
        $this->assertStringStartsWith('stream_select():', $recorded);
        $this->assertContains($recorded, $seen);
    }

    public function testSelectSwallowsItsWarningWithoutPreviousHandler(): void
    {
        set_error_handler(null);
        try {
            error_clear_last();
            [$recorded] = $this->selectWithUnselectableStream();
            $last = error_get_last();
        } finally {
            restore_error_handler();
        }

        $this->assertNotNull($recorded);
        $this->assertNull($last);
    }

    public function testSelectRecordsItsWarningWhenTheHandlerThrows(): void
    {
        $handler = static function (): bool {
            throw new LogicException('from the application handler');
        };
        set_error_handler($handler);
        try {
            $recorded = null;
            try {
                $this->selectWithUnselectableStream($recorded);
                self::fail('The exception of the handler must reach the caller');
            } catch (LogicException) {
                $this->assertStringStartsWith('stream_select():', (string) $recorded);
                $this->assertSame($handler, $this->currentHandler());
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @dataProvider forwardProvider
     */
    public function testALevelThatIsNotCollectedReachesThePreviousHandler(bool $forward): void
    {
        $seen = [];
        set_error_handler(static function (int $number, string $message) use (&$seen): bool {
            $seen[] = $message;
            return true;
        });
        try {
            $warnings = [];
            $install = new ReflectionMethod(StreamTransport::class, 'installWarningCollector');
            $install->invokeArgs(null, [&$warnings, E_WARNING | E_NOTICE, $forward]);
            try {
                @trigger_error('passed on', E_USER_DEPRECATED);
            } finally {
                restore_error_handler();
            }
        } finally {
            restore_error_handler();
        }

        $this->assertSame(['passed on'], $seen);
        $this->assertSame([], $warnings);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function forwardProvider(): array
    {
        return ['collected messages forwarded' => [true], 'collected messages swallowed' => [false]];
    }

    public function testTlsReadCollectsAndForwardsWarnings(): void
    {
        $seen = [];
        $handler = static function (int $number, string $message) use (&$seen): bool {
            $seen[] = $message;
            return true;
        };
        set_error_handler($handler);
        try {
            $warnings = [];
            StreamTransport::readChunk($this->unreadableStream(), 1, $warnings, true);
            $this->assertSame($handler, $this->currentHandler());
        } finally {
            restore_error_handler();
        }

        $this->assertNotSame([], $warnings);
        $this->assertSame($warnings, $seen);
    }

    public function testTlsReadSwallowsWarningsWithoutPreviousHandler(): void
    {
        set_error_handler(null);
        try {
            error_clear_last();
            $warnings = [];
            StreamTransport::readChunk($this->unreadableStream(), 1, $warnings, true);
            $last = error_get_last();
        } finally {
            restore_error_handler();
        }

        $this->assertNotSame([], $warnings);
        $this->assertNull($last);
    }

    public function testTlsReadRestoresTheHandlerWhenItThrows(): void
    {
        $handler = static function (): bool {
            throw new LogicException('from the application handler');
        };
        set_error_handler($handler);
        try {
            $warnings = [];
            try {
                StreamTransport::readChunk($this->unreadableStream(), 1, $warnings, true);
                self::fail('The exception of the handler must reach the caller');
            } catch (LogicException) {
                $this->assertSame($handler, $this->currentHandler());
                $this->assertCount(1, $warnings);
            }
        } finally {
            restore_error_handler();
        }
    }

    public function testDialKeepsItsWarningsFromThePreviousHandler(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $name = (string) stream_socket_get_name($server, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($server);

        $seen = [];
        set_error_handler(static function (int $number, string $message) use (&$seen): bool {
            $seen[] = $message;
            return true;
        });
        try {
            StreamTransport::dial('127.0.0.1', $port, null, 1.0);
            self::fail('Nothing listens on the port');
        } catch (ConnectionException) {
            $this->assertSame([], $seen);
        } finally {
            restore_error_handler();
        }
    }

    public function testTlsReadSkipsAPreviousHandlerThatIsAPrivateMethod(): void
    {
        $this->registerPrivateMethodHandler();
        try {
            $warnings = [];
            StreamTransport::readChunk($this->unreadableStream(), 1, $warnings, true);
        } finally {
            restore_error_handler();
        }

        $this->assertNotSame([], $warnings);
    }

    /**
     * No call of dial() raises a level that it passes on, so this runs its handler directly.
     */
    public function testDialHandlerSkipsAPreviousHandlerThatIsAPrivateMethod(): void
    {
        $this->registerPrivateMethodHandler();
        try {
            $warnings = [];
            $install = new ReflectionMethod(StreamTransport::class, 'installWarningCollector');
            $install->invokeArgs(null, [&$warnings, E_WARNING | E_NOTICE, false]);
            try {
                error_clear_last();
                @trigger_error('passed on', E_USER_DEPRECATED);
                $last = error_get_last();
            } finally {
                restore_error_handler();
            }
        } finally {
            restore_error_handler();
        }

        $this->assertSame('passed on', $last['message'] ?? null);
        $this->assertSame([], $warnings);
    }

    /**
     * Install an error handler that only the class of the application can call.
     */
    private function registerPrivateMethodHandler(): void
    {
        new class {
            public function __construct()
            {
                // An array, not a first-class callable: the closure of that form is callable from anywhere.
                $method = 'handle';
                set_error_handler([$this, $method]);
            }

            private function handle(): bool
            {
                return true;
            }
        };
    }

    /**
     * A memory stream has no descriptor: stream_select() warns and waits for the socket only.
     *
     * @param ?string $recorded Filled with the recorded warning, also when the select throws
     * @return array{?string, int|false}
     */
    private function selectWithUnselectableStream(?string &$recorded = null): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $memory = fopen('php://memory', 'r');
        $this->assertIsResource($memory);
        fwrite($pair[1], 'x');

        $read = [$pair[0], $memory];
        $write = null;
        $except = null;
        $ready = StreamTransport::selectStreams($read, $write, $except, 0, 0, $recorded);

        return [$recorded, $ready];
    }

    /**
     * A stream whose wrapper returns more bytes than asked for, so fread() raises an E_WARNING.
     *
     * @return resource
     */
    private function unreadableStream()
    {
        // PHP dictates the method names of a stream wrapper.
        // phpcs:disable PSR1.Methods.CamelCapsMethodName
        $wrapper = new class {
            /** @var resource|null */
            public $context;

            public function stream_open(): bool
            {
                return true;
            }

            public function stream_read(int $count): string
            {
                return str_repeat('x', $count + 1);
            }

            public function stream_eof(): bool
            {
                return false;
            }
        };
        // phpcs:enable PSR1.Methods.CamelCapsMethodName
        stream_wrapper_register('unreadable1065', $wrapper::class);
        try {
            $stream = fopen('unreadable1065://x', 'r');
        } finally {
            stream_wrapper_unregister('unreadable1065');
        }
        $this->assertIsResource($stream);

        return $stream;
    }

    private function currentHandler(): ?callable
    {
        $current = set_error_handler(null);
        restore_error_handler();

        return $current;
    }
}

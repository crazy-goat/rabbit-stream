<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Util;

use CrazyGoat\RabbitStream\Internal\PollingSocket;
use CrazyGoat\RabbitStream\Internal\StreamTransport;
use CrazyGoat\RabbitStream\Tests\Support\FakeSocket;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class PollingSocketTest extends TestCase
{
    /** @var resource */
    private $socket;

    /** @var resource */
    private $peer;

    protected function setUp(): void
    {
        $domain = DIRECTORY_SEPARATOR === '\\' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = stream_socket_pair($domain, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($pair);
        [$this->socket, $this->peer] = $pair;
        stream_set_blocking($this->socket, false);
    }

    protected function tearDown(): void
    {
        fclose($this->socket);
        fclose($this->peer);
    }

    public function testReadReturnsTheByteOfTheAttemptAndThenWaitsAgain(): void
    {
        $polling = new PollingSocket(false);
        fwrite($this->peer, 'a');
        self::assertSame(1, $polling->waitReadable($this->socket, 0.0));

        $warnings = [];
        self::assertSame('a', $polling->read($this->socket, 1, $warnings));
        self::assertSame(0, $polling->waitReadable($this->socket, 0.0));
    }

    public function testAReadAttemptThatGetsAByteResetsTheSleep(): void
    {
        $polling = $this->sleeping(10000);
        fwrite($this->peer, 'a');

        $polling->waitReadable($this->socket, 0.0);

        self::assertSame(50, $this->sleepOf($polling));
    }

    public function testAReadThatGetsBytesResetsTheSleep(): void
    {
        $polling = $this->sleeping(10000);
        fwrite($this->peer, 'abc');

        $warnings = [];
        $polling->read($this->socket, 3, $warnings);

        self::assertSame(50, $this->sleepOf($polling));
    }

    public function testAnAcceptedWriteResetsTheSleep(): void
    {
        $polling = $this->sleeping(10000);

        self::assertSame(1, $polling->write($this->socket, 'a', 0.0));
        self::assertSame(50, $this->sleepOf($polling));
    }

    public function testTheSleepGrowsUpToTenMilliseconds(): void
    {
        $polling = new PollingSocket(false);

        $polling->waitReadable($this->socket, 0.05);

        self::assertSame(10000, $this->sleepOf($polling));
    }

    public function testTheSleepDoesNotPassTheRemainingTime(): void
    {
        $polling = $this->sleeping(500000);

        $start = microtime(true);
        $polling->waitReadable($this->socket, 0.001);

        self::assertLessThan(0.25, microtime(true) - $start);
    }

    /**
     * @return array<string, array{string, bool, int|false}>
     */
    public static function emptyWrites(): array
    {
        return [
            'full buffer' => [FakeSocket::STALLED, true, 0],
            'TLS error with a warning' => [FakeSocket::WRITE_WARNING, true, false],
            'end of the stream' => [FakeSocket::WRITE_EOF, true, false],
        ];
    }

    #[DataProvider('emptyWrites')]
    public function testAWriteThatAcceptsNothing(string $mode, bool $tls, int|false $expected): void
    {
        $stream = FakeSocket::open($mode);

        self::assertSame($expected, (new PollingSocket($tls))->write($stream, 'a', 0.0));
        fclose($stream);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function warnings(): array
    {
        $text = ': You MUST recompile PHP with a larger value of FD_SETSIZE.';
        $link = " [<a href='http://x/function.stream-select'>function.stream-select</a>]";

        return [
            'plain' => ['stream_select()' . $text, true],
            'html_errors with docref_root' => ['stream_select()' . $link . $text, true],
            'another function' => ['socket_select()' . $text, false],
            'a longer name' => ['my_stream_select()' . $text, false],
            'a name in the text' => ['fread(): after stream_select()' . $text, false],
        ];
    }

    #[DataProvider('warnings')]
    public function testOnlyStreamSelectWarningsAreRecognised(string $warning, bool $expected): void
    {
        self::assertSame($expected, StreamTransport::isSelectWarning($warning));
    }

    private function sleeping(int $usec): PollingSocket
    {
        $polling = new PollingSocket(false);
        (new ReflectionProperty($polling, 'sleepUsec'))->setValue($polling, $usec);

        return $polling;
    }

    private function sleepOf(PollingSocket $polling): mixed
    {
        return (new ReflectionProperty($polling, 'sleepUsec'))->getValue($polling);
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Support;

use RuntimeException;

/**
 * A stream that behaves like a socket in the cases that a real one cannot produce on demand:
 * it accepts and returns no byte, and the host of its URL adds a warning or the end of the stream.
 * The warnings are real E_WARNINGs, raised by a failed file read.
 */
final class FakeSocket
{
    public const STALLED = 'stalled';
    /** A write raises a warning, as a failed TLS write does. */
    public const WRITE_WARNING = 'write-warning';
    /** A write reaches the end of the stream without a warning. */
    public const WRITE_EOF = 'write-eof';
    /** The first read raises a TLS alert and reaches the end of the stream. */
    public const ALERT = 'alert';

    private const SCHEME = 'fakesocket';

    /** @var resource|null */
    public $context;

    private string $mode = self::STALLED;
    private bool $eof = false;
    private bool $alerted = false;

    /**
     * @return resource
     */
    public static function open(string $mode)
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $stream = fopen(self::SCHEME . '://' . $mode, 'r+');
        if ($stream === false) {
            throw new RuntimeException('Cannot open the fake socket');
        }

        return $stream;
    }

    // phpcs:disable PSR1.Methods.CamelCapsMethodName -- the names that PHP calls on a stream wrapper.
    public function stream_open(string $path): bool
    {
        $this->mode = (string) parse_url($path, PHP_URL_HOST);

        return true;
    }

    public function stream_read(): string
    {
        if ($this->mode === self::ALERT && !$this->alerted) {
            $this->alerted = true;
            $this->eof = true;
            file_get_contents('/nonexistent/tlsv13 alert certificate required');
        }

        return '';
    }

    public function stream_write(): int
    {
        if ($this->mode === self::WRITE_WARNING) {
            file_get_contents('/nonexistent/SSL: Broken pipe');
        }
        $this->eof = $this->mode === self::WRITE_EOF;

        return 0;
    }

    public function stream_eof(): bool
    {
        return $this->eof;
    }
    // phpcs:enable PSR1.Methods.CamelCapsMethodName
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

/**
 * The I/O of one socket that stream_select() cannot wait on, because its
 * descriptor number is at or above FD_SETSIZE (GitHub #1061).
 *
 * The socket stays non-blocking. A wait for reading is a read attempt followed
 * by a sleep that grows from 50 µs to 10 ms; any progress resets the sleep. The
 * bytes that such an attempt takes from the socket are kept here and returned
 * by the next {@see read()}. Writing has no separate wait: {@see write()}
 * sleeps when the socket accepts nothing.
 *
 * One instance belongs to one socket. Drop it with the socket.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class PollingSocket
{
    private const MIN_SLEEP_USEC = 50;
    private const MAX_SLEEP_USEC = 10000;

    private int $sleepUsec = self::MIN_SLEEP_USEC;

    /** The byte that a read attempt took from the socket and that read() has not returned yet. */
    private string $pushback = '';

    /** @var list<string> The PHP warnings of the read attempt that reported readiness */
    private array $warnings = [];

    /** True from a successful read attempt until read() consumes it. */
    private bool $ready = false;

    public function __construct(private readonly bool $isTls)
    {
    }

    /**
     * Wait until a read() has a result: a byte or the end of the stream.
     *
     * A timeout of zero makes one attempt. The deadline is absolute, so signals,
     * which interrupt a sleep and run their handlers, do not lengthen it.
     *
     * @param resource        $stream
     * @param (\Closure(): bool)|null $abort Ends the wait early when it returns true
     * @return int 1 when readable, 0 on timeout or abort
     */
    public function waitReadable($stream, float $timeout, ?\Closure $abort = null): int
    {
        $deadline = microtime(true) + $timeout;

        while (true) {
            // A closed stream ends the wait, and StreamConnection then reports that it is not
            // connected. In the select path a close() from a signal handler gives a ValueError.
            if ($this->ready || !is_resource($stream) || $this->attemptRead($stream)) {
                return 1;
            }
            if ($abort instanceof \Closure && $abort()) {
                return 0;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return 0;
            }
            $this->sleep($remaining);
        }
    }

    /**
     * Like {@see StreamTransport::readChunk()}, but starts with what a read attempt took.
     *
     * @param resource     $stream
     * @param int<1, max>  $length
     * @param list<string> $warnings Filled with the PHP warnings of the reads
     */
    public function read($stream, int $length, array &$warnings): string|false
    {
        $data = $this->pushback;
        $warnings = $this->warnings;
        $this->pushback = '';
        $this->warnings = [];
        $this->ready = false;

        $rest = $length - strlen($data);
        if ($rest < 1) {
            return $data;
        }
        $chunk = StreamTransport::readChunk($stream, $rest, $warnings, $this->isTls);
        if (is_string($chunk) && $chunk !== '') {
            $this->sleepUsec = self::MIN_SLEEP_USEC;
        }

        return $data === '' ? $chunk : $data . $chunk;
    }

    /**
     * One non-blocking fwrite(). When the socket accepts nothing, sleep before returning 0.
     *
     * A TLS error can make fwrite() return 0, like a full send buffer. It is told
     * apart by its warning or by the end of the stream, and returned as false.
     *
     * @param resource $stream
     * @return int|false The bytes accepted, 0 to try again with the same bytes, or false on failure
     */
    public function write($stream, #[\SensitiveParameter] string $data, float $maxSleep): int|false
    {
        $warnings = [];
        $written = StreamTransport::writeChunk($stream, $data, $warnings, $this->isTls);

        if ($written === 0) {
            if ($warnings !== [] || stream_get_meta_data($stream)['eof']) {
                return false;
            }
            $this->sleep($maxSleep);

            return 0;
        }

        $this->sleepUsec = self::MIN_SLEEP_USEC;

        return $written;
    }

    /**
     * @param resource $stream
     */
    private function attemptRead($stream): bool
    {
        $warnings = [];
        $chunk = StreamTransport::readChunk($stream, 1, $warnings, $this->isTls);
        if (is_string($chunk) && $chunk !== '') {
            $this->pushback = $chunk;
            $this->sleepUsec = self::MIN_SLEEP_USEC;
        } elseif (!stream_get_meta_data($stream)['eof']) {
            return false;
        }
        $this->warnings = $warnings;
        $this->ready = true;

        return true;
    }

    private function sleep(float $maxSeconds): void
    {
        usleep(max(1, (int) min($this->sleepUsec, $maxSeconds * 1_000_000)));
        $this->sleepUsec = min($this->sleepUsec * 2, self::MAX_SLEEP_USEC);
    }
}

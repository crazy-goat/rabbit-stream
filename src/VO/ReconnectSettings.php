<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\VO;

use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;

/**
 * Limits for opt-in automatic reconnect (GitHub #916).
 *
 * Pass an instance as the trailing `$reconnect` argument of
 * {@see \CrazyGoat\RabbitStream\Client\Connection::create()}; `null`
 * (the default) keeps the previous behaviour, in which a lost socket is never
 * reopened by the library and the application opens a new connection itself.
 *
 * The settings bound every reconnect the library makes: at most
 * `$maxAttempts` dial-and-handshake attempts, with an exponential back-off
 * that starts at `$initialBackoffSeconds` and doubles up to
 * `$maxBackoffSeconds`. `$maxElapsedSeconds` is a real wall-clock budget:
 * no attempt starts after it has passed, and the dial and every handshake read
 * of the current attempt are capped by the time that is left, so a broker that
 * accepts TCP and then stops answering cannot hold the recovery far past the
 * budget (one I/O call that was already in progress may overshoot it). There
 * is no "retry forever" value: a caller that wants a practically endless
 * recovery loop raises the limits explicitly instead of relying on a hidden
 * default.
 *
 * The instance is immutable, like {@see TlsConfig} and the other value
 * objects of this package.
 */
final class ReconnectSettings
{
    /** Attempts a reconnect makes by default. */
    public const DEFAULT_MAX_ATTEMPTS = 5;

    /** Wall-clock budget of a reconnect in seconds, by default. */
    public const DEFAULT_MAX_ELAPSED_SECONDS = 30.0;

    /** Delay before the second attempt, by default. */
    public const DEFAULT_INITIAL_BACKOFF_SECONDS = 0.1;

    /** Ceiling of the exponential back-off, by default. */
    public const DEFAULT_MAX_BACKOFF_SECONDS = 5.0;

    /**
     * @param int   $maxAttempts            Upper bound on dial-and-handshake attempts,
     *                                      including the first one. Must be at least 1.
     * @param float $maxElapsedSeconds      Wall-clock budget of a reconnect, in seconds, counted
     *                                      from the moment the loss is detected. No attempt
     *                                      starts after it; the dial and each handshake read are
     *                                      capped by the remaining budget, and a back-off that
     *                                      would overrun it ends the reconnect. Must be positive.
     * @param float $initialBackoffSeconds  Delay before the second attempt, in seconds.
     *                                      Must be positive.
     * @param float $maxBackoffSeconds      Cap on the exponential back-off, in seconds.
     *                                      Must be at least $initialBackoffSeconds.
     * @throws InvalidArgumentException If a limit is zero, negative, not finite, or if
     *                                  $maxBackoffSeconds is below $initialBackoffSeconds.
     */
    public function __construct(
        public readonly int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        public readonly float $maxElapsedSeconds = self::DEFAULT_MAX_ELAPSED_SECONDS,
        public readonly float $initialBackoffSeconds = self::DEFAULT_INITIAL_BACKOFF_SECONDS,
        public readonly float $maxBackoffSeconds = self::DEFAULT_MAX_BACKOFF_SECONDS,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts must be at least 1');
        }
        if (!is_finite($maxElapsedSeconds) || $maxElapsedSeconds <= 0) {
            throw new InvalidArgumentException('maxElapsedSeconds must be a finite number greater than 0');
        }
        if (!is_finite($initialBackoffSeconds) || $initialBackoffSeconds <= 0) {
            throw new InvalidArgumentException(
                'initialBackoffSeconds must be a finite number greater than 0'
            );
        }
        if (!is_finite($maxBackoffSeconds) || $maxBackoffSeconds < $initialBackoffSeconds) {
            throw new InvalidArgumentException(
                'maxBackoffSeconds must be finite and at least initialBackoffSeconds'
            );
        }
    }
}

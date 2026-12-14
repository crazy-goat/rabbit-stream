<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\VO;

use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;
use PHPUnit\Framework\TestCase;

/**
 * Limits of the opt-in automatic reconnect (#916).
 *
 * The settings bound a recovery; none of the defaults allows an unbounded
 * retry loop, and every invalid value is rejected as a library
 * InvalidArgumentException before any connection is touched.
 */
final class ReconnectSettingsTest extends TestCase
{
    public function testDefaultsAreFiniteAndUsable(): void
    {
        $settings = new ReconnectSettings();

        self::assertSame(5, $settings->maxAttempts);
        self::assertSame(30.0, $settings->maxElapsedSeconds);
        self::assertSame(0.1, $settings->initialBackoffSeconds);
        self::assertSame(5.0, $settings->maxBackoffSeconds);
        self::assertGreaterThan(1, $settings->maxAttempts, 'No infinite-by-default retry loop');
    }

    public function testValuesAreKeptAsGiven(): void
    {
        $settings = new ReconnectSettings(
            maxAttempts: 3,
            maxElapsedSeconds: 2.5,
            initialBackoffSeconds: 0.05,
            maxBackoffSeconds: 0.4,
        );

        self::assertSame(3, $settings->maxAttempts);
        self::assertSame(2.5, $settings->maxElapsedSeconds);
        self::assertSame(0.05, $settings->initialBackoffSeconds);
        self::assertSame(0.4, $settings->maxBackoffSeconds);
    }

    /**
     * @dataProvider invalidSettings
     */
    public function testInvalidSettingsAreRejected(
        int $maxAttempts,
        float $maxElapsedSeconds,
        float $initialBackoffSeconds,
        float $maxBackoffSeconds,
        string $expectedMessage,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        new ReconnectSettings(
            maxAttempts: $maxAttempts,
            maxElapsedSeconds: $maxElapsedSeconds,
            initialBackoffSeconds: $initialBackoffSeconds,
            maxBackoffSeconds: $maxBackoffSeconds,
        );
    }

    /**
     * @return array<string, array{int, float, float, float, string}>
     */
    public static function invalidSettings(): array
    {
        return [
            'zero attempts' => [0, 30.0, 0.1, 5.0, 'maxAttempts must be at least 1'],
            'negative attempts' => [-1, 30.0, 0.1, 5.0, 'maxAttempts must be at least 1'],
            'zero budget' => [5, 0.0, 0.1, 5.0, 'maxElapsedSeconds must be a finite number greater than 0'],
            'negative budget' => [5, -1.0, 0.1, 5.0, 'maxElapsedSeconds must be a finite number greater than 0'],
            'infinite budget' => [5, INF, 0.1, 5.0, 'maxElapsedSeconds must be a finite number greater than 0'],
            'NaN budget' => [5, NAN, 0.1, 5.0, 'maxElapsedSeconds must be a finite number greater than 0'],
            'zero initial backoff' => [
                5,
                30.0,
                0.0,
                5.0,
                'initialBackoffSeconds must be a finite number greater than 0',
            ],
            'negative initial backoff' => [
                5,
                30.0,
                -0.1,
                5.0,
                'initialBackoffSeconds must be a finite number greater than 0',
            ],
            'NaN initial backoff' => [
                5,
                30.0,
                NAN,
                5.0,
                'initialBackoffSeconds must be a finite number greater than 0',
            ],
            'max backoff below initial' => [
                5,
                30.0,
                1.0,
                0.5,
                'maxBackoffSeconds must be finite and at least initialBackoffSeconds',
            ],
            'infinite max backoff' => [
                5,
                30.0,
                0.1,
                INF,
                'maxBackoffSeconds must be finite and at least initialBackoffSeconds',
            ],
        ];
    }
}

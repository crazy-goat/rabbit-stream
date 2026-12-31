<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use CrazyGoat\RabbitStream\Exception\DeserializationException;

/**
 * Readers for the AMQP 1.0 decimal types: decimal32 (0x74), decimal64 (0x84) and
 * decimal128 (0x94), all IEEE 754-2008 decimals in the Binary Integer Decimal
 * (BID) encoding.
 *
 * Each value becomes an exact string in the "to-scientific-string" form of the
 * General Decimal Arithmetic specification: the exponent of the encoded value is
 * kept, so `1.00` stays `1.00`. The format is documented in
 * docs/en/advanced/amqp-message-decoding.md.
 *
 * The bit layout, from the most significant bit: 1 sign bit, a combination field
 * that holds the exponent (w = 8, 10 or 14 bits, plus 3 bits shared with the
 * coefficient), and the coefficient.
 *
 * The coefficient of decimal128 has up to 113 bits, so it is converted in 32-bit
 * words. Every intermediate value fits a signed 64-bit PHP int.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class AmqpDecimalReader
{
    public static function readDecimal32(string $data, int &$position): string
    {
        return self::read($data, $position, 'decimal32', 4, 8, 101, 7);
    }

    public static function readDecimal64(string $data, int &$position): string
    {
        return self::read($data, $position, 'decimal64', 8, 10, 398, 16);
    }

    public static function readDecimal128(string $data, int &$position): string
    {
        return self::read($data, $position, 'decimal128', 16, 14, 6176, 34);
    }

    /**
     * @param int $width encoded size in bytes
     * @param int $exponentBits number of bits of the biased exponent (w)
     * @param int $bias value subtracted from the biased exponent
     * @param int $precision maximum number of coefficient digits
     */
    private static function read(
        string $data,
        int &$position,
        string $type,
        int $width,
        int $exponentBits,
        int $bias,
        int $precision
    ): string {
        if ($position + $width > strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading ' . $type);
        }

        // Big-endian 32-bit words, the most significant first. Each is 0..2^32-1.
        $words = [];
        for ($offset = 0; $offset < $width; $offset += 4) {
            $words[] = AmqpScalarReader::unpackIntAt('N', $data, $position + $offset, $type);
        }
        $position += $width;

        $top = $words[0];
        $sign = ($top >> 31) === 1 ? '-' : '';
        $combination = ($top >> 26) & 0x1f; // the five bits after the sign

        if ($combination === 0x1e) {
            return $sign . 'Infinity';
        }

        if ($combination === 0x1f) {
            $signaling = (($top >> 25) & 1) === 1 ? 's' : '';
            $words[0] = $top & ((1 << (28 - $exponentBits)) - 1);
            $payload = self::toDigits($words);
            // A payload above the canonical maximum, like a zero payload, is not shown.
            if ($payload === '0' || strlen($payload) >= $precision) {
                $payload = '';
            }

            return $sign . $signaling . 'NaN' . $payload;
        }

        $exponentMask = (1 << $exponentBits) - 1;
        if (($combination >> 3) !== 0b11) {
            // The exponent follows the sign; the coefficient takes all remaining bits.
            $exponent = ($top >> (31 - $exponentBits)) & $exponentMask;
            $words[0] = $top & ((1 << (31 - $exponentBits)) - 1);
        } else {
            // Large-coefficient form: bits "11", then the exponent; the coefficient
            // is the remaining bits with an implicit "100" in front.
            $exponent = ($top >> (29 - $exponentBits)) & $exponentMask;
            $words[0] = ($top & ((1 << (29 - $exponentBits)) - 1)) | (1 << (31 - $exponentBits));
        }

        $coefficient = self::toDigits($words);
        // A coefficient above 10^precision - 1 is non-canonical and counts as zero.
        if (strlen($coefficient) > $precision) {
            $coefficient = '0';
        }

        return $sign . self::format($coefficient, $exponent - $bias);
    }

    /**
     * Decimal digits of an unsigned integer given as 32-bit words, most
     * significant first. Long division by 10^9: the remainder is below 10^9, so
     * `remainder * 2^32 + word` stays below PHP_INT_MAX.
     *
     * @param list<int> $words
     */
    private static function toDigits(array $words): string
    {
        $digits = '';
        do {
            $remainder = 0;
            $rest = 0;
            foreach ($words as $i => $word) {
                $current = ($remainder << 32) | $word;
                $words[$i] = intdiv($current, 1_000_000_000);
                $remainder = $current % 1_000_000_000;
                $rest |= $words[$i];
            }
            $digits = str_pad((string) $remainder, 9, '0', STR_PAD_LEFT) . $digits;
        } while ($rest !== 0);

        $digits = ltrim($digits, '0');

        return $digits === '' ? '0' : $digits;
    }

    /**
     * The General Decimal Arithmetic "to-scientific-string" conversion, without the sign.
     */
    private static function format(string $coefficient, int $exponent): string
    {
        $length = strlen($coefficient);
        $adjusted = $exponent + $length - 1;

        if ($exponent <= 0 && $adjusted >= -6) {
            if ($exponent === 0) {
                return $coefficient;
            }
            $digits = str_pad($coefficient, 1 - $exponent, '0', STR_PAD_LEFT);

            return substr($digits, 0, $exponent) . '.' . substr($digits, $exponent);
        }

        $mantissa = $length === 1 ? $coefficient : $coefficient[0] . '.' . substr($coefficient, 1);

        return $mantissa . 'E' . ($adjusted < 0 ? '' : '+') . $adjusted;
    }
}

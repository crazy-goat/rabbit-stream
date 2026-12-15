<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use CrazyGoat\RabbitStream\Exception\DeserializationException;

/**
 * Scalar and string readers for AMQP 1.0 values: fixed-width numbers, booleans,
 * timestamps and UUIDs, plus the variable-width binary, string and symbol
 * readers, with their unpack helpers. Moved verbatim from
 * {@see \CrazyGoat\RabbitStream\Client\AmqpDecoder} (#917 stage 2);
 * every reader is stateless and takes the data and the read cursor explicitly.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class AmqpScalarReader
{
    // Fixed-width type readers

    public static function readUint8(string $data, int &$position): int
    {
        if ($position >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading uint8');
        }
        $value = ord($data[$position]);
        $position++;
        return $value;
    }

    /**
     * Unpack an integer at $position without slicing $data first (offset-form
     * unpack()). $format must describe exactly one value.
     */
    public static function unpackIntAt(string $format, string $data, int $position, string $context): int
    {
        $result = unpack($format, $data, $position);
        if ($result === false) {
            throw new DeserializationException('Failed to unpack ' . $context);
        }
        return (int) $result[1];
    }

    /**
     * Unpack a float/double at $position without slicing $data first. $format
     * must be a big-endian format ('G' float, 'E' double) — 'f'/'d' are
     * machine-endian and must never be used here.
     */
    private static function unpackFloatAt(string $format, string $data, int $position, string $context): float
    {
        $result = unpack($format, $data, $position);
        if ($result === false) {
            throw new DeserializationException('Failed to unpack ' . $context);
        }
        return (float) $result[1];
    }

    public static function readInt8(string $data, int &$position): int
    {
        if ($position >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading int8');
        }
        $value = self::unpackIntAt('c', $data, $position, 'int8');
        $position++;
        return $value;
    }

    public static function readUint16(string $data, int &$position): int
    {
        if ($position + 1 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading uint16');
        }
        $value = self::unpackIntAt('n', $data, $position, 'uint16');
        $position += 2;
        return $value;
    }

    public static function readInt16(string $data, int &$position): int
    {
        if ($position + 1 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading int16');
        }
        $value = self::unpackIntAt('n', $data, $position, 'int16');
        $position += 2;
        if ($value >= 0x8000) {
            $value -= 0x10000;
        }
        return $value;
    }

    public static function readUint32(string $data, int &$position): int
    {
        if ($position + 3 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading uint32');
        }
        $value = self::unpackIntAt('N', $data, $position, 'uint32');
        $position += 4;
        return $value;
    }

    public static function readInt32(string $data, int &$position): int
    {
        if ($position + 3 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading int32');
        }
        $value = self::unpackIntAt('N', $data, $position, 'int32');
        $position += 4;
        if ($value >= 0x80000000) {
            $value -= 0x100000000;
        }
        return $value;
    }

    public static function readFloat(string $data, int &$position): float
    {
        if ($position + 3 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading float');
        }
        $value = self::unpackFloatAt('G', $data, $position, 'float');
        $position += 4;
        return $value;
    }

    /**
     * Read an AMQP char: a uint32 Unicode code point (#1166). Surrogates and
     * values above U+10FFFF are not valid scalar values and are rejected.
     */
    public static function readChar(string $data, int &$position): string
    {
        if ($position + 3 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading char');
        }
        $codePoint = self::unpackIntAt('N', $data, $position, 'char');
        $position += 4;
        if ($codePoint > 0x10FFFF || ($codePoint >= 0xD800 && $codePoint <= 0xDFFF)) {
            throw new DeserializationException(sprintf(
                'Invalid AMQP char code point U+%04X',
                $codePoint
            ));
        }
        return mb_chr($codePoint, 'UTF-8');
    }
    public static function readUint64(string $data, int &$position): int
    {
        if ($position + 7 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading uint64');
        }
        $value = self::unpackIntAt('J', $data, $position, 'uint64');
        if ($value < 0) {
            throw new DeserializationException(sprintf(
                'uint64 value 0x%s at position %d exceeds PHP_INT_MAX',
                bin2hex(substr($data, $position, 8)),
                $position
            ));
        }
        $position += 8;
        return $value;
    }

    public static function readInt64(string $data, int &$position): int
    {
        if ($position + 7 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading int64');
        }
        // 'J' is PHP's big-endian unsigned 64-bit format; on the 64-bit builds
        // this library requires it unpacks to a native signed PHP int, so no
        // manual sign correction is needed here — unlike the 16/32-bit readers,
        // where 'n'/'N' return an unsigned value (#1207).
        $value = self::unpackIntAt('J', $data, $position, 'int64');
        $position += 8;
        return $value;
    }

    public static function readDouble(string $data, int &$position): float
    {
        if ($position + 7 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading double');
        }
        $value = self::unpackFloatAt('E', $data, $position, 'double');
        $position += 8;
        return $value;
    }

    public static function readTimestamp(string $data, int &$position): int
    {
        if ($position + 7 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading timestamp');
        }
        // Timestamp is milliseconds since Unix epoch (int64); see readInt64() for
        // why no manual sign correction is needed for a 'J' unpack.
        $value = self::unpackIntAt('J', $data, $position, 'timestamp');
        $position += 8;
        return $value;
    }

    public static function readUuid(string $data, int &$position): string
    {
        if ($position + 15 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading uuid');
        }
        // Format as UUID string: 8-4-4-4-12 hex digits
        $p1 = self::unpackIntAt('N', $data, $position, 'uuid part1');
        $p2 = self::unpackIntAt('n', $data, $position + 4, 'uuid part2');
        $p3 = self::unpackIntAt('n', $data, $position + 6, 'uuid part3');
        $p4 = self::unpackIntAt('n', $data, $position + 8, 'uuid part4');
        $p5a = self::unpackIntAt('N', $data, $position + 10, 'uuid part5a');
        $p5b = self::unpackIntAt('n', $data, $position + 14, 'uuid part5b');
        $position += 16;
        return sprintf(
            '%08x-%04x-%04x-%04x-%012x',
            $p1,
            $p2,
            $p3,
            $p4,
            $p5a * 65536 + $p5b
        );
    }

    public static function readBoolean(string $data, int &$position): bool
    {
        if ($position >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading boolean');
        }
        $value = ord($data[$position]) !== 0;
        $position++;
        return $value;
    }

    // Variable-width type readers

    public static function readBinary8(string $data, int &$position): string
    {
        if ($position >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading binary8 length');
        }
        $length = ord($data[$position]);
        $position++;
        if ($position + $length > strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading binary8 content');
        }
        $value = substr($data, $position, $length);
        $position += $length;
        return $value;
    }

    public static function readBinary32(string $data, int &$position): string
    {
        if ($position + 3 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading binary32 length');
        }
        $length = self::unpackIntAt('N', $data, $position, 'binary32 length');
        $position += 4;
        // Written as a subtraction, never as $position + $length: on 32-bit PHP an
        // attacker-supplied 32-bit $length near PHP_INT_MAX makes that addition
        // overflow to a negative int and skip the check entirely (#451).
        // strlen($data) - $position is always >= 0 here, so it cannot overflow.
        if ($length < 0 || $length > strlen($data) - $position) {
            throw new DeserializationException('Unexpected end of data reading binary32 content');
        }
        $value = substr($data, $position, $length);
        $position += $length;
        return $value;
    }

    public static function readString8(string $data, int &$position): string
    {
        if ($position >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading string8 length');
        }
        $length = ord($data[$position]);
        $position++;
        if ($position + $length > strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading string8 content');
        }
        $value = substr($data, $position, $length);
        $position += $length;
        return $value;
    }

    public static function readString32(string $data, int &$position): string
    {
        if ($position + 3 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading string32 length');
        }
        $length = self::unpackIntAt('N', $data, $position, 'string32 length');
        $position += 4;
        // Written as a subtraction, never as $position + $length: on 32-bit PHP an
        // attacker-supplied 32-bit $length near PHP_INT_MAX makes that addition
        // overflow to a negative int and skip the check entirely (#451).
        // strlen($data) - $position is always >= 0 here, so it cannot overflow.
        if ($length < 0 || $length > strlen($data) - $position) {
            throw new DeserializationException('Unexpected end of data reading string32 content');
        }
        $value = substr($data, $position, $length);
        $position += $length;
        return $value;
    }

    public static function readSymbol8(string $data, int &$position): string
    {
        if ($position >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading symbol8 length');
        }
        $length = ord($data[$position]);
        $position++;
        if ($position + $length > strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading symbol8 content');
        }
        $value = substr($data, $position, $length);
        $position += $length;
        return $value;
    }

    public static function readSymbol32(string $data, int &$position): string
    {
        if ($position + 3 >= strlen($data)) {
            throw new DeserializationException('Unexpected end of data reading symbol32 length');
        }
        $length = self::unpackIntAt('N', $data, $position, 'symbol32 length');
        $position += 4;
        // Written as a subtraction, never as $position + $length: on 32-bit PHP an
        // attacker-supplied 32-bit $length near PHP_INT_MAX makes that addition
        // overflow to a negative int and skip the check entirely (#451).
        // strlen($data) - $position is always >= 0 here, so it cannot overflow.
        if ($length < 0 || $length > strlen($data) - $position) {
            throw new DeserializationException('Unexpected end of data reading symbol32 content');
        }
        $value = substr($data, $position, $length);
        $position += $length;
        return $value;
    }
}

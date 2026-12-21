<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Client;

use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\LengthException;

/**
 * Encodes message payloads as AMQP 1.0 sections for publishing.
 *
 * RabbitStream consumers decode every delivered entry as an AMQP 1.0
 * message (see AmqpDecoder::decodeMessage()). Producers therefore wrap
 * each payload in an AMQP 1.0 Data section (descriptor 0x75) so that a
 * plain string published via Producer::send() round-trips to
 * Message::getBody() as the same plain string.
 */
class AmqpMessageEncoder
{
    /**
     * Wrap a raw payload in an AMQP 1.0 Data section.
     *
     * Wire format: 0x00 (described-type marker) + 0x53 0x75 (smallulong
     * descriptor 0x75 = Data section) + 0xb0 (vbin32) + big-endian 32-bit
     * length + payload. The payload is length-prefixed, so it is
     * binary-safe (null bytes and arbitrary bytes are preserved).
     *
     * @throws LengthException when the payload exceeds the AMQP vbin32
     *                          maximum of 4294967295 bytes, since the
     *                          32-bit length prefix could not represent it
     *                          and silent truncation would corrupt framing.
     */
    public static function encodeDataSection(string $body): string
    {
        if (strlen($body) > 0xFFFFFFFF) {
            throw new LengthException(
                'AMQP 1.0 Data section payload exceeds the 4294967295-byte vbin32 limit'
            );
        }

        return "\x00\x53\x75\xb0" . pack('N', strlen($body)) . $body;
    }

    /**
     * Alias of encodeDataSection().
     */
    public static function encode(string $body): string
    {
        return self::encodeDataSection($body);
    }
    /**
     * Encode one PHP value as an AMQP 1.0 value (#1166), the inverse of
     * {@see AmqpDecoder} value decoding for the covered types: null, bool,
     * int (uint when it fits in 32 bits, long otherwise), float (double),
     * string (utf8, 8-bit length form up to 255 bytes, 32-bit above), list
     * (a PHP list) and map (any other PHP array; keys keep their int or
     * string type). Strings must be valid UTF-8.
     *
     * @throws InvalidArgumentException For a non-UTF-8 string, an
     *                                    unsupported type, or nesting beyond the decoder limit.
     * @throws LengthException When a string or compound value exceeds the 32-bit
     *                             length form maximum.
     */
    public static function encodeValue(mixed $value): string
    {
        return self::encodeValueAtDepth($value, 0);
    }

    /**
     * Wrap a value in an AMQP 1.0 AmqpValue section (descriptor 0x77), for
     * publishing through the low-level API (#1166).
     *
     * @throws InvalidArgumentException Same failures as encodeValue().
     * @throws LengthException Same failures as encodeValue().
     */
    public static function encodeAmqpValueSection(mixed $value): string
    {
        return "\x00\x53\x77" . self::encodeValue($value);
    }

    private static function encodeValueAtDepth(mixed $value, int $depth): string
    {
        if ($depth > AmqpDecoder::MAX_RECURSION_DEPTH) {
            throw new InvalidArgumentException(
                'AMQP value nesting exceeds the maximum depth of ' . AmqpDecoder::MAX_RECURSION_DEPTH
            );
        }

        if ($value === null) {
            return "\x40";
        }
        if (is_bool($value)) {
            return $value ? "\x41" : "\x42";
        }
        if (is_int($value)) {
            if ($value >= 0 && $value <= 0xFFFFFFFF) {
                return "\x70" . pack('N', $value);
            }
            return "\x81" . pack('N2', ($value >> 32) & 0xFFFFFFFF, $value & 0xFFFFFFFF);
        }
        if (is_float($value)) {
            return "\x82" . pack('E', $value);
        }
        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException('AMQP string value is not valid UTF-8');
            }
            $length = strlen($value);
            if ($length > 0xFFFFFFFF) {
                throw new LengthException(
                    'AMQP string value exceeds the 4294967295-byte str32 limit'
                );
            }
            if ($length <= 255) {
                return "\xA1" . chr($length) . $value;
            }
            return "\xB1" . pack('N', $length) . $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                if ($value === []) {
                    return "\x45";
                }
                $body = '';
                foreach ($value as $item) {
                    $body .= self::encodeValueAtDepth($item, $depth + 1);
                }
                return self::wrapCompound("\xC0", "\xD0", $body, count($value));
            }
            $body = '';
            foreach ($value as $key => $item) {
                $body .= self::encodeValueAtDepth($key, $depth + 1);
                $body .= self::encodeValueAtDepth($item, $depth + 1);
            }
            return self::wrapCompound("\xC1", "\xD1", $body, count($value) * 2);
        }

        throw new InvalidArgumentException(sprintf(
            'Unsupported AMQP value type: %s',
            get_debug_type($value)
        ));
    }

    private static function wrapCompound(string $marker8, string $marker32, string $body, int $count): string
    {
        // The size field counts the count field as well as the elements:
        // 1 byte for the 8-bit form, 4 for the 32-bit form (#1166).
        $size8 = strlen($body) + 1;
        if ($size8 <= 255 && $count >= 0 && $count <= 255) {
            return $marker8 . chr($size8) . chr($count) . $body;
        }
        $size32 = strlen($body) + 4;
        if ($size32 > 0xFFFFFFFF) {
            throw new LengthException(
                'AMQP compound value exceeds the 4294967295-byte 32-bit length form limit'
            );
        }
        return $marker32 . pack('N', $size32) . pack('N', $count) . $body;
    }
}

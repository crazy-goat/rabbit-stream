<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\AmqpDecoder;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\RabbitStreamExceptionInterface;
use CrazyGoat\RabbitStream\Internal\AmqpScalarReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AmqpDecoderTest extends TestCase
{
    // ========== Fixed-width types ==========

    public function testDecodeNull(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x40", 0);
        $this->assertNull($value);
        $this->assertSame(1, $pos);
    }

    public function testDecodeBooleanTrue(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x41", 0);
        $this->assertTrue($value);
        $this->assertSame(1, $pos);
    }

    public function testDecodeBooleanFalse(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x42", 0);
        $this->assertFalse($value);
        $this->assertSame(1, $pos);
    }

    public function testDecodeUintZero(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x43", 0);
        $this->assertSame(0, $value);
        $this->assertSame(1, $pos);
    }

    public function testDecodeUlongZero(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x44", 0);
        $this->assertSame(0, $value);
        $this->assertSame(1, $pos);
    }

    public function testDecodeList0(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x45", 0);
        $this->assertSame([], $value);
        $this->assertSame(1, $pos);
    }

    public function testDecodeUbyte(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x50\xff", 0);
        $this->assertSame(255, $value);
        $this->assertSame(2, $pos);
    }

    public function testDecodeByte(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x51\xff", 0);
        $this->assertSame(-1, $value);
        $this->assertSame(2, $pos);
    }

    public function testDecodeSmalluint(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x52\x7f", 0);
        $this->assertSame(127, $value);
        $this->assertSame(2, $pos);
    }

    public function testDecodeSmallulong(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x53\x7f", 0);
        $this->assertSame(127, $value);
        $this->assertSame(2, $pos);
    }

    public function testDecodeSmallint(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x54\xff", 0);
        $this->assertSame(-1, $value);
        $this->assertSame(2, $pos);
    }

    public function testDecodeSmalllong(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x55\xff", 0);
        $this->assertSame(-1, $value);
        $this->assertSame(2, $pos);
    }

    public function testDecodeBoolean(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x56\x01", 0);
        $this->assertTrue($value);
        $this->assertSame(2, $pos);

        [$value, $pos] = AmqpDecoder::decodeValue("\x56\x00", 0);
        $this->assertFalse($value);
        $this->assertSame(2, $pos);
    }

    public function testDecodeUshort(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x60\x01\x02", 0);
        $this->assertSame(0x0102, $value);
        $this->assertSame(3, $pos);
    }

    public function testDecodeShort(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x61\xff\xfe", 0);
        $this->assertSame(-2, $value);
        $this->assertSame(3, $pos);
    }

    public function testDecodeUint(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x70\x01\x02\x03\x04", 0);
        $this->assertSame(0x01020304, $value);
        $this->assertSame(5, $pos);
    }

    public function testDecodeInt(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x71\xff\xff\xff\xfe", 0);
        $this->assertSame(-2, $value);
        $this->assertSame(5, $pos);
    }

    public function testDecodeFloat(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x72\x3f\x80\x00\x00", 0);
        $this->assertEqualsWithDelta(1.0, $value, 0.0001);
        $this->assertSame(5, $pos);
    }

    public function testDecodeUlong(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x80\x01\x02\x03\x04\x05\x06\x07\x08", 0);
        $this->assertSame(0x0102030405060708, $value);
        $this->assertSame(9, $pos);
    }

    /**
     * @dataProvider ulongAbovePhpIntMaxProvider
     */
    public function testDecodeUlongAbovePhpIntMaxThrows(string $bytes, string $hex): void
    {
        try {
            AmqpDecoder::decodeValue("\x80" . $bytes, 0);
            self::fail('Expected an unrepresentable AMQP ulong to be rejected');
        } catch (DeserializationException $exception) {
            self::assertSame(
                sprintf('uint64 value 0x%s at position 1 exceeds PHP_INT_MAX', $hex),
                $exception->getMessage()
            );
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ulongAbovePhpIntMaxProvider(): array
    {
        return [
            '2^63' => ["\x80\x00\x00\x00\x00\x00\x00\x00", '8000000000000000'],
            '2^64-1' => [str_repeat("\xff", 8), 'ffffffffffffffff'],
        ];
    }

    public function testDecodeLong(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x81\xff\xff\xff\xff\xff\xff\xff\xfe", 0);
        $this->assertSame(-2, $value);
        $this->assertSame(9, $pos);
    }

    public function testDecodeDouble(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\x82\x3f\xf0\x00\x00\x00\x00\x00\x00", 0);
        $this->assertEqualsWithDelta(1.0, $value, 0.0001);
        $this->assertSame(9, $pos);
    }

    public function testDecodeTimestamp(): void
    {
        // Timestamp: milliseconds since Unix epoch
        // 1700000000000 ms = 2023-11-14 22:13:20 UTC
        // Pack as big-endian int64: 0x0000018BCFE56800
        [$value, $pos] = AmqpDecoder::decodeValue("\x83\x00\x00\x01\x8b\xcf\xe5\x68\x00", 0);
        $this->assertSame(1700000000000, $value);
        $this->assertSame(9, $pos);
    }

    public function testDecodeUuid(): void
    {
        // UUID: 16 bytes
        $uuidBytes = "\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10";
        [$value, $pos] = AmqpDecoder::decodeValue("\x98" . $uuidBytes, 0);
        $this->assertSame('01020304-0506-0708-090a-0b0c0d0e0f10', $value);
        $this->assertSame(17, $pos);
    }

    // ========== Numeric boundary widths (issue #406) ==========

    /**
     * Every fixed-width numeric format decoded at both ends of its range, so the
     * offset-form unpack() (and its manual sign correction for the 16/32-bit
     * types) is pinned down for min/max, not just one representative value.
     *
     * @dataProvider numericBoundaryProvider
     */
    public function testDecodeNumericBoundary(string $what, string $encoded, int|float $expected): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue($encoded, 0);

        $this->assertSame($expected, $value, $what);
        $this->assertSame(strlen($encoded), $pos, $what . ' must consume the whole fixture');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int|float}>
     */
    public static function numericBoundaryProvider(): array
    {
        return [
            // ubyte (0x50): unsigned 8-bit
            'ubyte min' => ['ubyte', "\x50" . pack('C', 0x00), 0],
            'ubyte max' => ['ubyte', "\x50" . pack('C', 0xFF), 255],

            // byte (0x51): signed 8-bit
            'byte min' => ['byte', "\x51" . pack('c', -128), -128],
            'byte max' => ['byte', "\x51" . pack('c', 127), 127],

            // ushort (0x60): unsigned 16-bit
            'ushort min' => ['ushort', "\x60" . pack('n', 0x0000), 0],
            'ushort max' => ['ushort', "\x60" . pack('n', 0xFFFF), 65535],

            // short (0x61): signed 16-bit
            'short min' => ['short', "\x61" . pack('n', 0x8000), -32768],
            'short max' => ['short', "\x61" . pack('n', 0x7FFF), 32767],
            'short minus one' => ['short', "\x61" . pack('n', 0xFFFF), -1],

            // uint (0x70): unsigned 32-bit
            'uint min' => ['uint', "\x70" . pack('N', 0x00000000), 0],
            'uint max' => ['uint', "\x70" . pack('N', 0xFFFFFFFF), 4294967295],

            // int (0x71): signed 32-bit
            'int min' => ['int', "\x71" . pack('N', 0x80000000), -2147483648],
            'int max' => ['int', "\x71" . pack('N', 0x7FFFFFFF), 2147483647],
            'int minus one' => ['int', "\x71" . pack('N', 0xFFFFFFFF), -1],

            // ulong (0x80): unsigned 64-bit, representable (<= PHP_INT_MAX) values
            'ulong min' => ['ulong', "\x80" . pack('J', 0), 0],
            'ulong max representable' => ['ulong', "\x80" . pack('J', PHP_INT_MAX), PHP_INT_MAX],

            // long (0x81): signed 64-bit
            'long min' => ['long', "\x81" . pack('J', PHP_INT_MIN), PHP_INT_MIN],
            'long max' => ['long', "\x81" . pack('J', PHP_INT_MAX), PHP_INT_MAX],
            'long minus one' => ['long', "\x81" . pack('J', -1), -1],

            // timestamp (0x83): signed 64-bit milliseconds, incl. pre-epoch values
            'timestamp min' => ['timestamp', "\x83" . pack('J', PHP_INT_MIN), PHP_INT_MIN],
            'timestamp negative' => ['timestamp', "\x83" . pack('J', -1000), -1000],
            'timestamp zero' => ['timestamp', "\x83" . pack('J', 0), 0],
            'timestamp max' => ['timestamp', "\x83" . pack('J', PHP_INT_MAX), PHP_INT_MAX],

            // float (0x72): big-endian IEEE-754 single precision
            'float negative' => ['float', "\x72" . pack('G', -1.5), -1.5],
            'float one' => ['float', "\x72" . pack('G', 1.0), 1.0],

            // double (0x82): big-endian IEEE-754 double precision
            'double negative' => ['double', "\x82" . pack('E', -1.5), -1.5],
            'double one' => ['double', "\x82" . pack('E', 1.0), 1.0],
        ];
    }

    public function testDecodeNumericAtNonZeroOffset(): void
    {
        // Two consecutive int32 values: the second is read at a non-zero offset
        // through unpack()'s offset form, with no substr()/strrev() slicing, and
        // both ends of the signed 32-bit range are covered.
        $data = "\x71" . pack('N', 0x7FFFFFFF) . "\x71" . pack('N', 0x80000000);

        [$first, $position] = AmqpDecoder::decodeValue($data, 0);
        $this->assertSame(2147483647, $first);
        $this->assertSame(5, $position);

        [$second, $position] = AmqpDecoder::decodeValue($data, $position);
        $this->assertSame(-2147483648, $second);
        $this->assertSame(10, $position);
    }

    // ========== Variable-width types (8-bit length) ==========

    public function testDecodeVbin8(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\xa0\x05hello", 0);
        $this->assertSame('hello', $value);
        $this->assertSame(7, $pos);
    }

    public function testDecodeStr8Utf8(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\xa1\x05hello", 0);
        $this->assertSame('hello', $value);
        $this->assertSame(7, $pos);
    }

    public function testDecodeSym8(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\xa3\x05hello", 0);
        $this->assertSame('hello', $value);
        $this->assertSame(7, $pos);
    }

    // ========== Variable-width types (32-bit length) ==========

    public function testDecodeVbin32(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\xb0\x00\x00\x00\x05hello", 0);
        $this->assertSame('hello', $value);
        $this->assertSame(10, $pos); // 1 (type) + 4 (length) + 5 (data)
    }

    public function testDecodeStr32Utf8(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\xb1\x00\x00\x00\x05hello", 0);
        $this->assertSame('hello', $value);
        $this->assertSame(10, $pos); // 1 (type) + 4 (length) + 5 (data)
    }

    public function testDecodeSym32(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\xb3\x00\x00\x00\x05hello", 0);
        $this->assertSame('hello', $value);
        $this->assertSame(10, $pos); // 1 (type) + 4 (length) + 5 (data)
    }

    // ========== Compound types ==========

    public function testDecodeList8(): void
    {
        // list8: size (1 byte) + count (1 byte) + items
        // size=5, count=2, items: 0x52 0x01 (smalluint 1), 0x52 0x02 (smalluint 2)
        [$value, $pos] = AmqpDecoder::decodeValue("\xc0\x05\x02\x52\x01\x52\x02", 0);
        $this->assertSame([1, 2], $value);
        $this->assertSame(7, $pos);
    }

    public function testDecodeList8WithNestedValues(): void
    {
        // list8 with string and int
        // size=7, count=2, items: str8 "hi" (0xa1 0x02 "hi" = 4 bytes), smalluint 42 (0x52 0x2a = 2 bytes)
        // size covers the count byte + the 6 content bytes only — NOT the format code
        // or the size byte itself, which is what the pre-#453 fixture (size=9, the
        // whole encoded length) wrongly used. Total on the wire: 1 (format) +
        // 1 (size) + 1 (count) + 4 + 2 = 9 bytes.
        [$value, $pos] = AmqpDecoder::decodeValue("\xc0\x07\x02\xa1\x02hi\x52\x2a", 0);
        $this->assertSame(['hi', 42], $value);
        $this->assertSame(9, $pos);
    }

    public function testDecodeList32(): void
    {
        // list32: size (4 bytes) + count (4 bytes) + items
        // size=8 = 4 count bytes + 4 content bytes (two smalluints); the pre-#453
        // fixture declared 6, which the exact-consumption check now rejects.
        [$value, $pos] = AmqpDecoder::decodeValue("\xd0\x00\x00\x00\x08\x00\x00\x00\x02\x52\x01\x52\x02", 0);
        $this->assertSame([1, 2], $value);
        $this->assertSame(13, $pos);
    }

    public function testDecodeMap8(): void
    {
        // map8: size (1 byte) + count (1 byte) + key-value pairs
        // size=6, count=2 (1 pair), key: str8 "k" (0xa1 0x01 "k"), value: smalluint 1 (0x52 0x01)
        [$value, $pos] = AmqpDecoder::decodeValue("\xc1\x06\x02\xa1\x01k\x52\x01", 0);
        $this->assertSame(['k' => 1], $value);
        $this->assertSame(8, $pos);
    }

    public function testDecodeMap8WithMultiplePairs(): void
    {
        // map8 with 2 pairs
        // size=11 = 1 count byte + 10 content bytes (the pre-#453 fixture declared 10,
        // forgetting that size covers the count byte too)
        // pair1: str8 "a" (0xa1 0x01 "a" = 3 bytes), smalluint 1 (0x52 0x01 = 2 bytes)
        // pair2: str8 "b" (0xa1 0x01 "b" = 3 bytes), smalluint 2 (0x52 0x02 = 2 bytes)
        // Total: 1 (format) + 1 (size) + 1 (count) + 3 + 2 + 3 + 2 = 13 bytes
        [$value, $pos] = AmqpDecoder::decodeValue("\xc1\x0b\x04\xa1\x01a\x52\x01\xa1\x01b\x52\x02", 0);
        $this->assertSame(['a' => 1, 'b' => 2], $value);
        $this->assertSame(13, $pos);
    }

    public function testDecodeMap32(): void
    {
        // map32: size (4 bytes) + count (4 bytes) + items
        // size=9 (4 bytes count + 5 bytes items: str8 "k" (3 bytes) + smalluint 1 (2 bytes))
        // count=2 (1 pair = 2 elements)
        // Total: 1 (format) + 4 (size) + 4 (count) + 3 + 2 = 14 bytes
        [$value, $pos] = AmqpDecoder::decodeValue("\xd1\x00\x00\x00\x09\x00\x00\x00\x02\xa1\x01k\x52\x01", 0);
        $this->assertSame(['k' => 1], $value);
        $this->assertSame(14, $pos);
    }

    // ========== Described types ==========

    public function testDecodeDescribedType(): void
    {
        // Described type: 0x00 + descriptor + value
        // Descriptor: smallulong 0x73 (0x53 0x73) = Properties section
        // Value: list8 with 1 item (smalluint 42)
        [$value, $pos] = AmqpDecoder::decodeValue("\x00\x53\x73\xc0\x03\x01\x52\x2a", 0);
        $this->assertIsArray($value);
        $this->assertSame(0x73, $value['descriptor']);
        $this->assertSame([42], $value['value']);
        $this->assertSame(8, $pos);
    }

    public function testDecodeDescribedTypeWithStringDescriptor(): void
    {
        // Described type with string descriptor
        [$value, $pos] = AmqpDecoder::decodeValue("\x00\xa1\x04test\x52\x2a", 0);
        $this->assertIsArray($value);
        $this->assertSame('test', $value['descriptor']);
        $this->assertSame(42, $value['value']);
        $this->assertSame(9, $pos); // 1 (marker) + 1 (str8 type) + 1 (len) + 4 (str) + 1 (smalluint type) + 1 (value)
    }

    // ========== Error cases ==========

    public function testDecodeUnsupportedTypeThrowsException(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported AMQP type: 0x99');

        AmqpDecoder::decodeValue("\x99", 0);
    }

    public function testDecodeUnexpectedEndOfData(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of data');

        AmqpDecoder::decodeValue("", 0);
    }

    public function testDecodeUnexpectedEndReadingUint8(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of data reading uint8');

        AmqpDecoder::decodeValue("\x50", 0);
    }

    public function testDecodeUnexpectedEndReadingUint16(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of data reading uint16');

        AmqpDecoder::decodeValue("\x60\x01", 0);
    }

    public function testDecodeUnexpectedEndReadingUint32(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of data reading uint32');

        AmqpDecoder::decodeValue("\x70\x01\x02\x03", 0);
    }

    public function testDecodeUnexpectedEndReadingUint64(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of data reading uint64');

        AmqpDecoder::decodeValue("\x80\x01\x02\x03\x04\x05\x06\x07", 0);
    }

    public function testDecodeUnexpectedEndReadingBinary8(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of data reading binary8 content');

        AmqpDecoder::decodeValue("\xa0\x05hi", 0);
    }

    public function testDecodeUnexpectedEndReadingBinary32(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of data reading binary32 content');

        AmqpDecoder::decodeValue("\xb0\x00\x00\x00\x05hi", 0);
    }

    public function testDecodeUnexpectedEndReadingList8(): void
    {
        // list8: size=3 (2 content bytes) with only 1 byte of content present.
        // Since #488 the content window is validated against the frame up front,
        // so this is rejected before the element loop rather than by whichever
        // element read happened to run off the end of the string.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('List8 declares 2 content bytes but only 1 remain in the frame');

        AmqpDecoder::decodeValue("\xc0\x03\x05\x52", 0);
    }

    public function testDecodeUnexpectedEndReadingMap8(): void
    {
        // map8: size=3 (2 content bytes) with only 1 byte of content present — see
        // testDecodeUnexpectedEndReadingList8().
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Map8 declares 2 content bytes but only 1 remain in the frame');

        AmqpDecoder::decodeValue("\xc1\x03\x04\xa1", 0);
    }

    // ========== Recursion depth limit (issue #397) ==========

    public function testDecodeDeeplyNestedPoCPayloadThrowsCatchableException(): void
    {
        // PoC payload from issue #397: 6 MB of nested list8 frames, well under the
        // 8 MB frame limit. Must throw a catchable DeserializationException, not a fatal.
        $payload = str_repeat("\xc0\xff\x01", 2_000_000);
        $baseline = memory_get_usage(true);

        try {
            AmqpDecoder::decodeValue($payload, 0);
            $this->fail('Expected DeserializationException for deeply nested payload');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('AMQP recursion depth limit exceeded (max 32)', $e->getMessage());
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }

        // The depth check must fire long before the payload can exhaust memory.
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
    }

    public function testDecodeMessageWithDeeplyNestedBodyThrows(): void
    {
        // Exposure path from Consumer::read(): section value nested 33 lists deep.
        // Section value enters at depth 1, so the innermost element exceeds the limit.
        $message = "\x00\x53\x75" . $this->buildNestedList8(33);

        try {
            AmqpDecoder::decodeMessage($message);
            $this->fail('Expected DeserializationException for deeply nested body');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('AMQP recursion depth limit exceeded (max 32)', $e->getMessage());
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }
    }

    public function testDecodeNestedListsAtDepthLimit(): void
    {
        // depth == limit must still decode: 32 nested lists with a null at the center.
        [$value, $pos] = AmqpDecoder::decodeValue($this->buildNestedList8(32), 0);
        $this->assertSame($this->buildExpectedNestedValue(32), $value);
        $this->assertSame(strlen($this->buildNestedList8(32)), $pos);
    }

    public function testDecodeNestedListsBeyondDepthLimitThrows(): void
    {
        // depth == limit + 1 must throw.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('AMQP recursion depth limit exceeded (max 32)');

        AmqpDecoder::decodeValue($this->buildNestedList8(33), 0);
    }

    public function testDecodeValueHonorsCustomMaxDepth(): void
    {
        // Custom maxDepth: 5 nested lists exceed a limit of 3...
        try {
            AmqpDecoder::decodeValue($this->buildNestedList8(5), 0, 0, 3);
            $this->fail('Expected DeserializationException when exceeding custom maxDepth');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('AMQP recursion depth limit exceeded (max 3)', $e->getMessage());
        }

        // ...but 3 nested lists decode fine with a limit of 3.
        [$value] = AmqpDecoder::decodeValue($this->buildNestedList8(3), 0, 0, 3);
        $this->assertSame($this->buildExpectedNestedValue(3), $value);
    }

    public function testDecodeMessageHonorsCustomMaxDepth(): void
    {
        // Direct test of decodeMessage()'s $maxDepth param: 5-deep body exceeds a limit of 3.
        // Section value enters at depth 1, so depth 4 is reached and the limit of 3 is exceeded.
        $message = "\x00\x53\x76" . $this->buildNestedList8(5);

        try {
            AmqpDecoder::decodeMessage($message, 3);
            $this->fail('Expected DeserializationException when exceeding custom maxDepth via decodeMessage');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('AMQP recursion depth limit exceeded (max 3)', $e->getMessage());
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }
    }

    public function testDecodeMessageWithShallowNestedBodyStillDecodes(): void
    {
        // Regression guard: legitimately nested message (20 levels) decodes normally.
        // AmqpValue section (0x76) is the correct carrier for a structured body.
        $message = "\x00\x53\x76" . $this->buildNestedList8(20);

        $sections = AmqpDecoder::decodeMessage($message);
        $this->assertSame($this->buildExpectedNestedValue(20), $sections['body']);
    }

    // ========== Element-count cap (issue #449) ==========

    public function testDecodeList32WithOversizedCountThrowsBeforeAllocating(): void
    {
        // PoC from issue #449 (lying variant): a list32 whose attacker-supplied
        // 32-bit count far exceeds the bytes available. A single null element
        // (0x40) is 1 byte, so count must be <= the available content bytes.
        // count = 8,388,608 with only 1 real content byte would otherwise build an
        // ~8-million-entry array from a 10-byte frame (uncatchable OOM fatal).
        // size = 5 (4 count bytes + 1 content byte), count = 0x00800000, content = 0x40.
        // The available-bytes window is exactly size - 4 (= 1 here) since #488 fixed
        // the off-by-one that made it one byte too generous.
        $payload = "\xd0\x00\x00\x00\x05\x00\x80\x00\x00\x40";
        $baseline = memory_get_usage(true);

        try {
            AmqpDecoder::decodeValue($payload, 0);
            $this->fail('Expected DeserializationException for oversized list32 count');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('List32 count 8388608 exceeds available bytes 1', $e->getMessage());
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }

        // The guard must fire long before the array can be allocated: an
        // unguarded decode of count=8,388,608 would need hundreds of MB.
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
    }

    public function testDecodeMap32WithOversizedCountThrowsBeforeAllocating(): void
    {
        // Same breadth vector for map32: count is total key+value elements (pairs*2).
        // count = 8,388,608 with only 1 real content byte available -> throws before
        // allocating the multi-hundred-MB map.
        $payload = "\xd1\x00\x00\x00\x05\x00\x80\x00\x00\x40";
        $baseline = memory_get_usage(true);

        try {
            AmqpDecoder::decodeValue($payload, 0);
            $this->fail('Expected DeserializationException for oversized map32 count');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('Map32 count 8388608 exceeds available bytes 1', $e->getMessage());
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }

        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
    }

    public function testDecodeList32CountWithinAvailableBytesStillDecodes(): void
    {
        // Boundary: count exactly fills the available window. size = 7 (content = 3
        // null bytes), count = 3. available = size - 4 = 3, 3 <= 3 -> decodes.
        [$value, $pos] = AmqpDecoder::decodeValue("\xd0\x00\x00\x00\x07\x00\x00\x00\x03\x40\x40\x40", 0);
        $this->assertSame([null, null, null], $value);
        $this->assertSame(12, $pos);
    }

    public function testDecodeMap32CountWithinAvailableBytesStillDecodes(): void
    {
        // Boundary: 1 pair = 2 elements, both 1-byte. size = 6 (content = 2),
        // count = 2. available = size - 4 = 2, 2 <= 2 -> decodes. The key is
        // uint zero (0x43), a 1-byte representable key; a null key would now be
        // rejected (#525) because PHP cannot hold it without colliding.
        [$value, $pos] = AmqpDecoder::decodeValue("\xd1\x00\x00\x00\x06\x00\x00\x00\x02\x43\x40", 0);
        $this->assertSame([0 => null], $value);
        $this->assertSame(11, $pos);
    }

    public function testDecodeList32CountExceedingAvailableThrows(): void
    {
        // Boundary just past the cap: size = 7 -> available = 3, count = 5 > 3.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('List32 count 5 exceeds available bytes 3');

        AmqpDecoder::decodeValue("\xd0\x00\x00\x00\x07\x00\x00\x00\x05\x40\x40\x40", 0);
    }

    public function testDecodeMap32CountExceedingAvailableThrows(): void
    {
        // Boundary just past the cap: size = 6 -> available = 2, count = 4 > 2.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map32 count 4 exceeds available bytes 2');

        AmqpDecoder::decodeValue("\xd1\x00\x00\x00\x06\x00\x00\x00\x04\x40\x40", 0);
    }

    public function testDecodeValidList32AndMap32StillDecodeIdentically(): void
    {
        // Regression guard: the existing valid fixtures from testDecodeList32 /
        // testDecodeMap32 must decode byte-for-byte identically after the guard.
        [$list, $listPos] = AmqpDecoder::decodeValue(
            "\xd0\x00\x00\x00\x08\x00\x00\x00\x02\x52\x01\x52\x02",
            0
        );
        $this->assertSame([1, 2], $list);
        $this->assertSame(13, $listPos);

        [$map, $mapPos] = AmqpDecoder::decodeValue(
            "\xd1\x00\x00\x00\x09\x00\x00\x00\x02\xa1\x01k\x52\x01",
            0
        );
        $this->assertSame(['k' => 1], $map);
        $this->assertSame(14, $mapPos);
    }

    public function testDecodeMessageWithOversizedList32BodyThrows(): void
    {
        // Exposure path from Consumer::read() -> decodeMessage(): an AmqpValue
        // body (0x76) carrying a list32 with an oversized count must throw
        // catchably rather than fatal-OOM.
        $body = "\xd0\x00\x00\x00\x05\x00\x80\x00\x00\x40";
        $message = "\x00\x53\x76" . $body;

        try {
            AmqpDecoder::decodeMessage($message);
            $this->fail('Expected DeserializationException for oversized list32 body');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('List32 count 8388608 exceeds available bytes 1', $e->getMessage());
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }
    }

    public function testDecodeList32HonestLargeFrameThrowsBeforeAllocating(): void
    {
        // Headline PoC from issue #449: an *honest* list32 whose count truthfully
        // equals the available bytes. count = MAX_COMPOUND_ELEMENTS + 1 null
        // elements (0x40), each 1 byte, with a truthful size. The available-bytes
        // guard does NOT fire (count == available), but the element cap does —
        // before the loop allocates the multi-hundred-MB array.
        $count = 131073; // MAX_COMPOUND_ELEMENTS (131072) + 1
        $content = str_repeat("\x40", $count);
        $size = $count + 4; // 4 count bytes + count content bytes
        $payload = "\xd0" . pack('N', $size) . pack('N', $count) . $content;
        $baseline = memory_get_usage(true);

        try {
            AmqpDecoder::decodeValue($payload, 0);
            $this->fail('Expected DeserializationException for honest large list32');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString(
                'List32 count 131073 exceeds maximum compound elements 131072',
                $e->getMessage()
            );
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }

        // The guard fires before the loop: no multi-hundred-MB allocation.
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
    }

    public function testDecodeMap32HonestLargeFrameThrowsBeforeAllocating(): void
    {
        // Same honest-large-frame vector for map32. count is total key+value
        // elements; use MAX_COMPOUND_ELEMENTS + 1 one-byte nulls with truthful size.
        $count = 131073;
        $content = str_repeat("\x40", $count);
        $size = $count + 4;
        $payload = "\xd1" . pack('N', $size) . pack('N', $count) . $content;
        $baseline = memory_get_usage(true);

        try {
            AmqpDecoder::decodeValue($payload, 0);
            $this->fail('Expected DeserializationException for honest large map32');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString(
                'Map32 count 131073 exceeds maximum compound elements 131072',
                $e->getMessage()
            );
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }

        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
    }

    public function testDecodeList32AtElementCapDecodes(): void
    {
        // Boundary: exactly MAX_COMPOUND_ELEMENTS elements decodes without error.
        // Use smalluint (0x52, 2 bytes: format code + value) to keep the payload
        // small while exercising a count near the cap.
        $count = 131072; // MAX_COMPOUND_ELEMENTS
        $element = "\x52\x00"; // smalluint 0 (2 bytes)
        $content = str_repeat($element, $count);
        $size = strlen($content) + 4;
        $payload = "\xd0" . pack('N', $size) . pack('N', $count) . $content;

        [$value, $pos] = AmqpDecoder::decodeValue($payload, 0);
        assert(is_array($value));
        $this->assertCount($count, $value);
        $this->assertSame(0, $value[0]);
        $this->assertSame(strlen($payload), $pos);
    }

    public function testDecodeMap32AtElementCapDecodes(): void
    {
        // Boundary: exactly MAX_COMPOUND_ELEMENTS key+value elements (i.e.
        // 65 536 pairs) decodes without error. Use uint16 (0x60, 3 bytes) as
        // keys (unique int keys 0..65535) and null (0x40) as values, so each
        // pair lands under a distinct key. 4 bytes per pair × 65536 = 262 144
        // bytes of content + 8-byte header — a compact payload near the cap.
        $numPairs = 65536; // MAX_COMPOUND_ELEMENTS / 2
        $content = '';
        for ($i = 0; $i < $numPairs; $i++) {
            $content .= "\x60" . pack('n', $i); // uint16 key (3 bytes, big-endian)
            $content .= "\x40";                 // null value (1 byte)
        }
        $count = $numPairs * 2; // 131072 = MAX_COMPOUND_ELEMENTS
        $size = strlen($content) + 4;
        $payload = "\xd1" . pack('N', $size) . pack('N', $count) . $content;

        [$value, $pos] = AmqpDecoder::decodeValue($payload, 0);
        assert(is_array($value));
        $this->assertCount($numPairs, $value);
        $this->assertArrayHasKey(255, $value);
        $this->assertSame(null, $value[255]);
        $this->assertSame(strlen($payload), $pos);
    }

    // ========== Compound size arithmetic (issues #488, #453, #489) ==========

    public function testCompoundSizeOneByteShortOfItsContentIsRejected(): void
    {
        // list8 declaring size=2 (1 content byte) around a 2-byte element. Before
        // #488 the content window was treated as inclusive and ran one byte past
        // the declared content, so this frame decoded happily; the window is now
        // exactly size - 1 bytes wide, and #453's exact-consumption check catches
        // the overrun.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('List8 size mismatch: declared 2 bytes, elements consumed 3');

        AmqpDecoder::decodeValue("\xc0\x02\x01\x52\x01", 0);
    }

    public function testCompoundDeclaringMoreBytesThanItsElementsConsumeIsRejected(): void
    {
        // list32 with a truthful count (1) but a size claiming 3 content bytes for a
        // 2-byte element. The elements are all decodable, so nothing else notices;
        // only the #453 consumption check does. A lying size like this used to be
        // accepted and left the cursor short of the compound's end, desynchronising
        // whatever the caller decoded next.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('List32 size mismatch: declared 7 bytes, elements consumed 6');

        AmqpDecoder::decodeValue("\xd0\x00\x00\x00\x07\x00\x00\x00\x01\x52\x01\x40", 0);
    }

    public function testMapWithOddCountIsRejected(): void
    {
        // map8 count=3: keys and values are counted separately, so an odd count
        // cannot describe whole pairs. Pre-#489 it was truncated to 1 pair and the
        // orphan key silently dropped, accepting the malformed frame.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map8 count must be even (keys and values are counted separately), got 3');

        AmqpDecoder::decodeValue("\xc1\x06\x03\xa1\x01k\x52\x01", 0);
    }

    public function testMap32WithOddCountIsRejected(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map32 count must be even (keys and values are counted separately), got 3');

        AmqpDecoder::decodeValue("\xd1\x00\x00\x00\x09\x00\x00\x00\x03\xa1\x01k\x52\x01", 0);
    }

    public function testCompoundSizeSmallerThanItsOwnCountFieldIsRejected(): void
    {
        // size=0 cannot even cover the count field it is defined to include.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('List8 size 0 is smaller than its own 1-byte count field');

        AmqpDecoder::decodeValue("\xc0\x00\x00", 0);
    }

    // ========== Map keys (issue #525) ==========

    public function testMap8WithNullKeyIsRejected(): void
    {
        // A null AMQP key is legal, but PHP would have to store it under '' —
        // colliding with an empty-string key and with any other non-scalar key.
        // Pre-#525 it was silently mapped to '' and overwrote the earlier entry.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage(
            'Map8 key of type null cannot be represented as a PHP array key '
            . '(only int and string keys are supported)'
        );

        // map8: size=4 (count byte + 3 content bytes), count=2, key null (0x40), value 1.
        AmqpDecoder::decodeValue("\xc1\x04\x02\x40\x52\x01", 0);
    }

    public function testUnsupportedMapKeyMessageDescribesCurrentRule(): void
    {
        // The message must not claim that the key is mapped to '' (the rule was changed by #525).
        try {
            AmqpDecoder::decodeValue("\xc1\x04\x02\x40\x52\x01", 0);
            $this->fail('A null map key must be rejected');
        } catch (DeserializationException $e) {
            $this->assertSame(
                'Map8 key of type null cannot be represented as a PHP array key '
                . '(only int and string keys are supported)',
                $e->getMessage()
            );
        }
    }

    public function testMap8WithListKeyIsRejected(): void
    {
        // list0 (0x45) as a key: a non-scalar AMQP value, previously stored under ''.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map8 key of type array cannot be represented as a PHP array key');

        AmqpDecoder::decodeValue("\xc1\x04\x02\x45\x52\x01", 0);
    }

    public function testMap8WithMapKeyIsRejected(): void
    {
        // An empty map8 (0xc1 0x01 0x00) as a key: a non-scalar AMQP value.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map8 key of type array cannot be represented as a PHP array key');

        AmqpDecoder::decodeValue("\xc1\x06\x02\xc1\x01\x00\x52\x01", 0);
    }

    public function testMap32WithNullKeyIsRejected(): void
    {
        // The map32 reader shares the guard: size=7 (4 count bytes + 3 content).
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map32 key of type null cannot be represented as a PHP array key');

        AmqpDecoder::decodeValue("\xd1" . pack('N', 7) . pack('N', 2) . "\x40\x52\x01", 0);
    }

    public function testMap8WithFalseKeyIsRejected(): void
    {
        // false is scalar, but (string) false === '', so it collided with an
        // explicit empty-string key. PHP would also retype it to an int key.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage(
            'Map8 key of type bool cannot be represented as a PHP array key without colliding'
        );

        AmqpDecoder::decodeValue("\xc1\x04\x02\x42\x52\x01", 0);
    }

    public function testMap8WithFloatKeyIsRejected(): void
    {
        // float 1.0 and uint 1 both became the PHP int key 1 before #525.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage(
            'Map8 key of type float cannot be represented as a PHP array key without colliding'
        );

        AmqpDecoder::decodeValue("\xc1\x08\x02\x72" . pack('G', 1.0) . "\x52\x01", 0);
    }

    public function testMap8WithTwoIntEncodingsOfTheSameValueIsRejected(): void
    {
        // ubyte 1 (0x50 0x01) and smalluint 1 (0x52 0x01) are distinct AMQP
        // keys of different types but both decode to the PHP int key 1, so the
        // second silently overwrote the first before #525.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage("Map8 key of type int collides with an earlier key");

        // map8: size=9 (count byte + 8 content), count=4, pairs (ubyte 1,1) and (smalluint 1,2).
        AmqpDecoder::decodeValue("\xc1\x09\x04\x50\x01\x52\x01\x52\x01\x52\x02", 0);
    }

    public function testMap8WithTrueAndUintOneKeysIsRejected(): void
    {
        // true (0x41) and uint 1 are distinct AMQP keys that both became the PHP
        // int key 1 before #525; true is rejected first because PHP would retype it.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map8 key of type bool cannot be represented as a PHP array key');

        // map8: size=8 (count byte + 7 content), count=4, pairs (true,1) and (1,2).
        AmqpDecoder::decodeValue("\xc1\x08\x04\x41\x52\x01\x52\x01\x52\x02", 0);
    }

    public function testMap8WithIntAndNumericStringKeyIsRejected(): void
    {
        // uint 1 and str8 "1" are distinct AMQP keys but PHP normalises the
        // numeric string to the int key 1.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage("Map8 key of type string collides with an earlier key");

        // map8: size=10 (count byte + 9 content), count=4, pairs (1,1) and ("1",2).
        AmqpDecoder::decodeValue("\xc1\x0a\x04\x52\x01\x52\x01\xa1\x011\x52\x02", 0);
    }

    public function testMap8WithSymbolAndStringKeyOfSameTextIsRejected(): void
    {
        // sym8 "foo" (0xa3) and str8 "foo" (0xa1) are different AMQP types but
        // both decode to the PHP string 'foo', so the second overwrote the first.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage("Map8 key of type string collides with an earlier key");

        // map8: size=15 (count byte + 14 content), count=4.
        AmqpDecoder::decodeValue(
            "\xc1\x0f\x04" . "\xa3\x03foo\x52\x01" . "\xa1\x03foo\x52\x02",
            0
        );
    }

    public function testMap8WithDuplicateStringKeysIsRejected(): void
    {
        // AMQP 1.0 §1.6.23 requires a map's keys to be distinct, so an exact
        // duplicate is malformed; keeping only the last value would lose data.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage("Map8 key of type string collides with an earlier key");

        AmqpDecoder::decodeValue("\xc1\x0b\x04\xa1\x01k\x52\x01\xa1\x01k\x52\x02", 0);
    }

    public function testMap32WithCollidingKeysIsRejected(): void
    {
        // Same collision through the map32 reader (count=4, content=9 bytes).
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage("Map32 key of type string collides with an earlier key");

        AmqpDecoder::decodeValue(
            "\xd1" . pack('N', 13) . pack('N', 4) . "\x52\x01\x52\x01\xa1\x011\x52\x02",
            0
        );
    }

    public function testMap8WithDistinctIntAndStringKeysStillDecodes(): void
    {
        // Regression guard: ordinary maps keep decoding unchanged. uint 1 and
        // str8 "k" do not collide, so both entries survive.
        [$value, $pos] = AmqpDecoder::decodeValue(
            "\xc1\x0a\x04\x52\x01\x52\x01\xa1\x01k\x52\x02",
            0
        );

        $this->assertSame([1 => 1, 'k' => 2], $value);
        $this->assertSame(12, $pos);
    }

    public function testMap8WithEmptyStringKeyStillDecodes(): void
    {
        // An empty-string key is representable losslessly, so it is accepted as
        // long as nothing else maps to it (see the null/false-key tests).
        [$value, $pos] = AmqpDecoder::decodeValue("\xc1\x05\x02\xa1\x00\x52\x01", 0);

        $this->assertSame(['' => 1], $value);
        $this->assertSame(7, $pos);
    }

    public function testApplicationPropertiesMapWithNullKeyIsRejectedOnDecodeMessage(): void
    {
        // The guard is reached from untrusted broker data: an ApplicationProperties
        // section (0x74) whose map8 has a null key. decodeMessage() decodes the
        // section eagerly, so it throws there rather than at Message::getApplicationProperties().
        $mapItems = "\x40\x52\x01"; // key null, value 1
        $mapSize = strlen($mapItems) + 1; // +1 for the count byte
        $section = "\x00\x53\x74" . "\xc1" . chr($mapSize) . chr(2) . $mapItems;

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Map8 key of type null cannot be represented as a PHP array key');

        AmqpDecoder::decodeMessage($section);
    }

    // ========== Non-binary Data section (issue #452) ==========

    public function testDataSectionCarryingANonBinaryValueThrows(): void
    {
        // Data section (0x75) holding a list8 instead of binary. Pre-#452 this was
        // silently dropped and the caller got body = '' with no way to notice.
        $message = "\x00\x53\x75" . "\xc0\x03\x01\x52\x2a";

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Data section (0x75) must carry binary data, got array');

        AmqpDecoder::decodeMessage($message);
    }

    // ========== Un-framed payload hint (issue #456) ==========

    public function testDecodeMessageHintsThatThePayloadMayBeRawBytes(): void
    {
        try {
            AmqpDecoder::decodeMessage('plain text, never AMQP-framed');
            $this->fail('Expected DeserializationException for a non-AMQP payload');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('Expected described type marker (0x00) at position 0', $e->getMessage());
            $this->assertStringContainsString('raw, un-framed body', $e->getMessage());
            $this->assertStringContainsString('OsirisChunkParser::parseEntries()', $e->getMessage());
        }
    }

    // ========== 32-bit-safe length bounds (issue #451) ==========

    public function testBinary32LengthBeyondTheFrameIsRejected(): void
    {
        // length = 0xFFFFFFFF with 2 bytes of content. The check is written as
        // $length > strlen($data) - $position precisely so that a length this large
        // cannot overflow the comparison into passing on a 32-bit build.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Unexpected end of data reading binary32 content');

        AmqpDecoder::decodeValue("\xb0\xff\xff\xff\xffhi", 0);
    }

    public function testString32AndSymbol32LengthsBeyondTheFrameAreRejected(): void
    {
        foreach (["\xb1" => 'string32', "\xb3" => 'symbol32'] as $formatCode => $what) {
            try {
                AmqpDecoder::decodeValue($formatCode . "\xff\xff\xff\xffhi", 0);
                $this->fail("Expected DeserializationException for an oversized {$what} length");
            } catch (DeserializationException $e) {
                $this->assertSame("Unexpected end of data reading {$what} content", $e->getMessage());
            }
        }
    }

    // ========== Variable-width reader messages and cursor (issue #1143) ==========

    /**
     * Every truncation message of the six variable-width readers. Each *8 length
     * prefix is 1 byte and each *32 length prefix is 4 bytes.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function truncatedVariableWidthProvider(): array
    {
        $formatCodes = ['binary' => ["\xa0", "\xb0"], 'string' => ["\xa1", "\xb1"], 'symbol' => ["\xa3", "\xb3"]];
        $cases = [];
        foreach ($formatCodes as $type => [$code8, $code32]) {
            $prefix = 'Unexpected end of data reading ';
            $cases["{$type}8 length"] = [$code8, "{$prefix}{$type}8 length"];
            $cases["{$type}8 content"] = [$code8 . "\x05hi", "{$prefix}{$type}8 content"];
            $cases["{$type}32 length"] = [$code32 . "\x00\x00\x00", "{$prefix}{$type}32 length"];
            $cases["{$type}32 content"] = [$code32 . "\x00\x00\x00\x05hi", "{$prefix}{$type}32 content"];
        }
        return $cases;
    }

    #[DataProvider('truncatedVariableWidthProvider')]
    public function testTruncatedVariableWidthValueNamesTheTypeAndThePart(string $data, string $message): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage($message);

        AmqpDecoder::decodeValue($data, 0);
    }

    /**
     * The length prefix is consumed before the content check throws: the cursor
     * ends past the prefix, not at its start.
     *
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function variableWidthContentCursorProvider(): array
    {
        $cases = [];
        foreach (['binary', 'string', 'symbol'] as $type) {
            $cases["{$type}8"] = ["{$type}8", "\x05hi", 1];
            $cases["{$type}32"] = ["{$type}32", "\x00\x00\x00\x05hi", 4];
        }
        return $cases;
    }

    #[DataProvider('variableWidthContentCursorProvider')]
    public function testVariableWidthContentErrorLeavesTheCursorPastTheLength(
        string $reader,
        string $data,
        int $lengthWidth,
    ): void {
        $position = 0;
        try {
            $this->readVariableWidth($reader, $data, $position);
            $this->fail("Expected DeserializationException from {$reader}");
        } catch (DeserializationException) {
            $this->assertSame($lengthWidth, $position);
        }
    }

    public function testVariableWidthReadersReturnTheContentAndAdvanceTheCursor(): void
    {
        foreach (['binary', 'string', 'symbol'] as $type) {
            $position = 1;
            $this->assertSame('hi', $this->readVariableWidth("{$type}8", "x\x02hi!", $position));
            $this->assertSame(4, $position);

            $position = 1;
            $this->assertSame('hi', $this->readVariableWidth("{$type}32", "x\x00\x00\x00\x02hi!", $position));
            $this->assertSame(7, $position);
        }
    }

    /**
     * @throws DeserializationException From the reader.
     */
    private function readVariableWidth(string $reader, string $data, int &$position): string
    {
        return match ($reader) {
            'binary8' => AmqpScalarReader::readBinary8($data, $position),
            'binary32' => AmqpScalarReader::readBinary32($data, $position),
            'string8' => AmqpScalarReader::readString8($data, $position),
            'string32' => AmqpScalarReader::readString32($data, $position),
            'symbol8' => AmqpScalarReader::readSymbol8($data, $position),
            'symbol32' => AmqpScalarReader::readSymbol32($data, $position),
            default => throw new \LogicException("Unknown variable-width reader {$reader}"),
        };
    }

    /**
     * Build a list8 chain $depth lists deep (each list holds a single child, innermost holds null).
     */
    private function buildNestedList8(int $depth): string
    {
        $payload = "\x40"; // innermost element: null
        for ($i = 0; $i < $depth; $i++) {
            $size = strlen($payload) + 1; // size includes the count byte
            if ($size > 0xFF) {
                // A list8 size is a single byte. Masking with & 0xFF would
                // silently wrap and produce a malformed fixture; fail loudly.
                throw new \LogicException('list8 size exceeds the 1-byte size field');
            }
            $payload = "\xc0" . chr($size) . "\x01" . $payload;
        }
        return $payload;
    }

    /**
     * Build the expected decoded value for buildNestedList8().
     */
    private function buildExpectedNestedValue(int $depth): mixed
    {
        $value = null;
        for ($i = 0; $i < $depth; $i++) {
            $value = [$value];
        }
        return $value;
    }

    // ========== Array types (#464) ==========

    public function testDecodeArray8(): void
    {
        // array8: size (1 byte, incl. count byte) + count (1 byte) + items
        // size=2, count=1, item: 0x41 (boolean true)
        [$value, $pos] = AmqpDecoder::decodeValue("\xe0\x02\x01\x41", 0);
        $this->assertSame([true], $value);
        $this->assertSame(4, $pos);
    }

    public function testDecodeArray8OfSmallints(): void
    {
        // AMQP 1.0 layout: size=4 (count byte + constructor + 2 element bodies),
        // count=2, one constructor smallint (0x54) for both elements, values 65 and 66
        [$value, $pos] = AmqpDecoder::decodeValue("\xe0\x04\x02\x54\x41\x42", 0);
        $this->assertSame([65, 66], $value);
        $this->assertSame(6, $pos);
    }

    public function testDecodeArray8OfStrings(): void
    {
        // size=8, count=2, one constructor str8 (0xa1) for both elements: "hi" and "yo"
        [$value, $pos] = AmqpDecoder::decodeValue("\xe0\x08\x02\xa1\x02hi\x02yo", 0);
        $this->assertSame(['hi', 'yo'], $value);
        $this->assertSame(10, $pos);
    }

    public function testDecodeArray32OfSmallints(): void
    {
        // array32, same single-constructor layout: size=7 (count, constructor, 2 bytes),
        // count=2, constructor 0x54
        [$value, $pos] = AmqpDecoder::decodeValue("\xf0\x00\x00\x00\x07\x00\x00\x00\x02\x54\x41\x42", 0);
        $this->assertSame([65, 66], $value);
        $this->assertSame(12, $pos);
    }

    public function testDecodeArray8OfNullsTakesNoBytesPerElement(): void
    {
        // null constructor (0x40) has no body: count=5 needs no element bytes
        [$value, $pos] = AmqpDecoder::decodeValue("\xe0\x02\x05\x40", 0);
        $this->assertSame([null, null, null, null, null], $value);
        $this->assertSame(4, $pos);
    }

    public function testDecodeArray8Empty(): void
    {
        // size=1, count=0
        [$value, $pos] = AmqpDecoder::decodeValue("\xe0\x01\x00", 0);
        $this->assertSame([], $value);
        $this->assertSame(3, $pos);
    }

    public function testDecodeArray32(): void
    {
        // array32: size (4 bytes) + count (4 bytes) + items
        // size=6 (count bytes + 2 content bytes), count=1, item: smalluint 7
        [$value, $pos] = AmqpDecoder::decodeValue("\xf0\x00\x00\x00\x06\x00\x00\x00\x01\x52\x07", 0);
        $this->assertSame([7], $value);
        $this->assertSame(11, $pos);
    }

    public function testDecodeArray32Empty(): void
    {
        // size=4, count=0
        [$value, $pos] = AmqpDecoder::decodeValue("\xf0\x00\x00\x00\x04\x00\x00\x00\x00", 0);
        $this->assertSame([], $value);
        $this->assertSame(9, $pos);
    }

    public function testDecodeArray8EmptyWithConstructor(): void
    {
        // Spec form: count 0 still carries one constructor byte (zero-width 0x40, variable-width 0xa3).
        foreach (["\xe0\x02\x00\x40", "\xe0\x02\x00\xa3"] as $data) {
            [$value, $pos] = AmqpDecoder::decodeValue($data, 0);
            $this->assertSame([], $value);
            $this->assertSame(4, $pos);
        }
    }

    public function testDecodeArray32EmptyWithConstructor(): void
    {
        [$value, $pos] = AmqpDecoder::decodeValue("\xf0\x00\x00\x00\x05\x00\x00\x00\x00\xa1", 0);
        $this->assertSame([], $value);
        $this->assertSame(10, $pos);
    }

    public function testDecodeEmptyArrayWithExtraBytesThrowsSizeMismatch(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Array8 size mismatch');
        AmqpDecoder::decodeValue("\xe0\x03\x00\x40\x40", 0);
    }

    public function testDecodeArray8WithDescribedConstructor(): void
    {
        // Constructor 0x00 + descriptor (ubyte 0x77) + format smallint (0x54); bodies 0x41, 0x42.
        [$value, $pos] = AmqpDecoder::decodeValue("\xe0\x07\x02\x00\x53\x77\x54\x41\x42", 0);
        $this->assertSame([
            ['descriptor' => 0x77, 'value' => 65],
            ['descriptor' => 0x77, 'value' => 66],
        ], $value);
        $this->assertSame(9, $pos);
    }
    public function testDecodeArray8OfLists(): void
    {
        // array8 of two list8 values: one constructor list8 (0xc0) for both, then the bodies
        // list8 body = size (1) + count (1) + elements: [1, 2] = 05 02 52 01 52 02 (6 bytes)
        // list8 body [3, 4] = 05 02 52 03 52 04 (6 bytes)
        $body = "\x05\x02\x52\x01\x52\x02" . "\x05\x02\x52\x03\x52\x04";
        $data = "\xe0" . chr(2 + strlen($body)) . "\x02\xc0" . $body;
        [$value, $pos] = AmqpDecoder::decodeValue($data, 0);
        $this->assertSame([[1, 2], [3, 4]], $value);
        $this->assertSame(16, $pos);
    }

    public function testDecodeArray8OfArrays(): void
    {
        // nested array8: outer contains inner array8 [smalluint 5]
        // inner = e0 03 01 52 05 (5 bytes)
        $data = "\xe0\x06\x01\xe0\x03\x01\x52\x05";
        [$value, $pos] = AmqpDecoder::decodeValue($data, 0);
        $this->assertSame([[5]], $value);
        $this->assertSame(8, $pos);
    }

    public function testDecodeArray32HonestLargeFrameThrowsBeforeAllocating(): void
    {
        // Mirrors the #449 list32 PoC: an *honest* array32 whose count truthfully
        // equals the available bytes, above MAX_COMPOUND_ELEMENTS. The constructor is
        // a smalluint (0x52), so each element is 1 body byte. The available-bytes
        // guard does NOT fire (count == available); the element cap does, before the
        // loop allocates the multi-hundred-MB array.
        $count = 131073; // MAX_COMPOUND_ELEMENTS (131072) + 1
        $content = "\x52" . str_repeat("\x00", $count);
        $size = 4 + 1 + $count; // 4 count bytes + constructor + count body bytes
        $payload = "\xf0" . pack('N', $size) . pack('N', $count) . $content;
        $baseline = memory_get_usage(true);

        try {
            AmqpDecoder::decodeValue($payload, 0);
            $this->fail('Expected DeserializationException for honest large array32');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString(
                'Array32 count 131073 exceeds maximum compound elements 131072',
                $e->getMessage()
            );
            $this->assertInstanceOf(RabbitStreamExceptionInterface::class, $e);
        }

        // The guard fires before the loop: no multi-hundred-MB allocation.
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
    }

    public function testDecodeArray32AtElementCapDecodes(): void
    {
        // Boundary: an honest array32 with exactly MAX_COMPOUND_ELEMENTS elements
        // must be accepted — only count > 131072 is rejected. The constructor is a
        // smalluint (0x52), so each element is one body byte (0).
        $count = 131072; // exactly MAX_COMPOUND_ELEMENTS
        $content = "\x52" . str_repeat("\x00", $count);
        $size = 4 + 1 + $count; // 4 count bytes + constructor + count body bytes
        $payload = "\xf0" . pack('N', $size) . pack('N', $count) . $content;
        $baseline = memory_get_usage(true);

        [$value, $pos] = AmqpDecoder::decodeValue($payload, 0);
        assert(is_array($value));
        $this->assertCount($count, $value);
        $this->assertSame(0, $value[0]);
        $this->assertSame(strlen($payload), $pos);

        // A truthful frame at the cap decodes with bounded memory (~128 KB input
        // + one PHP array), not the multi-hundred-MB blow-up the guard exists for.
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $baseline);
    }

    public function testDecodeArray32CountExceedingAvailableThrows(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Array32 count 4 exceeds available bytes 1');
        // declares count=4, constructor smallint (0x52), but only 1 byte after the constructor
        AmqpDecoder::decodeValue("\xf0\x00\x00\x00\x06\x00\x00\x00\x04\x52\x01", 0);
    }

    public function testDecodeArray32MultiByteElementsOverrunStillThrows(): void
    {
        // Multi-byte-element variant of the overrun guard: constructor short (0x61)
        // takes 2 bytes per element. Content after the constructor is 3 bytes, so the
        // up-front guard does not fire (count 3 <= 3 bytes). The second element
        // needs bytes 12 and 13, past the content end at 13, so the per-element guard fires.
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Array32 count exceeds available data');
        // size=8 (count bytes + 4 content bytes), count=3, constructor short, two shorts
        AmqpDecoder::decodeValue("\xf0\x00\x00\x00\x08\x00\x00\x00\x03\x61\x00\x01\x00\x02", 0);
    }

    public function testDecodeArray8CountExceedsSizeThrows(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Array8 count 2 exceeds available bytes 0');
        // size=2 (count byte + constructor), count=2 — no bytes left for the elements
        AmqpDecoder::decodeValue("\xe0\x02\x02\x52\x41", 0);
    }

    public function testDecodeArray8SizeMismatchThrows(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Array8 size mismatch');
        // size declares 3 content bytes, but only 2 bytes of elements follow
        AmqpDecoder::decodeValue("\xe0\x03\x01\x40\x41\x42", 0);
    }

    public function testDecodeArrayRespectsMaxDepth(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('AMQP recursion depth limit exceeded');
        // 40 nested array8s: each element is depth+1, exceeding the default max of 32
        $data = "\xe0\x02\x01\x41";
        for ($i = 0; $i < 40; $i++) {
            $size = 1 + strlen($data);
            if ($size > 0xFF) {
                // An array8 size is a single byte. Masking with & 0xFF would
                // silently wrap and produce a malformed fixture; fail loudly.
                throw new \LogicException('array8 size exceeds the 1-byte size field');
            }
            $data = "\xe0" . chr($size) . "\x01" . $data;
        }
        AmqpDecoder::decodeValue($data, 0);
    }

    public function testDecodeMessageBodyAsArray(): void
    {
        // AmqpValue body wrapping an array8 of two strings
        $array = "\xe0\x06\x02\xa1\x01a\x01b";
        $body = "\x00\x53\x77" . $array; // AmqpValue (0x77) section carrying an array8
        $decoded = AmqpDecoder::decodeMessage($body);
        $this->assertSame(['a', 'b'], $decoded['body']);
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\AmqpDecoder;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * decimal32/64/128 (BID) decoding (#1206).
 *
 * The expected values do not come from this library. Two independent sources:
 *
 * - "gcc": the bytes are what GCC 15.2 (x86-64, BID `_Decimal32/64/128`) emits
 *   for the C literal or builtin that equals the expected string.
 * - "libgcc+gdb": hand-built bit patterns (non-canonical forms, NaN payloads),
 *   which no literal can produce. The expected value is the canonical result of
 *   `x * 1` in libgcc (the Intel BID library), printed by GDB 17.1. GDB
 *   misprints NaN payloads, so those are the integer in the trailing field of
 *   libgcc's canonical result, as IEEE 754-2008 defines it.
 */
class AmqpDecoderDecimalTest extends TestCase
{
    private const FORMAT_CODES = [8 => "\x74", 16 => "\x84", 32 => "\x94"];

    #[DataProvider('gccVectors')]
    #[DataProvider('handBuiltVectors')]
    public function testDecodesDecimal(string $hex, string $expected): void
    {
        $data = self::FORMAT_CODES[strlen($hex)] . hex2bin($hex);

        [$value, $position] = AmqpDecoder::decodeValue($data, 0);

        self::assertSame($expected, $value);
        self::assertSame(strlen($data), $position);
    }

    /**
     * Source: gcc.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function gccVectors(): iterable
    {
        $vectors = [
            // decimal32
            ['32800001', '1'],
            ['31800064', '1.00'],
            ['b18002ee', '-7.50'],
            ['32000001', '0.1'],
            ['32800000', '0'],
            ['b2800000', '-0'],
            ['31800000', '0.00'],
            ['34000000', '0E+3'],
            ['2f000000', '0E-7'],
            ['34000001', '1E+3'],
            ['2f800001', '0.000001'],
            ['2f000001', '1E-7'],
            ['3412d687', '1.234567E+9'],
            ['32ffffff', '8388607'],
            ['6ca00000', '8388608'], // large-coefficient form starts here
            ['6cb8967f', '9999999'],
            ['77f8967f', '9.999999E+96'], // largest
            ['f7f8967f', '-9.999999E+96'],
            ['00000001', '1E-101'], // smallest subnormal
            ['80000001', '-1E-101'],
            ['000f4240', '1.000000E-95'], // smallest normal
            ['00000000', '0E-101'],
            ['5f800000', '0E+90'],
            ['78000000', 'Infinity'],
            ['f8000000', '-Infinity'],
            ['7c000000', 'NaN'],
            ['7e000000', 'sNaN'],
            ['fe000000', '-sNaN'],
            // decimal64
            ['31c0000000000001', '1'],
            ['3180000000000064', '1.00'],
            ['b1800000000002ee', '-7.50'],
            ['b1c0000000000000', '-0'],
            ['0000000000000000', '0E-398'],
            ['5fe0000000000000', '0E+369'],
            ['31dfffffffffffff', '9007199254740991'],
            ['6c70000000000000', '9007199254740992'],
            ['77fb86f26fc0ffff', '9.999999999999999E+384'],
            ['f7fb86f26fc0ffff', '-9.999999999999999E+384'],
            ['0000000000000001', '1E-398'],
            ['310462d53c8abac0', '1234567890.123456'],
            ['f800000000000000', '-Infinity'],
            ['fc00000000000000', '-NaN'],
            ['7e00000000000000', 'sNaN'],
            // decimal128
            ['30400000000000000000000000000001', '1'],
            ['303c0000000000000000000000000064', '1.00'],
            ['b03c00000000000000000000000002ee', '-7.50'],
            ['b0400000000000000000000000000000', '-0'],
            ['00000000000000000000000000000000', '0E-6176'],
            ['5ffe0000000000000000000000000000', '0E+6111'],
            ['00000000000000000000000000000001', '1E-6176'],
            ['5fffed09bead87c0378d8e63ffffffff', '9.999999999999999999999999999999999E+6144'],
            ['dfffed09bead87c0378d8e63ffffffff', '-9.999999999999999999999999999999999E+6144'],
            ['30323cde6fff9732de825cd07e96aff2', '123456789012345678901234567.8901234'],
            ['30400000000000010000000000000000', '18446744073709551616'],
            ['302e0000000000000de0b6b3a7640000', '1000000000.000000000'],
            ['78000000000000000000000000000000', 'Infinity'],
            ['7c000000000000000000000000000000', 'NaN'],
            ['fe000000000000000000000000000000', '-sNaN'],
        ];
        foreach ($vectors as [$hex, $expected]) {
            yield "gcc $hex $expected" => [$hex, $expected];
        }
    }

    /**
     * Source: libgcc+gdb.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function handBuiltVectors(): iterable
    {
        $vectors = [
            // coefficient above the maximum counts as zero
            ['6cb89680', '0'],
            ['ecbfffff', '-0'],
            ['6c7386f26fc10000', '0'],
            ['ec77ffffffffffff', '-0'],
            ['3041ed09bead87c0378d8e6400000000', '0'],
            ['3041ed09bead87c0378d8e63ffffffff', '9999999999999999999999999999999999'],
            ['b03dffffffffffffffffffffffffffff', '-0.00'],
            // decimal128 large-coefficient form is always non-canonical
            ['6c100000000000000000000000000005', '0'],
            ['f7ffffffffffffffffffffffffffffff', '-0E+6111'],
            // trailing bits of an infinity are ignored
            ['78123456', 'Infinity'],
            ['78000000000000ff', 'Infinity'],
            ['78000000000000000000000000000001', 'Infinity'],
            // NaN payloads; a payload above the maximum counts as zero
            ['7c00007b', 'NaN123'],
            ['7e0f423f', 'sNaN999999'],
            ['7c0f4240', 'NaN'],
            ['7c100007', 'NaN7'], // bit 20 is reserved, not payload
            ['7c038d7ea4c67fff', 'NaN999999999999999'],
            ['7c038d7ea4c68000', 'NaN'],
            ['fe00000000000007', '-sNaN7'],
            ['7c00314dc6448d9338c15b09ffffffff', 'NaN999999999999999999999999999999999'],
            ['7c00314dc6448d9338c15b0a00000000', 'NaN'],
            ['fe000000000000010000000000000003', '-sNaN18446744073709551619'],
        ];
        foreach ($vectors as [$hex, $expected]) {
            yield "hand $hex $expected" => [$hex, $expected];
        }
    }

    #[DataProvider('shortBuffers')]
    public function testRejectsShortBuffer(string $data, string $type): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Unexpected end of data reading ' . $type);

        AmqpDecoder::decodeValue($data, 0);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shortBuffers(): iterable
    {
        $types = ['decimal32' => ["\x74", 4], 'decimal64' => ["\x84", 8], 'decimal128' => ["\x94", 16]];
        foreach ($types as $type => $t) {
            yield "$type empty" => [$t[0], $type];
            yield "$type one byte short" => [$t[0] . str_repeat("\0", $t[1] - 1), $type];
        }
    }

    public function testDecodesArrayOfDecimals(): void
    {
        $data = "\xe0\x0a\x02\x74" . hex2bin('31800064') . hex2bin('b18002ee');

        self::assertSame(['1.00', '-7.50'], AmqpDecoder::decodeValue($data, 0)[0]);
    }

    public function testDecodesDescribedDecimal(): void
    {
        $data = "\x00\x53\x01\x84" . hex2bin('3180000000000064');

        self::assertSame(['descriptor' => 1, 'value' => '1.00'], AmqpDecoder::decodeValue($data, 0)[0]);
    }

    public function testDecodesDecimalAmqpValueBody(): void
    {
        $data = "\x00\x53\x77\x74" . hex2bin('31800064');

        self::assertSame('1.00', AmqpDecoder::decodeMessage($data)['body']);
    }

    public function testRejectsDecimalInDataSection(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Data section (0x75) must carry binary data, got format code 0x74');

        AmqpDecoder::decodeMessage("\x00\x53\x75\x74" . hex2bin('31800064'));
    }
}

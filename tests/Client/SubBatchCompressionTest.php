<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Client\ChunkEntry;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Internal\Compression\Lz4FrameDecoder;
use CrazyGoat\RabbitStream\Internal\Compression\SnappyFramedDecoder;
use CrazyGoat\RabbitStream\Internal\Compression\ZstdFrameDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * SNAPPY, LZ4 and ZSTD sub-batches (#1070).
 *
 * The byte vectors were not produced by the code under test:
 *  - SNAPPY: snappy.NewBufferedWriter of github.com/golang/snappy v1.0.0, the writer of the Go client;
 *  - ZSTD: zstd.NewWriter of github.com/klauspost/compress v1.20.1, the writer of the Go client
 *    (the "cli" vector: zstd 1.5.7 command line tool);
 *  - LZ4: LZ4F_compressFrame() of liblz4 1.10.0, independent 64 KiB blocks as the Java client
 *    writes them.
 * RECORDS is three sub-batch records (AMQP data sections "first", "second", "third"),
 * REPEATED is 'abcdefgh' 40 times.
 */
class SubBatchCompressionTest extends TestCase
{
    private const SNAPPY = 2;
    private const LZ4 = 3;
    private const ZSTD = 4;

    private const RECORDS = '0000000a005375a00566697273740000000b005375a0067365636f6e640000000a005375a0057468697264';

    private const SNAPPY_RECORDS = 'ff060000734e61507059012f0000e44c2e030000000a005375a00566697273740000000b005375a0'
        . '067365636f6e640000000a005375a0057468697264';
    // Two compressed chunks, each holding REPEATED.
    private const SNAPPY_COMPRESSED = 'ff060000734e61507059'
        . '001e000017b0c639c0021c6162636465666768fe0800fe0800fe0800fe0800de0800'
        . '001e000017b0c639c0021c6162636465666768fe0800fe0800fe0800fe0800de0800';

    private const LZ4_RECORDS = '04224d1860408226000000f0030000000a005375a00566697273740000000b0e0075067365636f'
        . '6e641d0050746869726400000000';
    // Block checksum, content checksum and content size.
    private const LZ4_CHECKSUMS = '04224d187c402b00000000000000a926000000f0030000000a005375a00566697273740000000b'
        . '0e0075067365636f6e641d005074686972644922fae5000000004fa4bc70';
    private const LZ4_REPEATED = '04224d187440bd130000008f61626364656667680800ff21506465666768141bd76d000000009f'
        . '1123d5';

    // No content size and an 8 MiB window, as the streaming writers leave it.
    private const ZSTD_RECORDS = '28b52ffd04685801000000000a005375a00566697273740000000b005375a0067365636f6e6400'
        . '00000a005375a00574686972640100008b30ec92';
    // One block per record.
    private const ZSTD_BLOCKS = '28b52ffd04687000000000000a005375a00566697273747800000000000b005375a0067365636f'
        . '6e647000000000000a005375a00574686972640100008b30ec92';
    private const ZSTD_REPEATED = '28b52ffd04587d0000406162636465666768010035530b174be72dfe';
    // Declares its content size.
    private const ZSTD_CLI_REPEATED = '28b52ffd6440007d0000406162636465666768010035530b174be72dfe';

    /**
     * A 2 byte content size (stored minus 256) and one RLE block of 300 bytes.
     */
    private const ZSTD_RLE = '28b52ffd602c0063090061';

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function recordsVectorProvider(): iterable
    {
        yield 'snappy' => [self::SNAPPY, self::SNAPPY_RECORDS];
        yield 'lz4' => [self::LZ4, self::LZ4_RECORDS];
        yield 'lz4 with checksums' => [self::LZ4, self::LZ4_CHECKSUMS];
        yield 'zstd' => [self::ZSTD, self::ZSTD_RECORDS];
        yield 'zstd with several blocks' => [self::ZSTD, self::ZSTD_BLOCKS];
    }

    #[DataProvider('recordsVectorProvider')]
    public function testSubBatchIsDecodedOnBothPaths(int $codec, string $vector): void
    {
        $this->requireCodec($codec);
        $chunk = self::chunk($codec, 3, strlen(self::bytes(self::RECORDS)), self::bytes($vector));

        $entries = OsirisChunkParser::parse($chunk);
        $messages = iterator_to_array(OsirisChunkParser::parseMessages($chunk), false);

        $this->assertSame([0, 1, 2], array_map(static fn (ChunkEntry $e): int => $e->getOffset(), $entries));
        $this->assertSame(
            ['first', 'second', 'third'],
            array_map(static fn (Message $m): mixed => $m->getBody(), $messages)
        );
    }

    /**
     * @return iterable<string, array{int, string, int}>
     */
    public static function repeatedVectorProvider(): iterable
    {
        yield 'snappy' => [self::SNAPPY, self::SNAPPY_COMPRESSED, 2];
        yield 'lz4' => [self::LZ4, self::LZ4_REPEATED, 1];
        yield 'zstd' => [self::ZSTD, self::ZSTD_REPEATED, 1];
        yield 'zstd with content size' => [self::ZSTD, self::ZSTD_CLI_REPEATED, 1];
    }

    #[DataProvider('repeatedVectorProvider')]
    public function testCompressedBlocksAreDecodedToExactlyTheDeclaredSize(int $codec, string $vector, int $times): void
    {
        $this->requireCodec($codec);
        $expected = str_repeat('abcdefgh', 40 * $times);
        $size = strlen($expected);

        $this->assertSame($expected, self::decode($codec, self::bytes($vector), $size));

        foreach ([$size - 1, $size + 1] as $wrong) {
            try {
                self::decode($codec, self::bytes($vector), $wrong);
                self::fail("Declared size $wrong must be rejected");
            } catch (DeserializationException $e) {
                $this->assertStringContainsString('sub-batch', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{int, string, int}>
     */
    public static function corruptBodyProvider(): iterable
    {
        yield 'snappy bad copy offset' => [
            self::SNAPPY,
            substr_replace(self::bytes(self::SNAPPY_COMPRESSED), "\xff\xff", 29, 2),
            640,
        ];
        yield 'lz4 bad match offset' => [
            self::LZ4,
            substr_replace(self::bytes(self::LZ4_REPEATED), "\xff\xff", 20, 2),
            320,
        ];
        yield 'zstd bad checksum' => [
            self::ZSTD,
            substr_replace(self::bytes(self::ZSTD_REPEATED), "\x00", -1),
            320,
        ];
    }

    #[DataProvider('corruptBodyProvider')]
    public function testCorruptCompressedDataThrowsWithoutAWarning(int $codec, string $body, int $size): void
    {
        $this->requireCodec($codec);

        $this->assertCorruptWithoutWarning(static fn (): string => self::decode($codec, $body, $size));
    }

    public function testExtensionFalseWithAWarningThrowsWithoutLeakingIt(): void
    {
        $failing = static function (): bool {
            trigger_error('data error', E_USER_WARNING);

            return false;
        };

        $this->assertCorruptWithoutWarning(
            static fn (): string => (new Lz4FrameDecoder($failing))->decode(self::bytes(self::LZ4_REPEATED), 320)
        );
    }

    /**
     * @return iterable<string, array{Closure, string}>
     */
    public static function missingExtensionProvider(): iterable
    {
        yield 'snappy' => [
            static fn (): string => (new SnappyFramedDecoder(null))->decode('', 0),
            'Reading a SNAPPY sub-batch needs the snappy PHP extension (ext-snappy), which is not loaded',
        ];
        yield 'lz4' => [
            static fn (): string => (new Lz4FrameDecoder(null))->decode('', 0),
            'Reading an LZ4 sub-batch needs the lz4 PHP extension (ext-lz4), which is not loaded',
        ];
        yield 'zstd' => [
            static fn (): string => (new ZstdFrameDecoder(null, null))->decode('', 0),
            'Reading a ZSTD sub-batch needs the zstd PHP extension (ext-zstd), which is not loaded',
        ];
    }

    #[DataProvider('missingExtensionProvider')]
    public function testMissingExtensionIsNamed(Closure $decode, string $message): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage($message);

        $decode();
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function codecProvider(): iterable
    {
        yield 'snappy' => [self::SNAPPY, 'SNAPPY', 'snappy_uncompress'];
        yield 'lz4' => [self::LZ4, 'LZ4', 'lz4_uncompress'];
        yield 'zstd' => [self::ZSTD, 'ZSTD', 'zstd_uncompress_add'];
    }

    #[DataProvider('codecProvider')]
    public function testParserReportsAMissingExtensionOnBothPaths(int $codec, string $name, string $function): void
    {
        if (function_exists($function)) {
            $this->markTestSkipped("$function() exists, so the extension is not missing here.");
        }

        $this->assertBothPathsFail(self::chunk($codec, 1, 8, 'body'), "$name sub-batch needs the");
    }

    #[DataProvider('codecProvider')]
    public function testBudgetIsCheckedBeforeTheBodyIsReadOnBothPaths(int $codec, string $name): void
    {
        $this->assertBothPathsFail(
            self::chunk($codec, 1, OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE + 1, 'garbage'),
            "$name sub-batch declares uncompressedSize 33554433; the chunk total"
        );
    }

    /**
     * The guards of the snappy framing, with hand-built bytes. The fake extension
     * function fails the test when called, so these run without the extension.
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function snappyGuardProvider(): iterable
    {
        $id = "\xff\x06\x00\x00sNaPpY";
        $abc = self::snappyChunk(0x01, 'abc');

        yield 'raw block without framing' => ["\x05\x10hello", 5, 'does not start with the snappy framing'];
        yield 'truncated chunk header' => [$id . "\x01\x07", 3, 'truncated chunk header'];
        yield 'truncated chunk' => [substr($id . $abc, 0, -1), 3, 'truncated chunk'];
        yield 'bad repeated identifier' => [$id . "\xff\x06\x00\x00sNaPpX", 0, 'bad stream identifier'];
        yield 'unskippable chunk type' => [$id . "\x02\x00\x00\x00", 0, 'unknown chunk type 0x02'];
        yield 'compressed chunk without checksum' => [$id . "\x00\x02\x00\x00ab", 3, 'bad block length'];
        yield 'stored chunk without checksum' => [$id . "\x01\x02\x00\x00ab", 0, 'checksum mismatch'];
        yield 'checksum mismatch' => [$id . substr($abc, 0, -1) . 'X', 3, 'checksum mismatch'];
        yield 'block length of more than 5 bytes' => [
            $id . self::snappyChunk(0x00, "\x80\x80\x80\x80\x80\x00"),
            100,
            'bad block length',
        ];
        yield 'compressed block above 65536' => [
            $id . self::snappyChunk(0x00, "\x81\x80\x04"),
            100000,
            'a chunk of 65537 bytes is above the limit of 65536',
        ];
        yield 'stored block above 65536' => [
            $id . self::snappyChunk(0x01, str_repeat('a', 65537)),
            100000,
            'a chunk of 65537 bytes is above the limit of 65536',
        ];
        yield 'compressed block above the declared size' => [
            $id . self::snappyChunk(0x00, "\x80\x80\x01"),
            100,
            'holds more than its uncompressedSize 100',
        ];
        yield 'compressed block above the rest of the declared size' => [
            $id . $abc . self::snappyChunk(0x00, "\x03"),
            5,
            'holds more than its uncompressedSize 5',
        ];
        yield 'less than the declared size' => [$id . $abc, 4, 'holds 3 bytes but declares uncompressedSize 4'];
    }

    #[DataProvider('snappyGuardProvider')]
    public function testSnappyGuard(string $body, int $size, string $message): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage($message);

        (new SnappyFramedDecoder(self::neverCalled()))->decode($body, $size);
    }

    public function testSnappySkippableChunksAreSkippedAndAnEmptyBodyIsEmpty(): void
    {
        $decoder = new SnappyFramedDecoder(self::neverCalled());
        // Skippable (0x80) and padding (0xfe) chunks around the data.
        $body = "\xff\x06\x00\x00sNaPpY" . "\x80\x01\x00\x00x" . self::snappyChunk(0x01, 'abc') . "\xfe\x00\x00\x00";

        $this->assertSame('abc', $decoder->decode($body, 3));
        $this->assertSame('', $decoder->decode('', 0));
    }

    public function testLz4BlockAndContentChecksumsAreAccepted(): void
    {
        $checksum = static fn (string $data): string => pack('V', (int) hexdec(hash('xxh32', $data)));
        $frame = self::lz4Frame(
            0x74,
            0x40,
            self::lz4Stored('abc') . $checksum('abc') . pack('V', 0) . $checksum('abc')
        );

        $this->assertSame('abc', (new Lz4FrameDecoder(self::neverCalled()))->decode($frame, 3));
    }

    public function testZstdZeroDictionaryIdMeansNoDictionary(): void
    {
        $decoder = new ZstdFrameDecoder(
            static fn (): object => new stdClass(),
            static fn (): string => 'abc'
        );

        $this->assertSame('abc', $decoder->decode("\x28\xb5\x2f\xfd\x01\x00\x00" . self::zstdBlock(0, 'abc', true), 3));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function lz4GuardProvider(): iterable
    {
        $stored = self::lz4Stored('abc');
        $end = pack('V', 0);
        $frame = self::lz4Frame(0x60, 0x40, $stored . $end);

        yield 'not a frame' => ['garbage', 3, 'it is not an LZ4 frame'];
        yield 'version bits' => [self::lz4Frame(0x20, 0x40, $stored . $end), 3, 'bad frame descriptor'];
        yield 'reserved flag bit' => [self::lz4Frame(0x62, 0x40, $stored . $end), 3, 'bad frame descriptor'];
        yield 'reserved block size bit' => [self::lz4Frame(0x60, 0x41, $stored . $end), 3, 'bad frame descriptor'];
        yield 'block size code below 4' => [self::lz4Frame(0x60, 0x30, $stored . $end), 3, 'bad frame descriptor'];
        yield 'dependent blocks' => [self::lz4Frame(0x40, 0x40, $stored . $end), 3, 'dependent blocks'];
        yield 'dictionary' => [self::lz4Frame(0x61, 0x40, $stored . $end), 3, 'uses a dictionary'];
        yield 'content size' => [
            self::lz4Frame(0x68, 0x40, $stored . $end, pack('P', 4)),
            3,
            'declares a content size that differs from the uncompressedSize 3',
        ];
        yield 'header checksum' => [
            substr_replace($frame, chr(ord($frame[6]) ^ 1), 6, 1),
            3,
            'header checksum mismatch',
        ];
        yield 'truncated frame' => [substr($frame, 0, -4), 3, 'truncated frame'];
        yield 'empty block' => [self::lz4Frame(0x60, 0x40, pack('V', 0x80000000) . $end), 3, 'bad block size'];
        yield 'block above the maximum of the frame' => [
            self::lz4Frame(0x60, 0x40, self::lz4Stored(str_repeat('a', 65537)) . $end),
            65537,
            'bad block size',
        ];
        yield 'block checksum' => [
            self::lz4Frame(0x70, 0x40, $stored . pack('V', 1) . $end),
            3,
            'block checksum mismatch',
        ];
        yield 'stored block above the declared size' => [$frame, 2, 'holds more than its uncompressedSize 2'];
        // lz4_uncompress() reads a maximum of 0 as no maximum, so it must not get one.
        yield 'compressed block after the declared size is full' => [
            self::lz4Frame(0x60, 0x40, $stored . pack('V', 1) . 'x' . $end),
            3,
            'holds more than its uncompressedSize 3',
        ];
        yield 'content checksum' => [
            self::lz4Frame(0x64, 0x40, $stored . $end . pack('V', 1)),
            3,
            'content checksum mismatch',
        ];
        yield 'bytes after the frame' => [$frame . 'x', 3, 'bytes follow the frame'];
        yield 'less than the declared size' => [$frame, 4, 'holds 3 bytes but declares uncompressedSize 4'];
    }

    #[DataProvider('lz4GuardProvider')]
    public function testLz4Guard(string $body, int $size, string $message): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage($message);

        (new Lz4FrameDecoder(self::neverCalled()))->decode($body, $size);
    }

    public function testLz4StoredBlockIsCopied(): void
    {
        $frame = self::lz4Frame(0x60, 0x40, self::lz4Stored('abc') . self::lz4Stored('def') . pack('V', 0));

        $this->assertSame('abcdef', (new Lz4FrameDecoder(self::neverCalled()))->decode($frame, 6));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function lz4MaximumProvider(): iterable
    {
        yield 'the rest of the declared size' => [30, 20];
        yield 'the block maximum of the frame' => [100000, 65536];
    }

    #[DataProvider('lz4MaximumProvider')]
    public function testLz4BlockGetsABoundedMaximum(int $size, int $maximum): void
    {
        $calls = [];
        $fake = static function (string $data, int $max, int $offset) use (&$calls): string {
            $calls[] = [$data, $max, $offset];

            return str_repeat('b', 20);
        };
        $frame = self::lz4Frame(0x60, 0x40, self::lz4Stored(str_repeat('a', 10)) . pack('V', 1) . 'x' . pack('V', 0));

        try {
            (new Lz4FrameDecoder($fake))->decode($frame, $size);
        } catch (DeserializationException) {
            // The larger declared size is not reached; only the arguments matter here.
        }

        $this->assertSame([["\0\0\0\0x", $maximum, 4]], $calls);
    }

    /**
     * Each block of the fake output is 10 bytes.
     *
     * @return iterable<string, array{string, int, string}>
     */
    public static function zstdGuardProvider(): iterable
    {
        $magic = "\x28\xb5\x2f\xfd";
        $header = $magic . "\x00\x00";
        $last = self::zstdBlock(0, 'abc', true);

        yield 'not a frame' => ['garbage', 10, 'it is not a zstd frame'];
        yield 'reserved header bit' => [$magic . "\x08\x00" . $last, 10, 'reserved bit set'];
        yield 'dictionary' => [$magic . "\x01\x00\x07" . $last, 10, 'uses a dictionary'];
        yield 'content size' => [
            $magic . "\x20\x0b" . $last,
            10,
            'declares a content size that differs from the uncompressedSize 10',
        ];
        yield '8 byte content size' => [
            $magic . "\xe0" . str_repeat("\xff", 8),
            10,
            'declares a content size that differs',
        ];
        yield 'window' => [$magic . "\x00\x70", 10, 'window of 16777216 bytes, above the limit of 8388608'];
        yield 'window mantissa' => [$magic . "\x00\x69", 10, 'window of 9437184 bytes, above the limit of 8388608'];
        // The window passes, as the declared size is as large. The frame then ends.
        yield 'window up to the declared size' => [$magic . "\x00\x69", 9437184, 'truncated frame'];
        yield 'reserved block type' => [$header . self::zstdBlock(3, 'abc', true), 10, 'bad block header'];
        yield 'block above 128 KiB' => [
            $header . self::zstdBlock(0, str_repeat('a', 131073), true),
            10,
            'bad block header',
        ];
        yield 'missing checksum' => [$magic . "\x04\x00" . $last, 10, 'truncated frame'];
        yield 'bytes after the frame' => [$header . $last . 'x', 10, 'bytes follow the frame'];
        yield 'output above the declared size stops at once' => [
            $header . self::zstdBlock(0, 'abc', false) . $last,
            5,
            'holds more than its uncompressedSize 5',
        ];
        yield 'less than the declared size' => [$header . $last, 11, 'holds 10 bytes but declares uncompressedSize 11'];
    }

    #[DataProvider('zstdGuardProvider')]
    public function testZstdGuard(string $body, int $size, string $message): void
    {
        $decoder = new ZstdFrameDecoder(
            static fn (): object => new stdClass(),
            static fn (): string => str_repeat('a', 10)
        );

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage($message);

        $decoder->decode($body, $size);
    }

    public function testZstdContextThatCannotBeCreatedThrowsWithoutAWarning(): void
    {
        $init = static function (): bool {
            trigger_error('no context', E_USER_WARNING);

            return false;
        };
        $decoder = new ZstdFrameDecoder($init, self::neverCalled());

        $this->assertCorruptWithoutWarning(
            static fn (): string => $decoder->decode(self::bytes(self::ZSTD_REPEATED), 320)
        );
    }

    public function testZstdRleBlockIsOneByteInTheFrame(): void
    {
        $slices = [];
        $add = static function (object $context, string $slice) use (&$slices): string {
            $slices[] = bin2hex($slice);

            return str_repeat('a', 300);
        };
        $decoder = new ZstdFrameDecoder(static fn (): object => new stdClass(), $add);

        $this->assertSame(str_repeat('a', 300), $decoder->decode(self::bytes(self::ZSTD_RLE), 300));
        $this->assertSame([self::ZSTD_RLE], $slices);
    }

    public function testZstdRleBlockIsDecoded(): void
    {
        $this->requireCodec(self::ZSTD);

        $this->assertSame(str_repeat('a', 300), self::decode(self::ZSTD, self::bytes(self::ZSTD_RLE), 300));
    }

    /**
     * @param Closure(): string $decode
     */
    private function assertCorruptWithoutWarning(Closure $decode): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $decode();
            self::fail('Corrupt data must be rejected');
        } catch (DeserializationException $e) {
            $this->assertStringContainsString('sub-batch', $e->getMessage());
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
    }

    private function assertBothPathsFail(string $chunk, string $message): void
    {
        $paths = [
            static fn (): array => OsirisChunkParser::parse($chunk),
            static fn (): array => iterator_to_array(OsirisChunkParser::parseMessages($chunk), false),
        ];
        foreach ($paths as $path) {
            try {
                $path();
                self::fail('The chunk must be rejected');
            } catch (DeserializationException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    private function requireCodec(int $codec): void
    {
        [$extension, $function] = [
            self::SNAPPY => ['snappy', 'snappy_uncompress'],
            self::LZ4 => ['lz4', 'lz4_uncompress'],
            self::ZSTD => ['zstd 0.15.0 or later', 'zstd_uncompress_add'],
        ][$codec];
        if (!function_exists($function)) {
            $this->markTestSkipped("Real decoding needs ext-$extension, which is not loaded.");
        }
    }

    private static function decode(int $codec, string $body, int $size): string
    {
        return match ($codec) {
            self::SNAPPY => SnappyFramedDecoder::create()->decode($body, $size),
            self::LZ4 => Lz4FrameDecoder::create()->decode($body, $size),
            default => ZstdFrameDecoder::create()->decode($body, $size),
        };
    }

    private static function neverCalled(): Closure
    {
        return static function (): string {
            self::fail('The extension must not be called');
        };
    }

    /**
     * A snappy chunk with the masked CRC-32C of $data (right for a stored chunk only).
     */
    private static function snappyChunk(int $type, string $data): string
    {
        $crc = (int) hexdec(hash('crc32c', $data));
        $masked = ((($crc >> 15) | ($crc << 17)) + 0xa282ead8) & 0xffffffff;

        return pack('V', $type | ((strlen($data) + 4) << 8)) . pack('V', $masked) . $data;
    }

    /**
     * An LZ4 frame with a valid header checksum.
     */
    private static function lz4Frame(int $flags, int $blockCode, string $rest, string $contentSize = ''): string
    {
        $descriptor = pack('CC', $flags, $blockCode) . $contentSize;
        $checksum = chr(((int) hexdec(hash('xxh32', $descriptor)) >> 8) & 0xff);

        return "\x04\x22\x4d\x18" . $descriptor . $checksum . $rest;
    }

    private static function lz4Stored(string $data): string
    {
        return pack('V', 0x80000000 | strlen($data)) . $data;
    }

    private static function zstdBlock(int $type, string $content, bool $last): string
    {
        return substr(pack('V', (strlen($content) << 3) | ($type << 1) | (int) $last), 0, 3) . $content;
    }

    private static function bytes(string $hex): string
    {
        return (string) hex2bin($hex);
    }

    /**
     * A chunk with one sub-batch entry.
     */
    private static function chunk(int $codec, int $records, int $uncompressedSize, string $body): string
    {
        $data = pack('CnNN', 0x80 | ($codec << 4), $records, $uncompressedSize, strlen($body)) . $body;

        return pack('CCnNJJJNNNN', 0x50, 0, 1, $records, 1234567890, 1, 0, crc32($data), strlen($data), 0, 0) . $data;
    }
}

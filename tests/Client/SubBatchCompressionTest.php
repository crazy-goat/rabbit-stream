<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\ChunkEntry;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Internal\Compression\Lz4FrameDecoder;
use CrazyGoat\RabbitStream\Internal\Compression\SnappyFramedDecoder;
use CrazyGoat\RabbitStream\Internal\Compression\ZstdFrameDecoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
     * @return iterable<string, array{\Closure, string}>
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
    public function testMissingExtensionIsNamed(\Closure $decode, string $message): void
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
     * Headers that declare too much. The fake extension functions fail the test when
     * called, so these run without the extensions.
     *
     * @return iterable<string, array{int, string, int, string}>
     */
    public static function oversizedHeaderProvider(): iterable
    {
        $identifier = "\xff\x06\x00\x00sNaPpY";
        yield 'snappy preamble above the declared size' => [
            self::SNAPPY,
            $identifier . "\x00\x07\x00\x00" . "\x00\x00\x00\x00" . "\x80\x80\x01",
            100,
            'holds more than its uncompressedSize 100',
        ];
        yield 'snappy preamble above the chunk limit' => [
            self::SNAPPY,
            $identifier . "\x00\x09\x00\x00" . "\x00\x00\x00\x00" . "\xff\xff\xff\xff\x0f",
            100,
            'above the limit of 65536',
        ];
        yield 'snappy raw block without framing' => [
            self::SNAPPY,
            "\x05\x10hello",
            5,
            'does not start with the snappy framing stream identifier',
        ];
        yield 'lz4 content size' => [
            self::LZ4,
            self::bytes(self::LZ4_CHECKSUMS),
            42,
            'declares a content size that differs from the uncompressedSize 42',
        ];
        yield 'lz4 dependent blocks' => [
            self::LZ4,
            "\x04\x22\x4d\x18\x40\x40\x00",
            5,
            'dependent blocks, which are not supported',
        ];
        yield 'zstd content size' => [
            self::ZSTD,
            self::bytes(self::ZSTD_CLI_REPEATED),
            319,
            'declares a content size that differs from the uncompressedSize 319',
        ];
        yield 'zstd 8 byte content size' => [
            self::ZSTD,
            "\x28\xb5\x2f\xfd\xe0" . str_repeat("\xff", 8),
            320,
            'declares a content size that differs',
        ];
        yield 'zstd window' => [
            self::ZSTD,
            "\x28\xb5\x2f\xfd\x00\x70",
            320,
            'needs a window of 16777216 bytes, above the limit of 8388608',
        ];
        yield 'zstd dictionary' => [
            self::ZSTD,
            "\x28\xb5\x2f\xfd\x01\x58\x07",
            320,
            'uses a dictionary',
        ];
    }

    #[DataProvider('oversizedHeaderProvider')]
    public function testHeaderIsRejectedBeforeTheExtensionIsCalled(
        int $codec,
        string $body,
        int $size,
        string $message
    ): void {
        $never = static function (): string {
            self::fail('The extension must not be called');
        };

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage($message);

        match ($codec) {
            self::SNAPPY => (new SnappyFramedDecoder($never))->decode($body, $size),
            self::LZ4 => (new Lz4FrameDecoder($never))->decode($body, $size),
            default => (new ZstdFrameDecoder($never, $never))->decode($body, $size),
        };
    }

    public function testUncompressedSnappyChunkAndSkippableChunksAreRead(): void
    {
        $never = static function (): string {
            self::fail('The extension must not be called');
        };
        // A padding chunk (0xfe) after the data.
        $body = self::bytes(self::SNAPPY_RECORDS) . "\xfe\x02\x00\x00\x00\x00";

        $this->assertSame(
            self::bytes(self::RECORDS),
            (new SnappyFramedDecoder($never))->decode($body, 43)
        );
    }

    public function testSnappyChecksumMismatchIsRejected(): void
    {
        $body = substr_replace(self::bytes(self::SNAPPY_RECORDS), 'X', -1);

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('SNAPPY sub-batch is corrupt: checksum mismatch');

        (new SnappyFramedDecoder(static fn (): string => ''))->decode($body, 43);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function truncatedProvider(): iterable
    {
        yield 'snappy' => [self::SNAPPY, substr(self::bytes(self::SNAPPY_RECORDS), 0, -1)];
        yield 'lz4 without end mark' => [self::LZ4, substr(self::bytes(self::LZ4_RECORDS), 0, -4)];
        yield 'zstd without checksum' => [self::ZSTD, substr(self::bytes(self::ZSTD_RECORDS), 0, -4)];
    }

    #[DataProvider('truncatedProvider')]
    public function testTruncatedStreamIsRejected(int $codec, string $body): void
    {
        $fake = static fn (): string => str_repeat('a', 43);

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('truncated');

        match ($codec) {
            self::SNAPPY => (new SnappyFramedDecoder($fake))->decode($body, 43),
            self::LZ4 => (new Lz4FrameDecoder($fake))->decode($body, 43),
            default => (new ZstdFrameDecoder(static fn (): object => new \stdClass(), $fake))->decode($body, 43),
        };
    }

    /**
     * @param \Closure(): string $decode
     */
    private function assertCorruptWithoutWarning(\Closure $decode): void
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

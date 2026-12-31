<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal\Compression;

use CrazyGoat\RabbitStream\Exception\DeserializationException;

/**
 * Decodes the Snappy framing format, which the Java client (SnappyFramedOutputStream) and
 * the Go client (snappy.NewBufferedWriter) write. ext-snappy decodes only raw blocks, so
 * the framing is read here and each block goes to snappy_uncompress().
 *
 * @see https://github.com/google/snappy/blob/main/framing_format.txt
 * @internal
 */
final class SnappyFramedDecoder
{
    private const STREAM_IDENTIFIER = "\xff\x06\x00\x00sNaPpY";
    private const MAX_CHUNK_DATA = 65536;

    public function __construct(private readonly ?\Closure $uncompress)
    {
    }

    public static function create(): self
    {
        return new self(ExtensionCall::find('snappy_uncompress'));
    }

    /**
     * @param int $size Declared uncompressed size. The caller has checked it against its budget.
     * @throws DeserializationException If the extension is missing, the stream is malformed or
     *                                  corrupt, or it does not hold exactly $size bytes.
     */
    public function decode(string $data, int $size): string
    {
        $uncompress = ExtensionCall::require($this->uncompress, 'a SNAPPY', 'snappy');
        $length = strlen($data);
        if ($length > 0 && !str_starts_with($data, self::STREAM_IDENTIFIER)) {
            throw new DeserializationException(
                'SNAPPY sub-batch is corrupt: it does not start with the snappy framing stream identifier'
            );
        }

        $output = '';
        $pos = 0;
        while ($pos < $length) {
            if ($length - $pos < 4) {
                throw self::corrupt('truncated chunk header');
            }
            $type = ord($data[$pos]);
            $chunkLength = ord($data[$pos + 1]) | (ord($data[$pos + 2]) << 8) | (ord($data[$pos + 3]) << 16);
            $pos += 4;
            if ($chunkLength > $length - $pos) {
                throw self::corrupt('truncated chunk');
            }
            $chunk = substr($data, $pos, $chunkLength);
            $pos += $chunkLength;

            if ($type === 0xff) {
                if ($chunk !== 'sNaPpY') {
                    throw self::corrupt('bad stream identifier');
                }
                continue;
            }
            // 0x80 to 0xfe are skippable chunks, padding included.
            if ($type >= 0x80) {
                continue;
            }
            if ($type > 0x01) {
                throw self::corrupt(sprintf('unknown chunk type 0x%02x', $type));
            }
            if ($chunkLength < 4) {
                throw self::corrupt('chunk without checksum');
            }

            $body = substr($chunk, 4);
            // The size of the block is checked before anything allocates it.
            $blockSize = $type === 0x00 ? self::preamble($body) : strlen($body);
            if ($blockSize > self::MAX_CHUNK_DATA) {
                throw self::corrupt(sprintf('a chunk of %d bytes is above the limit of 65536', $blockSize));
            }
            if ($blockSize > $size - strlen($output)) {
                throw new DeserializationException(sprintf(
                    'SNAPPY sub-batch holds more than its uncompressedSize %d',
                    $size
                ));
            }
            $block = $type === 0x00 ? ExtensionCall::string('SNAPPY', $uncompress, $body) : $body;
            if (strlen($block) !== $blockSize) {
                throw self::corrupt('a block does not have the length it declares');
            }
            self::assertChecksum($block, substr($chunk, 0, 4));
            $output .= $block;
        }

        if (strlen($output) !== $size) {
            throw new DeserializationException(sprintf(
                'SNAPPY sub-batch holds %d bytes but declares uncompressedSize %d',
                strlen($output),
                $size
            ));
        }

        return $output;
    }

    /**
     * Reads the uncompressed length (a varint) at the start of a raw snappy block.
     */
    private static function preamble(string $block): int
    {
        $value = 0;
        for ($i = 0; $i < 5 && $i < strlen($block); $i++) {
            $byte = ord($block[$i]);
            $value |= ($byte & 0x7f) << (7 * $i);
            if ($byte < 0x80) {
                return $value;
            }
        }

        throw self::corrupt('bad block length');
    }

    private static function assertChecksum(string $block, string $stored): void
    {
        $crc = (int) hexdec(hash('crc32c', $block));
        $masked = ((($crc >> 15) | ($crc << 17)) + 0xa282ead8) & 0xffffffff;
        if (pack('V', $masked) !== $stored) {
            throw self::corrupt('checksum mismatch');
        }
    }

    private static function corrupt(string $reason): DeserializationException
    {
        return new DeserializationException('SNAPPY sub-batch is corrupt: ' . $reason);
    }
}

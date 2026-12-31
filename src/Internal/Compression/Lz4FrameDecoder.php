<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal\Compression;

use CrazyGoat\RabbitStream\Exception\DeserializationException;

/**
 * Decodes the LZ4 frame format, which the Java client (LZ4FrameOutputStream) and the Go
 * client (pierrec/lz4) write. lz4_uncompress_frame() of ext-lz4 grows its buffer without a
 * limit for a frame that declares no content size (both clients write such frames), so the
 * frame is read here and each block goes to lz4_uncompress() with a maximum output size.
 *
 * Not supported: dependent (linked) blocks, dictionaries, legacy and skippable frames.
 * The Java and Go clients write none of these.
 *
 * @see https://github.com/lz4/lz4/blob/dev/doc/lz4_Frame_format.md
 * @internal
 */
final class Lz4FrameDecoder
{
    private const MAGIC = "\x04\x22\x4d\x18";

    public function __construct(private readonly ?\Closure $uncompress)
    {
    }

    public static function create(): self
    {
        return new self(ExtensionCall::find('lz4_uncompress'));
    }

    /**
     * @param int $size Declared uncompressed size. The caller has checked it against its budget.
     * @throws DeserializationException If the extension is missing, the frame is malformed,
     *                                  corrupt or unsupported, or it does not hold exactly $size bytes.
     */
    public function decode(string $data, int $size): string
    {
        $uncompress = ExtensionCall::require($this->uncompress, 'an LZ4', 'lz4');

        $pos = 0;
        if (self::take($data, $pos, 4) !== self::MAGIC) {
            throw self::corrupt('it is not an LZ4 frame');
        }
        $descriptor = self::take($data, $pos, 2);
        $flags = ord($descriptor[0]);
        $blockCode = ord($descriptor[1]);
        if (($flags & 0xc0) !== 0x40 || ($flags & 0x02) !== 0 || ($blockCode & 0x8f) !== 0 || $blockCode < 0x40) {
            throw self::corrupt('bad frame descriptor');
        }
        if (($flags & 0x20) === 0) {
            throw new DeserializationException('LZ4 sub-batch uses dependent blocks, which are not supported');
        }
        if (($flags & 0x01) !== 0) {
            throw new DeserializationException('LZ4 sub-batch uses a dictionary, which is not supported');
        }
        $blockMax = 1 << (8 + 2 * ($blockCode >> 4));

        if (($flags & 0x08) !== 0) {
            $declared = self::take($data, $pos, 8);
            $descriptor .= $declared;
            // A content size above PHP_INT_MAX unpacks as negative, so it never equals $size.
            if (unpack('P', $declared) !== [1 => $size]) {
                throw new DeserializationException(sprintf(
                    'LZ4 sub-batch frame declares a content size that differs from the uncompressedSize %d',
                    $size
                ));
            }
        }
        if (ord(self::take($data, $pos, 1)) !== ((self::xxh32($descriptor) >> 8) & 0xff)) {
            throw self::corrupt('header checksum mismatch');
        }

        $output = '';
        while (true) {
            $word = self::uint32(self::take($data, $pos, 4));
            if ($word === 0) {
                break;
            }
            $stored = ($word & 0x80000000) !== 0;
            $length = $word & 0x7fffffff;
            if ($length === 0 || $length > $blockMax) {
                throw self::corrupt('bad block size');
            }
            $block = self::take($data, $pos, $length);
            if (($flags & 0x10) !== 0 && self::uint32(self::take($data, $pos, 4)) !== self::xxh32($block)) {
                throw self::corrupt('block checksum mismatch');
            }

            $max = min($blockMax, $size - strlen($output));
            if ($max <= 0 || ($stored && $length > $max)) {
                throw new DeserializationException(sprintf(
                    'LZ4 sub-batch holds more than its uncompressedSize %d',
                    $size
                ));
            }
            if (!$stored) {
                // With a maximum size, lz4_uncompress() reads the block at the given offset
                // and allocates that maximum. Offset 0 means 4 to it, hence the 4 bytes.
                $block = ExtensionCall::string('LZ4', $uncompress, "\0\0\0\0" . $block, $max, 4);
                if (strlen($block) > $max) {
                    throw self::corrupt('a block is larger than allowed');
                }
            }
            $output .= $block;
        }

        if (($flags & 0x04) !== 0 && self::uint32(self::take($data, $pos, 4)) !== self::xxh32($output)) {
            throw self::corrupt('content checksum mismatch');
        }
        if ($pos !== strlen($data)) {
            throw self::corrupt('bytes follow the frame');
        }
        if (strlen($output) !== $size) {
            throw new DeserializationException(sprintf(
                'LZ4 sub-batch holds %d bytes but declares uncompressedSize %d',
                strlen($output),
                $size
            ));
        }

        return $output;
    }

    private static function take(string $data, int &$pos, int $length): string
    {
        if ($length > strlen($data) - $pos) {
            throw self::corrupt('truncated frame');
        }
        $bytes = substr($data, $pos, $length);
        $pos += $length;

        return $bytes;
    }

    private static function uint32(string $bytes): int
    {
        return (int) hexdec(bin2hex(strrev($bytes)));
    }

    private static function xxh32(string $data): int
    {
        return (int) hexdec(hash('xxh32', $data));
    }

    private static function corrupt(string $reason): DeserializationException
    {
        return new DeserializationException('LZ4 sub-batch is corrupt: ' . $reason);
    }
}

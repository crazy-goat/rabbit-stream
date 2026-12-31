<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal\Compression;

use Closure;
use CrazyGoat\RabbitStream\Exception\DeserializationException;

/**
 * Decodes one zstd frame, as the Java client (ZstdOutputStream) and the Go client
 * (klauspost/compress) write it. These streaming writers need not declare the content
 * size, and zstd_uncompress() of ext-zstd has no output limit then. The frame is therefore
 * walked here, and the incremental API gets one block at a time. A zstd block is at most
 * 128 KiB, so the output never passes the declared size by more than one block. The walk
 * also detects a truncated frame, which the incremental API does not report.
 *
 * Not supported: dictionaries, skippable frames, and more than one frame.
 *
 * @see https://www.rfc-editor.org/rfc/rfc8878
 * @internal
 */
final class ZstdFrameDecoder
{
    private const MAGIC = "\x28\xb5\x2f\xfd";
    private const MAX_BLOCK_SIZE = 131072;

    /**
     * Largest window accepted regardless of the content size. The decoder allocates the
     * window natively, outside the PHP memory limit. RFC 8878 recommends supporting 8 MB.
     */
    private const MIN_WINDOW_LIMIT = 8388608;

    public function __construct(private readonly ?Closure $init, private readonly ?Closure $add)
    {
    }

    public static function create(): self
    {
        return new self(ExtensionCall::find('zstd_uncompress_init'), ExtensionCall::find('zstd_uncompress_add'));
    }

    /**
     * @param int $size Declared uncompressed size. The caller has checked it against its budget.
     * @throws DeserializationException If the extension is missing, the frame is malformed,
     *                                  corrupt or unsupported, or it does not hold exactly $size bytes.
     */
    public function decode(string $data, int $size): string
    {
        // Both functions came with ext-zstd 0.15.0.
        $init = ExtensionCall::require($this->init, 'a ZSTD', 'zstd');
        $add = ExtensionCall::require($this->add, 'a ZSTD', 'zstd');

        $pos = 0;
        if (self::take($data, $pos, 4) !== self::MAGIC) {
            throw self::corrupt('it is not a zstd frame');
        }
        $checksum = self::readHeader($data, $pos, $size);

        set_error_handler(static fn (): bool => true);
        try {
            $context = $init();
        } finally {
            restore_error_handler();
        }
        if (!is_object($context)) {
            throw new DeserializationException('ZSTD sub-batch: the decompression context cannot be created');
        }

        $output = '';
        $sent = 0;
        do {
            $header = self::uintLe(self::take($data, $pos, 3));
            $last = ($header & 1) !== 0;
            $type = ($header >> 1) & 3;
            $blockSize = $header >> 3;
            if ($type === 3 || $blockSize > self::MAX_BLOCK_SIZE) {
                throw self::corrupt('bad block header');
            }
            // An RLE block holds one byte, which the decoder repeats.
            self::take($data, $pos, $type === 1 ? 1 : $blockSize);
            if ($last) {
                if ($checksum) {
                    self::take($data, $pos, 4);
                }
                if ($pos !== strlen($data)) {
                    throw self::corrupt('bytes follow the frame');
                }
            }

            $output .= ExtensionCall::string('ZSTD', $add, $context, substr($data, $sent, $pos - $sent));
            $sent = $pos;
            if (strlen($output) > $size) {
                throw new DeserializationException(sprintf(
                    'ZSTD sub-batch holds more than its uncompressedSize %d',
                    $size
                ));
            }
        } while (!$last);

        if (strlen($output) !== $size) {
            throw new DeserializationException(sprintf(
                'ZSTD sub-batch holds %d bytes but declares uncompressedSize %d',
                strlen($output),
                $size
            ));
        }

        return $output;
    }

    /**
     * Reads the frame header and checks the sizes it declares, before anything is allocated.
     *
     * @return bool Whether a content checksum follows the last block.
     */
    private static function readHeader(string $data, int &$pos, int $size): bool
    {
        $descriptor = ord(self::take($data, $pos, 1));
        $singleSegment = ($descriptor & 0x20) !== 0;
        if (($descriptor & 0x08) !== 0) {
            throw self::corrupt('reserved bit set in the frame header');
        }

        $window = 0;
        if (!$singleSegment) {
            $byte = ord(self::take($data, $pos, 1));
            $base = 1 << (10 + ($byte >> 3));
            $window = $base + ($base >> 3) * ($byte & 7);
        }
        $dictionaryLength = [0, 1, 2, 4][$descriptor & 3];
        // No field and a zero dictionary ID both read as 0: no dictionary.
        if (self::uintLe(self::take($data, $pos, $dictionaryLength)) !== 0) {
            throw new DeserializationException('ZSTD sub-batch uses a dictionary, which is not supported');
        }

        $fieldLength = [$singleSegment ? 1 : 0, 2, 4, 8][$descriptor >> 6];
        if ($fieldLength > 0) {
            // A content size above PHP_INT_MAX comes out negative, so it never equals $size.
            $contentSize = self::uintLe(self::take($data, $pos, $fieldLength)) + ($fieldLength === 2 ? 256 : 0);
            if ($contentSize !== $size) {
                throw new DeserializationException(sprintf(
                    'ZSTD sub-batch frame declares a content size that differs from the uncompressedSize %d',
                    $size
                ));
            }
        }

        $limit = max(self::MIN_WINDOW_LIMIT, $size);
        if ($window > $limit) {
            throw new DeserializationException(sprintf(
                'ZSTD sub-batch needs a window of %d bytes, above the limit of %d',
                $window,
                $limit
            ));
        }

        return ($descriptor & 0x04) !== 0;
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

    private static function uintLe(string $bytes): int
    {
        $value = 0;
        for ($i = strlen($bytes) - 1; $i >= 0; $i--) {
            $value = ($value << 8) | ord($bytes[$i]);
        }

        return $value;
    }

    private static function corrupt(string $reason): DeserializationException
    {
        return new DeserializationException('ZSTD sub-batch is corrupt: ' . $reason);
    }
}

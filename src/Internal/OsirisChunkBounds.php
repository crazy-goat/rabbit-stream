<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use CrazyGoat\RabbitStream\Exception\DeserializationException;

/**
 * Bounds-checked reads and offset/entry-limit assertions used by
 * {@see \CrazyGoat\RabbitStream\Client\OsirisChunkParser}.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class OsirisChunkBounds
{
    /**
     * Read a uint8 at $pos in $data (of known length $len), matching
     * ReadBuffer::getUint8()'s bounds-check exception exactly, and advance $pos.
     */
    public static function readUint8At(string $data, int $len, int &$pos): int
    {
        $available = $len - $pos;
        if ($available < 1) {
            throw new DeserializationException(sprintf(
                'Buffer underflow: need %d bytes at position %d, but only %d available',
                1,
                $pos,
                $available
            ));
        }
        $value = ord($data[$pos]);
        $pos++;
        return $value;
    }

    /**
     * Read a big-endian uint16 at $pos in $data (of known length $len), matching
     * ReadBuffer::getUint16()'s bounds-check exception exactly, and advance $pos.
     */
    public static function readUint16At(string $data, int $len, int &$pos): int
    {
        $available = $len - $pos;
        if ($available < 2) {
            throw new DeserializationException(sprintf(
                'Buffer underflow: need %d bytes at position %d, but only %d available',
                2,
                $pos,
                $available
            ));
        }
        $unpacked = unpack('n', $data, $pos);
        if ($unpacked === false) {
            throw new DeserializationException('Failed to unpack uint16 at position ' . $pos);
        }
        $pos += 2;
        return $unpacked[1];
    }

    /**
     * Read a big-endian uint32 at $pos in $data (of known length $len), matching
     * ReadBuffer::getUint32()'s bounds-check exception exactly, and advance $pos.
     */
    public static function readUint32At(string $data, int $len, int &$pos): int
    {
        $available = $len - $pos;
        if ($available < 4) {
            throw new DeserializationException(sprintf(
                'Buffer underflow: need %d bytes at position %d, but only %d available',
                4,
                $pos,
                $available
            ));
        }
        $unpacked = unpack('N', $data, $pos);
        if ($unpacked === false) {
            throw new DeserializationException('Failed to unpack uint32 at position ' . $pos);
        }
        $pos += 4;
        return $unpacked[1];
    }

    /**
     * Read $length bytes at $pos in $data (of known length $len), matching
     * ReadBuffer::readBytes()'s exceptions exactly, and advance $pos.
     */
    public static function readBytesAt(string $data, int $len, int &$pos, int $length): string
    {
        if ($length < 0) {
            throw new DeserializationException(
                sprintf('Invalid read length %d at position %d', $length, $pos)
            );
        }
        $available = $len - $pos;
        if ($length > $available) {
            throw new DeserializationException(
                sprintf(
                    'Buffer underflow: need %d bytes at position %d, but only %d available',
                    $length,
                    $pos,
                    $available
                )
            );
        }
        $result = substr($data, $pos, $length);
        $pos += $length;
        return $result;
    }

    /**
     * Same bounds-check and $pos advance as readBytesAt(), but returns the
     * (pre-advance) start position instead of substr()-ing the bytes out — used by
     * parseRawViews() to validate an entry's range without copying it.
     */
    public static function checkBytesAt(int $len, int &$pos, int $length): int
    {
        if ($length < 0) {
            throw new DeserializationException(
                sprintf('Invalid read length %d at position %d', $length, $pos)
            );
        }
        $available = $len - $pos;
        if ($length > $available) {
            throw new DeserializationException(
                sprintf(
                    'Buffer underflow: need %d bytes at position %d, but only %d available',
                    $length,
                    $pos,
                    $available
                )
            );
        }
        $start = $pos;
        $pos += $length;
        return $start;
    }

    /**
     * Rejects the record at index $recordCount (0-based) when its offset,
     * $chunkFirstOffset + $recordCount, does not fit in an int. Called before each
     * yield, so a chunk that holds more records than it declares fails with a
     * DeserializationException instead of a float offset.
     */
    public static function assertOffsetFits(int $recordCount, int $chunkFirstOffset): void
    {
        if ($recordCount > PHP_INT_MAX - $chunkFirstOffset) {
            throw new DeserializationException(sprintf(
                'Chunk record %d starting at offset %d exceeds PHP_INT_MAX',
                $recordCount,
                $chunkFirstOffset
            ));
        }
    }

    public static function entryLimitExceeded(int $maxEntriesPerChunk): DeserializationException
    {
        return new DeserializationException(sprintf(
            'Chunk contains more than %d entries (the maximum allowed per chunk)',
            $maxEntriesPerChunk
        ));
    }
}

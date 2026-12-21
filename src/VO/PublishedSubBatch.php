<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\VO;

use CrazyGoat\RabbitStream\Buffer\ToArrayInterface;
use CrazyGoat\RabbitStream\Buffer\ToStreamBufferInterface;
use CrazyGoat\RabbitStream\Buffer\WriteBuffer;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;

/**
 * A sub-batch entry published in a Publish v1 frame.
 *
 * The broker stores a sub-batch entry as one Osiris sub-batch and confirms only
 * its lead publishing id. The body is the compressed concatenation of inner
 * records, each encoded as a uint32 length prefix followed by the record bytes.
 *
 * Wire layout after the publishing id:
 *   1 byte  - bit 7 = 1 (sub-batch), bits 6-4 = codec, bits 3-0 = 0
 *   2 bytes - number of records (uint16)
 *   4 bytes - uncompressed record bytes length (uint32)
 *   4 bytes - compressed body length (uint32)
 *   N bytes - compressed body
 */
class PublishedSubBatch implements ToStreamBufferInterface, ToArrayInterface
{
    public const CODEC_NONE = 0;
    public const CODEC_GZIP = 1;
    private const UINT16_MAX = 65535;
    private const UINT32_MAX = 4294967295;

    public function __construct(
        private readonly int $publishingId,
        private readonly int $messageCount,
        private readonly int $uncompressedSize,
        private readonly string $compressedData,
        private readonly int $codec = self::CODEC_GZIP,
    ) {
    }

    public function toStreamBuffer(): WriteBuffer
    {
        return new WriteBuffer($this->toWire());
    }

    /**
     * Encode the complete publish entry: publishingId(uint64) followed by the
     * sub-batch header and body.
     */
    public function toWire(): string
    {
        if ($this->publishingId < 0) {
            throw new InvalidArgumentException(
                "Value {$this->publishingId} is out of range for uint64 (0 to " . PHP_INT_MAX . ")"
            );
        }
        if ($this->messageCount < 1 || $this->messageCount > self::UINT16_MAX) {
            throw new InvalidArgumentException(
                "Value {$this->messageCount} is out of range for sub-batch message count (1 to "
                . self::UINT16_MAX . ")"
            );
        }
        if ($this->uncompressedSize < 0 || $this->uncompressedSize > self::UINT32_MAX) {
            throw new InvalidArgumentException(
                "Value {$this->uncompressedSize} is out of range for uint32 (0 to " . self::UINT32_MAX . ")"
            );
        }
        if ($this->codec < 0 || $this->codec > 7) {
            throw new InvalidArgumentException(
                "Value {$this->codec} is out of range for sub-batch codec (0 to 7)"
            );
        }

        $compressedSize = strlen($this->compressedData);
        if ($compressedSize > self::UINT32_MAX) {
            throw new InvalidArgumentException(
                "Value {$compressedSize} is out of range for uint32 (0 to " . self::UINT32_MAX . ")"
            );
        }

        $entryType = 0x80 | ($this->codec << 4);
        $header = pack('J', $this->publishingId)
            . pack('C', $entryType)
            . pack('n', $this->messageCount)
            . pack('N', $this->uncompressedSize)
            . pack('N', $compressedSize);

        return $header . $this->compressedData;
    }

    public function getPublishingId(): int
    {
        return $this->publishingId;
    }

    public function getMessageCount(): int
    {
        return $this->messageCount;
    }

    public function getUncompressedSize(): int
    {
        return $this->uncompressedSize;
    }

    public function getCompressedSize(): int
    {
        return strlen($this->compressedData);
    }

    public function getCodec(): int
    {
        return $this->codec;
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'publishingId' => $this->publishingId,
            'messageCount' => $this->messageCount,
            'uncompressedSize' => $this->uncompressedSize,
            'compressedSize' => $this->getCompressedSize(),
            'codec' => $this->codec,
            'data' => $this->compressedData,
        ];
    }
}

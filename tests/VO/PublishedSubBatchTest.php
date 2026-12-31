<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\VO;

use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\VO\PublishedSubBatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PublishedSubBatchTest extends TestCase
{
    public function testSerializesGzipSubBatchEntry(): void
    {
        $body = "\x1f\x8bcompressed";
        $batch = new PublishedSubBatch(7, 3, 42, $body);

        $expected = pack('J', 7)
            . pack('C', 0x90) // bit 7 = sub-batch, codec 1 (gzip) in bits 6-4
            . pack('n', 3)
            . pack('N', 42)
            . pack('N', strlen($body))
            . $body;

        $this->assertSame($expected, $batch->toWire());
        $this->assertSame($expected, $batch->toStreamBuffer()->getContents());
        $this->assertSame(7, $batch->getPublishingId());
        $this->assertSame(3, $batch->getMessageCount());
        $this->assertSame(42, $batch->getUncompressedSize());
        $this->assertSame(strlen($body), $batch->getCompressedSize());
        $this->assertSame(PublishedSubBatch::CODEC_GZIP, $batch->getCodec());
        $this->assertSame([
            'publishingId' => 7,
            'messageCount' => 3,
            'uncompressedSize' => 42,
            'compressedSize' => strlen($body),
            'codec' => PublishedSubBatch::CODEC_GZIP,
            'data' => $body,
        ], $batch->toArray());
    }

    public function testEncodesNoneCodecInHeaderBits(): void
    {
        $batch = new PublishedSubBatch(0, 1, 4, 'abcd', PublishedSubBatch::CODEC_NONE);

        $bytes = $batch->toWire();
        $headerByte = ord($bytes[8]);

        $this->assertSame(0x80, $headerByte);
        $this->assertSame(0, ($headerByte >> 4) & 0x07);
    }

    /**
     * @return iterable<string, array{0: PublishedSubBatch, 1: string}>
     */
    public static function invalidBatchProvider(): iterable
    {
        yield 'negative publishing id' => [new PublishedSubBatch(-1, 1, 4, ''), 'out of range for uint64'];
        yield 'zero message count' => [new PublishedSubBatch(0, 0, 4, ''), 'sub-batch message count'];
        yield 'too many messages' => [new PublishedSubBatch(0, 65536, 4, ''), 'sub-batch message count'];
        yield 'negative uncompressed size' => [new PublishedSubBatch(0, 1, -1, ''), 'out of range for uint32'];
        yield 'uncompressed size above uint32' => [
            new PublishedSubBatch(0, 1, 4294967296, ''),
            'out of range for uint32',
        ];
        yield 'codec above 7' => [new PublishedSubBatch(0, 1, 4, '', 8), 'out of range for sub-batch codec'];
        yield 'negative codec' => [new PublishedSubBatch(0, 1, 4, '', -1), 'out of range for sub-batch codec'];
    }

    #[DataProvider('invalidBatchProvider')]
    public function testRejectsOutOfRangeFields(PublishedSubBatch $batch, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $batch->toWire();
    }
}

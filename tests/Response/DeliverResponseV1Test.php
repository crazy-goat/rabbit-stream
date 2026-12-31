<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Response;

use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Response\DeliverResponseV1;
use Exception;
use PHPUnit\Framework\TestCase;

class DeliverResponseV1Test extends TestCase
{
    public function testDeserializesV1Frame(): void
    {
        $chunkBytes = 'test-chunk-data';
        $raw = pack('n', 0x0008)
            . pack('n', 1)
            . pack('C', 3)
            . $chunkBytes;

        $response = DeliverResponseV1::fromStreamBuffer(new ReadBuffer($raw));

        $this->assertInstanceOf(DeliverResponseV1::class, $response);
        $this->assertSame(3, $response->getSubscriptionId());
        $this->assertSame($chunkBytes, $response->getChunkBytes());
    }

    public function testDeserializesV2FrameReadsCommittedChunkId(): void
    {
        $chunkBytes = 'test-chunk-data';
        $committedChunkId = pack('J', 123456789);
        $raw = pack('n', 0x0008)
            . pack('n', 2)
            . pack('C', 7)
            . $committedChunkId
            . $chunkBytes;

        $response = DeliverResponseV1::fromStreamBuffer(new ReadBuffer($raw));

        $this->assertInstanceOf(DeliverResponseV1::class, $response);
        $this->assertSame(7, $response->getSubscriptionId());
        $this->assertSame($chunkBytes, $response->getChunkBytes());
        $this->assertSame(123456789, $response->getCommittedChunkId());
    }

    public function testAVersion1FrameHasNoCommittedChunkId(): void
    {
        $raw = "\x00\x08\x00\x01\x07chunk";

        $response = DeliverResponseV1::fromStreamBuffer(new ReadBuffer($raw));

        $this->assertInstanceOf(DeliverResponseV1::class, $response);
        $this->assertNull($response->getCommittedChunkId());
        $this->assertSame('chunk', $response->getChunkBytes());
    }

    public function testACommittedChunkIdAbovePhpIntMaxIsRejected(): void
    {
        $raw = "\x00\x08\x00\x02\x07" . str_repeat("\xff", 8) . 'chunk';

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('exceeds PHP_INT_MAX');

        DeliverResponseV1::fromStreamBuffer(new ReadBuffer($raw));
    }

    public function testThrowsOnWrongKey(): void
    {
        $raw = pack('n', 0x0003)
            . pack('n', 1)
            . pack('C', 1)
            . 'data';

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Unexpected command code');

        DeliverResponseV1::fromStreamBuffer(new ReadBuffer($raw));
    }

    public function testThrowsOnUnsupportedVersion3(): void
    {
        $raw = pack('n', 0x0008)
            . pack('n', 3)
            . pack('C', 1)
            . 'data';

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Unexpected version: 3');

        DeliverResponseV1::fromStreamBuffer(new ReadBuffer($raw));
    }

    public function testThrowsOnUnsupportedVersion99(): void
    {
        $raw = pack('n', 0x0008)
            . pack('n', 99)
            . pack('C', 1)
            . 'data';

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Unexpected version: 99');

        DeliverResponseV1::fromStreamBuffer(new ReadBuffer($raw));
    }
}

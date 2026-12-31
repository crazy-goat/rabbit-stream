<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Response;

use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Response\ResolveOffsetSpecResponseV1;
use Exception;
use PHPUnit\Framework\TestCase;

class ResolveOffsetSpecResponseV1Test extends TestCase
{
    public function testDeserializesCorrectly(): void
    {
        $raw = pack('n', 0x801f)    // key
            . pack('n', 1)          // version
            . pack('N', 7)          // correlationId
            . pack('n', 0x0001)     // responseCode OK
            . pack('n', 0x0004)     // offsetType (OFFSET = 4)
            . pack('J', 123456);    // offset (uint64 big-endian)

        $response = ResolveOffsetSpecResponseV1::fromStreamBuffer(new ReadBuffer($raw));

        $this->assertInstanceOf(ResolveOffsetSpecResponseV1::class, $response);
        $this->assertSame(7, $response->getCorrelationId());
        $this->assertSame(123456, $response->getOffset());
    }

    public function testRejectsNonOffsetOffsetType(): void
    {
        // OffsetType 5 (timestamp): the value must not come back as a plain offset (#1124).
        $raw = pack('n', 0x801f)
            . pack('n', 1)
            . pack('N', 7)
            . pack('n', 0x0001)
            . pack('n', 0x0005)
            . pack('J', 1797252830236);

        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Unexpected ResolveOffsetSpec response offset type 5');
        ResolveOffsetSpecResponseV1::fromStreamBuffer(new ReadBuffer($raw));
    }

    public function testFromArrayRejectsNonOffsetOffsetType(): void
    {
        $this->expectException(DeserializationException::class);
        $this->expectExceptionMessage('Unexpected ResolveOffsetSpec response offset type 5');
        ResolveOffsetSpecResponseV1::fromArray(['correlationId' => 7, 'offset' => 42, 'offsetType' => 5]);
    }

    public function testFromArrayAcceptsOffsetTypeFourAndMissingKey(): void
    {
        $withType = ResolveOffsetSpecResponseV1::fromArray(['correlationId' => 7, 'offset' => 42, 'offsetType' => 4]);
        $this->assertSame(42, $withType->getOffset());

        $withoutType = ResolveOffsetSpecResponseV1::fromArray(['correlationId' => 7, 'offset' => 43]);
        $this->assertSame(43, $withoutType->getOffset());
    }
    public function testThrowsOnErrorResponseCode(): void
    {
        $raw = pack('n', 0x801f)
            . pack('n', 1)
            . pack('N', 1)
            . pack('n', 0x0002); // Stream does not exist

        $this->expectException(Exception::class);
        ResolveOffsetSpecResponseV1::fromStreamBuffer(new ReadBuffer($raw));
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use Throwable;

/**
 * E2E tests for Connection::resolveOffsetSpec().
 *
 * The command exists since RabbitMQ 4.3. The gate below reads the broker's
 * advertised command versions and skips the suite on an older broker.
 *
 * The client advertises only Publish in ExchangeCommandVersions, so a passing
 * run also proves that the unadvertised v1 ResolveOffsetSpec frame (0x001f) is
 * accepted: the command is v1-only and advertising it crashes RabbitMQ
 * releases that never defined the key (3.13-4.2).
 */
class ResolveOffsetSpecE2ETest extends E2ETestCase
{
    private static bool $commandSupported = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        try {
            $connection = Connection::create(host: self::$host, port: self::$port);
            self::$commandSupported = isset(
                $connection->getSupportedCommandVersions()[KeyEnum::RESOLVE_OFFSET_SPEC->value]
            );
            $connection->close();
        } catch (Throwable) {
            self::$commandSupported = false;
        }
    }

    protected function setUp(): void
    {
        if (!self::$commandSupported) {
            $this->markTestSkipped(
                'ResolveOffsetSpec command (0x001f) is not supported by the server. ' .
                'This command requires RabbitMQ 4.3+.'
            );
        }
    }

    public function testResolveFirstLastAndNextOffset(): void
    {
        $connection = $this->createConnection();
        $stream = 'test-resolve-offsets-stream-' . uniqid();
        $connection->createStream($stream);

        try {
            $this->publishMessages($connection, $stream, 20);
            $stats = $connection->getStreamStats($stream);

            $this->assertSame(
                (int) $stats['first_chunk_id'],
                $connection->resolveOffsetSpec($stream, OffsetSpec::first())
            );
            $this->assertSame(
                (int) $stats['last_chunk_id'],
                $connection->resolveOffsetSpec($stream, OffsetSpec::last())
            );
            $this->assertSame(
                (int) $stats['committed_offset'] + 1,
                $connection->resolveOffsetSpec($stream, OffsetSpec::next())
            );
        } finally {
            $connection->deleteStream($stream);
            $connection->close();
        }
    }

    public function testResolveOnEmptyStream(): void
    {
        // GitHub #1125: on a stream with no messages every spec resolves
        // to 0, while getStreamStats() reports -1 chunk ids.
        $connection = $this->createConnection();
        $stream = 'test-resolve-empty-stream-' . uniqid();
        $connection->createStream($stream);

        try {
            $stats = $connection->getStreamStats($stream);
            $this->assertSame(-1, (int) $stats['first_chunk_id']);
            $this->assertSame(-1, (int) $stats['last_chunk_id']);

            $this->assertSame(0, $connection->resolveOffsetSpec($stream, OffsetSpec::first()));
            $this->assertSame(0, $connection->resolveOffsetSpec($stream, OffsetSpec::last()));
            $this->assertSame(0, $connection->resolveOffsetSpec($stream, OffsetSpec::next()));
            $this->assertSame(0, $connection->resolveOffsetSpec($stream, OffsetSpec::offset(0)));
        } finally {
            $connection->deleteStream($stream);
            $connection->close();
        }
    }

    public function testResolveOffsetAndTimestamp(): void
    {
        $connection = $this->createConnection();
        $stream = 'test-resolve-offset-timestamp-stream-' . uniqid();
        $connection->createStream($stream);

        try {
            $this->publishMessages($connection, $stream, 20);
            $stats = $connection->getStreamStats($stream);
            $firstChunkId = (int) $stats['first_chunk_id'];
            $lastChunkId = (int) $stats['last_chunk_id'];
            $endOffset = (int) $stats['committed_offset'] + 1;

            // An offset inside the stream resolves to the chunk that contains it.
            $this->assertSame(
                $firstChunkId,
                $connection->resolveOffsetSpec($stream, OffsetSpec::offset($firstChunkId))
            );
            $this->assertSame(
                $lastChunkId,
                $connection->resolveOffsetSpec($stream, OffsetSpec::offset($endOffset - 1))
            );

            // At or past the end the answer is the next offset to be written.
            $this->assertSame(
                $endOffset,
                $connection->resolveOffsetSpec($stream, OffsetSpec::offset($endOffset))
            );
            $this->assertSame(
                $endOffset,
                $connection->resolveOffsetSpec($stream, OffsetSpec::offset($endOffset + 100))
            );

            // A timestamp before every chunk resolves to the first chunk; one
            // after the last chunk resolves to the next offset to be written.
            $this->assertSame(
                $firstChunkId,
                $connection->resolveOffsetSpec($stream, OffsetSpec::timestamp(0))
            );
            $this->assertSame(
                $endOffset,
                $connection->resolveOffsetSpec($stream, OffsetSpec::timestamp((int) (microtime(true) * 1000) + 60_000))
            );
        } finally {
            $connection->deleteStream($stream);
            $connection->close();
        }
    }

    public function testResolveOffsetSpecAcceptsProperties(): void
    {
        $connection = $this->createConnection();
        $stream = 'test-resolve-properties-stream-' . uniqid();
        $connection->createStream($stream);

        try {
            $this->publishMessages($connection, $stream, 20);

            $defaults = $connection->resolveOffsetSpec($stream, OffsetSpec::last());
            $chunkSelector = $connection->resolveOffsetSpec(
                $stream,
                OffsetSpec::last(),
                ['chunk_selector' => 'all']
            );
            $filters = $connection->resolveOffsetSpec(
                $stream,
                OffsetSpec::last(),
                ['filter.0' => 'important', 'match-unfiltered' => 'true']
            );

            $this->assertSame($defaults, $chunkSelector);
            $this->assertSame($defaults, $filters);
        } finally {
            $connection->deleteStream($stream);
            $connection->close();
        }
    }

    private function publishMessages(Connection $connection, string $stream, int $count): void
    {
        $producer = $connection->createProducer($stream);

        try {
            for ($i = 0; $i < $count; $i++) {
                $producer->send("message-{$i}");
            }
            $producer->waitForConfirms();
        } finally {
            $producer->close();
        }
    }
}

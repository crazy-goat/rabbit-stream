<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use Exception;

class CompressedPublishE2ETest extends E2ETestCase
{
    private ?Connection $connection = null;
    private string $streamName;

    protected function setUp(): void
    {
        $this->connection = $this->createConnection();
        $this->streamName = 'test-compressed-publish-' . uniqid();
        $this->connection->createStream($this->streamName);
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection) {
            try {
                $this->connection->deleteStream($this->streamName);
            } catch (Exception) {
            }
            $this->connection->close();
        }
    }

    public function testCompressedBatchIsReadBackWithSameMessagesOffsetsAndOrder(): void
    {
        $connection = $this->requireConnection();

        /** @var list<ConfirmationStatus> $confirmed */
        $confirmed = [];
        $producer = $connection->createProducer(
            $this->streamName,
            onConfirm: static function (ConfirmationStatus $status) use (&$confirmed): void {
                $confirmed[] = $status;
            },
        );

        $messages = [];
        for ($i = 0; $i < 100; $i++) {
            $messages[] = sprintf('message-%04d-%s', $i, str_repeat('compressible-data-', 20));
        }

        $producer->sendBatchCompressed($messages);
        $producer->waitForConfirms(timeout: 10.0);
        $producer->close();

        $this->assertCount(count($messages), $confirmed, 'every message must get its own confirmation');
        $confirmedIds = [];
        foreach ($confirmed as $status) {
            $this->assertTrue($status->isConfirmed());
            $id = $status->getPublishingId();
            $this->assertNotNull($id);
            $confirmedIds[] = $id;
        }
        sort($confirmedIds);
        $this->assertSame(range(0, count($messages) - 1), $confirmedIds);

        $received = $this->consumeMessages($connection, count($messages));
        $this->assertCount(count($messages), $received);

        $bodies = [];
        foreach ($received as $index => $message) {
            $this->assertSame($index, $message->getOffset(), 'offsets must be consecutive and in order');
            $body = $message->getBody();
            $this->assertIsString($body);
            $bodies[] = $body;
        }
        $this->assertSame($messages, $bodies);
    }

    public function testCompressedBatchMixesWithSimplePublishes(): void
    {
        $connection = $this->requireConnection();

        /** @var list<ConfirmationStatus> $confirmed */
        $confirmed = [];
        $producer = $connection->createProducer(
            $this->streamName,
            onConfirm: static function (ConfirmationStatus $status) use (&$confirmed): void {
                $confirmed[] = $status;
            },
        );

        $expected = ['before'];
        $producer->send('before');
        $producer->sendBatch(['mid-1', 'mid-2']);
        $expected[] = 'mid-1';
        $expected[] = 'mid-2';
        $compressed = ['c-1', 'c-2', 'c-3'];
        $producer->sendBatchCompressed($compressed);
        array_push($expected, ...$compressed);
        $producer->send('after');
        $expected[] = 'after';

        $producer->waitForConfirms(timeout: 10.0);
        $producer->close();

        $this->assertCount(count($expected), $confirmed);
        $ids = [];
        foreach ($confirmed as $status) {
            $this->assertTrue($status->isConfirmed());
            $id = $status->getPublishingId();
            $this->assertNotNull($id);
            $ids[] = $id;
        }
        sort($ids);
        $this->assertSame(range(0, count($expected) - 1), $ids);

        $received = $this->consumeMessages($connection, count($expected));
        $this->assertSame(
            $expected,
            array_map(static fn(Message $message): string|int|float|bool|array|null => $message->getBody(), $received)
        );
    }

    public function testBatchAboveTheDefaultLimitNeedsRaisedLimitsOnBothSides(): void
    {
        $connection = $this->requireConnection();
        $limit = 40 * 1024 * 1024;
        // 33 MiB of one repeated byte: above the 32 MiB default, but far below the
        // broker's frame_max once compressed.
        $messages = array_fill(0, 33, str_repeat('a', 1024 * 1024));

        $producer = $connection->createProducer($this->streamName);
        try {
            $producer->sendBatchCompressed($messages);
            self::fail('The default producer limit must reject the batch.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('maxUncompressedBatchSize', $exception->getMessage());
        }
        $producer->close();

        $producer = $connection->createProducer($this->streamName, maxUncompressedBatchSize: $limit);
        $producer->sendBatchCompressed($messages);
        $producer->waitForConfirms(timeout: 10.0);
        $producer->close();

        try {
            $this->consumeMessages($connection, count($messages));
            self::fail('The default consumer limit must reject the chunk.');
        } catch (DeserializationException $exception) {
            $this->assertStringContainsString('maxUncompressedChunkSize', $exception->getMessage());
        }

        $received = $this->consumeMessages($connection, count($messages), $limit);
        $this->assertCount(count($messages), $received);
        $this->assertSame($messages[0], $received[32]->getBody());
    }

    public function testLoweredLimitsReachSuperStreamPartitions(): void
    {
        $connection = $this->requireConnection();
        $superStream = 'test-compressed-limit-super-' . uniqid();
        $connection->createSuperStream($superStream, [$superStream . '-0'], ['0']);

        try {
            $limited = $connection->createSuperStreamProducer($superStream, maxUncompressedBatchSize: 10);
            try {
                $limited->sendBatchCompressed([['more than ten bytes', 'key']]);
                self::fail('The lowered producer limit must reject the batch.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('10-byte limit', $exception->getMessage());
            }
            $limited->close();

            $producer = $connection->createSuperStreamProducer($superStream);
            $producer->sendBatchCompressed([['more than ten bytes', 'key']]);
            $producer->waitForConfirms(timeout: 10.0);
            $producer->close();

            $consumer = $connection->createSuperStreamConsumer(
                $superStream,
                OffsetSpec::first(),
                maxUncompressedChunkSize: 10
            );
            try {
                $consumer->read(timeout: 5.0);
                self::fail('The lowered consumer limit must reject the chunk.');
            } catch (DeserializationException $exception) {
                $this->assertStringContainsString('budget of 10 bytes', $exception->getMessage());
            } finally {
                $consumer->close();
            }
        } finally {
            $connection->deleteSuperStream($superStream);
        }
    }

    private function requireConnection(): Connection
    {
        $this->assertInstanceOf(Connection::class, $this->connection);

        return $this->connection;
    }

    /**
     * @return list<Message>
     */
    private function consumeMessages(
        Connection $connection,
        int $count,
        int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE
    ): array {
        $consumer = $connection->createConsumer(
            $this->streamName,
            OffsetSpec::first(),
            maxUncompressedChunkSize: $maxUncompressedChunkSize
        );
        $received = [];
        $deadline = microtime(true) + 10.0;
        try {
            while (count($received) < $count && microtime(true) < $deadline) {
                foreach ($consumer->read(timeout: 0.5) as $message) {
                    $received[] = $message;
                }
            }
        } finally {
            $consumer->close();
        }

        return $received;
    }
}

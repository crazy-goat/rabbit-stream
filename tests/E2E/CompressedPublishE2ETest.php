<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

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
            } catch (\Exception) {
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

    private function requireConnection(): Connection
    {
        $this->assertInstanceOf(Connection::class, $this->connection);

        return $this->connection;
    }

    /**
     * @return list<Message>
     */
    private function consumeMessages(Connection $connection, int $count): array
    {
        $consumer = $connection->createConsumer($this->streamName, OffsetSpec::first());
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

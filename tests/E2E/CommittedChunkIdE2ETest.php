<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

/** Deliver version 2 against a real broker (#1159). */
class CommittedChunkIdE2ETest extends E2ETestCase
{
    public function testTheConsumerGetsTheCommittedChunkIdOfTheStream(): void
    {
        $connection = $this->createConnection();
        $stream = 'test-committed-chunk-id-' . uniqid();
        $connection->createStream($stream);

        try {
            $producer = $connection->createProducer($stream);
            // One confirmed send after another: each gets its own chunk.
            for ($i = 0; $i < 5; $i++) {
                $producer->send("message $i");
                $producer->waitForConfirms();
            }

            $consumer = $connection->createConsumer($stream, OffsetSpec::first());
            $this->assertInstanceOf(Consumer::class, $consumer);
            $this->assertNull($consumer->getCommittedChunkId());

            $messages = [];
            $deadline = microtime(true) + 10;
            while (count($messages) < 5 && microtime(true) < $deadline) {
                $messages = [...$messages, ...$consumer->read(1.0)];
            }
            $this->assertCount(5, $messages);

            // Not null: the broker sent Deliver version 2. Nothing is published any
            // more, so the value is the last committed chunk of the stream.
            $this->assertSame(
                $connection->getStreamStats($stream)['committed_chunk_id'],
                $consumer->getCommittedChunkId()
            );
            $this->assertGreaterThan(0, $consumer->getCommittedChunkId());
            $this->assertLessThanOrEqual($messages[4]->getOffset(), $consumer->getCommittedChunkId());
        } finally {
            $connection->deleteStream($stream);
            $connection->close();
        }
    }
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Contract\ProducerInterface;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use Exception;

class NamedProducerResumeTest extends E2ETestCase
{
    private ?Connection $connection = null;
    private ?ProducerInterface $producer = null;
    private string $streamName;
    private string $producerRef;

    protected function setUp(): void
    {
        $this->streamName = 'test-resume-stream-' . uniqid();
        $this->producerRef = 'test-resume-producer-' . uniqid();
        $this->connection = $this->createConnection();
        $this->connection->createStream($this->streamName);
    }

    protected function tearDown(): void
    {
        if ($this->producer instanceof ProducerInterface) {
            try {
                $this->producer->close();
            } catch (Exception) {
                // Ignore cleanup errors
            }
            $this->producer = null;
        }

        // The test body may close the connection or leave it null (see the reconnect step),
        // so the stream is deleted over a fresh cleanup connection.
        if ($this->connection instanceof Connection) {
            try {
                $this->connection->close();
            } catch (Exception) {
                // Ignore cleanup errors
            }
            $this->connection = null;
        }

        $cleanup = $this->openCleanupConnection();
        if ($cleanup instanceof Connection) {
            try {
                $cleanup->deleteStream($this->streamName);
            } catch (Exception) {
                // Ignore cleanup errors
            }
            try {
                $cleanup->close();
            } catch (Exception) {
                // Ignore cleanup errors
            }
        }
    }

    private function openCleanupConnection(): ?Connection
    {
        try {
            return $this->createConnection();
        } catch (Exception) {
            return null;
        }
    }

    public function testNamedProducerResumesSequenceAcrossReconnect(): void
    {
        $this->assertNotNull($this->connection);

        // Step 1: Create a named producer with reference and publish messages
        $confirmed = [];
        $this->producer = $this->connection->createProducer(
            stream: $this->streamName,
            name: $this->producerRef,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmed): void {
                $confirmed[] = $status;
            }
        );

        // Publish first batch of messages (IDs 1-10)
        // Producer automatically starts from sequence+1 (1) when created with name
        $messages = [];
        for ($i = 1; $i <= 10; $i++) {
            $messages[] = "message-{$i}";
        }
        $this->producer->sendBatch($messages);
        $this->producer->waitForConfirms(timeout: 5);

        $this->assertCount(10, $confirmed, 'Should have 10 confirmed messages');
        foreach ($confirmed as $status) {
            $this->assertTrue($status->isConfirmed(), 'All messages should be confirmed');
        }

        // Step 2: Query sequence - should return 10 (last published ID)
        $sequence = $this->producer->querySequence();
        $this->assertSame(10, $sequence, 'Sequence should be 10 after publishing IDs 1-10');

        // Step 3: Close the producer and connection completely
        $this->producer->close();
        $this->producer = null;
        $this->connection->close();
        $this->connection = null;

        // Step 4: Create a NEW connection with the same producer reference
        $this->connection = $this->createConnection();

        // Step 5: Create new producer with same reference
        $confirmed = [];
        $this->producer = $this->connection->createProducer(
            stream: $this->streamName,
            name: $this->producerRef,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmed): void {
                $confirmed[] = $status;
            }
        );

        // Step 6: Query sequence again - should still return 10
        $sequenceAfterReconnect = $this->producer->querySequence();
        $this->assertSame(
            10,
            $sequenceAfterReconnect,
            'Sequence should still be 10 after reconnect with same producer reference'
        );

        // Step 7: Publish messages with IDs 11-15 (5 new messages)
        // Producer automatically resumed from sequence+1 (11) when created with name
        $messages = [];
        for ($i = 11; $i <= 15; $i++) {
            $messages[] = "message-{$i}";
        }
        $this->producer->sendBatch($messages);
        $this->producer->waitForConfirms(timeout: 5);

        // All 5 messages should get confirms
        $this->assertCount(5, $confirmed, 'Should have 5 confirms for second batch (IDs 11-15)');

        // Step 8: Create consumer and read all messages
        $consumer = $this->connection->createConsumer($this->streamName, OffsetSpec::first());

        $receivedMessages = [];
        $deadline = microtime(true) + 10.0;

        // Read ALL stored messages from both sessions, without client-side filtering.
        // An empty poll ends the loop only when all 15 messages are already read. Before that,
        // an empty poll is a slow broker, so the loop keeps polling until the deadline.
        while (microtime(true) < $deadline) {
            $messages = $consumer->read(timeout: 0.5);
            if ($messages === [] && count($receivedMessages) >= 15) {
                break;
            }
            foreach ($messages as $msg) {
                $receivedMessages[] = $msg;
            }
        }

        $consumer->close();

        // Step 9: Verify exactly the 15 messages published across both sessions exist
        $this->assertCount(15, $receivedMessages, 'Should have exactly 15 messages');

        // Extract message IDs and verify they are 1-15
        $receivedIds = [];
        foreach ($receivedMessages as $msg) {
            $body = $msg->getBody();
            if (is_string($body) && preg_match('/message-(\d+)/', $body, $matches)) {
                $receivedIds[] = (int)$matches[1];
            }
        }

        sort($receivedIds);
        $expectedIds = range(1, 15);
        $this->assertSame(
            $expectedIds,
            $receivedIds,
            'Stream should hold message-1 to message-15 exactly once across both sessions'
        );
    }
}

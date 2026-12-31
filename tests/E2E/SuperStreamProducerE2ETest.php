<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Routing\HashRoutingStrategy;
use CrazyGoat\RabbitStream\Client\Routing\KeyRoutingStrategy;
use CrazyGoat\RabbitStream\Client\Routing\Murmur3;
use CrazyGoat\RabbitStream\Contract\ConsumerInterface;
use CrazyGoat\RabbitStream\Exception\NoRouteForKeyException;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use Exception;

class SuperStreamProducerE2ETest extends E2ETestCase
{
    private ?Connection $connection = null;
    private string $superStreamName = '';

    protected function setUp(): void
    {
        $this->connection = $this->createConnection();
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection) {
            try {
                if ($this->superStreamName !== '') {
                    $this->connection->deleteSuperStream($this->superStreamName);
                }
            } catch (Exception) {
                // Ignore cleanup errors — super stream may already be deleted
            }
            $this->connection->close();
        }
    }

    public function testHashRoutingPublishesToTheCorrectPartitions(): void
    {
        $this->assertNotNull($this->connection);

        $this->superStreamName = 'test-ssp-hash-' . uniqid();
        $partitions = [
            $this->superStreamName . '-0',
            $this->superStreamName . '-1',
            $this->superStreamName . '-2',
        ];
        $this->connection->createSuperStream($this->superStreamName, $partitions, ['0', '1', '2']);

        $producer = $this->connection->createSuperStreamProducer($this->superStreamName);

        $keys = [];
        $expected = [];
        for ($i = 0; $i < 60; $i++) {
            $keys[] = "key-{$i}";
            $expected[] = "message-{$i}";
            $producer->send("message-{$i}", "key-{$i}");
        }
        $producer->waitForConfirms(timeout: 5.0);
        $producer->close();

        $expectedCounts = $this->expectedCountsPerPartition($keys);
        $allReceived = [];
        foreach ($partitions as $partitionIndex => $partition) {
            $consumer = $this->connection->createConsumer($partition, OffsetSpec::first());
            $received = $this->readBodies($consumer, $expectedCounts[$partitionIndex]);
            $consumer->close();

            foreach ($received as $body) {
                $this->assertIsString($body);
                $this->assertStringStartsWith('message-', $body);
                $key = 'key-' . substr($body, strlen('message-'));
                $expectedPartitionIndex = Murmur3::hash32($key, HashRoutingStrategy::SEED) % 3;
                $this->assertSame(
                    $expectedPartitionIndex,
                    $partitionIndex,
                    "Message routed with key '{$key}' landed on partition {$partitionIndex}, " .
                    "expected partition {$expectedPartitionIndex}"
                );
            }
            $allReceived = [...$allReceived, ...$received];
        }

        // Compare the bodies, not the count: a duplicate must not hide a lost message.
        sort($expected);
        sort($allReceived);
        $this->assertSame($expected, $allReceived);
    }

    public function testSendBatchCompressedPublishesCompressedSubBatchesPerPartition(): void
    {
        // GitHub #1134: one compressed sub-batch per destination partition,
        // read back through the normal per-partition consumers.
        if (!extension_loaded('zlib')) {
            self::markTestSkipped('ext-zlib is required for compressed batches');
        }

        $this->assertNotNull($this->connection);

        $this->superStreamName = 'test-ssp-compressed-' . uniqid();
        $partitions = [
            $this->superStreamName . '-0',
            $this->superStreamName . '-1',
            $this->superStreamName . '-2',
        ];
        $this->connection->createSuperStream($this->superStreamName, $partitions, ['0', '1', '2']);

        $producer = $this->connection->createSuperStreamProducer($this->superStreamName);
        $pairs = [];
        $expected = [];
        $keys = [];
        for ($i = 0; $i < 20; $i++) {
            $keys[] = "key-{$i}";
            $pairs[] = ["compressed-{$i}", "key-{$i}"];
            $expected[] = "compressed-{$i}";
        }
        $producer->sendBatchCompressed($pairs);
        $producer->waitForConfirms(timeout: 5.0);
        $producer->close();

        $expectedCounts = $this->expectedCountsPerPartition($keys);
        $received = [];
        foreach ($partitions as $partitionIndex => $partition) {
            $consumer = $this->connection->createConsumer($partition, OffsetSpec::first());
            $received = [...$received, ...$this->readBodies($consumer, $expectedCounts[$partitionIndex])];
            $consumer->close();
        }

        sort($received);
        sort($expected);
        $this->assertSame($expected, $received);
    }

    public function testKeyRoutingUsesBrokerBindings(): void
    {
        $this->assertNotNull($this->connection);

        $this->superStreamName = 'test-ssp-key-' . uniqid();
        $partitions = [
            $this->superStreamName . '-0',
            $this->superStreamName . '-1',
            $this->superStreamName . '-2',
        ];
        $this->connection->createSuperStream($this->superStreamName, $partitions, ['0', '1', '2']);

        $strategy = new KeyRoutingStrategy($this->connection, $this->superStreamName);
        $producer = $this->connection->createSuperStreamProducer($this->superStreamName, $strategy);

        $producer->send('for-0', '0');
        $producer->send('for-1', '1');
        $producer->send('for-2', '2');
        $producer->waitForConfirms(timeout: 5.0);
        $producer->close();

        foreach (['0', '1', '2'] as $index => $bindingKey) {
            $partition = $this->superStreamName . '-' . $index;
            $consumer = $this->connection->createConsumer($partition, OffsetSpec::first());
            $received = [];
            $deadline = microtime(true) + 5;
            while (count($received) < 1 && microtime(true) < $deadline) {
                foreach ($consumer->read(timeout: 0.5) as $msg) {
                    $received[] = $msg->getBody();
                }
            }
            $consumer->close();

            $this->assertCount(1, $received, "Expected exactly one message on partition {$partition}");
            $this->assertSame("for-{$bindingKey}", $received[0]);
        }

        $this->expectException(NoRouteForKeyException::class);
        $producer2 = $this->connection->createSuperStreamProducer($this->superStreamName, $strategy);
        $producer2->send('unbound', 'no-such-binding-key');
    }

    public function testNamedProducerStoresItsSequenceUnderThePlainNameOnEveryPartition(): void
    {
        $this->assertNotNull($this->connection);

        $this->superStreamName = 'test-ssp-plain-name-' . uniqid();
        $partitions = [$this->superStreamName . '-0', $this->superStreamName . '-1'];
        $this->connection->createSuperStream($this->superStreamName, $partitions, ['0', '1']);

        $producerName = 'php-named-ssp-' . uniqid();
        $strategy = new KeyRoutingStrategy($this->connection, $this->superStreamName);
        $producer = $this->connection->createSuperStreamProducer(
            $this->superStreamName,
            $strategy,
            name: $producerName,
        );

        // Binding key "0" routes to partition 0 and "1" to partition 1, so each
        // partition receives exactly two messages.
        foreach (['0', '1'] as $bindingKey) {
            $producer->send("first-{$bindingKey}", $bindingKey);
            $producer->send("second-{$bindingKey}", $bindingKey);
        }
        $producer->waitForConfirms(timeout: 5.0);
        $producer->close();

        foreach ($partitions as $partition) {
            // The Java/.NET/Node convention: one sequence per partition under
            // the plain producer name (#931).
            $plain = $this->connection->createProducer($partition, name: $producerName);
            $this->assertSame(2, $plain->querySequence(), "Plain-name sequence on {$partition}");
            $plain->close();

            // The 1.x derived name must stay empty, so the two clients share one
            // sequence per partition.
            $legacy = $this->connection->createProducer($partition, name: "{$producerName}-{$partition}");
            $this->assertSame(0, $legacy->querySequence(), "Derived-name sequence on {$partition}");
            $legacy->close();
        }
    }

    public function testNamedProducerContinuesAboveALegacyPerPartitionSequence(): void
    {
        $this->assertNotNull($this->connection);

        $this->superStreamName = 'test-ssp-migration-' . uniqid();
        $partitions = [$this->superStreamName . '-0', $this->superStreamName . '-1'];
        $this->connection->createSuperStream($this->superStreamName, $partitions, ['0', '1']);

        $producerName = 'php-migrated-ssp-' . uniqid();

        // A 1.x producer stored ids 1..3 under the derived name on partition 0.
        $legacy = $this->connection->createProducer(
            $partitions[0],
            name: "{$producerName}-{$partitions[0]}",
        );
        $legacy->sendBatch(['legacy-1', 'legacy-2', 'legacy-3']);
        $legacy->waitForConfirms(timeout: 5.0);
        $this->assertSame(3, $legacy->querySequence());
        $legacy->close();

        $confirmedIds = [];
        $strategy = new KeyRoutingStrategy($this->connection, $this->superStreamName);
        $producer = $this->connection->createSuperStreamProducer(
            $this->superStreamName,
            $strategy,
            name: $producerName,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmedIds): void {
                $confirmedIds[] = $status->getPublishingId();
            },
        );
        $producer->send('after-upgrade', '0');
        $producer->waitForConfirms(timeout: 5.0);
        $producer->close();

        $this->assertSame(
            [4],
            $confirmedIds,
            'The first post-upgrade publishing id must continue above the 1.x derived sequence'
        );

        $plain = $this->connection->createProducer($partitions[0], name: $producerName);
        $this->assertSame(4, $plain->querySequence());
        $plain->close();
    }

    /**
     * How many of these keys hash routing sends to each of three partitions.
     *
     * @param list<string> $keys
     * @return array{int, int, int}
     */
    private function expectedCountsPerPartition(array $keys): array
    {
        $counts = [0, 0, 0];
        foreach ($keys as $key) {
            $counts[Murmur3::hash32($key, HashRoutingStrategy::SEED) % 3]++;
        }

        return $counts;
    }

    /**
     * Reads until the expected number of messages has arrived and the next poll
     * is empty, so that surplus messages are still collected. An empty poll before
     * that means a slow broker, so the loop polls on until the deadline.
     *
     * @return list<mixed>
     */
    private function readBodies(ConsumerInterface $consumer, int $expected): array
    {
        $bodies = [];
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $messages = $consumer->read(timeout: 0.5);
            if ($messages === [] && count($bodies) >= $expected) {
                break;
            }
            foreach ($messages as $msg) {
                $bodies[] = $msg->getBody();
            }
        }

        return $bodies;
    }
}

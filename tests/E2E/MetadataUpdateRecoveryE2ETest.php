<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Client\SuperStreamProducer;
use CrazyGoat\RabbitStream\Tests\Util\RecordingLogger;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use Exception;

/**
 * Recovery from a MetadataUpdate: the broker drops every publisher and
 * subscription of a stream that becomes unavailable, and the client
 * re-declares/re-subscribes them transparently (#499).
 *
 * Each test deletes the stream from a second (admin) connection, which is what
 * makes the broker push MetadataUpdate to the connection under test.
 *
 * @group slow
 */
class MetadataUpdateRecoveryE2ETest extends E2ETestCase
{
    private ?Connection $connection = null;
    private ?Connection $admin = null;
    private RecordingLogger $logger;
    /** @var list<string> */
    private array $streamsToDelete = [];
    private string $superStreamName = '';

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->connection = $this->createConnection(logger: $this->logger);
        $this->admin = $this->createConnection();
    }

    protected function tearDown(): void
    {
        $admin = $this->admin;
        if ($admin instanceof Connection) {
            foreach ($this->streamsToDelete as $stream) {
                try {
                    $admin->deleteStream($stream);
                } catch (Exception) {
                    // Already gone — the test deleted it on purpose.
                }
            }
            if ($this->superStreamName !== '') {
                try {
                    $admin->deleteSuperStream($this->superStreamName);
                } catch (Exception) {
                    // Already gone.
                }
            }
            $admin->close();
        }
        if ($this->connection instanceof Connection) {
            $this->connection->close();
        }
        $this->connection = null;
        $this->admin = null;
        $this->streamsToDelete = [];
        $this->superStreamName = '';
    }

    public function testProducerRedeclaresItselfAfterTheStreamIsDeletedAndRecreated(): void
    {
        $connection = $this->connection;
        $admin = $this->admin;
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Connection::class, $admin);

        $stream = 'test-mu-producer-' . uniqid();
        $this->streamsToDelete[] = $stream;
        $admin->createStream($stream);

        $producer = $connection->createProducer($stream);
        $this->assertInstanceOf(Producer::class, $producer);
        $producer->send('before');
        $producer->waitForConfirms(timeout: 5.0);
        $this->assertFalse($producer->isStale());

        // Deleting from the admin connection makes the broker push
        // MetadataUpdate to the publishing connection.
        $admin->deleteStream($stream);
        $this->awaitMetadataUpdate($connection, fn(): bool => $producer->isStale());
        $this->assertTrue($producer->isStale(), 'MetadataUpdate must mark the publisher stale');
        $this->assertSame(0, $producer->getRedeclareCount(), 'Re-declare happens on the next publish, not eagerly');

        $admin->createStream($stream);

        $producer->send('after');
        $producer->waitForConfirms(timeout: 5.0);

        $this->assertFalse($producer->isStale());
        $this->assertSame(1, $producer->getRedeclareCount());

        // The message published after the recreate really is in the stream.
        $consumer = $connection->createConsumer($stream, OffsetSpec::first());
        $bodies = $this->bodiesOf($consumer->read(timeout: 5.0));
        $consumer->close();
        $producer->close();

        $this->assertSame(['after'], $bodies);
    }

    public function testConsumerResubscribesAfterTheStreamIsDeletedAndRecreated(): void
    {
        $connection = $this->connection;
        $admin = $this->admin;
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Connection::class, $admin);

        $stream = 'test-mu-consumer-' . uniqid();
        $this->streamsToDelete[] = $stream;
        $admin->createStream($stream);

        $seed = $admin->createProducer($stream);
        $seed->sendBatch(['a', 'b', 'e', 'f']);
        $seed->waitForConfirms(timeout: 5.0);
        $seed->close();

        $consumer = $connection->createConsumer($stream, OffsetSpec::first());
        $this->assertInstanceOf(Consumer::class, $consumer);

        // read() waits for the first message and returns everything buffered at
        // that point; it is not a promise to collect every currently available
        // message. Keep reading until the whole seeded batch has arrived.
        $bodies = [];
        $deadline = microtime(true) + 5.0;
        while (count($bodies) < 4 && microtime(true) < $deadline) {
            $message = $consumer->readOne(timeout: $deadline - microtime(true));
            if ($message instanceof Message) {
                $body = $message->getBody();
                $this->assertIsString($body);
                $bodies[] = $body;
            }
        }
        $this->assertSame(['a', 'b', 'e', 'f'], $bodies, 'The initial subscription must deliver every seeded message');
        $this->assertFalse($consumer->isSubscriptionLost());

        $admin->deleteStream($stream);
        $this->awaitMetadataUpdate($connection, fn(): bool => $consumer->isSubscriptionLost());
        $this->assertTrue($consumer->isSubscriptionLost(), 'MetadataUpdate must mark the subscription lost');

        $admin->createStream($stream);
        $reseed = $admin->createProducer($stream);
        // Keep the recreated stream shorter than the old one so its committed
        // offset is below the consumer's last processed offset.
        $reseed->send('c');
        $reseed->waitForConfirms(timeout: 5.0);
        $reseed->close();

        // read() re-subscribes on its own; the recreated stream restarts its
        // offsets, so the consumer falls back to its initial OffsetSpec (FIRST)
        // instead of waiting past an offset that no longer exists. Retry if the
        // first read races the broker's delivery after re-subscribing.
        $bodies = [];
        $deadline = microtime(true) + 5.0;
        while ($bodies === [] && microtime(true) < $deadline) {
            $bodies = $this->bodiesOf($consumer->read(timeout: max(0.01, min(0.5, $deadline - microtime(true)))));
        }
        $consumer->close();

        $this->assertSame(['c'], $bodies);
        $this->assertFalse($consumer->isSubscriptionLost());
        $this->assertSame(1, $consumer->getResubscribeCount());
        $this->assertRecreateReportedOnce($consumer);
    }

    public function testConsumerRestartsFromItsInitialOffsetWhenTheRecreatedStreamIsLonger(): void
    {
        $connection = $this->connection;
        $admin = $this->admin;
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Connection::class, $admin);

        $stream = 'test-mu-consumer-longer-' . uniqid();
        $this->streamsToDelete[] = $stream;
        $admin->createStream($stream);

        $seed = $admin->createProducer($stream);
        $seed->sendBatch(['old-0', 'old-1', 'old-2', 'old-3']);
        $seed->waitForConfirms(timeout: 5.0);
        $seed->close();

        $consumer = $connection->createConsumer($stream, OffsetSpec::first());
        $this->assertInstanceOf(Consumer::class, $consumer);

        $bodies = [];
        $deadline = microtime(true) + 5.0;
        while (count($bodies) < 4 && microtime(true) < $deadline) {
            $message = $consumer->readOne(timeout: max(0.01, min(0.5, $deadline - microtime(true))));
            if ($message instanceof Message) {
                $body = $message->getBody();
                $this->assertIsString($body);
                $bodies[] = $body;
            }
        }
        $this->assertSame(['old-0', 'old-1', 'old-2', 'old-3'], $bodies);

        $admin->deleteStream($stream);
        $this->awaitMetadataUpdate($connection, fn(): bool => $consumer->isSubscriptionLost());
        $this->assertTrue($consumer->isSubscriptionLost(), 'MetadataUpdate must mark the subscription lost');

        // The recreated stream is LONGER than the old one (8 > 4), so its
        // committed offset is above the consumer's last processed offset. The
        // committed-offset check alone would resume at offset 4 and silently
        // skip new-0 .. new-3.
        $admin->createStream($stream);
        $reseed = $admin->createProducer($stream);
        $reseed->sendBatch(['new-0', 'new-1', 'new-2', 'new-3', 'new-4', 'new-5', 'new-6', 'new-7']);
        $reseed->waitForConfirms(timeout: 5.0);
        $reseed->close();

        $bodies = [];
        $deadline = microtime(true) + 5.0;
        while (count($bodies) < 8 && microtime(true) < $deadline) {
            $message = $consumer->readOne(timeout: max(0.01, min(0.5, $deadline - microtime(true))));
            if ($message instanceof Message) {
                $body = $message->getBody();
                $this->assertIsString($body);
                $bodies[] = $body;
            }
        }
        $consumer->close();

        $this->assertSame(
            ['new-0', 'new-1', 'new-2', 'new-3', 'new-4', 'new-5', 'new-6', 'new-7'],
            $bodies,
            'A recreated stream must restart from the initial OffsetSpec, not skip its first messages'
        );
        $this->assertFalse($consumer->isSubscriptionLost());
        $this->assertSame(1, $consumer->getResubscribeCount());
        $this->assertRecreateReportedOnce($consumer);
    }

    public function testConsumerRestartsFromItsInitialOffsetWhenTheRecreatedStreamIsEmpty(): void
    {
        $connection = $this->connection;
        $admin = $this->admin;
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Connection::class, $admin);

        $stream = 'test-mu-consumer-empty-' . uniqid();
        $this->streamsToDelete[] = $stream;
        $admin->createStream($stream);

        $seed = $admin->createProducer($stream);
        $seed->sendBatch(['old-0', 'old-1', 'old-2', 'old-3']);
        $seed->waitForConfirms(timeout: 5.0);
        $seed->close();

        $consumer = $connection->createConsumer($stream, OffsetSpec::first());
        $this->assertInstanceOf(Consumer::class, $consumer);

        $bodies = [];
        $deadline = microtime(true) + 5.0;
        while (count($bodies) < 4 && microtime(true) < $deadline) {
            $message = $consumer->readOne(timeout: max(0.01, min(0.5, $deadline - microtime(true))));
            if ($message instanceof Message) {
                $body = $message->getBody();
                $this->assertIsString($body);
                $bodies[] = $body;
            }
        }
        $this->assertSame(['old-0', 'old-1', 'old-2', 'old-3'], $bodies);

        // Recreate the stream EMPTY before the client services the MetadataUpdate.
        // The probe then sees an existing stream, not STREAM_NOT_EXIST, and only
        // its committed_offset -1 can prove that the stream was recreated.
        $admin->deleteStream($stream);
        $admin->createStream($stream);
        $this->awaitMetadataUpdate($connection, fn(): bool => $consumer->isSubscriptionLost());
        $this->assertTrue($consumer->isSubscriptionLost(), 'MetadataUpdate must mark the subscription lost');

        // Publish only after the probe ran: a later re-subscribe would see a
        // longer stream and the committed-offset check alone would resume at 4.
        $reseed = $admin->createProducer($stream);
        $reseed->sendBatch(['new-0', 'new-1', 'new-2', 'new-3', 'new-4', 'new-5', 'new-6', 'new-7']);
        $reseed->waitForConfirms(timeout: 5.0);
        $reseed->close();

        $bodies = [];
        $deadline = microtime(true) + 5.0;
        while (count($bodies) < 8 && microtime(true) < $deadline) {
            $message = $consumer->readOne(timeout: max(0.01, min(0.5, $deadline - microtime(true))));
            if ($message instanceof Message) {
                $body = $message->getBody();
                $this->assertIsString($body);
                $bodies[] = $body;
            }
        }
        $consumer->close();

        $this->assertSame(
            ['new-0', 'new-1', 'new-2', 'new-3', 'new-4', 'new-5', 'new-6', 'new-7'],
            $bodies,
            'An empty recreated stream must restart from the initial OffsetSpec'
        );
        $this->assertFalse($consumer->isSubscriptionLost());
        $this->assertSame(1, $consumer->getResubscribeCount());
        $this->assertRecreateReportedOnce($consumer);
    }

    public function testConsumerForgetsTheOldPositionAfterRestartingOnARecreatedStream(): void
    {
        $connection = $this->connection;
        $admin = $this->admin;
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Connection::class, $admin);

        $stream = 'test-mu-consumer-position-' . uniqid();
        $this->streamsToDelete[] = $stream;
        $admin->createStream($stream);
        $this->publish($admin, $stream, ['old-0', 'old-1', 'old-2', 'old-3']);

        $consumer = $connection->createConsumer($stream, OffsetSpec::first(), name: 'app', autoCommit: 1000);
        $this->assertInstanceOf(Consumer::class, $consumer);
        $this->assertSame(['old-0', 'old-1', 'old-2', 'old-3'], $this->readBodies($consumer, 4));

        // The consumer restarts on the new, empty stream and reads nothing from it.
        $admin->deleteStream($stream);
        $this->awaitMetadataUpdate($connection, fn(): bool => $consumer->isSubscriptionLost());
        $admin->createStream($stream);
        $this->awaitResubscribe($consumer);
        $this->assertRecreateReportedOnce($consumer);

        // A second loss. The stream has 8 messages before the client services the
        // MetadataUpdate, so with the old position the consumer resumed at offset 4.
        $admin->deleteStream($stream);
        $admin->createStream($stream);
        $new = ['new-0', 'new-1', 'new-2', 'new-3', 'new-4', 'new-5', 'new-6', 'new-7'];
        $this->publish($admin, $stream, $new);
        $this->awaitMetadataUpdate($connection, fn(): bool => $consumer->isSubscriptionLost());
        $this->assertTrue($consumer->isSubscriptionLost(), 'MetadataUpdate must mark the subscription lost');
        $this->assertSame($new, $this->readBodies($consumer, 8));
        $consumer->close();
    }

    public function testCloseDoesNotStoreTheOldOffsetOnARecreatedStream(): void
    {
        $connection = $this->connection;
        $admin = $this->admin;
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Connection::class, $admin);

        $stream = 'test-mu-consumer-store-' . uniqid();
        $this->streamsToDelete[] = $stream;
        $admin->createStream($stream);
        $this->publish($admin, $stream, ['old-0', 'old-1', 'old-2', 'old-3']);

        $consumer = $connection->createConsumer($stream, OffsetSpec::first(), name: 'app', autoCommit: 1000);
        $this->assertInstanceOf(Consumer::class, $consumer);
        $this->assertSame(['old-0', 'old-1', 'old-2', 'old-3'], $this->readBodies($consumer, 4));

        $admin->deleteStream($stream);
        $this->awaitMetadataUpdate($connection, fn(): bool => $consumer->isSubscriptionLost());
        $admin->createStream($stream);
        $this->awaitResubscribe($consumer);
        $consumer->close();

        // The same connection keeps the order: a store would run before this query.
        $successor = $connection->createConsumer($stream, OffsetSpec::first(), name: 'app');
        $this->assertNull($successor->queryOffset());
        $successor->close();
    }

    /** @param list<string> $bodies */
    private function publish(Connection $connection, string $stream, array $bodies): void
    {
        $producer = $connection->createProducer($stream);
        $producer->sendBatch($bodies);
        $producer->waitForConfirms(timeout: 5.0);
        $producer->close();
    }

    /** @return list<mixed> the bodies of $count messages, or fewer after 5 seconds */
    private function readBodies(Consumer $consumer, int $count): array
    {
        $bodies = [];
        $deadline = microtime(true) + 5.0;
        while (count($bodies) < $count && microtime(true) < $deadline) {
            array_push($bodies, ...$this->bodiesOf($consumer->read(timeout: 0.5)));
        }
        return $bodies;
    }

    private function awaitResubscribe(Consumer $consumer): void
    {
        $deadline = microtime(true) + 5.0;
        while (!$consumer->resubscribeIfLost() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertFalse($consumer->isSubscriptionLost(), 'The consumer must re-subscribe to the new stream');
    }

    public function testSuperStreamProducerRefreshesPartitionsAfterOneIsDeleted(): void
    {
        $connection = $this->connection;
        $admin = $this->admin;
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Connection::class, $admin);

        $this->superStreamName = 'test-mu-ss-' . uniqid();
        $partitions = [
            $this->superStreamName . '-0',
            $this->superStreamName . '-1',
            $this->superStreamName . '-2',
        ];
        $admin->createSuperStream($this->superStreamName, $partitions, ['0', '1', '2']);

        $producer = $connection->createSuperStreamProducer($this->superStreamName);
        $this->assertInstanceOf(SuperStreamProducer::class, $producer);
        for ($i = 0; $i < 30; $i++) {
            $producer->send("message-{$i}", "key-{$i}");
        }
        $producer->waitForConfirms(timeout: 5.0);
        $this->assertCount(3, $producer->getPartitions());

        // Deleting a partition stream unbinds it from the super stream, so the
        // refreshed partition list is one shorter.
        $admin->deleteStream($partitions[1]);
        $this->awaitMetadataUpdate($connection, fn(): bool => $producer->isPartitionsStale());
        $this->assertTrue($producer->isPartitionsStale(), 'MetadataUpdate on a partition must mark the topology stale');
        $this->assertSame(3, count($producer->getPartitions()), 'Refresh happens on the next publish, not eagerly');

        for ($i = 30; $i < 60; $i++) {
            $producer->send("message-{$i}", "key-{$i}");
        }
        $producer->waitForConfirms(timeout: 5.0);

        $this->assertFalse($producer->isPartitionsStale());
        $this->assertSame(1, $producer->getRefreshCount());
        $this->assertCount(2, $producer->getPartitions(), 'The deleted partition is dropped from the routing set');
        $this->assertNotContains($partitions[1], $producer->getPartitions());

        $producer->close();
    }

    private function assertRecreateReportedOnce(Consumer $consumer): void
    {
        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertCount(1, array_filter(
            $this->logger->warningMessages(),
            static fn(string $message): bool => str_contains($message, 'the stream was deleted and recreated')
        ));
    }

    /**
     * @param array<Message> $messages
     * @return list<mixed> each message's body, asserted to be a string
     */
    private function bodiesOf(array $messages): array
    {
        $bodies = [];
        foreach ($messages as $message) {
            $body = $message->getBody();
            $this->assertIsString($body);
            $bodies[] = $body;
        }
        return $bodies;
    }

    /**
     * Service the socket until the pushed MetadataUpdate has been dispatched
     * (or the deadline passes, so a failing assertion reports the real state).
     */
    private function awaitMetadataUpdate(Connection $connection, callable $isHandled, float $timeout = 5.0): void
    {
        $deadline = microtime(true) + $timeout;
        while (!$isHandled() && microtime(true) < $deadline) {
            $connection->readLoop(maxFrames: 1, timeout: 0.2);
        }
    }
}

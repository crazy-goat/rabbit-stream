# Consumer Auto-Commit Example

This example demonstrates automatic offset management using the auto-commit feature. Auto-commit stores offsets at regular intervals, reducing the need for manual `storeOffset()` calls. It does not choose the initial subscription offset: query the stored offset and pass `$stored + 1` to `OffsetSpec::offset()` when creating the consumer to resume after a restart.

## Overview

Auto-commit is ideal for:
- High-throughput scenarios where manual offset storage would be too slow
- Applications that can tolerate reprocessing up to N messages after a crash
- Simplifying code by removing explicit `storeOffset()` calls

## Complete Working Example

<!-- docs-lint: example examples/consumer_auto_commit_full.php -->
```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Contract\ConsumerInterface;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * Consumer Auto-Commit Example
 *
 * Demonstrates:
 * - Creating a named consumer with auto-commit enabled
 * - Automatic offset storage every N messages
 * - Final offset storage on close()
 * - Recovery after restart
 */
class ConsumerAutoCommitExample
{
    private Connection $connection;
    private string $consumerName = 'auto-commit-demo';
    private int $messagesToProcess = 50;

    public function run(): void
    {
        echo "=== Consumer Auto-Commit Example ===\n\n";

        // Step 1: Create connection
        $this->createConnection();

        // Step 2: Create the stream (if it doesn't exist)
        $this->createStream();

        // Step 3: Check for existing offset (resume scenario)
        $startOffset = $this->checkExistingOffset();

        // Step 4: Create consumer with auto-commit
        $consumer = $this->createConsumer($startOffset);

        // Step 5: Process messages
        $processed = $this->processMessages($consumer);

        // Step 6: Cleanup (triggers final offset storage)
        $this->cleanup($consumer);

        echo "\n=== Example Complete ===\n";
        echo "Messages processed: {$processed}\n";
        echo "Consumer name: {$this->consumerName}\n";
        echo "\nRun this example again to see resume behavior!\n";
    }

    private function createConnection(): void
    {
        echo "Step 1: Creating connection...\n";

        $host = getenv('RABBITMQ_HOST') ?: '127.0.0.1';
        $port = (int)(getenv('RABBITMQ_PORT') ?: 5552);

        $this->connection = Connection::create(
            host: $host,
            port: $port,
            user: 'guest',
            password: 'guest',
        );

        echo "  ✓ Connected to {$host}:{$port}\n\n";
    }

    private function createStream(): void
    {
        echo "Step 2: Creating stream 'example-stream'...\n";

        try {
            $this->connection->createStream('example-stream', [
                'max-length-bytes' => '1000000000',
            ]);
            echo "  ✓ Stream created\n\n";
        } catch (Exception $e) {
            echo "  ℹ Stream may already exist: {$e->getMessage()}\n\n";
        }
    }

    private function checkExistingOffset(): ?int
    {
        echo "Step 3: Checking for existing offset...\n";

        // Create temporary consumer to query offset
        $tempConsumer = $this->connection->createConsumer(
            stream: 'example-stream',
            offset: OffsetSpec::first(),
            name: $this->consumerName
        );

        $storedOffset = $tempConsumer->queryOffset();

        if ($storedOffset === null) {
            echo "  ℹ No stored offset found (first run)\n\n";
        } else {
            echo "  ✓ Found stored offset {$storedOffset}; will resume at " . ($storedOffset + 1) . "\n\n";
        }

        $tempConsumer->close();

        return $storedOffset;
    }

    private function createConsumer(?int $startOffset): ConsumerInterface
    {
        echo "Step 4: Creating consumer with auto-commit...\n";

        // Create consumer with auto-commit every 10 messages
        $consumer = $this->connection->createConsumer(
            stream: 'example-stream',
            offset: $startOffset === null
                ? OffsetSpec::first()
                : OffsetSpec::offset($startOffset + 1),
            name: $this->consumerName,
            autoCommit: 10,  // Store offset every 10 messages
            initialCredit: 20
        );

        echo "  ✓ Consumer created\n";
        echo "  ℹ Auto-commit interval: 10 messages\n";
        echo "  ℹ Consumer name: {$this->consumerName}\n\n";

        return $consumer;
    }

    private function processMessages(ConsumerInterface $consumer): int
    {
        echo "Step 5: Processing messages (max {$this->messagesToProcess})...\n";

        $processed = 0;
        $lastStoredOffset = null;

        try {
            while ($processed < $this->messagesToProcess) {
                // Read messages with 5-second timeout
                $messages = $consumer->read(timeout: 5.0);

                if ($messages === []) {
                    echo "  ℹ No more messages, stopping\n";
                    break;
                }

                foreach ($messages as $message) {
                    $processed++;
                    $currentOffset = $message->getOffset();

                    // Simulate message processing
                    $this->simulateProcessing($message);

                    // Auto-commit happens automatically every 10 messages
                    // We can track when it happens by checking the offset
                    if ($processed % 10 === 0) {
                        echo "  ✓ [{$currentOffset}] Processed {$processed} messages ";
                        echo "(auto-commit triggered)\n";
                        $lastStoredOffset = $currentOffset;
                    } else {
                        echo "  ✓ [{$currentOffset}] Processed message {$processed}\n";
                    }

                    if ($processed >= $this->messagesToProcess) {
                        echo "  ℹ Reached message limit ({$this->messagesToProcess})\n";
                        break 2;
                    }
                }
            }
        } catch (Exception $e) {
            echo "  ✗ Error: {$e->getMessage()}\n";
        }

        if ($lastStoredOffset === null) {
            echo "\n  ℹ No auto-commit yet\n";
        } else {
            echo "\n  ℹ Last auto-commit at offset: {$lastStoredOffset}\n";
        }
        echo "  ℹ Final offset will be stored on close()\n\n";

        return $processed;
    }

    private function simulateProcessing(Message $message): void
    {
        // Simulate some processing work
        $message->getBody();

        // In a real application, you would:
        // - Parse the message
        // - Validate the data
        // - Update a database
        // - Send notifications
        // - etc.

        // Small delay to simulate work
        usleep(1000); // 1ms
    }

    private function cleanup(ConsumerInterface $consumer): void
    {
        echo "Step 6: Cleaning up...\n";

        // close() automatically stores the final offset
        $consumer->close();
        echo "  ✓ Consumer closed (final offset stored)\n";

        $this->connection->close();
        echo "  ✓ Connection closed\n";
    }
}

// Run the example
$example = new ConsumerAutoCommitExample();
$example->run();
```

## Key Concepts

### Enabling Auto-Commit

Set the `autoCommit` parameter when creating the consumer:

```php
$consumer = $connection->createConsumer(
    stream: 'my-stream',
    offset: OffsetSpec::first(),
    name: 'my-consumer',        // Required for offset tracking
    autoCommit: 100              // Store offset every 100 messages
);
```

**Requirements:**
- Must be a named consumer (provide `name` parameter)
- `autoCommit` is the number of messages between offset stores
- Set to `0` (default) to disable auto-commit

### How Auto-Commit Works

1. **Counter-based**: The consumer counts messages internally
2. **Automatic storage**: Every N messages, the offset is stored on the server
3. **Final commit**: When `close()` is called, the final offset is stored
4. **Fire-and-forget**: Storage happens asynchronously in the background

```
Message Flow with Auto-Commit (interval=10):

Offset:  0   1   2   3   4   5   6   7   8   9   10  11  12
         │   │   │   │   │   │   │   │   │   │   │   │
Process: ✓   ✓   ✓   ✓   ✓   ✓   ✓   ✓   ✓   ✓   ✓   ✓   ✓
         │                           │               │
         └───────────┬───────────────┘               │
                     │                               │
              Store offset 9                    Store offset 12
              (every 10th msg)                  (on close())
```

### Trade-offs

| Aspect | Manual Commit | Auto-Commit |
|--------|--------------|-------------|
| **Durability** | High (store after each message) | Medium (store every N messages) |
| **Performance** | Lower (more server round-trips) | Higher (fewer round-trips) |
| **Code complexity** | Higher (explicit storeOffset calls) | Lower (automatic) |
| **Reprocessing** | At most 1 message (at-least-once) | Up to N messages (at-least-once) |

### Choosing the Auto-Commit Interval

```php
// High reliability: small interval
// May reprocess up to 10 messages after crash
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'reliable-consumer',
    autoCommit: 10
);

// Balanced: medium interval
// May reprocess up to 100 messages after crash
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'balanced-consumer',
    autoCommit: 100
);

// High throughput: large interval
// May reprocess up to 1000 messages after crash
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'fast-consumer',
    autoCommit: 1000
);
```

### Recovery After Restart

A consumer can resume from the last stored offset by querying it and passing `$stored + 1` to `OffsetSpec::offset()` (as shown here), because the stored value is the last processed offset and `OffsetSpec::offset()` is inclusive. Auto-commit stores offsets but does not select the initial subscription offset on the first Subscribe; query the stored offset and pass the resume position explicitly when creating the consumer.

```php
// Check for existing offset
$tempConsumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'my-consumer'
);

$startOffset = OffsetSpec::first();
$storedOffset = $tempConsumer->queryOffset();

if ($storedOffset === null) {
    echo "Starting from beginning\n";
} else {
    $startOffset = OffsetSpec::offset($storedOffset + 1);
    echo "Resuming at offset " . ($storedOffset + 1) . "\n";
}

$tempConsumer->close();

// Create consumer with auto-commit
$consumer = $connection->createConsumer(
    'events',
    $startOffset,
    name: 'my-consumer',
    autoCommit: 100
);
```

## Running the Example

1. Start RabbitMQ with the stream plugin enabled:
```bash
docker run -d --name rabbitmq-stream \
  -p 5552:5552 \
  -p 15672:15672 \
  -e RABBITMQ_SERVER_ADDITIONAL_ERL_ARGS='-rabbitmq_stream advertised_host localhost' \
  rabbitmq:3.13-management-alpine
```

2. Enable the stream plugin:
```bash
docker exec rabbitmq-stream rabbitmq-plugins enable rabbitmq_stream
```

3. Publish some test messages (the script from [Basic Producer Example](basic-producer.md) is saved as `examples/basic_producer.php`):
```bash
cd /path/to/rabbit-stream
php examples/basic_producer.php
```

4. Run the complete script above (it is saved as `examples/consumer_auto_commit_full.php`):
```bash
cd /path/to/rabbit-stream
php examples/consumer_auto_commit_full.php
```

5. Run it again to see the resume behavior:
```bash
php examples/consumer_auto_commit_full.php
```

## Expected Output

**First Run:**

The output below is illustrative; it assumes six messages are available. With fewer than ten messages, no periodic auto-commit occurs, but the consumer stores the last processed offset on `close()`.

```
=== Consumer Auto-Commit Example ===

Step 1: Creating connection...
  ✓ Connected to 127.0.0.1:5552

Step 2: Creating stream 'example-stream'...
  ℹ Stream may already exist: Stream already exists

Step 3: Checking for existing offset...
  ℹ No stored offset found (first run)

Step 4: Creating consumer with auto-commit...
  ✓ Consumer created
  ℹ Auto-commit interval: 10 messages
  ℹ Consumer name: auto-commit-demo

Step 5: Processing messages (max 50)...
  ✓ [0] Processed message 1
  ✓ [1] Processed message 2
  ✓ [2] Processed message 3
  ✓ [3] Processed message 4
  ✓ [4] Processed message 5
  ✓ [5] Processed message 6
  ℹ No more messages, stopping

  ℹ No auto-commit yet
  ℹ Final offset will be stored on close()

Step 6: Cleaning up...
  ✓ Consumer closed (final offset stored)
  ✓ Connection closed

=== Example Complete ===
Messages processed: 6
Consumer name: auto-commit-demo

Run this example again to see resume behavior!
```

**Second Run (Resume):**

The output below is illustrative: it assumes the first run processed 50 messages (offsets 0 to 49, so the last processed offset is 49) and that more messages are available (publish more than 50 first). The resume position is `$stored + 1`, so the second run starts at offset 50.

```
=== Consumer Auto-Commit Example ===

Step 1: Creating connection...
  ✓ Connected to 127.0.0.1:5552

Step 2: Creating stream 'example-stream'...
  ℹ Stream may already exist: Stream already exists

Step 3: Checking for existing offset...
  ✓ Found stored offset 49; will resume at 50

Step 4: Creating consumer with auto-commit...
  ✓ Consumer created
  ℹ Auto-commit interval: 10 messages
  ℹ Consumer name: auto-commit-demo

Step 5: Processing messages (max 50)...
  ✓ [50] Processed message 1
  ...
```

## Best Practices

### 1. Choose the Right Interval

```php
// For critical data (payments, orders): small interval
$consumer = $connection->createConsumer(
    'payments',
    OffsetSpec::first(),
    name: 'payment-processor',
    autoCommit: 10  // Max 10 messages reprocessed
);

// For analytics: larger interval
$consumer = $connection->createConsumer(
    'analytics',
    OffsetSpec::first(),
    name: 'analytics-consumer',
    autoCommit: 1000  // Max 1000 messages reprocessed
);
```

### 2. Handle Duplicate Messages

Since auto-commit provides at-least-once semantics, your processing should be idempotent:

```php
function processMessage(Message $message): void
{
    $body = $message->getBody();
    if (!is_string($body)) {
        throw new \UnexpectedValueException('The message body is not a string.');
    }
    $data = json_decode($body, true);
    
    // Use idempotent operations
    // Example: UPSERT instead of INSERT
    $db->upsert('events', 
        ['id' => $data['id']],  // Unique key
        $data  // Data to insert/update
    );
}
```

### 3. Monitor Offset Lag

```php
// Periodically check how far behind the consumer is
function checkOffsetLag(Connection $connection, string $stream, string $consumerName): void
{
    $tempConsumer = $connection->createConsumer(
        $stream,
        OffsetSpec::first(),
        name: $consumerName
    );
    
    $storedOffset = $tempConsumer->queryOffset();

    if ($storedOffset !== null) {
        // Get latest offset from stream stats
        $latestOffset = getLatestStreamOffset($connection, $stream);

        $lag = $latestOffset - $storedOffset;

        if ($lag > 1000) {
            alert("Consumer {$consumerName} is {$lag} messages behind!");
        }
    }

    $tempConsumer->close();
}
```

## See Also

- [Basic Consumer Example](basic-consumer.md) - Simple consumer without offset tracking
- [Offset Resume Example](offset-resume.md) - Manual offset management
- [Consuming Guide](../guide/consuming.md) - Comprehensive consuming documentation
- [Offset Tracking Guide](../guide/offset-tracking.md) - Detailed offset management
- [Consumer API Reference](../api-reference/consumer.md) - Complete API documentation

# Offset Tracking

This guide covers managing message offsets in RabbitMQ Streams, including storage mechanisms, resume patterns, and best practices.

## Overview

Offset tracking is the mechanism that allows consumers to persist their position in a stream and resume consumption from that point after a restart or failure. RabbitMQ Streams provides **server-side** offset storage (persisted on the broker), eliminating the need for external databases or file-based **client-side** tracking.

## Key Concepts

### What is an Offset?

An offset is a monotonically increasing integer that represents the position of a message in a stream. Message offsets are usually contiguous, but broker-internal offset-tracking entries can create gaps:

- **Sequential**: Offsets usually increase by 1, but broker-internal offset-tracking entries can create gaps
- **Immutable**: Once assigned, an offset never changes
- **Durable**: Offsets survive server restarts
- **Per-stream**: Each stream has its own offset sequence

```
Stream: "events"
┌─────┬─────┬─────┬─────────┬─────┬─────┐
│  0  │  1  │  2  │   3     │  4  │  5  │
├─────┼─────┼─────┼─────────┼─────┼─────┤
│ msg │ msg │ msg │tracking │ msg │ msg │
└─────┴─────┴─────┴─────────┴─────┴─────┘
  ▲                                   ▲
  │                                   │
Offset 0 (first message)        Offset 5 (latest message)

Offset 3 is a broker-internal tracking entry, not a message delivered to the consumer.
```

### Named Consumers

Offset tracking requires a **named consumer** - a unique identifier that associates stored offsets with a specific consumer instance:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'payment-processor-v1'  // Unique consumer name
);
```

**Naming Best Practices:**
- Use descriptive names: `{service}-{version}`
- Include version numbers for compatibility: `order-processor-v2`
- Use consistent naming across restarts
- Avoid dynamic or random names

## Offset Types

RabbitMQ Streams supports the following offset specification types:

### 1. First

Start from the first message in the stream:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first()
);
```

**Use Cases:**
- Initial data load
- Full stream replay
- Backfilling historical data
- Testing and debugging

### 2. Last

Start from the last chunk of messages, delivered in full. The broker can deliver multiple messages from that final chunk, then continues with messages published later:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::last()
);
```

**Use Cases:**
- Real-time processing
- Event streaming
- Live monitoring
- Forward-only processing

### 3. Next

Start at the end of the stream—the next offset to be written—so only messages published after the subscription are delivered. A `Subscribe` frame carries no consumer reference, so `OffsetSpec::next()` does not consult a named consumer's stored offset and is not a resume mechanism.

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::next()
);
```

**Use cases:**
- Start processing live events from the current end of the stream
- Receive only messages published after subscribing

To resume an offset-tracked consumer, query its stored offset and pass `$stored + 1` to `OffsetSpec::offset()`; see the resume patterns below.

### 4. Offset

Start from a specific offset number:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::offset(1000)  // Start from offset 1000
);
```

**Use Cases:**
- Resume from known position
- Skip corrupted messages
- Partial replay
- Debugging specific messages

### 5. Timestamp

Ask the broker to start from a point in time:

```php
// The value is in MILLISECONDS since the Unix epoch.
$yesterday = (time() - 86400) * 1000;
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::timestamp($yesterday)
);
```

> **Chunk-granular, not per-message.** The broker resolves the value to the
> **first chunk whose chunk timestamp is greater than or equal to it, then
> delivers that chunk in full**. Chunks are the broker's batching unit and
> carry a single timestamp shared by every message in them, so messages
> written *before* the boundary are legitimately delivered whenever they
> share a chunk with a message written at or after it. A tie — the value
> exactly equal to a chunk's timestamp — selects the *earlier* chunk. An
> out-of-range value clamps to the closest end of the log.
>
> To pick a boundary reliably, derive it from the chunk timestamps the broker
> actually wrote — the `Message::getTimestamp()` values you read back from the
> stream — rather than from the client clock. See
> [`Message::getTimestamp()`](../api-reference/message.md#gettimestamp).
>
> **Milliseconds, not seconds.** `timestamp()` takes milliseconds since the
> Unix epoch. A value in seconds resolves near 1970 and replays the whole
> stream, like `first()`.

**Use Cases:**
- Time-based replay
- Recovery from specific time
- Processing recent data only
- Archival and cleanup

### 6. Server-Side Resolution (RabbitMQ 4.3+)

Resolve an OffsetSpec to a concrete offset on the broker before subscribing:

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$lastChunkOffset = $connection->resolveOffsetSpec('events', OffsetSpec::last());
$fromYesterday = $connection->resolveOffsetSpec(
    'events',
    OffsetSpec::timestamp((time() - 86400) * 1000)
);
```

The answer is usually a **chunk id**: `first()`/`last()` give the first and
last chunk id, `offset($n)` gives the chunk that contains offset `n`, and
`timestamp($ms)` the first chunk whose chunk timestamp is at or after the
value. A specification at or past the end of the stream — `next()`, an offset
above the last message, or a timestamp later than the last chunk's timestamp —
answers with the **next offset to be written** (the committed offset + 1)
instead. On an empty stream, `first()`, `last()` and `next()` all answer
`0` (and the stream statistics report `-1`). The optional third argument is a
properties map the broker applies when resolving
(for example `['filter.0' => 'important', 'match-unfiltered' => 'true']`);
the client sends it unchanged.

**Use Cases:**
- Pre-flight offset validation
- Converting relative specs to concrete values
- Determining exact resume positions
- Offset lag monitoring

**Note:** Requires RabbitMQ 4.3 or later. The client sends the command as an
unadvertised v1 frame. When the broker's handshake reported command versions
without a v1 range for the key, the method throws `ProtocolException` before
writing. When that optional exchange did not complete — RabbitMQ older than
3.11, a timeout, a non-OK reply or a malformed reply — no range is known and
the frame is sent; on a broker that predates 4.3 the unknown frame closes the
connection. There is no client-side fallback — resolve the position on the
client instead, from the messages you consume.

## Offset Storage

### What a Stored Offset Means

The consumer stores the offset of the **last processed message** — the same
convention as the Java, Go and .NET clients. Auto-commit, `close()` and a
manual `storeOffset()` all write that value. Resume with
`OffsetSpec::offset($stored + 1)`, because `OffsetSpec::offset()` is
inclusive:

```php
$stored = $consumer->queryOffset();               // e.g. 42, or null if none
$offset = $stored === null ? OffsetSpec::first() : OffsetSpec::offset($stored + 1);
$consumer = $connection->createConsumer(
    'events',
    $offset,                                       // inclusive: starts AT 43
    name: 'payment-processor-v1'
);
```

> **Changed in 2.0.0 (breaking).** In the 1.x line the library stored the *next*
> offset (`lastProcessedOffset + 1`). Stored values carry no marker of the
> version that wrote them, so the client cannot detect the difference. On the
> first resume from a pre-upgrade value, pass it to `OffsetSpec::offset()`
> **unchanged**: that subscribes at the stored value, which is the next
> unprocessed message. Afterwards use `$stored + 1` as above. Adding 1 to a
> pre-upgrade value skips one message once; keeping the old pattern with new
> values redelivers one message once. Both failures are bounded to that first
> resume. A single-active-consumer group's default activation handler adds 1
> itself; [Upgrade Notes](upgrade-notes.md) give the one-time rewrite that
> avoids a skip.

> **History.** Auto-commit stored the last *consumed* offset before v1.3.0,
> which redelivered that message on every resume (#396), and the next offset
> from v1.3.0 through the 1.x line.

### Manual Storage

Store offsets explicitly after successful message processing:

```php
// processMessage() and handleFailure() are placeholders for your application code.
$messages = $consumer->read();

foreach ($messages as $message) {
    // Process the message
    $success = processMessage($message);
    
    if ($success) {
        // Store the offset of the last processed message
        $consumer->storeOffset($message->getOffset());
    } else {
        // Handle failure - don't store offset
        handleFailure($message);
        break; // Stop processing
    }
}
```

**Characteristics:**
- **At-least-once semantics**: Offset stored only after successful processing. If the process dies after processing a message but before `storeOffset()` returns, that one message is delivered again on resume
- **Granular control**: Store offset per message or batch
- **Synchronous**: `storeOffset()` makes a round-trip to the server
- **Durable**: Offsets are persisted on the server

### Auto-Commit Storage

Enable automatic offset storage at regular intervals:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'auto-consumer',
    autoCommit: 100  // Store every 100 messages
);
```

**Characteristics:**
- **At-least-once semantics**: May reprocess up to N messages after crash
- **Counter-based**: Stores offset every N messages
- **Final commit**: Stores offset on `close()`
- **Performance**: Fewer server round-trips than manual storage

### Storage Comparison

| Approach | Durability | Performance | Complexity | Use Case |
|----------|-----------|-------------|------------|----------|
| Manual | High | Lower | Higher | At-least-once, at most one message reprocessed after a crash |
| Auto-commit | Medium | Higher | Lower | At-least-once, up to N messages reprocessed after a crash |

## Querying Offsets

### Query Stored Offset

Retrieve the last stored offset for a named consumer:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'my-consumer'
);

$lastOffset = $consumer->queryOffset();

if ($lastOffset === null) {
    echo "No stored offset found\n";
} else {
    echo "Last stored offset: {$lastOffset}\n";
}
```

**Important Notes:**
- Requires a named consumer
- Returns the offset last stored via `storeOffset()` or auto-commit: the offset of the last processed message, so a resume passes `$stored + 1` to `OffsetSpec::offset()`
- Returns `null` when no offset has been stored (the broker's `NO_OFFSET`) — no exception
- Values written by this library up to 1.x are next offsets; resume from them at the stored value itself (see [Upgrade Notes](upgrade-notes.md))
- Makes a round-trip to the server

## Resume Patterns

### Pattern 1: Simple Resume

Basic resume from stored offset:

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

function createResumingConsumer(
    Connection $connection,
    string $stream,
    string $consumerName
): \CrazyGoat\RabbitStream\Client\Consumer {
    // Create temporary consumer to query offset
    $tempConsumer = $connection->createConsumer(
        $stream,
        OffsetSpec::first(),
        name: $consumerName
    );

    $storedOffset = $tempConsumer->queryOffset();
    $tempConsumer->close();

    // No stored offset (null): start from the beginning. Otherwise resume one
    // past the last processed offset (OffsetSpec::offset() is inclusive).
    $resumeAt = $storedOffset === null ? OffsetSpec::first() : OffsetSpec::offset($storedOffset + 1);

    return $connection->createConsumer(
        $stream,
        $resumeAt,
        name: $consumerName
    );
}

// Usage
$connection = Connection::create('127.0.0.1');
$consumer = createResumingConsumer($connection, 'events', 'processor-v1');

try {
    while ($message = $consumer->readOne()) {
        processEvent($message);
        $consumer->storeOffset($message->getOffset());
    }
} finally {
    $consumer->close();
}
```

### Pattern 2: Resume with queryOffset() and OffsetSpec::offset()

`OffsetSpec::next()` starts at the end of the stream; it does not resume from a named consumer's stored offset. Query that offset explicitly, then subscribe one past it (or start from the beginning if no offset exists):

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('127.0.0.1');
$stream = 'events';
$consumerName = 'my-consumer';

$storedOffset = $connection->queryOffset($consumerName, $stream);
$startOffset = $storedOffset === null
    ? OffsetSpec::first()
    : OffsetSpec::offset($storedOffset + 1);

$consumer = $connection->createConsumer(
    $stream,
    $startOffset,
    name: $consumerName
);

try {
    while ($message = $consumer->readOne()) {
        processEvent($message);
        $consumer->storeOffset($message->getOffset());
    }
} finally {
    $consumer->close();
}
```

### Pattern 3: Resume with Auto-Commit

Combine auto-commit with resume for automatic offset management:

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('127.0.0.1');

// Query last offset
$tempConsumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'auto-consumer'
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
    name: 'auto-consumer',
    autoCommit: 100
);

try {
    $processed = 0;
    while ($message = $consumer->readOne(timeout: 10.0)) {
        processEvent($message);
        $processed++;
    }
    echo "Processed {$processed} messages\n";
} finally {
    // Final offset automatically stored on close()
    $consumer->close();
}
```

### Pattern 4: Batch Processing with Offset Tracking

Process messages in batches and store offset after each batch:

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('127.0.0.1');

// Resume from last offset
$tempConsumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'batch-processor'
);

$startOffset = OffsetSpec::first();
$storedOffset = $tempConsumer->queryOffset();

if ($storedOffset !== null) {
    $startOffset = OffsetSpec::offset($storedOffset + 1);
}

$tempConsumer->close();

$consumer = $connection->createConsumer(
    'events',
    $startOffset,
    name: 'batch-processor',
    initialCredit: 100
);

$batch = [];
$batchSize = 50;
$lastOffset = 0;

try {
    while (true) {
        $messages = $consumer->read(timeout: 5.0);
        
        foreach ($messages as $message) {
            $batch[] = $message;
            $lastOffset = $message->getOffset();
            
            if (count($batch) >= $batchSize) {
                // Process batch
                processBatch($batch);
                
                // Store the offset of the last processed message
                $consumer->storeOffset($lastOffset);
                
                $batch = [];
            }
        }
        
        // Process remaining messages
        if (!empty($batch)) {
            processBatch($batch);
            $consumer->storeOffset($lastOffset);
            $batch = [];
        }
    }
} finally {
    $consumer->close();
}
```

## Best Practices

### 1. Choose the Right Offset Type

```php
// For initial data load
OffsetSpec::first()

// For real-time processing
OffsetSpec::last()

// For resume after restart, query the stored last processed offset first
$storedOffset = $connection->queryOffset('my-consumer', 'events');
$resumeAt = $storedOffset === null ? OffsetSpec::first() : OffsetSpec::offset($storedOffset + 1);

// For time-based replay (value in milliseconds since the Unix epoch)
OffsetSpec::timestamp($timestamp)
```

### 2. Use Descriptive Consumer Names

```php
// Good: descriptive and versioned
name: 'order-processor-v2'
name: 'payment-service-prod'
name: 'analytics-consumer-2024'

// Bad: non-descriptive or dynamic
name: 'consumer-' . uniqid()  // Changes every restart!
name: 'my-consumer'           // Too generic
```

The name must be at most 255 bytes long when you store or query offsets, or when you use `autoCommit`, `autoCommitIntervalSeconds` or `singleActiveConsumer`; a longer name throws `InvalidArgumentException`.

### 3. Store Offsets After Successful Processing

```php
// processMessage() and handleFailure() are placeholders for your application code.
foreach ($messages as $message) {
    try {
        // Process first
        processMessage($message);
        
        // Store the offset of the last processed message, only after success
        $consumer->storeOffset($message->getOffset());
    } catch (\Exception $e) {
        // Don't store offset on failure
        // Message will be reprocessed on restart
        handleFailure($e, $message);
        break;
    }
}
```

### 4. Handle Missing Offsets Gracefully

```php
$storedOffset = $consumer->queryOffset();
$startOffset = $storedOffset === null ? OffsetSpec::first() : OffsetSpec::offset($storedOffset + 1);
```

### 5. Use Auto-Commit for High Throughput

```php
// When processing thousands of messages per second
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'high-throughput-consumer',
    autoCommit: 1000  // Store every 1000 messages
);
```

### 6. Monitor Offset Lag

```php
// Periodically check how far behind the consumer is
function getOffsetLag(Connection $connection, string $stream, string $consumerName): int {
    // Query stored offset
    $tempConsumer = $connection->createConsumer($stream, OffsetSpec::first(), name: $consumerName);
    $storedOffset = $tempConsumer->queryOffset();
    $tempConsumer->close();

    if ($storedOffset === null) {
        // Nothing consumed yet: the whole stream is "behind".
        $storedOffset = 0;
    }

    // Get latest offset (would need to query stream stats)
    // This is a simplified example
    $latestOffset = getLatestStreamOffset($connection, $stream);

    return $latestOffset - $storedOffset;
}

// Alert if lag is too high
$lag = getOffsetLag($connection, 'events', 'my-consumer');
if ($lag > 10000) {
    alert("Consumer is {$lag} messages behind!");
}
```

### 7. Clean Up Old Consumer Names

When deploying new versions, clean up old consumer names to free server resources:

```php
// Old consumer names may accumulate over time
// Consider a cleanup strategy for obsolete names

// Example: versioned naming with cleanup
$version = getenv('CONSUMER_VERSION') ?: 'v1';
$consumerName = "processor-{$version}";

// On deployment, clean up old versions
if ($version === 'v2') {
    // Delete offset storage for v1
    deleteConsumerOffset('processor-v1');
}
```

## Common Pitfalls

### 1. Forgetting to Name the Consumer

```php
// Wrong: unnamed consumer can't store offsets
$consumer = $connection->createConsumer('events', OffsetSpec::first());
$consumer->storeOffset(100);  // Throws exception!

// Right: named consumer can store offsets
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'my-consumer'
);
$consumer->storeOffset(100);  // Works!
```

### 2. Storing Offset Before Processing

```php
// processMessage() is a placeholder for your application code.
// Wrong: may lose messages on crash
foreach ($messages as $message) {
    $consumer->storeOffset($message->getOffset());  // Stored before processing!
    processMessage($message);  // If crash here, message is lost
}

// Right: store after successful processing
foreach ($messages as $message) {
    processMessage($message);
    $consumer->storeOffset($message->getOffset());  // Stored after success
}
```

### 3. Using Dynamic Consumer Names

```php
// Wrong: new name every restart = no resume possible
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'consumer-' . gethostname()  // Changes on every host!
);

// Right: consistent name across restarts
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'payment-processor-v1'  // Consistent name
);
```

### 4. Not Handling a Missing Offset

```php
// Wrong: treating null as a real offset
$storedOffset = $consumer->queryOffset();  // null if no offset stored!
$start = OffsetSpec::offset($storedOffset + 1); // TypeError / bogus offset

// Right: treat null as "no offset stored yet"
$storedOffset = $consumer->queryOffset();
$start = $storedOffset === null ? OffsetSpec::first() : OffsetSpec::offset($storedOffset + 1);
```

## Low-Level Offset Operations

For advanced use cases, use protocol-level commands. The snippets below use a raw `StreamConnection` (`$stream`) — the low-level API. If you only need to store or query an offset by reference, the high-level `Connection` already covers it:

```php
// High-level, reference-based (no consumer instance needed)
$connection->storeOffset('my-consumer', 'events', 1000);

$stored = $connection->queryOffset('my-consumer', 'events');
```

### Store Offset (Fire-and-Forget)

```php
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;

// $stream is a handshaken StreamConnection (low-level API)
$storeOffset = new StoreOffsetRequestV1(
    reference: 'my-consumer',
    stream: 'events',
    offset: 1000
);

$stream->sendMessage($storeOffset);
// No response expected
```

### Query Offset

```php
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;

// $stream is a handshaken StreamConnection (low-level API)
$queryOffset = new QueryOffsetRequestV1(
    reference: 'my-consumer',
    stream: 'events'
);

$stream->sendMessage($queryOffset);
$response = $stream->readMessage();

if ($response instanceof QueryOffsetResponseV1) {
    $offset = $response->getOffset();
    echo "Stored offset: {$offset}\n";
}
```

## See Also

- [Consuming Guide](consuming.md) - Main consuming documentation
- [Consumer API Reference](../api-reference/consumer.md) - Complete Consumer API
- [Message API Reference](../api-reference/message.md) - Message object documentation
- [Offset Resume Example](../examples/offset-resume.md) - Complete resume example
- [Consumer Auto-Commit Example](../examples/consumer-auto-commit.md) - Auto-commit example

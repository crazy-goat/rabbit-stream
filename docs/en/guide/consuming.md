# Consuming Messages

This guide covers receiving messages from RabbitMQ Streams using both the high-level Consumer API and low-level protocol commands.

## Overview

RabbitMQ Streams provides durable, append-only message streams. Consumers read messages from these streams using an offset-based subscription model. The client library offers two approaches:

1. **High-level Consumer API** - Simple, convenient interface for most use cases
2. **Low-level Protocol** - Direct protocol access for advanced scenarios

## 1. Basic Consuming

### Creating a Consumer

Use `Connection::createConsumer()` to create a high-level consumer. Save the PHP snippets in this guide as scripts in your Composer project's root directory; they load Composer dependencies with `require_once __DIR__ . '/vendor/autoload.php';`. The snippets use the stream `my-stream`. Create it once before you run them. The [Quick Start guide](../getting-started/quick-start.md) shows the call (step 2, `createStream()`). `createStream()` throws `ProtocolException` if the stream already exists.

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

require_once __DIR__ . '/vendor/autoload.php';

$connection = Connection::create('127.0.0.1');

// Create a consumer starting from the first message
$consumer = $connection->createConsumer(
    stream: 'my-stream',
    offset: OffsetSpec::first()
);
```

### Reading Messages

The Consumer provides two methods for reading messages:

**Read multiple messages:**
```php
// Read up to available messages with 5-second timeout
$messages = $consumer->read(timeout: 5.0);

foreach ($messages as $message) {
    echo "Offset: {$message->getOffset()}\n";
    echo "Body: {$message->getBody()}\n";
}
```

**Read a single message:**
```php
// Read one message with 5-second timeout
$message = $consumer->readOne(timeout: 5.0);

if ($message !== null) {
    echo "Received: {$message->getBody()}\n";
} else {
    echo "No message received within timeout\n";
}
```

**Note:** The body is not always a string. A message from another AMQP 1.0 client can carry an array, `null`, a `bool`, an `int` or a `float`. Check the type before you print the body. See [`Message::getBody()`](../api-reference/message.md#getbody).

`readOne()` returns the oldest unread `Message`, or `null` when none arrived
within `$timeout` (it never throws on timeout). `read()` instead returns the
whole buffered batch as an array — empty when nothing arrived. Passing
`timeout: 0.0` to either method drains only what is already buffered and does
**not** poll the socket, which is useful to interleave consumption with other
work.

### Consumer Lifecycle

Always close the consumer when done to free resources:

```php
// processMessage() is a placeholder for your application code.
try {
    while ($message = $consumer->readOne()) {
        processMessage($message);
    }
} finally {
    $consumer->close();  // Unsubscribes and cleans up
}
```

`while ($message = $consumer->readOne())` ends at the first 5-second idle period, when `readOne()` returns `null`. It does not mean that the stream has no more messages later. To keep consuming, use `while (true)` and skip the `null` results.

The `close()` method:
- Sends `Unsubscribe` command to the server
- Stores final offset if auto-commit is enabled
- Clears the internal message buffer
- Frees the subscription ID for reuse

### Complete Basic Example

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

require_once __DIR__ . '/vendor/autoload.php';

$connection = Connection::create('127.0.0.1');

// Create consumer starting from the beginning
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first()
);

try {
    echo "Consuming messages...\n";
    
    while (true) {
        $messages = $consumer->read(timeout: 5.0);
        
        if (empty($messages)) {
            echo "No new messages, waiting...\n";
            continue;
        }
        
        foreach ($messages as $message) {
            echo "[{$message->getOffset()}] {$message->getBody()}\n";
        }
    }
} catch (\Exception $e) {
    echo "Error: {$e->getMessage()}\n";
} finally {
    $consumer->close();
    $connection->close();
}
```

## 2. OffsetSpec - Where to Start

The `OffsetSpec` determines where consumption begins in the stream. The protocol defines five offset types for a subscription:

| Method | Description | Use Case |
|--------|-------------|----------|
| `OffsetSpec::first()` | Start from the first message | Initial data load, full replay |
| `OffsetSpec::last()` | Start from the last chunk of messages, delivered in full | Real-time processing including the final chunk |
| `OffsetSpec::next()` | Start at the end of the stream (messages published after subscription) | Receive only new messages |
| `OffsetSpec::offset(int $offset)` | Start at a specific offset (inclusive); if retention has removed it, start at the first available offset | Resume from known position |
| `OffsetSpec::timestamp(int $timestamp)` | Start at the first chunk with chunk timestamp >= the value; **milliseconds** since the epoch (chunk-granular) | Time-based replay |

### Offset Type Examples

**First - Full Replay:**
```php
// Process all messages from the beginning
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first()
);
```

**Last - Start at the Last Chunk:**
```php
// The broker delivers the final chunk in full, then newer messages
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::last()
);
```

**Next - New Messages Only:**
```php
// Start at the end of the stream; receive messages published after subscription
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::next()
);
```

**Specific Offset:**
```php
// Start from a known offset
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::offset(1000)
);
```

**Timestamp-based:**
```php
// Start at the first chunk whose chunk timestamp is >= the value.
// The value is in MILLISECONDS since the Unix epoch.
$yesterday = (time() - 86400) * 1000;
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::timestamp($yesterday)
);
```

> **Chunk-granular, not per-message.** The broker resolves the value to the
> **first chunk whose chunk timestamp is greater than or equal to it, then
> delivers that chunk in full**, so messages written before the boundary are
> still delivered when they share a chunk with one written at or after it (a
> tie selects the earlier chunk). Derive the boundary from the
> `Message::getTimestamp()` values the broker wrote — not the client clock —
> so it cannot land inside a chunk. An out-of-range value clamps to the closest
> end of the log.
>
> **Milliseconds, not seconds.** `timestamp()` takes milliseconds since the
> Unix epoch (as `Message::getTimestamp()` returns). A value in seconds
> resolves near 1970 and silently replays the whole stream, like `first()`.

### Choosing the Right Offset

```
┌─────────────────────────────────────────────────────────────────┐
│                    Offset Selection Guide                       │
└─────────────────────────────────────────────────────────────────┘

First time consuming?          →  OffsetSpec::first()
Start from the last chunk?      →  OffsetSpec::last() (delivered in full)
Start at the stream end?        →  OffsetSpec::next() (new messages only)

Resuming after restart?        →  Consumer::queryOffset() / Connection::queryOffset()
                              →  OffsetSpec::offset($storedOffset + 1) (or first() if none)

Processing recent data only?   →  OffsetSpec::timestamp((time() - 3600) * 1000)
```

## 3. Message Object

When consuming, you receive `Message` objects containing the message data and metadata.

### Core Properties

```php
$message = $consumer->readOne();

// Stream position
$offset = $message->getOffset();        // int: position in stream
$timestamp = $message->getTimestamp();    // int: timestamp of the CHUNK this
                                          // message was delivered in (ms since
                                          // epoch), shared by every message in
                                          // that chunk — not a per-message time

// Message content
$body = $message->getBody();              // string|array|int|float|bool|null
```

### AMQP Properties

Messages may include AMQP 1.0 properties set by the producer:

```php
// Get all properties
$properties = $message->getProperties();

// Common convenience getters
$messageId = $message->getMessageId();           // mixed
$correlationId = $message->getCorrelationId();   // mixed
$contentType = $message->getContentType();       // ?string
$subject = $message->getSubject();               // ?string
$creationTime = $message->getCreationTime();     // ?int
$groupId = $message->getGroupId();               // ?string
```

### Application Properties

Custom headers set by the producer:

```php
$headers = $message->getApplicationProperties();

// Access custom headers
$eventType = $headers['event-type'] ?? 'unknown';
$priority = $headers['priority'] ?? 'normal';
```

### Working with JSON Messages

```php
$message = $consumer->readOne();
$body = $message->getBody();

if ($message->getContentType() === 'application/json' && is_string($body)) {
    $data = json_decode($body, true);
    
    // Process with metadata
    $metadata = [
        'offset' => $message->getOffset(),
        'timestamp' => $message->getTimestamp(),
        'message-id' => $message->getMessageId(),
    ];
    
    processEvent($data, $metadata);
}
```

For complete Message API documentation, see [Message API Reference](../api-reference/message.md).

### Client-Side Post-Filter

Broker-side filters (above) narrow by filter value. For finer control, pass a `postFilter` predicate to `createConsumer()`: it runs on each delivered message after the broker filter and, when it returns `false`, the message is dropped before buffering and never reaches `read()` (#1155).

```php
$consumer = $connection->createConsumer(
    stream: 'orders',
    offset: OffsetSpec::next(),
    postFilter: static fn(Message $message): bool => $message->getSubject() === 'priority',
);
```

Dropped messages do not count as processed: a trailing run of dropped messages at a resume point is replayed and dropped again. A predicate that throws propagates to the `read()` caller and the chunk is not buffered, like a decode failure. The predicate receives the lazily decoded `Message`, so reading the body forces AMQP decoding of that message.

## 4. Offset Tracking and Resume

Offset tracking allows consumers to persist their position in a stream and resume from that point after a restart.

### Named Consumers

To enable offset tracking, provide a unique name when creating the consumer:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'event-processor-v1'  // Unique consumer name
);
```

### Storing Offsets

Manually store the current offset after successful processing:

```php
$messages = $consumer->read();

foreach ($messages as $message) {
    // Process the message
    processEvent($message);
    
    // Store the offset of the last processed message
    $consumer->storeOffset($message->getOffset());
}
```

### Querying Stored Offsets

Retrieve the last stored offset to resume consumption:

```php
// Create a temporary consumer to query the offset
$tempConsumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'event-processor-v1'
);

$storedOffset = $tempConsumer->queryOffset();
$tempConsumer->close();

if ($storedOffset === null) {
    // No stored offset found, start from beginning
    $consumer = $connection->createConsumer(
        'events',
        OffsetSpec::first(),
        name: 'event-processor-v1'
    );
} else {
    echo "Last processed offset: {$storedOffset}\n";

    // Resume one past the stored offset (OffsetSpec::offset() is inclusive)
    $consumer = $connection->createConsumer(
        'events',
        OffsetSpec::offset($storedOffset + 1),
        name: 'event-processor-v1'
    );
}
```

### Resume Pattern

Complete pattern for resuming consumption:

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
    // Try to query existing offset
    $tempConsumer = $connection->createConsumer(
        $stream,
        OffsetSpec::first(),
        name: $consumerName
    );
    
    $storedOffset = $tempConsumer->queryOffset();
    $tempConsumer->close();

    // null = no stored offset, so start from the beginning; otherwise resume one
    // past the stored offset (the offset of the last processed message).
    return $connection->createConsumer(
        $stream,
        $storedOffset === null ? OffsetSpec::first() : OffsetSpec::offset($storedOffset + 1),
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

For detailed offset tracking documentation, see [Offset Tracking Guide](offset-tracking.md).

## 5. Auto-Commit

Auto-commit automatically stores offsets at regular intervals, reducing the need for manual `storeOffset()` calls.

### Enabling Auto-Commit

Set the `autoCommit` parameter when creating the consumer:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'auto-consumer',
    autoCommit: 100, // Store offset every 100 messages
    autoCommitIntervalSeconds: 5.0, // or store at most once per 5 seconds (#1158)
);
```

### How It Works

1. **Counter-based**: The consumer counts messages and stores the offset every N messages
2. **Time-based**: With `autoCommitIntervalSeconds`, it also stores when the interval has elapsed, checked as messages are processed
3. **Final commit on close**: When `close()` is called, the final offset is stored, with either trigger set
4. **Requires named consumer**: Auto-commit only works with named consumers

### What Gets Stored

The consumer stores the offset of the **last processed message** — the same
convention as the Java, Go and .NET clients. Auto-commit, `close()` and a
manual `storeOffset()` all write that value. Resume with
`OffsetSpec::offset($stored + 1)`, because `OffsetSpec::offset()` is inclusive:

```php
$stored = $connection->queryOffset('auto-consumer', 'events');
$offset = $stored === null ? OffsetSpec::first() : OffsetSpec::offset($stored + 1);
$consumer = $connection->createConsumer('events', $offset, name: 'auto-consumer');
```

> `queryOffset()` returns `null` when nothing has been stored yet (the broker's
> `NO_OFFSET`), rather than throwing.

> **Changed in 2.0.0 (breaking).** In the 1.x line the library stored the *next*
> offset (`lastProcessedOffset + 1`). Stored values carry no marker of the
> version that wrote them, so the client cannot tell the two conventions apart.
> On the first resume from a pre-upgrade value, pass it to
> `OffsetSpec::offset()` **unchanged**: that subscribes at the stored value,
> which is the next unprocessed message. Afterwards use `$stored + 1` as
> above. Adding 1 to a pre-upgrade value skips one message once; keeping the
> old pattern with new values redelivers one message once. Both failures are
> bounded to that first resume. A single-active-consumer group's default
> activation handler cannot apply the "pass it unchanged" step; the upgrade
> notes describe how to rewrite the stored value to avoid one skipped message.
> See [Upgrade Notes](upgrade-notes.md).

> **History.** Auto-commit stored the last *consumed* offset before v1.3.0
> (resuming redelivered it, #396), and the next offset from v1.3.0 through the 1.x line.

### Trade-offs

| Approach | Pros | Cons |
|----------|------|------|
| Manual commit | At most one message reprocessed after a crash (at-least-once) | More code, slower |
| Auto-commit | Less code, faster | May reprocess up to N messages after crash |

### Best Practices

```php
// Choose auto-commit interval based on your requirements:

// High reliability: small interval
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'reliable-consumer',
    autoCommit: 10   // Store every 10 messages
);

// High throughput: larger interval
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'fast-consumer',
    autoCommit: 1000  // Store every 1000 messages
);
```

### Complete Auto-Commit Example

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('127.0.0.1');

// Create consumer with auto-commit every 100 messages
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'auto-commit-consumer',
    autoCommit: 100,
    initialCredit: 50
);

try {
    $processed = 0;
    
    while ($message = $consumer->readOne(timeout: 10.0)) {
        processEvent($message->getBody());
        $processed++;
        
        // Offset is automatically stored every 100 messages
        if ($processed % 100 === 0) {
            echo "Processed {$processed} messages\n";
        }
    }
    
    echo "Total processed: {$processed}\n";
} finally {
    // Final offset is automatically stored on close()
    $consumer->close();
}
```

## 6. Flow Control

RabbitMQ Streams uses a credit-based flow control system to prevent consumers from being overwhelmed.

### How It Works

1. **Initial Credit**: Specified when creating the consumer
2. **Credit Consumption**: Each delivered **chunk** consumes one credit, no matter how many messages it contains
3. **Credit Replenishment**: The client automatically sends more credits as buffered chunks are drained
4. **Backpressure**: When credits run out, the server stops sending **chunks**

### Configuration

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::last(),
    initialCredit: 100  // Request 100 chunks at a time
);
```

### Buffer Back-Pressure (`maxBufferSize`)

`initialCredit` (and the adaptive `creditWindowBytes`) control how many
**chunks** are in flight; `maxBufferSize` is a separate, **message**-granular
target — the ceiling on unread messages the consumer keeps in memory (default
`1000`). When the unread count reaches it, the consumer stops granting new
credit, so the server eventually stops delivering new chunks; withheld credit
is remembered and granted back as `read()`/`readOne()` drain the buffer.

A delivered chunk is atomic and is never split or dropped (at-least-once
delivery), so the buffer can transiently hold **more** than `maxBufferSize`
messages — by the chunks already in flight when it filled up, not by a single
chunk. Lower it for a slow or memory-constrained consumer:

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::last(),
    initialCredit: 10,
    maxBufferSize: 100,   // keep the in-memory backlog small
);
```

`maxBufferSize` must be positive; `0` or a negative value throws
`CrazyGoat\RabbitStream\Exception\InvalidArgumentException` when the consumer
is created. For the full chunk-vs-message contract, see the
[Consumer API reference](../api-reference/consumer.md#flow-control).

### Credit Guidelines

Credits are **chunk-granular**: one credit admits one future chunk delivery,
whatever its message count. Size the window from chunk size and consume speed,
not from a message count.

| Credit Value | Use Case | Trade-off |
|--------------|----------|-----------|
| 1-10 | Slow consumer, or large chunks (a batching producer) | Low memory, more round-trips |
| 10-50 | Balanced | Good default floor for most apps |
| 100+ | High throughput, small chunks | Higher memory |

The adaptive `creditWindowBytes` window (default 8 MiB) raises the target above
this floor automatically, so `initialCredit` is only the starting minimum. For
detailed flow control documentation, see [Flow Control Guide](flow-control.md).

## 7. Stream Filtering

The broker can filter a stream by a per-message filter value tagged at publish
time, so a consumer only receives chunks that may contain matching messages.

> **Caveat — chunk granularity.** Filtering happens on whole chunks via a
> bloom filter, not per message: a chunk is delivered as soon as its bloom
> filter *may* contain a subscribed value, and every message in a delivered
> chunk arrives, matching or not. A chunk containing *only* non-matching
> values is never delivered, but a delivered chunk can still contain
> non-matching messages if they share a chunk with a matching one. Exact,
> message-granular filtering requires the application to post-filter using
> the message's own filter value.

**Publishing with a filter value:**
```php
$producer = $connection->createProducer('events');
$producer->sendWithFilter('order created', filterValue: 'region-eu');
$producer->sendWithFilter('order created', filterValue: 'region-us');
```

**Subscribing with matching filter values:**
```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    filterValues: ['region-eu'],
    matchUnfiltered: false, // set true to also receive messages with no filter value
);
```

## 8. Single Active Consumer

Single active consumer (SAC) lets several consumers share one logical
subscription (identified by `name`): the broker activates exactly one at a
time and hands over activation to another when the active one disconnects —
useful for HA consumer groups without duplicate processing.

```php
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'order-processor',    // required: the broker groups SAC consumers by this reference
    autoCommit: 1,               // store progress so a successor can resume without gaps
    singleActiveConsumer: true,
);

if ($consumer->isActive()) {
    $messages = $consumer->read(timeout: 5.0);
}
```

By default, when this consumer is activated it resumes right after its
stored offset (or its initial `OffsetSpec` if nothing was stored yet). When
it is deactivated, it drops its unread messages. With auto-commit enabled
(`autoCommit` or `autoCommitIntervalSeconds`) and a
`name` set, it also stores its position (the offset of the last message it
processed), but only when that position is ahead of the stored offset. The next
active consumer resumes one past the stored offset, so at or after that message.
A crash can still deliver messages again, so make your processing safe to repeat.
While `isActive()` is `false`, `read()`, `readOne()` and `drain()` return no
messages. Override this with `onConsumerUpdate()`:

```php
$consumer->onConsumerUpdate(function (bool $active, $consumer): ?OffsetSpec {
    if (!$active) {
        return null; // keep current position, nothing else to do
    }
    // custom resume logic, e.g. always replay from the start
    return OffsetSpec::first();
});
```

Grouping is by `name` **across connections** — two consumers on the same
stream with the same `name` on different connections join the same SAC
group; on the same connection they would not (each subscription is
independent per connection).

## 9. Stream Deleted or Leader Moved (MetadataUpdate)

When the stream becomes unavailable the broker pushes a `MetadataUpdate` and
drops the subscription together with its outstanding credit. The `Consumer`
recovers on its own:

- `read()`/`readOne()` notice the lost subscription and re-`Subscribe`,
  retrying with exponential back-off (50 ms up to 1 s) while the stream is
  missing — usually because it is being recreated.
- After a brief unavailability (a leader move) the consumer resumes right
  after the last message it processed.
- If the stream was deleted and recreated its offsets start over. When the
  client services the `MetadataUpdate` (on the next `read()`/`readOne()`), the
  consumer asks the broker for the stream's statistics: `STREAM_NOT_EXIST`, or
  a still empty stream (`committed_offset` and `last_chunk_id` both -1), means the
  stream it read from is gone, so it restarts from the initial `OffsetSpec`
  instead of skipping the first messages of the new stream. A recreated stream
  that is shorter than what was consumed is still caught by the committed-offset
  check.
  **Limit:** a recreate that is complete *and already repopulated* past the
  consumer's last offset before the client services the `MetadataUpdate` (the
  application simply does not read for a while) is invisible to this check: the
  stream looks healthy, the consumer resumes at `lastOffset + 1` and can still
  skip the first messages of the new stream. `StreamStats` has no field that
  survives a recreate — a new stream starts again at chunk id 0 and offset 0 —
  so the client cannot detect that case. Check the stream out of band when an
  application deletes and recreates streams it also consumes.
- The probe is one synchronous `StreamStats` round trip with a 5 s timeout. It
  runs while the `MetadataUpdate` is dispatched by a library call, so a
  `read()`/`readOne($timeout)` that services the frame can run past its own
  timeout by up to that probe.
- One `MetadataUpdate` starts one probe per stream and connection. All consumers
  of the stream on that connection share the answer, and each applies it to its
  own progress: a consumer that has read nothing is not marked as restarted.
- A probe without a clear answer (a timeout, `STREAM_NOT_AVAILABLE`, an
  unexpected reply) is not repeated. The re-subscribe is the retry: each
  consumer that has processed a message asks for the statistics again on its next
  `read()`/`readOne()`. While the stream is unavailable or its statistics are not
  settled, it tries again with the 50 ms to 1 s back-off. Each attempt is one
  `StreamStats` request per consumer. A request without a reply is retried in the
  same way; an unexpected reply is thrown by `read()`/`readOne()`.
  **Limit:** this retry detects a recreate only if the stream is still missing,
  empty or shorter than what was consumed at that next read. If a new stream has
  grown past the consumer's last offset by then, the consumer resumes at
  `lastOffset + 1` and skips messages. No consumer gets an earlier probe of its
  own: an inconclusive answer applies to all of them.
- `committed_offset` -1 alone does not prove a recreate. After a leader election a
  healthy replicated stream reports it for a short time (5-160 ms on RabbitMQ 4),
  while `last_chunk_id` shows that the data is there. The consumer then waits with
  the same back-off until the statistics are settled, and resumes after the last
  processed message.
- In rare cases a healthy stream can still look shorter than what was consumed:
  while a slow quorum confirms the log again after an election, or when the answer
  comes from a new or lagging replica. The consumer then restarts and delivers
  messages again. This is on purpose, because the opposite mistake skips messages.
  This restart also sets `wasStreamRecreated()` and logs the warning.
- Brokers before RabbitMQ 4.3 do not report `committed_offset`. There only
  `STREAM_NOT_EXIST` proves a recreate, and otherwise the consumer resumes after
  the last processed message.
- The adaptive credit window is granted again after the re-subscribe, so
  throughput returns to where it was.

```php
$consumer = $connection->createConsumer('my-stream', OffsetSpec::first());

// ... the stream is deleted and recreated elsewhere ...

$messages = $consumer->read(timeout: 5.0);   // re-subscribes, then reads
echo $consumer->getResubscribeCount();       // 1
if ($consumer instanceof Consumer && $consumer->wasStreamRecreated()) {
    // The stream is a new one: drop offsets and state saved for the old stream.
}
```

`wasStreamRecreated()` is on the `CrazyGoat\RabbitStream\Client\Consumer` class only.
`createConsumer()` returns `ConsumerInterface`, so check the class first.

`wasStreamRecreated()` tells a restart on a recreated stream from a leader move.
It becomes `true` when the consumer has re-subscribed from its initial
`OffsetSpec`, and it stays `true` for the lifetime of the consumer. Use it to drop
offsets or deduplication state that you saved for the old stream. The consumer also
logs one warning per restart to the logger of the connection. A leader move
normally gives neither signal; the exception is the rare case above, where a healthy
stream looks shorter than what was consumed. Before you delete saved state that you
cannot rebuild, check that the stream really is a new one. Two recreates also give neither signal: one that hits the limit
above, and one that completes before the re-subscribe while the consumer has
processed no message (since its creation or its last restart). In the second case
the consumer starts from its initial `OffsetSpec`, as it would on the old stream.

After a restart the consumer forgets its position in the old stream. Another loss
before the first read starts from the initial `OffsetSpec` again, and auto-commit
does not store the old offset on the new stream.

### A re-subscribe without a reply

A re-subscribe can get no reply, for example on a cluster without a leader.
`read()`/`readOne()` do not throw then: the request is sent again with the 50 ms
to 1 s back-off, and the call ends at its timeout.

- After a `Subscribe` without a reply the broker may or may not have the
  subscription. The consumer sends `Unsubscribe` for the id before the next
  `Subscribe`, and accepts "subscription does not exist" as the answer. It does
  the same when a handler throws while the reply is waited for; that exception
  reaches the caller. `close()` also sends this `Unsubscribe`.
- A `read()` of the same consumer, or of the `SuperStreamConsumer` it belongs
  to, from a handler that runs during its re-subscribe returns at once, without
  a request. So a handler must not loop on `read()`/`readOne()` of that consumer
  until a message arrives: the loop never ends.
- A request that cannot be written within the socket timeout is not retried:
  `TimeoutException` is thrown.
- `close()` from a handler during a re-subscribe ends it: no `Subscribe` is sent
  after it, and a closed consumer never re-subscribes.

A call can still run past its `$timeout` while it waits for one reply:

| Request | Longest wait for the reply |
|---|---|
| `StreamStats` probe in the `MetadataUpdate` dispatch | 5 s |
| `StreamStats` and `Unsubscribe` of a re-subscribe | the rest of `$timeout`, at least 1 s and at most 5 s; the 1 s doubles after each unanswered request, up to 30 s, and then also exceeds the 5 s |
| `Subscribe` of a re-subscribe | 10 s; it doubles after each unanswered `Subscribe`, up to 30 s |

The `Subscribe` wait does not follow `$timeout`, because a `Subscribe` that is
given up is removed and sent again: a short wait would never succeed on a slow
broker. A request that gets no reply ends the attempt, so these waits add up only
when the broker answers slowly. A `SuperStreamConsumer` re-subscribes its
partitions one after another, so each lost partition can add its own wait.

`isSubscriptionLost()` reports whether the subscription is currently down, and
`resubscribeIfLost()` attempts one re-subscribe when it is due (returning `false`
without a request during the back-off, when the stream is still gone, or when its
statistics are not settled after a leader election, or when a request got no
reply). It also returns `false` when
the new subscription was lost again before the call returned; the next attempt is
then due at once. Any broker error other than
`STREAM_NOT_EXIST`/`STREAM_NOT_AVAILABLE` is rethrown as a `ProtocolException`
rather than retried.

For a `SuperStreamConsumer` this happens per partition: one deleted partition
does not stop the others. The warning names the partition stream. To read the
signal, check the partition consumers:

```php
foreach ($superStreamConsumer->getConsumers() as $partition => $consumer) {
    if ($consumer instanceof Consumer && $consumer->wasStreamRecreated()) {
        echo "Partition {$partition} was recreated\n";
    }
}
```

> **Replicated streams**: create the connection with
> [`ReconnectSettings`](reconnect.md#automatic-reconnect-opt-in). A leader
> election sends a `MetadataUpdate`, and the consumer then asks for statistics
> and re-subscribes while the election can still run. RabbitMQ 4.4.2 closes the
> client connection when such a request meets a stopping stream member. With
> `ReconnectSettings` the next `read()` reconnects and resumes. Without it,
> `read()` throws `ConnectionException`, and you must create the connection and
> the consumers again.

> **Cluster note**: a leader move to a different node cannot be followed on the
> same connection. Consuming can be served by any replica, so this affects
> single-node setups and recreated streams; a stream that moved away entirely
> needs a new connection.

## 10. Low-Level Consuming

For advanced use cases, you can use the protocol-level commands directly.
The snippets below use a raw `StreamConnection` (`$stream`) — the low-level
API. Create it and complete the handshake on it first:

```php
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Client\Connection;

// Low-level connection, handshaken by the high-level factory
$stream = new StreamConnection('127.0.0.1', 5552);
$stream->connect();
$connection = Connection::create(host: '127.0.0.1', port: 5552, streamConnection: $stream);
```

### Subscribe

```php
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$subscribe = new SubscribeRequestV1(
    subscriptionId: 1,
    stream: 'my-stream',
    offsetSpec: OffsetSpec::first(),
    credit: 100
);

$stream->sendMessage($subscribe);
$response = $stream->readMessage();
```

### Handle Deliver Frames

Deliver frames are server-push messages containing the actual data. Each `DeliverResponseV1` carries raw Osiris chunk bytes, which you must parse and decode yourself:

```php
use CrazyGoat\RabbitStream\Response\DeliverResponseV1;
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Client\AmqpMessageDecoder;
use CrazyGoat\RabbitStream\Request\CreditRequestV1;

// Register handler for deliver frames
$stream->registerSubscriber(
    subscriptionId: 1,
    onDeliver: function (DeliverResponseV1 $deliver) use ($stream) {
        $messages = AmqpMessageDecoder::decodeAll(OsirisChunkParser::parse($deliver->getChunkBytes()));
        
        foreach ($messages as $message) {
            echo "Offset: {$message->getOffset()}\n";
            echo "Body: {$message->getBody()}\n";
        }
        
        // Replenish one credit for this chunk (credit is chunk-granular)
        $stream->sendMessage(new CreditRequestV1(1, 1));
    }
);

// Process deliver frames
$stream->readLoop(maxFrames: 100);
```

### Store Offset (Fire-and-Forget)

```php
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;

$storeOffset = new StoreOffsetRequestV1(
    reference: 'my-consumer',
    stream: 'my-stream',
    offset: 1000
);

$stream->sendMessage($storeOffset);
// No response expected - fire and forget
```

### Query Offset

```php
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;

$queryOffset = new QueryOffsetRequestV1(
    reference: 'my-consumer',
    stream: 'my-stream'
);

$stream->sendMessage($queryOffset);
$response = $stream->readMessage();

if ($response instanceof QueryOffsetResponseV1) {
    $offset = $response->getOffset();
    echo "Stored offset: {$offset}\n";
}
```

### Unsubscribe

```php
use CrazyGoat\RabbitStream\Request\UnsubscribeRequestV1;

$unsubscribe = new UnsubscribeRequestV1(subscriptionId: 1);
$stream->sendMessage($unsubscribe);
$response = $stream->readMessage();
```

### Complete Low-Level Example

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Client\AmqpMessageDecoder;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\Request\CreditRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\UnsubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

require_once __DIR__ . '/vendor/autoload.php';

// Low-level connection, handshaken by the high-level factory
$stream = new StreamConnection('127.0.0.1', 5552);
$stream->connect();
$connection = Connection::create(host: '127.0.0.1', port: 5552, streamConnection: $stream);

// Query existing offset
$queryOffset = new QueryOffsetRequestV1(
    reference: 'low-level-consumer',
    stream: 'events'
);
$stream->sendMessage($queryOffset);
$queryResponse = $stream->readMessage();

$startOffset = OffsetSpec::first();
if ($queryResponse instanceof QueryOffsetResponseV1) {
    $storedOffset = $queryResponse->getOffset();

    if ($storedOffset !== null) {
        // The stored value is the last processed offset; resume one past it.
        $startOffset = OffsetSpec::offset($storedOffset + 1);
        echo "Resuming at offset " . ($storedOffset + 1) . "\n";
    }
}

// Subscribe
$subscribe = new SubscribeRequestV1(
    subscriptionId: 1,
    stream: 'events',
    offsetSpec: $startOffset,
    credit: 100
);
$stream->sendMessage($subscribe);
$stream->readMessage(); // SubscribeResponse

// Register deliver handler
$processed = 0;
$stream->registerSubscriber(1, function ($deliver) use ($stream, &$processed) {
    $messages = AmqpMessageDecoder::decodeAll(OsirisChunkParser::parse($deliver->getChunkBytes()));
    
    foreach ($messages as $message) {
        echo "[{$message->getOffset()}] {$message->getBody()}\n";
        $processed++;
    }
    
    // Store offset every 50 messages
    if ($processed % 50 === 0) {
        $lastOffset = $messages[count($messages) - 1]->getOffset();
        $stream->sendMessage(new StoreOffsetRequestV1(
            reference: 'low-level-consumer',
            stream: 'events',
            offset: $lastOffset
        ));
    }
    
    // Replenish one credit for this chunk (credit is chunk-granular)
    $stream->sendMessage(new CreditRequestV1(1, 1));
});

// Process 100 deliver frames
$stream->readLoop(maxFrames: 100);

// Unsubscribe
$unsubscribe = new UnsubscribeRequestV1(subscriptionId: 1);
$stream->sendMessage($unsubscribe);
$stream->readMessage(); // UnsubscribeResponse

$connection->close();
echo "Processed {$processed} messages\n";
```

## Error Handling

### Common Consumer Errors

```php
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;

// processMessage() is a placeholder for your application code.
try {
    $consumer = $connection->createConsumer(
        'non-existent-stream',
        OffsetSpec::first()
    );
} catch (ProtocolException $e) {
    echo "Stream does not exist: {$e->getMessage()}\n";
}

try {
    while (true) {
        $messages = $consumer->read(timeout: 5.0);
        
        foreach ($messages as $message) {
            try {
                processMessage($message);
                $consumer->storeOffset($message->getOffset());
            } catch (\Exception $e) {
                echo "Failed to process message: {$e->getMessage()}\n";
                // Decide whether to continue or stop
            }
        }
    }
} catch (ConnectionException $e) {
    // TimeoutException extends ConnectionException, so it lands here too.
    // read() does not throw when $timeout elapses (it returns []); a
    // TimeoutException means a write (credit, heartbeat, auto-commit) timed out.
    echo "Connection lost: {$e->getMessage()}\n";
    // Reconnect: open a new connection and resume from the stored offset (see reconnect.md)
} finally {
    $consumer->close();
}
```

### Consumer Recovery Pattern

The loop below is the manual recovery pattern for the default connection.
With [opt-in automatic reconnect](reconnect.md#automatic-reconnect-opt-in)
(`Connection::create(reconnect: ...)`) a `read()` that meets a lost socket
redials and re-subscribes within its own timeout, so the consumer object is
reused and this outer loop is only needed when reconnect is disabled.

The function opens a new connection for each attempt, because a lost `Connection`
must not be used again. It returns, without an error, when `readOne()` returns `null`,
that is, when no message arrives for 5 seconds. For a consumer that never stops,
replace the inner loop with `while (true)` and skip the `null` results.

It retries a `ConnectionException` and `STREAM_NOT_AVAILABLE`, and rethrows any
other error at once. Delivery is at-least-once: after a restart, messages since the
last stored offset can be processed again, so make `$processor` safe to repeat.
A broker restart can take longer than a few seconds, so size `$maxRetries` for it
(see [Reconnect](reconnect.md#what-happens-on-connection-loss)).

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\RabbitStreamExceptionInterface;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

/**
 * @param callable(): Connection $connect opens a new connection on each call
 */
function consumeWithRetry(
    callable $connect,
    string $stream,
    string $consumerName,
    callable $processor,
    int $maxRetries = 30
): void {
    $retries = 0;
    $lastError = null;

    while ($retries < $maxRetries) {
        $connection = null;
        try {
            $connection = $connect();

            // Resume one past the stored offset. queryOffset() returns null
            // when nothing is stored for this name and stream.
            $stored = $connection->queryOffset($consumerName, $stream);
            $offset = $stored === null ? OffsetSpec::first() : OffsetSpec::offset($stored + 1);
            $consumer = $connection->createConsumer($stream, $offset, name: $consumerName);

            // Ends when no message arrives for 5 seconds.
            while ($message = $consumer->readOne()) {
                $processor($message);
                $consumer->storeOffset($message->getOffset());
                $retries = 0; // $maxRetries limits failures in a row
            }

            return;
        } catch (ConnectionException $e) {
            // Includes TimeoutException.
            $lastError = $e;
        } catch (ProtocolException $e) {
            if ($e->getResponseCode() !== ResponseCodeEnum::STREAM_NOT_AVAILABLE) {
                throw $e;
            }
            $lastError = $e;
        } finally {
            try {
                $connection?->close();
            } catch (RabbitStreamExceptionInterface) {
                // A failed close() must not replace the original error.
            }
        }

        $retries++;
        echo "Error: {$lastError->getMessage()}. Retry {$retries}/{$maxRetries}\n";
        sleep(1);
    }

    throw new ConnectionException("Failed to consume after {$maxRetries} retries", previous: $lastError);
}

consumeWithRetry(
    fn (): Connection => Connection::create('127.0.0.1'),
    'my-stream',
    'my-consumer',
    function (Message $message): void {
        echo $message->getOffset(), "\n";
    },
);
```

## See Also

- [Basic Consumer Example](../examples/basic-consumer.md) - Simple, complete example
- [Consumer Auto-Commit Example](../examples/consumer-auto-commit.md) - Automatic offset management
- [Offset Resume Example](../examples/offset-resume.md) - Resume from stored offset
- [Consumer API Reference](../api-reference/consumer.md) - Complete API documentation
- [Message API Reference](../api-reference/message.md) - Message object documentation
- [Offset Tracking Guide](offset-tracking.md) - Detailed offset management
- [Flow Control Guide](flow-control.md) - Credit-based flow control

# Publishing Guide

This guide covers everything you need to know about publishing messages to RabbitMQ Streams using the RabbitStream PHP client.

## Overview

Publishing in RabbitMQ Streams is asynchronous by design. When you publish a message, the server does not immediately respond. Instead, confirmations arrive asynchronously via the `PublishConfirm` (0x0003) command. This design enables high throughput while ensuring message durability.

## 1. Basic Publishing

### Creating a Producer

The simplest way to publish messages is using the high-level `Producer` API. Save the PHP snippets in this guide as scripts in your Composer project's root directory; they load Composer dependencies with `require_once __DIR__ . '/vendor/autoload.php';`. The snippets use the stream `my-stream`. Create it once before you run them. The [Quick Start guide](../getting-started/quick-start.md) shows the call (step 2, `createStream()`). `createStream()` throws `ProtocolException` if the stream already exists.

```php
<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;

require_once __DIR__ . '/vendor/autoload.php';

$connection = Connection::create(
    host: '127.0.0.1',
    port: 5552,
    user: 'guest',
    password: 'guest',
);

// Create a producer for a stream
$producer = $connection->createProducer('my-stream');
```

### Sending a Single Message

Once you have a producer, sending a message is straightforward:

```php
$producer->send('Hello, World!');
```

### Sending a Batch

For better performance, you can send multiple messages in a single batch:

```php
$messages = [
    'Message 1',
    'Message 2',
    'Message 3',
];

$producer->sendBatch($messages);
```

Batch publishing reduces network overhead and improves throughput significantly.

### Buffering with automatic flush by batch size

When messages arrive one at a time, pass `batchSize` to `createProducer()` (#1165): `send()` then buffers and automatically publishes one batch when the buffer reaches that size. Call `flush()` to send a partial batch early; `waitForConfirms()` and `close()` flush first, and the other publish methods flush before sending so order is preserved. Publishing ids are assigned at flush time, like `sendBatch()`, and a failed flush keeps the buffer for a retry. Without `batchSize`, `send()` keeps its immediate behaviour. Super-stream producers are not buffered by this option. Add `lingerSeconds` to also flush a buffer whose oldest message has waited that long (#1154): on the next `send()` the aged buffer goes out as its own batch first. Linger requires `batchSize` and is evaluated on `send()` calls only (there is no background timer).

### Sending a Compressed Batch

To store a batch as a compressed Osiris sub-batch, use `sendBatchCompressed()`:

```php
$producer->sendBatchCompressed($messages);
$producer->waitForConfirms();
```

The messages are encoded exactly as in `sendBatch()` (each payload wrapped in an
AMQP 1.0 Data section), framed with their uint32 lengths, concatenated and
gzip-compressed into one Publish v1 sub-batch entry (codec 1, GZIP). The broker
stores it as one compressed sub-batch; a consumer reads back the same messages,
offsets and order. Compression pays off for batches of many small or repetitive
messages; a batch that is already incompressible gains little and pays the gzip
cost.

Requirements and limits:

- Requires the PHP `ext-zlib` extension, both to publish and to consume gzip
  sub-batches.
- A sub-batch entry holds at most 65535 records.
- The uncompressed inner records must be at most `maxUncompressedBatchSize`
  bytes (default 32 MiB, 33 554 432; see [Uncompressed size limits](#uncompressed-size-limits)).
  A larger batch throws `InvalidArgumentException` before anything is sent.
- The negotiated outgoing `frame_max` is checked against the serialized
  compressed frame before the send, not against the uncompressed messages.
- Confirmation and back-pressure semantics match `sendBatch()`: each message
  has its own publishing id, `pendingConfirms` slot and `onConfirm` result.
  On the wire the sub-batch entry carries the first message's id and the broker
  confirms only that lead id; the producer fans the confirmation (or publish
  error) out to every message in the batch.
- Named producers cannot use it: the broker stores only the sub-batch lead publishing id, so inner messages would fall outside broker-side deduplication. `sendBatchCompressed()` on a named producer throws `InvalidArgumentException` before anything is sent (#1135); use `sendBatch()` there, or an anonymous producer here.
- Empty arrays are a no-op. Like `sendBatch()`, this uses Publish v1, so there
  is no per-message filter value; use `sendBatch()` or `sendWithFilter()` when
  filtering is needed.

#### Uncompressed size limits

Two options, both 32 MiB by default, limit the memory that compressed data can use:

| Side | Option | Applies to | Set on |
|------|--------|------------|--------|
| Producer | `maxUncompressedBatchSize` | one `sendBatchCompressed()` batch (per partition batch on a super stream) | `createProducer()`, `createSuperStreamProducer()` |
| Consumer | `maxUncompressedChunkSize` | the sum of the compressed sub-batches of one chunk | `createConsumer()`, `createSuperStreamConsumer()` |

```php
$producer = $connection->createProducer('events', maxUncompressedBatchSize: 64 * 1024 * 1024);
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    maxUncompressedChunkSize: 64 * 1024 * 1024
);
```

- Raise the consumer limit first, then the producer limit. A consumer that reads
  a chunk above its limit throws `DeserializationException` before it decompresses
  the sub-batch that crosses the limit.
- The consumer limit is per chunk, not per batch. The broker can put several
  batches in one chunk, also batches of different producers. So batches that are
  each within the producer limit can together exceed the consumer limit. Give
  the consumer room for this.
- A higher limit means more memory per chunk. PHP needs the inflated data in
  memory, and a publish needs the plain and the compressed batch at the same
  time, so check `memory_limit` too.
- The consumer limit is not a memory bound for a consumer. Buffered messages
  keep the inflated data of their chunk in memory, and the consumer can hold
  messages of several chunks at once (see `maxBufferSize` and credit).
- A value below 1 throws `InvalidArgumentException`.
- Frame size limits apply to the compressed bytes and are independent of these
  options. On publish, the negotiated `frame_max` (the broker's default is
  1 MiB) is reached first when the data does not compress well enough: a batch
  within `maxUncompressedBatchSize` is rejected if its compressed frame is
  larger. Raise `stream.frame_max` on the broker for that. On consume, the
  library rejects a Deliver frame above `maxDeliverFrameSize` (default 64 MiB,
  see `Connection::create()`).

### Message Encoding

RabbitStream consumers expect every delivered entry to be an AMQP 1.0 message
(the consumer decodes each delivery with `AmqpDecoder::decodeMessage()`). To
keep the high-level API simple, `Producer::send()`, `Producer::sendBatch()`
and `Producer::sendBatchCompressed()` automatically wrap each payload in an AMQP 1.0 **Data section** (descriptor
`0x75`) before putting it on the wire:

```
0x00 0x53 0x75 0xb0 <uint32 length> <payload>
```

This means you always pass a **plain string** to `send()` / `sendBatch()` / `sendBatchCompressed()` —
UTF-8 text, binary data and null bytes are all safe (the payload is
length-prefixed) — and the consumer's `Message::getBody()` returns exactly
the same string, without any AMQP framing:

```php
$producer->send('Hello, World!');
// on the wire: a Data section wrapping "Hello, World!"
// consumer:   $message->getBody() === 'Hello, World!'
```

#### Publishing Raw (Pre-Encoded) Messages

If you build AMQP 1.0 messages yourself (e.g. to add `properties` or
`applicationProperties` sections, or to interoperate with a message already
produced by another library), publish the pre-encoded bytes through the
low-level API instead of `Producer::send()` — `Producer::send()` wraps its
argument again, so a pre-encoded message would be nested.

For the common case of a raw payload that must go on the wire as a plain Data
section, use the public helper `AmqpMessageEncoder::encodeDataSection($body)`
(or its alias `AmqpMessageEncoder::encode($body)`):

```php
use CrazyGoat\RabbitStream\Client\AmqpMessageEncoder;
use CrazyGoat\RabbitStream\Request\PublishRequestV1;
use CrazyGoat\RabbitStream\VO\PublishedMessage;

$message = new PublishedMessage(
    publishingId: 1,
    message: AmqpMessageEncoder::encodeDataSection('Hello'),
);

$request = new PublishRequestV1($publisherId, $message);

// Low-level API: $stream is a handshaken StreamConnection and $publisherId
// must have been declared first (see "Low-Level Publishing" below).
$stream->sendMessage($request);
```

### Closing the Producer

Always close producers when you are done. This frees resources on the server. `close()` drains the unconfirmed publishes, waiting at most `$closeConfirmDrainTimeout` (default `Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT`, 2.0 s). If the connection is lost, or the DeletePublisher request fails, the remaining publishing IDs are reported once through `onConfirm` as failed with the client-side `Producer::CONNECTION_LOST_ERROR_CODE` (`0x10000`). When the drain timeout expires first, the still-unconfirmed IDs are reported once through `onConfirm` as failed with `Producer::DRAIN_TIMEOUT_ERROR_CODE` (`0x10001`) instead, and they stay in `getPendingConfirms()`. The drain bound covers waiting for confirms only: after it expires, `close()` still runs one `onConfirm` call per stranded ID, so a slow callback on a producer with many stranded IDs can extend `close()` beyond `$closeConfirmDrainTimeout`. A later `waitForConfirms()` returns at once for those IDs instead of waiting again or reporting them twice. If the drain itself throws - a malformed frame, a protocol error, or your `onConfirm` callback throws while a confirm frame is being dispatched - `close()` reports the still-unconfirmed IDs once through `onConfirm` as failed with `Producer::CLOSE_DRAIN_FAILED_ERROR_CODE` (`0x10002`), counts them in `getLostConfirmCount()`, removes them from `getPendingConfirms()`, and then rethrows the drain exception. Both codes are outside the broker response-code range, and both paths include the IDs in `getLostConfirmCount()`. The outcomes are unknown. Decide whether to resend, based on your delivery guarantees. After `close()`, every publish method throws `ClosedProducerException` and writes nothing - including `sendBatch([])` - because the publisher id has been released and the next producer on the connection normally reuses it. Create a new producer to publish again.

```php
$producer->close();
```

## 2. Publish Confirms

### Understanding Confirms

RabbitMQ Streams uses asynchronous publish confirmations. When you publish a message:

1. The client sends the `Publish` (0x0002) command
2. The server stores the message durably
3. Later, the server sends `PublishConfirm` (0x0003) with the publishing IDs that were confirmed

This flow is illustrated in the [Publish Flow Diagram](../../assets/diagrams/publish-flow.md).

### Using onConfirm Callback

Register a callback to receive confirmation status for each message:

```php
<?php

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;

$producer = $connection->createProducer(
    'my-stream',
    onConfirm: function (ConfirmationStatus $status) {
        if ($status->isConfirmed()) {
            echo "Confirmed: #{$status->getPublishingId()}\n";
        } else {
            echo "Failed: #{$status->getPublishingId()} code={$status->getErrorCode()}\n";
        }
    }
);
```

The `ConfirmationStatus` object provides:
- `isConfirmed()`: Returns `true` if the message was confirmed
- `getPublishingId()`: The publishing ID of the message
- `getErrorCode()`: Error code if the message failed (see [Error Handling](#6-error-handling))

If the callback throws, the library still calls it for every other publishing ID of the same frame. It also calls it for every unconfirmed publish when the connection is lost, and for every publish stranded by a `close()` drain timeout. The first exception then reaches the code that read the frame, such as `waitForConfirms()` or `readLoop()`. A callback that throws during a `close()` drain timeout is only logged, so `close()` still returns normally.

### Blocking Wait for Confirms

To wait for all pending confirmations before continuing:

```php
// Publish some messages
for ($i = 0; $i < 100; $i++) {
    $producer->send("Message {$i}");
}

// Block until all messages are confirmed (or timeout)
$producer->waitForConfirms(timeout: 5.0);
```

The `waitForConfirms()` method:
- Blocks until all pending confirmations are received
- Throws `TimeoutException` if the timeout is reached
- Returns immediately if there are no pending confirms
- Throws `ConnectionException` if the connection is lost; any sent but unconfirmed IDs are reported once to `onConfirm` with `isConfirmed() === false`, removed from `getPendingConfirms()`, and included in `getLostConfirmCount()`

A connection loss detected by `waitForConfirms()`, back-pressure, `readLoop()`, or
`close()` fails every still-unconfirmed publish so the application can decide
which messages to retry. A failed DeletePublisher request in `close()` also
fails every still-unconfirmed publish, and then `close()` rethrows the request
exception. The callback's error code is
`Producer::CONNECTION_LOST_ERROR_CODE` (`0x10000`), a client-side code outside
the broker's 16-bit response-code range. A `close()` drain timeout reports the
stranded IDs the same way, with `Producer::DRAIN_TIMEOUT_ERROR_CODE`
(`0x10001`). Already-confirmed or broker-failed IDs are not reported again. A
warning records the number of lost IDs and a bounded prefix; it never logs an
unbounded set.

### Non-blocking Dispatch

For applications that need to process other work while waiting for confirms:

```php
// Process up to 10 server frames without blocking indefinitely
$connection->readLoop(maxFrames: 10, timeout: 1.0);
```

This is useful when you want to:
- Process incoming messages while publishing
- Handle heartbeats
- Dispatch confirms without blocking the main thread

### Batch Confirm Behavior

RabbitMQ batches confirmations for efficiency. A single `PublishConfirm` frame may contain multiple publishing IDs:

```
Publish #1 ──►  Publish #2 ──►  Publish #3 ──►  Publish #4
     │              │              │              │
     └──────────────┴──────────────┴──────────────┘
                        │
                        ▼
            PublishConfirm [1,2,3,4] (batch confirmation)
```

This is normal behavior and improves performance. Your `onConfirm` callback will be called once for each publishing ID in the batch.

## 3. Named Producers & Deduplication

### Creating a Named Producer

Named producers let the client resume a publishing sequence after a
reconnect or process restart, so it does not replay messages the broker has
already stored:

```php
$producer = $connection->createProducer(
    'my-stream',
    name: 'my-producer'
);
```

The name must be unique per stream. Multiple connections using the same name on the same stream
share the same publishing sequence. The name must be at most 255 bytes long; a longer name makes `createProducer()` throw `InvalidArgumentException`.

### How Deduplication Works

Each message published by a named producer carries a publishing ID. The broker
tracks the highest confirmed publishing ID for the producer's name on that
stream and ignores a publish whose ID is **less than or equal to** the stored
sequence, treating it as a duplicate.

The high-level `Producer` assigns publishing IDs itself and never lets the
application choose one. A named producer starts at `querySequence() + 1` and
advances monotonically, so after a restart it continues above the stored
sequence instead of replaying old IDs:

```
Producer (name=X) ──► Publish [ID=1] ──► Server (stored, last=1)
Producer (name=X) ──► Publish [ID=2] ──► Server (stored, last=2)
   ... process restarts ...
Producer (name=X) ──► querySequence() ──► Server returns 2
Producer (name=X) ──► Publish [ID=3] ──► Server (stored, last=3)
```

The publishing sequence is per stream and producer name, not per publisher
id or per connection. Because the API cannot re-send a specific old ID, the
broker's duplicate rule is not something the application can trigger by hand:
the guarantee it gives you is that a client which reconnects and continues the
same numbering is not duplicated.

### Querying Sequence After Reconnect

The constructor already queries the broker's last confirmed sequence and sets
the next publishing ID, so a new producer resumes automatically. Call
`querySequence()` yourself when you want to log the broker's state or decide
which application messages still need to be sent:

```php
// After creating a producer with the same name
$lastId = $producer->querySequence();
echo "Last confirmed ID: {$lastId}\n";
echo "Next ID: " . ($lastId + 1) . "\n";
```

### Local Tracking

To track the last publishing ID locally:

```php
$lastId = $producer->getLastPublishingId();
echo "Last published ID: {$lastId}\n";
```

This returns the highest publishing ID that was sent (not necessarily
confirmed). For a **named** producer it can be non-null before any `send()`:
the constructor queries the broker's last confirmed sequence and resumes from
`sequence + 1`, so it returns that sequence (`0` when nothing was stored)
immediately. See [getLastPublishingId()](../api-reference/producer.md#getlastpublishingid).

### Resume Example

A process publishes five orders, exits, restarts and continues where the
broker left off. The new producer's first send uses ID 6 — it does not replay
IDs 1-5:

```php
<?php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

// First run - publish messages with IDs 1-5
$connection1 = Connection::create(host: '127.0.0.1', port: 5552, user: 'guest', password: 'guest');

// Create the stream once. Skip this step when the stream exists.
if ($connection1->streamStatus('my-stream') === ResponseCodeEnum::STREAM_NOT_EXIST) {
    $connection1->createStream('my-stream');
}

$producer1 = $connection1->createProducer('my-stream', name: 'order-producer');

for ($i = 1; $i <= 5; $i++) {
    $producer1->send("Order #{$i}");
}
$producer1->waitForConfirms(timeout: 5.0);
$producer1->close();
$connection1->close();

// Process restarts - same producer name, new connection
$connection2 = Connection::create(host: '127.0.0.1', port: 5552, user: 'guest', password: 'guest');
$producer2 = $connection2->createProducer('my-stream', name: 'order-producer');

// The constructor already resumed the sequence: querySequence() returns 5
$lastId = $producer2->querySequence();
echo "Broker stored IDs up to: {$lastId}\n"; // 5
echo "Next ID: " . ($producer2->getLastPublishingId() + 1) . "\n"; // 6

// Continue from ID 6 - these are stored, not deduplicated
$producer2->send("Order #6");
$producer2->send("Order #7");

$producer2->waitForConfirms(timeout: 5.0);
$producer2->close();
```

## 4. Publish V2 with Filter Values

### When to Use V2

Use `PublishRequestV2` when you need to include filter values with your messages. Filter values enable consumers to filter messages based on application-defined criteria.

### Using PublishRequestV2

```php
<?php

use CrazyGoat\RabbitStream\Request\PublishRequestV2;
use CrazyGoat\RabbitStream\VO\PublishedMessageV2;

// Create a message with a filter value
$message = new PublishedMessageV2(
    publishingId: 1,
    filterValue: 'customer-123',
    message: 'Order confirmed'
);

// Create the publish request
$request = new PublishRequestV2($publisherId, $message);

// Send via the low-level connection
// (low-level API: $stream is a handshaken StreamConnection)
$stream->sendMessage($request);
```

### V1 vs V2 Comparison

| Feature | V1 | V2 |
|---------|-----|-----|
| Basic publishing | ✅ | ✅ |
| Filter values | ❌ | ✅ |
| Publishing ID | ✅ | ✅ |
| Message body | ✅ | ✅ |

For high-level API usage, the `Producer` class handles the protocol version automatically. Use the low-level API directly only when you need filter values.

## 5. Low-Level Publishing

For advanced use cases, you can use the protocol-level API directly.
The snippets below use a raw `StreamConnection` (`$stream`) — the
low-level API. Create it and complete the handshake on it first:

```php
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Client\Connection;

// Low-level connection, handshaken by the high-level factory
$stream = new StreamConnection('127.0.0.1', 5552);
$stream->connect();
$connection = Connection::create(host: '127.0.0.1', port: 5552, streamConnection: $stream);
```

### Declare Publisher

```php
<?php

use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;

$request = new DeclarePublisherRequestV1(
    publisherId: 1,
    publisherReference: 'my-publisher',  // null for unnamed
    stream: 'my-stream'
);

$stream->sendMessage($request);
$response = $stream->readMessage();
```

### Publish Messages

```php
<?php

use CrazyGoat\RabbitStream\Request\PublishRequestV1;
use CrazyGoat\RabbitStream\VO\PublishedMessage;
use CrazyGoat\RabbitStream\Client\AmqpMessageEncoder;

$message = new PublishedMessage(
    publishingId: 1,
    message: AmqpMessageEncoder::encodeDataSection('Hello')
);

$request = new PublishRequestV1($publisherId, $message);
$stream->sendMessage($request);
```

### Handle Confirms

Register callbacks to handle asynchronous confirms before publishing:

```php
$stream->registerPublisher(
    $publisherId,
    onConfirm: function (array $publishingIds): void {
        echo "Confirmed: " . implode(', ', $publishingIds) . "\n";
    },
    onError: function (array $errors): void {
        foreach ($errors as $error) {
            echo "Error: #{$error->getPublishingId()} code={$error->getCode()}\n";
        }
    }
);
```

### Delete Publisher

Clean up when done:

```php
<?php

use CrazyGoat\RabbitStream\Request\DeletePublisherRequestV1;

$request = new DeletePublisherRequestV1($publisherId);
$stream->sendMessage($request);
$response = $stream->readMessage();
```

## 6. Error Handling

### Publish Error Response Codes

When publishing fails, you may receive these error codes:

| Code | Name | Description |
|------|------|-------------|
| 0x02 | STREAM_NOT_EXIST | Stream does not exist |
| 0x12 | PUBLISHER_NOT_EXIST | Invalid publisher ID |
| 0x10 | ACCESS_REFUSED | No write permission |
| 0x11 | PRECONDITION_FAILED | Stream precondition failed |

### A Failed send() Publishes Nothing

`send()`, `sendWithFilter()`, `sendBatch()` and `sendBatchCompressed()` count a message as pending —
and consume its publishing ID — only after the frame has been written. If the
write throws (`ConnectionException`, `TimeoutException`), nothing is pending
and the IDs stay contiguous, so the message can simply be sent again:

```php
try {
    $producer->send($payload);
} catch (ConnectionException $e) {
    // Nothing was published: reconnect, re-create the producer, resend.
}
```

Before v1.3.0 the counter was raised before the write, so one failed `send()`
made every later `waitForConfirms()` block for its full timeout and then throw
(#395).

### Timeout Handling

Handle timeouts when waiting for confirms:

```php
<?php

use CrazyGoat\RabbitStream\Exception\TimeoutException;

try {
    $producer->waitForConfirms(timeout: 5.0);
} catch (TimeoutException $e) {
    echo "Some messages were not confirmed: " . $e->getMessage();
    // Decide: retry, log, or fail
}
```

With [automatic reconnect](reconnect.md#automatic-reconnect-opt-in) enabled,
`waitForConfirms()` reads the socket through the same loop, so a call that
starts on an already-detected loss first spends the recovery budget and can
then hit its own timeout. The in-flight publishes of that loss are reported
once through `onConfirm` with `CONNECTION_LOST_ERROR_CODE`; the next
`send()` reconnects. Size `ReconnectSettings::maxElapsedSeconds` for the
latency a confirm wait may tolerate.

### Publishing to Non-existent Stream

Creating a producer for a stream that does not exist fails immediately with a `ProtocolException` (the publisher declare is rejected with `STREAM_NOT_EXIST`):

```php
<?php

use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

try {
    $producer = $connection->createProducer('non-existent-stream');
} catch (ProtocolException $e) {
    if ($e->getResponseCode() === ResponseCodeEnum::STREAM_NOT_EXIST) {
        echo "Stream does not exist!\n";
    } else {
        throw $e;
    }
}
```

If the stream is deleted while the producer is active, subsequent messages fail asynchronously and surface in the `onConfirm` callback as a failed `ConfirmationStatus`:

```php
$producer = $connection->createProducer(
    'my-stream',
    onConfirm: function (ConfirmationStatus $status) {
        if (!$status->isConfirmed()) {
            if ($status->getErrorCode() === ResponseCodeEnum::STREAM_NOT_EXIST->value) {
                echo "Stream does not exist!\n";
            }
        }
    }
);
```

### Stream Deleted or Leader Moved (MetadataUpdate)

When a stream becomes unavailable — it was deleted, or its leader moved to
another node — the broker pushes a `MetadataUpdate` frame and forgets every
publisher declared on that stream. The `Producer` handles this for you:

1. It marks itself **stale** as soon as the `MetadataUpdate` is dispatched
   (any `readLoop()`, `waitForConfirms()` or `read()` call services the socket).
2. Messages that were still unconfirmed are reported to the `onConfirm`
   callback as failed, with the `MetadataUpdate` response code. They will never
   be confirmed, so this is your cue to resend them.
3. The next `send()`/`sendBatch()`/`sendBatchCompressed()`/`sendWithFilter()` re-runs
   `DeclarePublisher` before publishing, retrying with exponential back-off
   while the stream is missing (it is usually being recreated). A named
   producer resumes above the broker's current publishing sequence, avoiding
   collisions with IDs already stored for that stream. However, deleting and
   recreating a stream resets its sequence. If connections share a producer
   name, each can query the reset sequence before either publishes and restart
   at ID 1; the broker may then silently drop one producer's messages as
   duplicates. Use unique producer names for independent producers, or
   coordinate recovery so each producer is recreated only after the previous
   producer has published, allowing it to query the resulting sequence. A
   query alone does not change an existing producer's in-memory next publishing ID.

```php
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;

$producer = $connection->createProducer(
    'my-stream',
    onConfirm: function (ConfirmationStatus $status) use (&$toResend) {
        if (!$status->isConfirmed()) {
            $toResend[] = $status->getPublishingId();
        }
    }
);

// ... the stream is deleted and recreated elsewhere ...

$producer->send('next message');  // re-declares transparently
echo $producer->getRedeclareCount();  // 1
```

`isStale()` exposes the current state and `getRedeclareCount()` how many times
the publisher had to be re-declared. If the stream is still gone after
`redeclareTimeout` seconds (default 5, configurable per producer), the publish
throws a `ProtocolException` carrying the broker's response code, and the
producer stays stale so a later `send()` can try again.

A `PublishError` with `PUBLISHER_NOT_EXIST` or `STREAM_NOT_AVAILABLE` triggers
the same recovery, which covers the case where the `MetadataUpdate` was missed.

> **Cluster note**: a leader move to a *different node* cannot be followed on
> the same connection — publishers must be connected to the partition leader.
> The re-declare then keeps failing with `STREAM_NOT_AVAILABLE` and you need a
> new connection to the new leader.

### Error Recovery Strategies

1. **Transient errors** (network issues): Retry with exponential backoff
2. **Permanent errors** (stream not found): Create the stream or fail
3. **Timeout**: Check if messages were actually stored before retrying

## Best Practices

1. **Use named producers when a restart must resume a publish sequence** - The producer continues from the broker's stored sequence instead of replaying it
2. **Set appropriate timeouts for waitForConfirms()** - Balance between reliability and responsiveness
3. **Handle publish errors gracefully** - Log errors and implement retry logic
4. **Close producers when done** - Frees server resources
5. **Use batch publishing for high throughput** - Reduces network overhead
6. **Monitor pending confirms** - Track `waitForConfirms()` timeouts as a health metric
7. **Use filter values (V2) for selective consumers** - Reduces network traffic for consumers

## See Also

- [Basic Producer Example](../examples/basic-producer.md)
- [Named Producer Resume](../examples/named-producer-resume.md)
- [Low-Level Protocol](../examples/low-level-protocol.md)
- [Publish Flow Diagram](../../assets/diagrams/publish-flow.md)
- [Producer API Reference](../api-reference/producer.md)

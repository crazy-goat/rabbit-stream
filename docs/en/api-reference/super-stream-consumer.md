# SuperStreamConsumer API Reference

Complete API reference for the `CrazyGoat\RabbitStream\Client\SuperStreamConsumer` class (implementing `SuperStreamConsumerInterface`).

## Class Overview

```php
namespace CrazyGoat\RabbitStream\Client;

class SuperStreamConsumer implements SuperStreamConsumerInterface
{
    // Constructor and internal methods...

    /** @return Message[] */
    public function read(float $timeout = 5.0): array;
    public function readOne(float $timeout = 5.0): ?Message;

    public function storeOffset(string $partition, int $offset): void;
    public function queryOffset(string $partition): ?int;

    /** @return list<string> */
    public function getPartitions(): array;
    /** @return array<string, ConsumerInterface> */
    public function getConsumers(): array;
    public function isActive(string $partition): bool;

    public function close(): void;
}
```

Consumes from every partition of a super stream through one object. Each
partition is a plain `Consumer` subscribed the same way
`Connection::createConsumer()` subscribes any consumer — auto-commit and
single-active-consumer activation/deactivation are handled per-partition by
that existing `Consumer` machinery. This class only aggregates reads and
delegates offset/activation queries to the right partition.

**Offset tracking is entirely per-partition** — each partition is a distinct
stream with its own offset sequence; there is no aggregate,
super-stream-wide offset. `storeOffset()`/`queryOffset()` always operate on
one named partition.

## Constructor

The `SuperStreamConsumer` class is instantiated via
`Connection::createSuperStreamConsumer()`. Direct instantiation is not
recommended.

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$consumer = $connection->createSuperStreamConsumer(
    string $superStream,                 // Required: super stream name
    OffsetSpec $offset,                  // Required: starting offset, applied to every partition
    ?string $name = null,                // Optional: consumer name shared by every partition
    int $autoCommit = 0,                 // Optional: auto-commit interval (messages)
    int $initialCredit = 10,             // Optional: initial flow control credits
    bool $singleActiveConsumer = false,  // Optional: single active consumer per partition
    int $creditWindowBytes = Consumer::DEFAULT_CREDIT_WINDOW_BYTES, // Optional: adaptive credit window in bytes
    int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH, // Optional: max AMQP nesting depth when decoding
    bool $verifyCrc = true,              // Optional: verify CRC-32 for every delivered chunk
    int $maxBufferSize = Consumer::DEFAULT_MAX_BUFFER_SIZE, // Optional: target buffer bound (messages)
    ?callable $postFilter = null,        // Optional: drop delivered messages the predicate rejects
    ?float $autoCommitIntervalSeconds = null, // Optional: time-based auto-commit interval in seconds
    int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE, // Optional: per chunk
): SuperStreamConsumerInterface
```

### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$superStream` | `string` | Yes | Name of the super stream to consume from |
| `$offset` | `OffsetSpec` | Yes | Starting offset, applied identically to every partition |
| `$name` | `?string` | No | Consumer name, shared by every partition's subscription. Required for `storeOffset()`/`queryOffset()` and for `singleActiveConsumer` — the shared name is what lets the broker group each partition's subscribers into a single-active-consumer group. |
| `$autoCommit` | `int` | No | Auto-commit interval (messages), passed through to every partition's `Consumer` |
| `$initialCredit` | `int` | No | Initial flow control credits, passed through to every partition's `Consumer` |
| `$singleActiveConsumer` | `bool` | No | Enables single active consumer per partition. Requires `$name`. |
| `$creditWindowBytes` | `int` | No | Adaptive credit window in bytes, passed through to every partition's `Consumer`. See [connection.md](connection.md) for the full description. |
| `$maxDecodeDepth` | `int` | No | Maximum AMQP nesting depth accepted when decoding, passed through to every partition's `Consumer`. |
| `$verifyCrc` | `bool` | No | Verify the CRC-32 in each delivered chunk header, passed through to every partition's `Consumer`. |
| `$maxBufferSize` | `int` | No | Target ceiling, in messages, on unread messages held in each partition consumer's buffer. |
| `$postFilter` | `?callable` | No | Client-side predicate called with each delivered `Message` before buffering; returning `false` drops the message. |
| `$autoCommitIntervalSeconds` | `?float` | No | Time-based auto-commit interval in seconds, passed through to every partition's `Consumer`. |
| `$maxUncompressedChunkSize` | `int` | No | Maximum total uncompressed size of the compressed sub-batches of one chunk. |

### Examples

**Basic consumer from the beginning:**
```php
$consumer = $connection->createSuperStreamConsumer('orders', OffsetSpec::first());
```

**Named consumer with auto-commit:**
```php
$consumer = $connection->createSuperStreamConsumer(
    'orders',
    OffsetSpec::last(),
    name: 'order-processor',
    autoCommit: 100,
    initialCredit: 50,
);
```

**Single active consumer per partition:**
```php
$consumer = $connection->createSuperStreamConsumer(
    'orders',
    OffsetSpec::first(),
    name: 'order-processor', // Same name on every worker process's SuperStreamConsumer
    singleActiveConsumer: true,
);
```

---

## Reading Methods

### read()

Return whatever messages are already buffered across all partitions without
blocking; only if nothing is buffered anywhere does this wait, until a message
arrives or `$timeout` elapses, and then collect whatever became buffered.

```php
/** @return Message[] */
public function read(float $timeout = 5.0): array
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$timeout` | `float` | No | Maximum time to wait for a message, in seconds. Default: `5.0` |

#### Return Value

`Message[]` - messages from every partition that had data, in no particular cross-partition order. Use `Message::getStream()` to tell which partition each one came from.

#### Exceptions

- `ProtocolException` - If a partition refresh, a re-subscribe or an automatic reconnect fails with a non-retryable broker error, if the `queryOffset()` call of a single-active-consumer handler fails, if the broker rejected a credit grant of a partition (see [Credit errors](#credit-errors)), or if a server-push frame has an unexpected version
- `UnexpectedResponseException` - If a Partitions, StreamStats, QueryOffset or automatic reconnect reply has the wrong type
- `ConnectionException` - If the socket is not connected, a read or write fails, or a partition refresh finds no free subscription id
- `DeserializationException` - If a delivered chunk or a frame cannot be deserialized
- `TimeoutException` - If a write does not start within the socket timeout, or a request gets no reply in time (a re-subscribe request without a reply is retried instead)
- `InvalidArgumentException` - If a frame exceeds the negotiated outgoing frame size, or a partition refresh would exceed `maxSubscribers`

A `$timeout` that elapses is not an exception. The method returns an empty array.

#### Example

```php
foreach ($consumer->read(timeout: 5.0) as $message) {
    echo "[{$message->getStream()}] offset={$message->getOffset()} {$message->getBody()}\n";
    $consumer->storeOffset($message->getStream(), $message->getOffset());
}
```

#### Notes

- If any partition already has buffered messages, this call does not read frames from the socket. It drains every partition's buffer. The drain can write withheld credit and auto-commit `StoreOffset` frames.
- Otherwise it reads frames until a message arrives or `$timeout` elapses. Frames without messages (heartbeats, confirms, `ConsumerUpdate`) do not end the wait
- May return an empty array if the timeout expires with no messages anywhere
- A due credit error can be thrown before any frame is read, see [Credit errors](#credit-errors)

---

### readOne()

Like `read()`, but returns at most one message, round-robining fairly across
partitions that currently have buffered data.

```php
public function readOne(float $timeout = 5.0): ?Message
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$timeout` | `float` | No | Maximum time to wait for a message, in seconds. Default: `5.0` |

#### Return Value

`?Message` - a single message, or `null` if nothing arrived within the timeout

#### Exceptions

- `ProtocolException` - If a partition refresh, a re-subscribe or an automatic reconnect fails with a non-retryable broker error, if the `queryOffset()` call of a single-active-consumer handler fails, if the broker rejected a credit grant of a partition (see [Credit errors](#credit-errors)), or if a server-push frame has an unexpected version
- `UnexpectedResponseException` - If a Partitions, StreamStats, QueryOffset or automatic reconnect reply has the wrong type
- `ConnectionException` - If the socket is not connected, a read or write fails, or a partition refresh finds no free subscription id
- `DeserializationException` - If a delivered chunk or a frame cannot be deserialized
- `TimeoutException` - If a write does not start within the socket timeout, or a request gets no reply in time (a re-subscribe request without a reply is retried instead)
- `InvalidArgumentException` - If a frame exceeds the negotiated outgoing frame size, or a partition refresh would exceed `maxSubscribers`

A `$timeout` that elapses is not an exception. The method returns `null`.

#### Example

```php
while (($message = $consumer->readOne(timeout: 1.0)) !== null) {
    process($message);
    $consumer->storeOffset($message->getStream(), $message->getOffset());
}
```

#### Notes

- Fair rotation: each call that finds buffered data starts scanning just past the partition it returned from last time, not always from the first partition — so one high-traffic partition can't starve the others
- Performs connection I/O only when no partition has anything buffered, same as `read()`
- A due credit error can be thrown before any frame is read, see [Credit errors](#credit-errors)

---

## Failed writes

`read()` and `readOne()` can write a withheld credit or an auto-commit
`StoreOffset` after they took messages from a buffer. When such a write fails, or
one partition fails while `read()` collects from the others, the call still
returns its messages. The next `read()` or `readOne()` throws the exception. When
the writes of several partitions failed, it throws the first one only.

## Credit errors

When the broker rejects a credit grant of one partition, that partition gets no
more chunks. `read()` and `readOne()` report this with a `ProtocolException`.
Its message names the partition, `getResponseCode()` is the code of the broker,
and `getPrevious()` is the exception of the partition consumer.

No message is lost. The order is:

- The buffered messages of the failing partition are returned before the error.
- `read()` returns everything that is buffered, on all partitions, and the next
  call throws.
- `readOne()` keeps its rotation. The failing partition throws in its turn, so
  each other partition with a buffered message returns one between two throws.

The error stays, as on a plain `Consumer`, and it is thrown again. The other
partitions still deliver: the call after a throw returns their messages, and it
waits up to `$timeout` for them. It throws again only when there is no message
(`read()`), or when the rotation reaches the failing partition (`readOne()`).
This wait also happens when every partition has failed. It keeps the client
reading heartbeats and a `MetadataUpdate`, which can clear the error.

To recover, call `close()` and create a new super stream consumer. Resume each
partition from its stored offset. A `MetadataUpdate` for the partition stream or
a reconnect also clears the error, because the partition then subscribes again.
If several partitions fail, `read()` names the first one until its error is
cleared, and `readOne()` names them in turn.

---

## Offset Management Methods

### storeOffset()

Store the current offset for one partition.

```php
public function storeOffset(string $partition, int $offset): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$partition` | `string` | Yes | Partition (physical stream) name — from `Message::getStream()` or `getPartitions()` |
| `$offset` | `int` | Yes | The offset of the last processed message in that partition — the same convention auto-commit and the Java/Go/.NET clients use. Resume with `OffsetSpec::offset($stored + 1)`; values written by this library up to 1.x are next offsets (see the [upgrade notes](../guide/upgrade-notes.md)) |

#### Exceptions

- `InvalidArgumentException` - If `$partition` is not one of this consumer's partitions
- `ProtocolException` - If this consumer was created without a `$name`
- `ConnectionException` - If the socket is not connected, or the write fails
- `TimeoutException` - If the write does not complete within the socket timeout

#### Example

```php
$consumer->storeOffset($message->getStream(), $message->getOffset());
```

---

### queryOffset()

Query the last stored offset for one partition.

```php
public function queryOffset(string $partition): ?int
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$partition` | `string` | Yes | Partition (physical stream) name |

#### Return Value

`int|null` - the offset of the last processed message stored for this
consumer's `$name` on that partition, or `null` when nothing has been stored
yet for it (`NO_OFFSET`). Resume at `$stored + 1`. Values written by this
library up to 1.x are next offsets; resume from them at the stored value
itself (see the [upgrade notes](../guide/upgrade-notes.md)).

#### Exceptions

- `InvalidArgumentException` - If `$partition` is not one of this consumer's partitions
- `ProtocolException` - If this consumer was created without a `$name`, or the broker returns a non-OK code other than `NO_OFFSET`
- `UnexpectedResponseException` - If the server returns an unexpected response
- `ConnectionException` - If the socket is not connected, or the request fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
foreach ($consumer->getPartitions() as $partition) {
    $storedOffset = $consumer->queryOffset($partition);
    echo "{$partition}: "
        . ($storedOffset === null ? 'no stored offset' : 'resume at ' . ($storedOffset + 1))
        . "\n";
}
```

---

## Introspection Methods

### getPartitions()

The super stream's partition names, as resolved when this consumer was created.

```php
/** @return list<string> */
public function getPartitions(): array
```

### getConsumers()

The underlying per-partition consumers.

```php
/** @return array<string, ConsumerInterface> partition stream name => Consumer */
public function getConsumers(): array
```

Useful for anything not exposed on `SuperStreamConsumerInterface` directly —
e.g. registering a custom `onConsumerUpdate()` callback on one specific
partition's `Consumer`.

```php
foreach ($consumer->getConsumers() as $partition => $partitionConsumer) {
    $partitionConsumer->onConsumerUpdate(function (bool $active, $c) use ($partition) {
        echo "{$partition}: " . ($active ? "activated" : "deactivated") . "\n";
        return null;
    });
}
```

Each partition consumer has its own committed chunk id, see
[`Consumer::getCommittedChunkId()`](consumer.md#getcommittedchunkid):

```php
foreach ($consumer->getConsumers() as $partition => $partitionConsumer) {
    if ($partitionConsumer instanceof Consumer) {
        echo "{$partition}: " . ($partitionConsumer->getCommittedChunkId() ?? 'unknown') . "\n";
    }
}
```

### isActive()

Single-active-consumer activation state for one partition.

```php
public function isActive(string $partition): bool
```

Always `true` for a `SuperStreamConsumer` created without
`singleActiveConsumer`. Otherwise tracks that partition's most recent
`ConsumerUpdate` from the broker — activation state is per partition, not
per super stream.

#### Exceptions

- `InvalidArgumentException` - If `$partition` is not one of this consumer's partitions

### markPartitionsStale()

Mark the partition list stale. Called by the connection after an automatic
reconnect, because a topology change during the outage never arrives as a
`MetadataUpdate` on the new socket; the next read then re-resolves it.

```php
public function markPartitionsStale(): void
```

---

### isPartitionsStale()

Whether a reconnect marked the partition list stale, so the next read
re-resolves the topology.

```php
public function isPartitionsStale(): bool
```

---

### refreshPartitions()

Re-resolve the partition list now, instead of lazily on the next read. The
partition list is re-read from the broker (a `Partitions` request), consumers
of partitions that no longer exist are closed and dropped, and a consumer
is created and subscribed for each partition that appeared. Kept partitions
keep their consumer, which re-subscribes on the next read.

```php
public function refreshPartitions(): void
```

#### Exceptions

- `ProtocolException` - If the super stream is unavailable or a new partition subscription is rejected
- `UnexpectedResponseException` - If the partitions resolver receives an unexpected response
- `InvalidArgumentException` - If a subscribe frame exceeds the outgoing frame size
- `ConnectionException` - If the resolver or a new subscription encounters a socket failure
- `DeserializationException` - If a response cannot be deserialized
- `TimeoutException` - If a response does not arrive in time

---

## Lifecycle Methods

### close()

Close every partition's `Consumer`.

```php
public function close(): void
```

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If the broker rejects the Unsubscribe with a non-OK response code, or a `ConsumerUpdate` handler of a sibling consumer, run while `close()` waits for the reply, fails with it
- `ConnectionException` - If the socket is not connected, or an exchange fails
- `DeserializationException` - If an Unsubscribe response frame cannot be deserialized
- `TimeoutException` - If an Unsubscribe response does not arrive in time
- `InvalidArgumentException` - If an Unsubscribe or auto-commit `StoreOffset` frame exceeds the negotiated outgoing frame size
- `UnexpectedResponseException` - If such a sibling handler gets a reply of the wrong type

#### Notes

- Every partition still gets its own `close()` attempt regardless of what happens to the others — see [Known limitation](#known-limitation) below
- Stores final offsets per-partition if auto-commit is enabled (same as a plain `Consumer::close()`)
- Safe to call multiple times

#### Known limitation

Closing several single-active-consumer partitions in a row on one connection
can occasionally race with the broker pushing a `ConsumerUpdate` activation
query for another partition while a partition's own `close()` is waiting on
its `UnsubscribeResponse`. This is a pre-existing limitation of `Consumer`'s
non-correlated response dispatch (see `Consumer::defaultConsumerUpdateHandler()`'s
docblock), not something `SuperStreamConsumer` introduces — `close()`
tolerates it per-partition, continuing to close the rest of the partitions
rather than aborting the whole call if one partition's unsubscribe races
like this.

---

## Usage Patterns

### Pattern 1: Basic Loop with Per-Partition Offset Tracking

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$consumer = $connection->createSuperStreamConsumer('orders', OffsetSpec::first(), name: 'order-processor');

try {
    while (true) {
        foreach ($consumer->read(timeout: 5.0) as $message) {
            processOrder($message->getBody());
            $consumer->storeOffset($message->getStream(), $message->getOffset());
        }
    }
} finally {
    $consumer->close();
}
```

### Pattern 2: Single Active Consumer Across Worker Processes

Run this same script in several worker processes; the broker activates
exactly one worker per partition and reassigns on disconnect:

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$consumer = $connection->createSuperStreamConsumer(
    'orders',
    OffsetSpec::first(),
    name: 'order-processor', // same name in every worker process
    autoCommit: 100,
    singleActiveConsumer: true,
);

while (true) {
    foreach ($consumer->getPartitions() as $partition) {
        if (!$consumer->isActive($partition)) {
            continue; // this worker isn't the active consumer for this partition right now
        }
    }
    foreach ($consumer->read(timeout: 1.0) as $message) {
        processOrder($message->getBody());
        $consumer->storeOffset($message->getStream(), $message->getOffset());
    }
}
```

---

## See Also

- [Super Streams Guide](../guide/super-streams.md)
- [Super Stream Routing Example](../examples/super-stream-routing.md)
- [Connection API Reference](connection.md)
- [Consumer API Reference](consumer.md)
- [Message API Reference](message.md)
- [SuperStreamProducer API Reference](super-stream-producer.md)

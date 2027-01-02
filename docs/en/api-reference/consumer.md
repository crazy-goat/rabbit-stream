# Consumer API Reference

Complete API reference for the `CrazyGoat\RabbitStream\Client\Consumer` class.

## Class Overview

```php
namespace CrazyGoat\RabbitStream\Client;

class Consumer
{
    // Constructor (direct; prefer Connection::createConsumer())
    public function __construct(
        StreamConnection $connection,
        string $stream,
        int $subscriptionId,
        OffsetSpec $offset,
        ?string $name = null,
        int $autoCommit = 0,
        int $initialCredit = 10,
        int $maxBufferSize = 1000,
        array $filterValues = [],
        bool $matchUnfiltered = false,
        bool $singleActiveConsumer = false,
        ?string $superStream = null,
        int $creditWindowBytes = self::DEFAULT_CREDIT_WINDOW_BYTES,
        int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH,
        ?callable $onClose = null,
        bool $verifyCrc = true,
        ?callable $postFilter = null,
        ?float $autoCommitIntervalSeconds = null,
        ?LoggerInterface $logger = null,
        int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
        ?MetricsCollectorInterface $metricsCollector = null,
    );
    
    // Reading methods
    /**
     * @return Message[]
     */
    public function read(float $timeout = 5.0): array;
    public function readOne(float $timeout = 5.0): ?Message;
    public function hasUnread(): bool;
    /** @return Message[] */
    public function drain(): array;
    
    // Offset management
    public function storeOffset(int $offset): void;
    public function queryOffset(): ?int;
    
    // Single active consumer
    public function isActive(): bool;
    public function onConsumerUpdate(callable $callback): void;
    
    // Lifecycle
    public function close(): void;
}
```

## Constructor

The `Consumer` class is instantiated via `Connection::createConsumer()`. Direct instantiation is not recommended.

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$consumer = $connection->createConsumer(
    string $stream,                    // Required: Stream name
    OffsetSpec $offset,               // Required: Starting offset specification
    ?string $name = null,             // Optional: Consumer name for offset tracking
    int $autoCommit = 0,             // Optional: Auto-commit interval (messages)
    int $initialCredit = 10,          // Optional: Initial flow control credits (chunk-granular)
    array $filterValues = [],         // Optional: broker-side stream filtering values
    bool $matchUnfiltered = false,    // Optional: also receive messages with no filter value
    bool $singleActiveConsumer = false, // Optional: single active consumer (requires $name)
    ?string $superStream = null,      // Optional: super-stream partition name
    int $creditWindowBytes = 8 * 1024 * 1024, // Optional: adaptive credit window in bytes (0 = fixed initialCredit)
    int $maxDecodeDepth = 32,         // Optional: max AMQP nesting depth accepted when decoding
    bool $verifyCrc = true,           // Optional: verify CRC-32 for every delivered chunk
    int $maxBufferSize = 1000,        // Optional: Target buffer bound (message-granular)
    ?callable $postFilter = null,     // Optional: drop delivered messages the predicate rejects (#1155)
    ?float $autoCommitIntervalSeconds = null, // Optional: time-based auto-commit interval in seconds (#1158)
    int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE, // Optional: per chunk
): ConsumerInterface
```

### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$stream` | `string` | Yes | Name of the stream to consume from |
| `$offset` | `OffsetSpec` | Yes | Starting offset specification. Use `OffsetSpec::first()`, `OffsetSpec::last()`, `OffsetSpec::offset()`, etc. |
| `$name` | `?string` | No | Unique consumer name for offset tracking. Required for `storeOffset()` and `queryOffset()`, and for `singleActiveConsumer`. Maximum 255 bytes. A longer name throws `InvalidArgumentException` at creation when `$singleActiveConsumer` is set or auto-commit is enabled (`$autoCommit` above 0, or `$autoCommitIntervalSeconds` set), and at `storeOffset()`/`queryOffset()` otherwise. |
| `$autoCommit` | `int` | No | Number of messages between automatic stores of the last processed offset. `0` disables the count trigger. A negative value throws `InvalidArgumentException`. |
| `$initialCredit` | `int` | No | Initial number of flow control credits. **Chunk-granular**: 1 credit = 1 future chunk delivery, and this is the starting and **minimum** in-flight chunk target; `$creditWindowBytes` may raise it when chunks turn out to be small. Must be 1–32767. |
| `$filterValues` | `array<int, string>` | No | Broker-side stream filtering values (sent as `filter.0`, `filter.1`, ... properties). Filtering is **chunk-granular** (bloom filter per chunk) — see [Stream Filtering](../guide/consuming.md#7-stream-filtering). |
| `$matchUnfiltered` | `bool` | No | When `$filterValues` is non-empty, also deliver chunks containing messages published with no filter value. |
| `$singleActiveConsumer` | `bool` | No | Enables single active consumer: the broker activates exactly one consumer per `$name` group at a time. Requires `$name`; throws `InvalidArgumentException` otherwise. See [Single Active Consumer](../guide/consuming.md#8-single-active-consumer). |
| `$superStream` | `?string` | No | Name of the super stream this partition belongs to (sent as the `super-stream` property). |
| `$creditWindowBytes` | `int` | No | Adaptive credit window in **bytes** (default 8 MiB). The consumer keeps `ceil(creditWindowBytes / observed average chunk size)` chunks in flight, never fewer than `$initialCredit`, never more than 32,767. `0` pins the window to `$initialCredit` chunks. See [Flow Control](../guide/flow-control.md#initial-credit-and-the-adaptive-window). |
| `$maxDecodeDepth` | `int` | No | Maximum AMQP nesting depth accepted when a delivered message is decoded (default `32`). Must be at least 1. A deeper frame is rejected with `DeserializationException` — the guard that stops a small malicious frame from exhausting the PHP stack. |
| `$verifyCrc` | `bool` | No | Verify the CRC-32 in each delivered chunk header (default `true`). A mismatch is rejected with `DeserializationException`; disable only when the cost matters or corruption is handled upstream. |
| `$maxBufferSize` | `int` | No | Target ceiling, in **messages** (not chunks), on unread messages held in the client-side buffer. See [Flow Control](#flow-control) for the exact chunk-vs-message contract — once the buffer is full no new credit is granted, but every chunk already granted (in flight) is still accepted in full (messages are never dropped), so the buffer can exceed this by the chunks in flight (each granted within the target in force then, ≤ `MAX_CREDIT`; a later shrink of `creditTarget` does not revoke them), not by a single chunk's worth. |
| `$postFilter` | `?callable` | No | Optional client-side predicate called with each delivered `Message` before buffering; returning `false` drops the message (#1155). Null keeps every message. Dropped messages do not count as processed. |
| `$autoCommitIntervalSeconds` | `?float` | No | Time-based auto-commit trigger in seconds (#1158); evaluated when messages are processed, must be greater than 0 when set. Enables auto-commit on its own, so the final offset is also stored by `close()` and on deactivation. |
| `$maxUncompressedChunkSize` | `int` | No | Maximum total uncompressed size of the compressed sub-batches of one chunk. Default: 33 554 432 (32 MiB). A higher value means more memory per chunk. Below 1 throws `InvalidArgumentException`. See [Uncompressed size limits](../guide/publishing.md#uncompressed-size-limits). |

### Where the Decode Limit Applies

Message decoding is **lazy**: `read()` hands back `Message` objects that still
hold their raw bytes, and the AMQP sections are decoded on the first accessor
call that needs them. `$maxDecodeDepth` therefore travels with each `Message`
and is enforced by `getBody()` / `getApplicationProperties()` / ..., not by
`read()`:

```php
$consumer = $connection->createConsumer('my-stream', OffsetSpec::first(), maxDecodeDepth: 8);

foreach ($consumer->read() as $message) {
    try {
        $body = $message->getBody();   // <- the limit is enforced here
    } catch (DeserializationException $e) {
        // Nesting deeper than 8, or otherwise malformed AMQP: skip this message.
        continue;
    }
}
```

The `Consumer` constructor also takes an optional PSR-3 `$logger` (default: a
`NullLogger`). `Connection::createConsumer()` passes the logger of the connection,
also for the partitions of a super stream. The consumer logs one warning when it
restarts on a recreated stream, see [`wasStreamRecreated()`](#wasstreamrecreated).

### OffsetSpec Factory Methods

| Method | Description |
|--------|-------------|
| `OffsetSpec::first()` | Start from the first message in the stream |
| `OffsetSpec::last()` | Start from the last chunk of messages, delivered in full |
| `OffsetSpec::next()` | Start at the end of the stream; receive messages published after subscription |
| `OffsetSpec::offset(int $offset)` | Start from a specific offset number (inclusive); if retention has removed it, the broker attaches at the first offset still available |
| `OffsetSpec::timestamp(int $timestamp)` | Start at the **first chunk whose chunk timestamp is >= the value**, delivered in full (chunk-granular). The value is in **milliseconds** since the Unix epoch |

> **Timestamp is chunk-granular.** Chunks are the broker's batching unit and
> share one timestamp across all their messages, so a timestamp subscription
> can deliver messages written before the boundary when they share a chunk
> with one written at or after it (a tie selects the earlier chunk). Derive
> the boundary from broker-written `Message::getTimestamp()` values rather
> than from the client clock.

### Examples

**Basic consumer from the beginning:**
```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::first()
);
```

**Named consumer with auto-commit:**
```php
$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::last(),
    name: 'my-consumer',
    autoCommit: 100,  // Auto-commit every 100 messages
    initialCredit: 50
);
```

**Consumer from specific offset:**
```php
$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::offset(1000),
    name: 'my-consumer'
);
```

---

## Reading Methods

### read()

Read multiple messages from the stream.

```php
/**
 * @return Message[]
 */
public function read(float $timeout = 5.0): array
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$timeout` | `float` | No | Maximum time to wait for messages in seconds. Default: `5.0` |

#### Return Value

`Message[]` - Array of `Message` objects. May be empty if no messages arrive within timeout.

#### Exceptions

- `ProtocolException` - If re-establishing a lost subscription or an automatic reconnect fails with a non-retryable broker error, if the broker rejected a credit grant that the consumer sent earlier, if the `queryOffset()` call of a single-active-consumer handler fails, or if a server-push frame has an unexpected version. The handler runs inside the read loop, so its exception reaches this call.
- `UnexpectedResponseException` - If the StreamStats reply used while re-subscribing is not a StreamStats response, or the `queryOffset()` reply of a single-active-consumer handler is not a QueryOffset response, or an automatic reconnect gets a reply of the wrong type
- `ConnectionException` - If the socket is not connected, or a read or write fails while the consumer sends one of these frames:
  - credit
  - auto-commit `StoreOffset`
  - a heartbeat echo
  - a server-close acknowledgement
  - a ConsumerUpdate reply
  - a re-subscribe request
- `DeserializationException` - If a delivered chunk or a frame cannot be deserialized
- `TimeoutException` - If a write does not start within the socket timeout, or an offset query request gets no reply in time (a re-subscribe request without a reply is retried, see [`resubscribeIfLost()`](#resubscribeiflost))
- `InvalidArgumentException` - If the re-subscribe `Subscribe` frame or the auto-commit `StoreOffset` frame exceeds the negotiated outgoing frame size

A `$timeout` that elapses is not an exception. The method returns an empty array.

#### Example

```php
// Read with default 5 second timeout
$messages = $consumer->read();

foreach ($messages as $message) {
    echo "Offset: {$message->getOffset()}\n";
    echo "Body: {$message->getBody()}\n";
}

// Read with custom timeout
$messages = $consumer->read(timeout: 10.0);
```

#### Notes

- Returns immediately if messages are already buffered
- Automatically manages flow control credits
- Triggers auto-commit if enabled and threshold reached
- May return an empty array if timeout expires with no messages
- Every `Message` returned carries this consumer's stream name — see [`Message::getStream()`](message.md#getstream)

---

### setMetricsCollector()

Set (or clear) the metrics collector reported to by this consumer (#1156):
`messageDelivered()` fires for each message that enters the buffer (see the
[Metrics guide](../guide/metrics.md)).

```php
public function setMetricsCollector(?MetricsCollectorInterface $collector): void
```

`Connection::setMetricsCollector()` calls this for every tracked consumer. The method
is on the `Consumer` class, not on `ConsumerInterface`.

### readOne()

Read a single message from the stream.

```php
public function readOne(float $timeout = 5.0): ?Message
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$timeout` | `float` | No | Maximum time to wait for a message in seconds. Default: `5.0` |

#### Return Value

`?Message` - A single `Message` object, or `null` if no message arrives within timeout.

#### Exceptions

- `ProtocolException` - If re-establishing a lost subscription or an automatic reconnect fails with a non-retryable broker error, if the broker rejected a credit grant that the consumer sent earlier, if the `queryOffset()` call of a single-active-consumer handler fails, or if a server-push frame has an unexpected version. The handler runs inside the read loop, so its exception reaches this call.
- `UnexpectedResponseException` - If the StreamStats reply used while re-subscribing is not a StreamStats response, or the `queryOffset()` reply of a single-active-consumer handler is not a QueryOffset response, or an automatic reconnect gets a reply of the wrong type
- `ConnectionException` - If the socket is not connected, or a read or write fails while the consumer sends one of these frames:
  - credit
  - auto-commit `StoreOffset`
  - a heartbeat echo
  - a server-close acknowledgement
  - a ConsumerUpdate reply
  - a re-subscribe request
- `DeserializationException` - If a delivered chunk or a frame cannot be deserialized
- `TimeoutException` - If a write does not start within the socket timeout, or an offset query request gets no reply in time (a re-subscribe request without a reply is retried, see [`resubscribeIfLost()`](#resubscribeiflost))
- `InvalidArgumentException` - If the re-subscribe `Subscribe` frame or the auto-commit `StoreOffset` frame exceeds the negotiated outgoing frame size

A `$timeout` that elapses is not an exception. The method returns `null`.

#### Example

```php
// Read one message with default timeout
$message = $consumer->readOne();

if ($message !== null) {
    echo "Received: {$message->getBody()}\n";
} else {
    echo "No message received within timeout\n";
}

// Read with custom timeout
$message = $consumer->readOne(timeout: 1.0);
```

#### Notes

- More convenient than `read()` when processing one message at a time
- Automatically manages flow control credits
- Triggers auto-commit if enabled and threshold reached
- Returns `null` on timeout, not an exception

---

### hasUnread()

Whether at least one already-buffered, not-yet-read message is currently held in memory.

```php
public function hasUnread(): bool
```

#### Return Value

`bool` - `true` if the in-process buffer holds an unread message

#### Notes

- Purely a check against the in-process buffer — performs **no connection I/O**
- Used internally by `SuperStreamConsumer::read()`/`readOne()` to decide whether a bounded `readLoop()` pass is needed before aggregating across partitions

---

### drain()

Non-blocking drain of whatever messages are already buffered.

```php
/** @return Message[] */
public function drain(): array
```

#### Return Value

`Message[]` - every currently-buffered message, or an empty array if none are buffered

#### Exceptions

- `ConnectionException` - If the socket is not connected, or a write fails while the consumer sends withheld credit or auto-commit `StoreOffset`
- `TimeoutException` - If a withheld credit or auto-commit `StoreOffset` write does not start within the socket timeout

#### Notes

- Does not read frames from the socket (no `readLoop()` call)
- Can write withheld credit and auto-commit `StoreOffset` frames, so it can raise `ConnectionException` or `TimeoutException`
- When a write fails after messages were taken from the buffer, this call returns them, and the next `drain()`, `read()` or `readOne()` throws the exception once. No message is lost, and the write is tried again with the next messages
- Mirrors the tail of `read()` exactly
- Used internally by `SuperStreamConsumer::read()` to collect each partition's buffered messages after one shared wait

---

## Offset Management Methods

### storeOffset()

Store the current offset for a named consumer.

```php
public function storeOffset(int $offset): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$offset` | `int` | Yes | The offset of the last processed message — the same convention auto-commit and the Java/Go/.NET clients use. Resume with `OffsetSpec::offset($stored + 1)`; values written by this library up to 1.x are next offsets (see the [upgrade notes](../guide/upgrade-notes.md)) |

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If called on an unnamed consumer (no name provided in constructor)
- `InvalidArgumentException` - If the consumer name is longer than 255 bytes, or the serialized `StoreOffset` request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected or the write fails
- `TimeoutException` - If the write does not complete within the socket timeout

#### Example

```php
// processMessage() is a placeholder for your application code.
// Create a named consumer
$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::first(),
    name: 'my-consumer'  // Name is required for offset tracking
);

// Process messages
$messages = $consumer->read();
foreach ($messages as $message) {
    processMessage($message);
    
    // Store the offset of the last processed message
    $consumer->storeOffset($message->getOffset());
}
```

#### Notes

- Requires a named consumer (name parameter in constructor)
- Stores offset on the server for durability
- Can be retrieved later with `queryOffset()`
- Automatically called on `close()` if auto-commit is enabled, storing the last processed offset

---

### queryOffset()

Query the last stored offset for this consumer.

```php
public function queryOffset(): ?int
```

#### Parameters

None

#### Return Value

`int|null` - The last stored offset for this consumer on this stream, or `null`
when nothing has been stored yet (the broker's `NO_OFFSET`, `0x13`). `null` is
a normal first-run outcome, not an error.

#### Exceptions

- `ProtocolException` - If called on an unnamed consumer, or if the broker returns any non-OK response code **other than** `NO_OFFSET`
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the consumer name is longer than 255 bytes, or the serialized `QueryOffset` request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected or the request fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
// Create a named consumer
$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::first(),
    name: 'my-consumer'
);

$storedOffset = $consumer->queryOffset();

if ($storedOffset === null) {
    echo "No stored offset found, starting from beginning\n";
} else {
    echo "Resuming at offset " . ($storedOffset + 1) . "\n";
}
```

#### Notes

- Requires a named consumer (name parameter in constructor)
- Returns the offset last stored via `storeOffset()` or auto-commit: the offset of the last processed message, so a resume passes `$stored + 1` to `OffsetSpec::offset()`
- Returns `null` (never throws) when no offset has been stored for this name/stream pair
- Values written by this library up to 1.x are next offsets; resume from them at the stored value itself (see the [upgrade notes](../guide/upgrade-notes.md))
- Useful for resuming consumption after restart
- Makes a round-trip to the server

---

## Single Active Consumer Methods

### isActive()

```php
public function isActive(): bool
```

Whether this consumer is currently allowed to receive messages. Always `true`
for a consumer created without `singleActiveConsumer`. For a single active
consumer, tracks the broker's most recent `ConsumerUpdate` activation state —
starts `false` and flips to `true`/`false` as the broker activates/deactivates
it. While the value is `false`, `read()`, `readOne()` and `drain()` return no messages. They send no credit.

### Consumer::onConsumerUpdate()

```php
public function onConsumerUpdate(callable $callback): void
```

Overrides the default single active consumer resume logic. The callback
receives `(bool $active, Consumer $consumer): ?OffsetSpec` and its return
value becomes the reply sent to the broker's `ConsumerUpdate` query
(`null` means "keep current position").

Default behavior (used when no callback is registered):
- **Activation** (`$active === true`): calls `queryOffset()` for the
  consumer's `name` and replies `OffsetSpec::offset($stored + 1)`; if `null`
  is returned (nothing stored yet, `NO_OFFSET`), replies with the consumer's
  initial `OffsetSpec`.
- **Deactivation** (`$active === false`): stores the offset of the last
  processed message only when auto-commit is enabled (`autoCommit` or
  `autoCommitIntervalSeconds`), a `name` is
  set, a message was processed since the last auto-commit, and the position is
  ahead of the stored offset
  (a missing stored offset counts as behind). The store is sent before the
  reply, so the next active consumer resumes at or after this position. Replies
  `null` (keep position).

On deactivation the consumer drops its unread messages before the default
logic or the callback runs, and it runs the store described above before the
callback. Both apply when a callback is registered. The callback decides only
the reply.

```php
$consumer->onConsumerUpdate(function (bool $active, Consumer $consumer): ?OffsetSpec {
    if (!$active) {
        return null;
    }
    return OffsetSpec::first(); // always replay from the start on activation
});
```

---

## Recovery Methods

### isSubscriptionLost()

```php
public function isSubscriptionLost(): bool
```

Whether the broker dropped this subscription because the stream became
unavailable (a `MetadataUpdate` frame: the stream was deleted, or its leader
moved) and it has not been re-established yet. `read()`/`readOne()` keep
trying to re-subscribe while this is `true`.

### onConnectionReestablished()

```php
public function onConnectionReestablished(): void
```

Internal callback of the opt-in automatic reconnect
([`ReconnectSettings`](value-objects.md#reconnectsettings)). The owning
`Connection` calls it after it has redialled and replayed the handshake. The
subscription is marked lost and unread chunks and credit accounting are
dropped, exactly as after a `MetadataUpdate`, so the next `read()`/`readOne()`
re-subscribes from the last processed offset through `resubscribeIfLost()`.
Because the stream itself did not move during a broker restart, the consumer
does not treat it as recreated and keeps its resume position.

Not part of the public API; do not call it from application code.

### readBuffered()

```php
public function readBuffered(): ?Message
```

Returns the oldest buffered message without waiting, also when the broker
rejected a credit grant. `SuperStreamConsumer` uses it to return the buffered
messages of a partition before it throws the credit error.

Not part of the public API; do not call it from application code.

### takeWriteError()

```php
public function takeWriteError(): ?Throwable
```

Returns the credit or auto-commit write failure that the next call would throw,
and forgets it. `SuperStreamConsumer` uses it to report a failure of several
partitions once.

Not part of the public API; do not call it from application code.

### getCreditError()

```php
public function getCreditError(): ?ProtocolException
```

The stored rejection of a credit grant, or `null`. `SuperStreamConsumer` uses it
to report the error of a partition.

Not part of the public API; do not call it from application code.

---

### isResubscribing()

```php
public function isResubscribing(): bool
```

Internal. `SuperStreamConsumer` uses it to not read frames while a partition
re-subscribes.

Not part of the public API; do not call it from application code.

---

### setReadDeadline()

```php
public function setReadDeadline(?float $deadline): void
```

Internal. `SuperStreamConsumer` calls it around `resubscribeIfLost()`, so that
the requests of a partition's re-subscribe are bounded by the end of the
caller's read (a `microtime(true)` value), or `null` for no bound.

Not part of the public API; do not call it from application code.

---

### getResubscribeCount()

```php
public function getResubscribeCount(): int
```

How many times the subscription has been successfully re-established after a
`MetadataUpdate`.

### wasStreamRecreated()

```php
public function wasStreamRecreated(): bool
```

Whether this consumer restarted from its initial `OffsetSpec` because the stream
was deleted and recreated. Offsets that the application saved for the old stream
are then no longer valid. This method is on the `Consumer` class only, not on
`ConsumerInterface`, which `createConsumer()` and `getConsumers()` return. Check the
class first:

```php
if ($consumer instanceof Consumer && $consumer->wasStreamRecreated()) {
    // Drop offsets and state saved for the old stream.
}
```

- The value becomes `true` when the re-subscribe to the recreated stream succeeds.
  While the stream is still missing it is `false`.
- It stays `true` for the lifetime of the consumer, also after a later leader move
  or reconnect. A second recreate does not change it, but it logs a new warning.
- A leader move normally does not set it and logs nothing. In rare cases a healthy
  stream looks shorter than what was consumed, see
  [`resubscribeIfLost()`](#resubscribeiflost). The consumer then restarts, and this
  restart also sets the value and logs the warning. Before you delete saved state that
  you cannot rebuild, check that the stream really is a new one.
- `false` is not a proof that the stream is the same. See the detection limit under
  [`resubscribeIfLost()`](#resubscribeiflost). Also, a consumer that has processed no
  message (since its creation or its last restart) does not probe the stream: it sees
  a recreate only when a re-subscribe meets the missing stream.

Each restart logs one warning, also when the re-subscribe needed several attempts.
The context has `subscriptionId`, `stream` and `lastOffset` (the last processed
offset in the old stream, or `null` when no message was processed).

After a restart the consumer forgets its position in the old stream, so a later loss
or auto-commit does not use the old offset on the new stream.

### resubscribeIfLost()

```php
public function resubscribeIfLost(): bool
```

Attempts one re-subscribe when it is due, instead of waiting for the next
`read()`/`readOne()`. During the back-off it returns `false` without a request. Returns `true` when the subscription is live (or was
never lost) and `false` when the stream is still missing, its statistics are not
settled after a leader election, or a request got no reply, and the next attempt has been scheduled (back-off
grows from 50 ms to 1 s). It also returns `false`
when a `MetadataUpdate` that follows the `SubscribeResponse` lost the new
subscription before the call returned; the next attempt is then due at once,
without a back-off. Broker errors other
than `STREAM_NOT_EXIST`/`STREAM_NOT_AVAILABLE` are thrown as a
`ProtocolException`.

The resume position is chosen automatically: right after the last processed
message after a leader move, or the consumer's initial `OffsetSpec` when the
stream was deleted and created again. When the client services the
`MetadataUpdate`, a `StreamStats` probe runs: `STREAM_NOT_EXIST` or an empty
stream (`committed_offset` and `last_chunk_id` both -1) proves the recreate, and a recreated stream that
is shorter than what was consumed is caught by its committed offset. The probe
is one synchronous round trip with a 5 s timeout, so the call that services the
frame can overrun its own timeout by up to that value. One `MetadataUpdate` starts
one probe for all consumers of the stream on the connection, and each applies the
answer to its own progress. A probe without a clear answer is not repeated; the
re-subscribe asks for the statistics again at the next `read()`/`readOne()`, so a
stream that is recreated and grows past the last offset before that is not
detected. That request backs off only while the stream is unavailable or not
settled, or when the request gets no reply; an unexpected reply is thrown. A recreate that is
already repopulated when the frame is serviced looks like a healthy stream and
is not detected.

`committed_offset` -1 with a `last_chunk_id` of 0 or more is not a recreate: a healthy
replicated stream reports it for a short time after a leader election. The consumer
then retries until the statistics are settled. A stream that is still confirming its
log, or a new or lagging replica, can in rare cases look shorter than what was
consumed. The consumer then restarts and delivers messages again, because the opposite
mistake skips messages. This restart also sets `wasStreamRecreated()` and logs the
warning. Brokers before RabbitMQ 4.3 do not report `committed_offset`:
only `STREAM_NOT_EXIST` proves a recreate there.

A request without a reply is retried, not thrown. Without a read around it, the
call waits up to 5 s for `StreamStats` or `Unsubscribe` and 10 s for `Subscribe`
(each up to 30 s after unanswered ones). A closed consumer returns `true` without
a request. After a `Subscribe` without a reply, or a
handler exception during that wait, the next attempt first sends `Unsubscribe`,
because the broker may have created the subscription. A nested call from a
handler that runs during a re-subscribe of this consumer returns `false` without
a request. Inside `read()`/`readOne()` these waits can make the call run past its
`$timeout`; see the [bounds in the guide](../guide/consuming.md#a-re-subscribe-without-a-reply).

See [Consuming → Stream Deleted or Leader Moved](../guide/consuming.md#9-stream-deleted-or-leader-moved-metadataupdate).

#### Exceptions

- `ProtocolException` - If the broker rejects the re-subscribe with an error other than `STREAM_NOT_EXIST` or `STREAM_NOT_AVAILABLE`
- `UnexpectedResponseException` - If the StreamStats reply used to pick the resume offset is not a StreamStats response
- `ConnectionException` - If the socket is not connected, or a re-subscribe write or read fails
- `DeserializationException` - If a re-subscribe response frame cannot be deserialized
- `TimeoutException` - If a write does not start within the socket timeout, or a handler that runs during the re-subscribe throws it
- `InvalidArgumentException` - If the re-subscribe `Subscribe` frame exceeds the negotiated outgoing frame size

---

## Lifecycle Methods

### close()

Close the consumer and unsubscribe from the stream.

```php
public function close(): void
```

`close()` never redials. A subscription the broker already dropped is released
locally without an `Unsubscribe` (except after a `Subscribe` that got no reply,
where the broker may still have it), and with automatic reconnect enabled a
transport already known to be lost is not reopened just to say goodbye **or to
persist the final auto-commit offset**. Skipping that store means the last
partial auto-commit batch is not persisted, so a resume redelivers from the last
stored offset — at-least-once, the same model as the rest of the consumer. The
subscription id is released in every case, also when a store or the
`Unsubscribe` fails. A connection without automatic reconnect keeps the
previous behaviour of attempting the store and the `Unsubscribe` and reporting
their failure.

#### Parameters

None

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If the broker rejects the Unsubscribe with a non-OK response code, or a `ConsumerUpdate` handler of a sibling consumer, run while `close()` waits for the reply, fails with it
- `UnexpectedResponseException` - If such a sibling handler gets a reply of the wrong type
- `ConnectionException` - If the socket is not connected or the exchange fails
- `DeserializationException` - If the Unsubscribe response frame cannot be deserialized
- `TimeoutException` - If a write does not start within the socket timeout, or the Unsubscribe response does not arrive in time
- `InvalidArgumentException` - If the auto-commit `StoreOffset` frame or the Unsubscribe frame exceeds the negotiated outgoing frame size

#### Example

```php
// processMessage() is a placeholder for your application code.
try {
    while ($message = $consumer->readOne()) {
        processMessage($message);
    }
} finally {
    $consumer->close();
}
```

`while ($message = $consumer->readOne())` ends at the first 5-second idle period, when `readOne()` returns `null`. It does not mean that the stream has no more messages later. To keep consuming, use `while (true)` and skip the `null` results.

#### Notes

- Sends `Unsubscribe` command to the server
- Stores the offset of the last processed message if auto-commit is enabled
- Clears the internal message buffer
- Frees the subscription ID for reuse
- Does not close the underlying connection
- Safe to call multiple times (idempotent)

---

## Usage Patterns

### Pattern 1: Basic Consumer Loop

Simple message consumption loop:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('localhost');
$consumer = $connection->createConsumer('events', OffsetSpec::last());

try {
    while (true) {
        $messages = $consumer->read(timeout: 5.0);
        
        foreach ($messages as $message) {
            echo "Received: {$message->getBody()}\n";
        }
    }
} catch (\Exception $e) {
    echo "Error: {$e->getMessage()}\n";
} finally {
    $consumer->close();
    $connection->close();
}
```

**Pros:** Simple, straightforward  
**Cons:** No offset tracking, messages may be reprocessed after restart

### Pattern 2: Named Consumer with Offset Tracking

Resume from last position after restart:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('localhost');

// Query the stored offset first (null = nothing stored yet)
$probe = $connection->createConsumer('events', OffsetSpec::first(), name: 'event-processor');
$storedOffset = $probe->queryOffset();
$probe->close();

$consumer = $connection->createConsumer(
    'events',
    $storedOffset === null ? OffsetSpec::first() : OffsetSpec::offset($storedOffset + 1),
    name: 'event-processor'
);

// Process and track offsets
while ($message = $consumer->readOne()) {
    processEvent($message->getBody());
    
    // Store the offset of the last processed message
    $consumer->storeOffset($message->getOffset());
}

$consumer->close();
```

**Pros:** At-least-once processing with at most one message reprocessed after a crash (between processing and `storeOffset()`), fault-tolerant  
**Cons:** More complex, requires careful offset management

### Pattern 3: Auto-Commit Consumer

Automatic offset tracking:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('localhost');

// Auto-commit every 100 messages
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'auto-commit-consumer',
    autoCommit: 100,
    initialCredit: 50
);

$processed = 0;
while ($message = $consumer->readOne(timeout: 10.0)) {
    processEvent($message->getBody());
    $processed++;
    
    // Offset is automatically stored every 100 messages
    if ($processed % 100 === 0) {
        echo "Processed {$processed} messages\n";
    }
}

// Final offset is stored on close()
$consumer->close();
echo "Total processed: {$processed}\n";
```

**Pros:** Automatic offset management, good performance  
**Cons:** May reprocess up to `autoCommit` messages after crash

### Pattern 4: Batch Processing

Process messages in batches for efficiency:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$connection = Connection::create('localhost');
$consumer = $connection->createConsumer(
    'events',
    OffsetSpec::first(),
    name: 'batch-processor',
    initialCredit: 100  // Request 100 chunks at a time
);

$batch = [];
$batchSize = 50;
$lastOffset = 0;

try {
    while (true) {
        // Read up to batchSize messages
        $messages = $consumer->read(timeout: 5.0);
        
        foreach ($messages as $message) {
            $batch[] = $message->getBody();
            $lastOffset = $message->getOffset();
            
            if (count($batch) >= $batchSize) {
                // Process batch
                processBatch($batch);
                
                // Store the offset of the last processed message
                $consumer->storeOffset($lastOffset);
                
                $batch = [];
            }
        }
        
        // Process remaining messages in partial batch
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

**Pros:** Efficient batch processing, controlled offset commits  
**Cons:** More complex, requires batch handling logic

---

## Flow Control

### Chunk vs. message semantics

This is the part of flow control that is easy to get wrong, so it's worth
stating precisely:

- The server always delivers whole **chunks** (one Deliver frame = one chunk,
  atomic on the wire) — anywhere from 1 to thousands of messages each.
- The server's credit system is **chunk-granular**: 1 credit grants exactly 1
  future chunk delivery, regardless of how many messages that chunk turns out
  to contain.
- `maxBufferSize` is a **message** bound: the target ceiling on unread
  messages held in the client-side buffer.

Because a delivered chunk is never split or dropped (at-least-once delivery —
no message is ever discarded once it arrives), once the buffer is full no new
credit is granted, yet every chunk already granted (in flight) still lands in
full, so the buffer can transiently hold more than `maxBufferSize` messages by
the chunks in flight — each granted within the target in force then
(≤ `MAX_CREDIT`); a later shrink of `creditTarget` does not revoke them, so
in-flight can transiently exceed the current target. What
`maxBufferSize` actually controls is credit: once the unread count reaches or
exceeds it, no further credit is granted, so the server stops delivering new
chunks until the buffer drains back below the limit.

### Credit Mechanism

RabbitMQ Streams uses a credit-based flow control system:

1. **Initial Credit** - Specified when creating the consumer (`initialCredit` parameter); it is the floor of the adaptive `creditTarget` (`min(32767, max(initialCredit, ceil(creditWindowBytes / avgChunk)))`). Outstanding (in-flight, i.e. sent-but-not-yet-consumed) credit is bounded by `creditTarget` only at the moment each chunk's credit is granted (≤ `MAX_CREDIT`); `observeChunkSize()` may later shrink the target below the in-flight count and granted credit is not revocable, so in-flight can transiently exceed the current target
2. **Credits Consumed** - Each delivered chunk consumes one credit, no matter how many messages it contains
3. **Credits Replenished** - Once the unread count drops below `maxBufferSize`, the buffer threshold is open and all pending credits are sent in one go, up to `creditTarget - creditsInFlight` and `MAX_CREDIT` (not one credit per chunk-sized amount of reopened space)
4. **Backpressure** - While the unread count is at or over `maxBufferSize`, no new credit is granted at all; credit withheld this way is remembered and sent together once the buffer drains below the threshold

### Buffer Management

The consumer maintains an internal buffer of messages:

- **Default Size**: 1000 messages (`maxBufferSize`) — a target, not a hard cap (see above)
- **Automatic Replenishment**: Credits are sent as the buffer drains
- **Pending Credits**: Credit units withheld while the buffer was full are remembered and sent once space is available, bounded by the adaptive `creditTarget` cap on outstanding credit

### Backpressure Handling

When the consumer cannot keep up with the message rate:

1. The internal buffer's unread count reaches `maxBufferSize`
2. No new credit is granted to the server (a chunk already in flight may still land — it is never dropped)
3. Once un-replenished, the server eventually runs out of credit and stops sending new chunks
4. As the buffer drains via `read()`/`readOne()`, withheld credit is granted back, up to the adaptive `creditTarget` cap on outstanding credit

```php
// High-throughput consumer with large buffer
$consumer = $connection->createConsumer(
    'high-volume-stream',
    OffsetSpec::last(),
    initialCredit: 100,  // Request 100 chunks at a time
    // maxBufferSize is 1000 by default
);

// Slow consumer with small buffer
$slowConsumer = $connection->createConsumer(
    'slow-stream',
    OffsetSpec::last(),
    initialCredit: 1,  // Request one chunk at a time
    // maxBufferSize is 1000 by default
);
```

---

## Error Handling

### Common Errors

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;

// processMessage() is a placeholder for your application code.
$connection = Connection::create('localhost');

try {
    $consumer = $connection->createConsumer(
        'non-existent-stream',
        OffsetSpec::first()
    );
} catch (ProtocolException $e) {
    echo "Stream does not exist: {$e->getMessage()}\n";
}

$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::first(),
    name: 'my-consumer'
);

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
    echo "Connection lost: {$e->getMessage()}\n";
    // Reconnect: open a new connection and resume from the stored offset (see ../guide/reconnect.md)
} finally {
    $consumer->close();
}
```

### Consumer Recovery

With automatic reconnect enabled
([`Connection::create(reconnect: ...)`](connection.md#automatic-reconnect)),
a `read()`/`readOne()` that meets a lost socket redials and re-subscribes
within its own timeout, so a manual loop is only needed for the default,
non-reconnecting connection. The manual pattern is also the place to add
back-off and a retry limit when reconnect is disabled.

See the `consumeWithRetry()` function in
[Consuming → Consumer Recovery Pattern](../guide/consuming.md#consumer-recovery-pattern).
It opens a new connection for each attempt, resumes from the stored offset, and
delivers at least once.

---

## See Also

- [Connection API Reference](connection.md)
- [Producer API Reference](producer.md)
- [Message API Reference](message.md)
- [Consuming Guide](../guide/consuming.md)
- [OffsetSpec Reference](../../../src/VO/OffsetSpec.php)


## Additional Public Methods

### isClosed()

Whether `close()` has already run.

```php
public function isClosed(): bool
```

### getCommittedChunkId()

Return the committed chunk id that the broker sent with the last delivered chunk.

```php
public function getCommittedChunkId(): ?int
```

The value is the id (first offset) of the last chunk that the broker had committed when it
sent that chunk. Use it to estimate the lag of the consumer:

```php
$message = $consumer->readOne();
$committed = $consumer->getCommittedChunkId();

if ($message !== null && $committed !== null) {
    $lag = max(0, $committed - $message->getOffset());
}
```

The estimate does not count the messages inside the last committed chunk, and it is only as
new as the newest delivered chunk. The value is **not** an offset to store: do not pass it to
`storeOffset()`.

It is `null` before the first chunk, after a re-subscribe or a reconnect until a chunk of the
new subscription arrives, and when the broker sends Deliver version 1 (RabbitMQ older than
3.11, or a failed `ExchangeCommandVersions` exchange). The method is on `Consumer` only, not
on `ConsumerInterface`.

### getCreditTarget()

Return the current in-flight chunk target used by the adaptive credit window.

```php
public function getCreditTarget(): int
```

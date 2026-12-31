# StreamConnection

The `StreamConnection` class manages the TCP socket connection to a RabbitMQ Stream server. It handles connection lifecycle, frame I/O, server-push frame dispatching, and provides an event loop for asynchronous message handling.

## Overview

`StreamConnection` is the low-level connection manager for the RabbitMQ Stream Protocol (port 5552). It provides:

- TCP socket connection management
- Frame-level I/O with timeout support
- Server-push frame handling (heartbeats, publish confirms, deliveries)
- Event loop for asynchronous operations
- Publisher/subscriber registration for callbacks

## Constructor

```php
public function __construct(
    private readonly string $host = '127.0.0.1',
    private readonly int $port = 5552,
    private readonly LoggerInterface $logger = new NullLogger(),
    private readonly BinarySerializerInterface $serializer = new PhpBinarySerializer(),
    float $socketTimeout = self::DEFAULT_SOCKET_TIMEOUT,
)
```

**Parameters:**

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `$host` | `string` | `'127.0.0.1'` | RabbitMQ server hostname or IP address; an IPv6 address may be given with or without brackets |
| `$port` | `int` | `5552` | RabbitMQ Stream protocol port |
| `$logger` | `LoggerInterface` | `NullLogger` | PSR-3 logger for debug output |
| `$serializer` | `BinarySerializerInterface` | `PhpBinarySerializer` | Binary serializer for frame encoding |
| `$socketTimeout` | `float` | `30.0` | Per-I/O-call timeout in seconds, enforced by a non-blocking `stream_select()` deadline. With heartbeats on, each received byte restarts the read deadline, so it limits the silence in the middle of a frame. With heartbeats off, it is the total budget for the read. See [setSocketTimeout()](#setsockettimeout). Must be > 0 |

**Throws:**
- `InvalidArgumentException` - If `$socketTimeout` is not positive

## Connection Lifecycle Methods

### connect()

Establishes the TCP socket connection to the RabbitMQ server. Calling it on an already connected instance throws a `ConnectionException` and leaves the open stream untouched; call `close()` before reconnecting. With a `TlsConfig`, the `ssl://` transport completes the TLS handshake inside this call, within `$socketTimeout`. The stream is closed when `connect()` fails.

```php
public function connect(): void
```

**Throws:**
- `ConnectionException` - If socket creation, connection or the TLS handshake fails, if the stream cannot be put in non-blocking mode, or if the connection is already open

**Example:**
```php
$connection = new StreamConnection('localhost', 5552);
$connection->connect();
```

The socket is kept non-blocking; every read and write is driven by an explicit
`stream_select()` bounded by `$socketTimeout`. Without that deadline a peer
that stops mid-frame blocks the client forever and every documented timeout
(`Consumer::read()`, `readFrame()`, `readLoop()`) silently becomes infinite.

`StreamConnection` deliberately keeps PHP stream resources for both plaintext and
TLS connections rather than converting the transport to `\Socket`. PHP's TLS
stream layer operates above the underlying descriptor, so importing that
descriptor as a `\Socket` would expose ciphertext and cannot replace the TLS
stream. It would also make the optional `ext-sockets` extension a runtime
requirement. Since streams expose no errno for a failed `stream_select()`, each
select temporarily captures its warning and delegates it to the application's
existing error handler; this makes EINTR detection reliable even when that
handler swallows warnings. The extra work is one short-lived PHP error-handler
stack entry per select, rather than per-socket errno access. No socket transport
or TLS behavior changes.

A socket whose descriptor number is at or above `FD_SETSIZE` (usually 1024)
cannot be waited on with `stream_select()`. The connection then polls that
socket, with a higher idle CPU use and latency. See
[A socket with a descriptor number of 1024 or higher](../guide/error-handling.md#a-socket-with-a-descriptor-number-of-1024-or-higher).

### close()

Closes the socket connection and cleans up resources.

```php
public function close(): void
```

**Note:** This method is also called automatically by the destructor.

### isConnected()

Returns the current connection state.

```php
public function isConnected(): bool
```

**Returns:** `true` if connected, `false` otherwise

When the stream resource is gone, the connection-lost handlers run before this
returns. A handler that throws is logged at error level and the method still
returns `false`; a query does not surface an application callback exception
(#979).

PHP streams have no equivalent sticky socket-error probe, so `isConnected()`
checks the connection flag and whether the stream resource is still valid. A dead
peer is detected by the next read or write; a timed-out read alone does not
mark a still-valid stream as disconnected. When created through `Connection::create()`,
the negotiated heartbeat is retained: active library I/O sends an idle heartbeat
once per interval and closes the connection after two intervals without inbound
data. Inbound data is any byte received, so a slow frame that keeps arriving is
not a silent peer. A read that waits in the middle of a frame also applies this
rule, and it sends an idle heartbeat while it waits. Each received byte also
restarts the `socketTimeout` read deadline, so a stalled frame closes the
connection after `socketTimeout` or two heartbeat intervals without a byte,
whichever is shorter. Heartbeats are not maintained while application code runs outside
a library call. A negotiated interval of zero disables heartbeat handling, and
`socketTimeout` is then the total budget for the read (#1000).

On a TLS connection only decrypted bytes count as received. PHP does not report
the bytes of an incomplete TLS record (up to 16 KiB). A link that needs longer
than `socketTimeout` or two heartbeat intervals for one record is therefore
closed as silent, although raw bytes arrive.

### setReconnectHandler()

Installs the hook that re-establishes this connection after a loss (GitHub #916).

```php
public function setReconnectHandler(?callable $handler): void
```

`Connection::create()` installs one when it is given a
[`ReconnectSettings`](value-objects.md#reconnectsettings); the closure redials this
very object, replays the handshake and repairs the producers and consumers that
live on it. Passing `null` disables reconnect again. A bare `StreamConnection`
has no handler, so it stays single-use: a lost socket throws
`ConnectionException` and the caller opens a new connection.

A server-initiated `Close` is never redialled, even with a handler.

### isReconnectEnabled()

Whether a reconnect handler is installed.

```php
public function isReconnectEnabled(): bool
```

**Returns:** `true` when a lost socket can be reopened by the library.

### ensureConnected()

Redials a connection that is known to be gone, when automatic reconnect is enabled.

```php
public function ensureConnected(): void
```

`sendMessage()`, `readMessage()` and `readLoop()` call it before using the
socket. With no handler it does nothing, preserving the previous behaviour;
with a handler it runs once. Only an already-detected loss triggers a redial:
a peer that closed the socket without this process noticing still reports
`isConnected()` as `true`, so the operation that discovers the loss fails and
the following one reconnects. A server-initiated `Close` is not recovered.

**Throws:** `ConnectionException` when a redial is attempted and cannot be
completed.

### resetServerClose()

Forgets the close code and reason of a socket the application never used.

```php
public function resetServerClose(): void
```

A `Close` frame received on a socket opened by an automatic recovery attempt
describes that throwaway attempt, not the session the application was using.
The attempt is retried or abandoned; on the give-up path `Connection`
calls this method, so the #941 rule ("a server-initiated Close is final") no
longer blocks later redials and the next failure is not reported as a
deliberate server close. The method is internal to the automatic reconnect and
is not meant for application code.

### setReadDeadline()

Sets an absolute time limit for all reads; `null` removes it.

```php
public function setReadDeadline(?float $deadline): void
```

This method is `@internal`: `Connection` calls it during an automatic reconnect, so
a peer that sends a handshake reply slowly cannot hold the recovery past
`maxElapsedSeconds`. While it is set, received bytes do not restart the
`socketTimeout` read deadline (#1000).

## Frame I/O Methods

### sendMessage()

Serializes and sends a request message to the server.

```php
public function sendMessage(object $request, ?float $timeout = null): void
```

**Parameters:**
- `$request` - Request object implementing `ToStreamBufferInterface`
- `$timeout` - Optional timeout in seconds (null = blocking)

**Throws:**
- `ConnectionException` - If socket is not connected or write fails
- `ProtocolException` - If the serialized request exceeds the pre-Open frame size ceiling set with `setPreOpenMaxFrameSize()` (the broker enforces `stream.initial_frame_max` until Open completes); the exception names the offending command
- `TimeoutException` - If write timeout expires

**Example:**
```php
$request = new OpenRequestV1('my-client');
$connection->sendMessage($request, 5.0);
```

### sendFrame()

Sends a raw frame buffer to the server.

```php
public function sendFrame(string $frame, ?float $timeout = null): int
```

**Parameters:**
- `$frame` - Raw frame data (binary string)
- `$timeout` - Optional timeout in seconds

**Returns:** Number of bytes written — always `strlen($frame)` on success

**Throws:**
- `ConnectionException` - If socket is not connected, the write fails, or a partial frame could not be completed (the connection is closed in that case: the broker cannot resynchronise mid-frame)
- `TimeoutException` - If the `$timeout` select expires, or the `$socketTimeout` write deadline expires before *any* byte was written (the frame never started, so it is safe to retry)

The whole frame is written by looping over partial `fwrite()` calls: a
non-blocking stream write may accept fewer bytes than requested under
send-buffer pressure, and a frame left half-written makes the broker read
payload bytes as the next frame length.

### readMessage()

Reads and deserializes a response message from the server.

```php
public function readMessage(float $timeout = 30.0): object
```

**Parameters:**
- `$timeout` - Timeout in seconds (default: 30.0)

**Returns:** Deserialized response object

**Throws:**
- `ConnectionException` - If connection is closed or the negotiated heartbeat detects a silent peer
- `TimeoutException` - If read timeout expires
- `DeserializationException` - If frame parsing fails

**Note:** This method automatically handles server-push frames (heartbeats, publish confirms, etc.) and only returns response frames.

**Example:**
```php
$response = $connection->readMessage(30.0);
// $response is a typed response object (e.g., OpenResponseV1)
```

### readFrame()

Reads a raw frame from the socket.

```php
public function readFrame(float $timeout = 30.0): ?ReadBuffer
```

**Parameters:**
- `$timeout` - Total time budget in seconds (default: 30.0, 0 = non-blocking).
  Each wait is capped at one second so a `stop()` request can be observed promptly
  at the next poll boundary.

**Returns:** `ReadBuffer` with frame data, or `null` if the timeout expires before
  a frame arrives — the socket is then still at a frame boundary, so calling again
  is safe. If `stop()` is requested during the wait, the method also returns `null`
  at the next poll boundary; in that case, `null` means the read was stopped, not
  that its timeout expired.

**Throws:**
- `ConnectionException` - If socket error occurs
- `ConnectionException` - If frame size exceeds `maxFrameSize`
- `ConnectionException` - If the peer stopped mid-frame (the `$socketTimeout` read deadline expired with part of a frame consumed; see [setSocketTimeout()](#setsockettimeout)). The connection is closed: the consumed bytes cannot be pushed back, so a retry would read payload as framing

## Server-Push Registration Methods

Server-push frames are sent asynchronously by the server. Register callbacks to handle them.

### registerPublisher()

Registers callbacks for publish confirmation and error frames.

```php
public function registerPublisher(
    int $publisherId,
    callable $onConfirm,
    callable $onError
): void
```

**Parameters:**
- `$publisherId` - Publisher ID from `DeclarePublisherRequestV1`
- `$onConfirm` - Callback receiving `array<int>` of confirmed publishing IDs
- `$onError` - Callback receiving `array<PublishError>` of failed publishes

**Example:**
```php
$connection->registerPublisher(
    publisherId: 1,
    onConfirm: fn(array $ids) => printf("Confirmed: %s\n", implode(', ', $ids)),
    onError: fn(array $errors) => printf("Errors: %d\n", count($errors))
);
```

**Dropped frames for unregistered publishers (since #522):** a
`PublishConfirm` or `PublishError` whose publisher id was unregistered (for
example the id was released by `Producer::close()`) or was never declared is
**not** dispatched — the `isset()` guard is intentional, so a tombstoned
producer cannot receive a late frame. The frame is not silently discarded any
more: `StreamConnection` logs it at `warning` level with the publisher id and
the frame type (`PublishConfirm`/`PublishError`) plus the affected publishing
ids. A healthy tombstone race and a real dispatch problem can therefore be
told apart from the logs. The guard and the dispatch order are otherwise
unchanged; the frame still counts as dispatched by `readLoop()`.

### registerSubscriber()

Registers a callback for message delivery frames.

```php
public function registerSubscriber(int $subscriptionId, callable $onDeliver): void
```

**Parameters:**
- `$subscriptionId` - Subscription ID from `SubscribeRequestV1`
- `$onDeliver` - Callback receiving `DeliverResponseV1` object

**Example:**
```php
// processMessage() is a placeholder for your application code.
$connection->registerSubscriber(
    subscriptionId: 1,
    onDeliver: fn(DeliverResponseV1 $deliver) => processMessage($deliver)
);
```

### unregisterSubscriber()

Removes a subscriber callback.

```php
public function unregisterSubscriber(int $subscriptionId): void
```

### unregisterPublisher()

Removes a publisher callback.

```php
public function unregisterPublisher(int $publisherId): void
```

### onMetadataUpdate()

Registers a global callback for metadata update frames. It runs after the
per-stream handlers registered with `registerMetadataUpdateHandler()`.

```php
public function onMetadataUpdate(callable $callback): void
```

**Parameters:**
- `$callback` - Receives `MetadataUpdateResponseV1` object

### registerMetadataUpdateHandler()

Registers a handler for `MetadataUpdate` frames concerning one specific stream.
This is how `Producer` and `Consumer` learn that the broker dropped their
publisher/subscription, so they can re-declare or re-subscribe on the next
call; applications normally use the high-level API and never call this.

```php
public function registerMetadataUpdateHandler(string $stream, string $handlerId, callable $handler): void
```

**Parameters:**
- `$stream` - Stream name the handler is interested in
- `$handlerId` - Unique id per registration (e.g. `"publisher-3"`), used to unregister
- `$handler` - Receives `MetadataUpdateResponseV1`

### unregisterMetadataUpdateHandler()

Removes a per-stream handler. `Producer::close()` and `Consumer::close()` do
this for their own registration.

```php
public function unregisterMetadataUpdateHandler(string $stream, string $handlerId): void
```

### onHeartbeat()

Registers a callback for heartbeat frames.

```php
public function onHeartbeat(?callable $callback = null): void
```

**Parameters:**
- `$callback` - Optional callback invoked when heartbeat is received (null to unregister)

**Note:** Heartbeats are automatically echoed back to the server. The callback is for application-level notification only.

### StreamConnection::onConsumerUpdate()

Registers a callback for consumer update query frames.

```php
public function onConsumerUpdate(callable $callback): void
```

**Parameters:**
- `$callback` - Receives `ConsumerUpdateResponseV1`, must return `[int $offsetType, int $offset]`. For the value-less `none`/`first`/`last`/`next` types (0–3), the offset must be `0`.

**Throws:** `InvalidArgumentException` (from the read loop or `readMessage()`) in these cases. Each case sends a `none` reply to the broker before the exception is rethrown:
- the global callback returns anything other than a two-element list of ints. The return value is checked before the reply is built, so a malformed return fails with a clear message instead of a PHP warning and a `TypeError`.
- a per-subscription handler returns a value that is neither an `OffsetSpec` nor `null`
- the offset type is outside 0–5
- a value-less type (`none`, `first`, `last` or `next`, values 0 to 3) has a non-zero offset

## Event Loop Methods

### readLoop()

Runs an event loop processing server-push frames.

```php
public function readLoop(?int $maxFrames = null, ?float $timeout = null): int
```

**Parameters:**
- `$maxFrames` - Maximum frames to process before returning (null = unlimited)
- `$timeout` - Maximum time to run in seconds (null = until `stop()` called)

**Returns:** the number of frames dispatched; `0` means the loop ended on timeout, `stop()` or disconnect.

**Throws:**
- `ConnectionException` if one of these cases occurs:
  - the socket is not connected, or `stream_select()` fails for a reason other than an interruption by a signal
  - signal interruptions outrun the retry bound below
  - a read fails, or the peer closes the connection
  - no inbound data arrives for two heartbeat intervals. The connection then closes.
  - a frame is incomplete and its read times out. The connection then closes.
  - a heartbeat write times out during an incomplete frame. The connection then closes.
  - a frame is larger than the maximum frame size. The connection then closes.
- `DeserializationException` if a frame cannot be deserialized
- `ProtocolException` if a server-push frame has an unexpected version, or a handler or an automatic reconnect fails with a broker error
- `UnexpectedResponseException` if a handler or an automatic reconnect gets a reply of the wrong type
- `InvalidArgumentException` if a registered `ConsumerUpdate` callback or handler returns an invalid reply. The cases are listed under `onConsumerUpdate()`.
- `TimeoutException` if a write cannot start within the socket timeout, or a request of a handler gets no reply

An exception that a callback throws (heartbeat, publish confirm, publish error, deliver or metadata update) reaches the caller of `readLoop()`. An exception that a `ConsumerUpdate` callback or handler throws also reaches the caller, after the loop sends a `none` reply.

A signal delivered while the loop waits (`SIGTERM` from a graceful shutdown, `SIGALRM` from a watchdog, …) interrupts `select(2)` with `EINTR`. The loop retries that wait instead of failing, so a handler that calls `stop()` shuts the loop down cleanly. The retry is bounded: a wait that completes resets the count, and an unbroken run of more than 1,000,000 interruptions raises `ConnectionException`. It takes roughly 16,700 signals per second, sustained for a minute, to reach that bound, so no ordinary watchdog, supervisor or shutdown handler can. Each retry blocks in `select(2)` until the next signal rather than spinning, so the wait costs 0.4% of a core at ~875 signals per second and 2.7% at ~14,900/s, rising to 15.8% at a pegged ~136,000/s storm — which the bound then trips after 7.4s. With `$timeout = null` this bound is the only thing that can end the loop, because the loop has no deadline of its own.

> **Known limitation.** PHP's stream API exposes no error number for `stream_select()`, so the client reads the warning text of each select call. A temporary error handler records that warning and then calls the application's handler. A handler that returns `true` does not stop this capture, so the `EINTR` retry and the warning text in the `ConnectionException` message still work. The `EINTR` check matches the English text `Interrupted system call`. A system that translates the `strerror()` text makes the retry fail, and the client throws `ConnectionException`.

**Example:**
```php
// Process up to 100 frames or for 30 seconds
$connection->readLoop(maxFrames: 100, timeout: 30.0);

// Run until stop() is called
$connection->readLoop();
```

### stop()

Stops the event loop and requests that an in-progress `readFrame()` or
`readMessage()` wait end at the next poll boundary. Since each wait polls at most
once per second, the request is observed within one second. A stopped
`readFrame()` returns `null`; a stopped `readMessage()` throws `TimeoutException`
because it cannot return a frame.

```php
public function stop(): void
```

**Example:**
```php
// Run event loop in background, stop after 5 seconds
async(fn() => $connection->readLoop());
sleep(5);
$connection->stop();
```

## Configuration Methods

### setMaxFrameSize()

Sets the maximum allowed frame size.

```php
public function setMaxFrameSize(int $maxFrameSize): void
```

**Parameters:**
- `$maxFrameSize` - Maximum frame size in bytes (0 = no limit)

**Throws:**
- `InvalidArgumentException` - If size is negative

**Example:**
```php
$connection->setMaxFrameSize(16 * 1024 * 1024); // 16MB limit
```

### getMaxFrameSize()

Returns the current maximum frame size.

```php
public function getMaxFrameSize(): int
```

**Returns:** Maximum frame size in bytes (0 = unlimited)

### setPreOpenMaxFrameSize()

Sets the outgoing frame size ceiling enforced **until `Open` completes** — the
client-side mirror of the broker's `stream.initial_frame_max` (8192 bytes by
default in RabbitMQ 4.3). A request serialized above it is rejected by
`sendMessage()` with a `ProtocolException` naming the command, before anything
is written to the socket.

This setter and `setOutgoingMaxFrameSize()` are independent: the ceiling stays
in force until you end the pre-Open window by calling this method with `0`.
`Connection::create()` does that right after Open completes, once the negotiated
`frame_max` has been applied.

```php
public function setPreOpenMaxFrameSize(int $size): void
```

**Parameters:**
- `$size` - Pre-Open maximum frame size in bytes (0 = no client-side check)

**Throws:**
- `InvalidArgumentException` - If size is negative

### getPreOpenMaxFrameSize()

Returns the current pre-Open outgoing frame size ceiling.

```php
public function getPreOpenMaxFrameSize(): int
```

**Returns:** Pre-Open maximum frame size in bytes (0 = no client-side check).
A bare `StreamConnection` defaults to 0; `Connection::create()` seeds it with
`DEFAULT_INITIAL_FRAME_SIZE` before the first handshake frame.

### setSocketTimeout()

Sets the per-I/O-call timeout enforced by the `stream_select()` deadline, applied immediately when the socket is open.

```php
public function setSocketTimeout(float $socketTimeout): void
```

**Parameters:**
- `$socketTimeout` - Seconds; must be > 0

**Throws:**
- `InvalidArgumentException` - If the value is not positive

**Note:** This is not an operation timeout. It limits a single low-level read or
write (the `stream_select()` deadline in `readBytes()`/`writeAll()`); per-call
timeouts stay the ones the caller passes to `readFrame()`, `readLoop()` and friends.

The rule for a read depends on the heartbeat:

- Heartbeats on (interval > 0): each received byte restarts the deadline.
  `$socketTimeout` limits the silence in the middle of a frame, not the time for
  the whole frame.
- Heartbeats off (interval 0): received bytes do not restart the deadline.
  `$socketTimeout` is the total budget for the read, so it must be longer than the
  time to receive the largest frame.

A per-call timeout is not checked in the middle of a frame. A call that started to
read a slow frame can therefore return after its own timeout. With heartbeats on,
a peer that keeps sending slowly has no total time limit: it can hold the call until
the frame is complete, up to the frame cap (`maxFrameSize`, or `maxDeliverFrameSize`
for Deliver frames). Only silence ends the read. The handshake of an automatic
reconnect is the exception: `maxElapsedSeconds` limits its reads in total.

On a TLS connection only decrypted bytes restart the deadline. The bytes of an
incomplete TLS record (up to 16 KiB) do not.

### getSocketTimeout()

```php
public function getSocketTimeout(): float
```

**Returns:** The current socket timeout in seconds

## Constants

### DEFAULT_MAX_FRAME_SIZE

Default maximum frame size: 8MB (8 * 1024 * 1024 bytes)

```php
public const DEFAULT_MAX_FRAME_SIZE = 8 * 1024 * 1024;
```

### DEFAULT_SOCKET_TIMEOUT

Default per-I/O-call timeout (the `stream_select()` deadline): 30 seconds.

```php
public const DEFAULT_SOCKET_TIMEOUT = 30.0;
```

### SERVER_PUSH_KEYS

Array of server-push frame command keys that are handled automatically:

| Key | Command | Description |
|-----|---------|-------------|
| `0x0003` | PublishConfirm | Async publish confirmation |
| `0x0004` | PublishError | Async publish error |
| `0x0008` | Deliver | Message delivery to consumer |
| `0x0010` | MetadataUpdate | Stream topology changed |
| `0x0016` | Close | Server-initiated close |
| `0x0017` | Heartbeat | Keepalive heartbeat |
| `0x001a` | ConsumerUpdate | Server asks for offset |

## Error Handling

### ConnectionException

Thrown for socket-level errors:
- Connection refused
- Socket read/write failures
- Frame size exceeded
- A frame that could not be finished in either direction (peer stopped mid-frame, or a partial write could not be completed) — the connection is closed, because framing can no longer be trusted

### TimeoutException

Thrown when I/O operations exceed the specified timeout.

### DeserializationException

Thrown when frame parsing fails.

## Examples

### Basic Connection

`connect()` opens only the TCP (or TLS) connection. The broker accepts `OpenRequestV1` after the full handshake. `Connection::create()` does these steps for you.

```php
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Request\OpenRequestV1;
use CrazyGoat\RabbitStream\Request\PeerPropertiesRequestV1;
use CrazyGoat\RabbitStream\Request\SaslAuthenticateRequestV1;
use CrazyGoat\RabbitStream\Request\SaslHandshakeRequestV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Response\TuneResponseV1;

$connection = new StreamConnection('localhost', 5552);
$connection->connect();

// 1. Peer properties
$connection->sendMessage(new PeerPropertiesRequestV1());
$connection->readMessage(5.0);

// 2. SASL handshake: the broker lists its mechanisms
$connection->sendMessage(new SaslHandshakeRequestV1());
$connection->readMessage(5.0);

// 3. SASL authenticate
$connection->sendMessage(new SaslAuthenticateRequestV1('PLAIN', 'guest', 'guest'));
$connection->readMessage(5.0);

// 4. Tune: the broker sends its limits, and the client answers
$tune = $connection->readMessage(5.0);
if (!$tune instanceof TuneRequestV1) {
    throw new \RuntimeException('Expected a Tune frame, got ' . $tune::class);
}
$connection->setHeartbeatInterval($tune->getHeartbeat());
$connection->sendMessage(new TuneResponseV1($tune->getFrameMax(), $tune->getHeartbeat()));

// 5. Open the virtual host
$connection->sendMessage(new OpenRequestV1('/'));
$connection->readMessage(5.0);
```

See [Connection Lifecycle](../guide/connection-lifecycle.md#connection-handshake-sequence) for each step.

### Publishing with Confirmations

```php
use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\PublishRequestV1;
use CrazyGoat\RabbitStream\VO\PublishedMessage;

// $connection is the StreamConnection from the previous example, after the handshake.
// The stream 'my-stream' must exist before DeclarePublisher (see createStream()).
// Register publisher with callbacks
$connection->registerPublisher(
    publisherId: 1,
    onConfirm: function (array $ids) {
        echo "Confirmed messages: " . implode(', ', $ids) . "\n";
    },
    onError: function (array $errors) {
        foreach ($errors as $error) {
            echo "Publish error: {$error->getCode()}\n";
        }
    }
);

// Declare publisher
$connection->sendMessage(new DeclarePublisherRequestV1(1, null, 'my-stream'));
$connection->readMessage(5.0);

// Publish messages: each PublishedMessage has a publishing ID and a body
$connection->sendMessage(new PublishRequestV1(1, new PublishedMessage(1, 'hello')));

// Process confirmations
$connection->readLoop(maxFrames: 1, timeout: 5.0);
```

### Consuming Messages

```php
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\DeliverResponseV1;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

// Register subscriber
$connection->registerSubscriber(
    subscriptionId: 1,
    onDeliver: function (DeliverResponseV1 $deliver) {
        // A Deliver frame carries a raw Osiris chunk, not decoded messages.
        [$chunk, $offset, $length] = $deliver->getChunkView();
        foreach (OsirisChunkParser::parseMessages($chunk, offset: $offset, length: $length) as $message) {
            echo "Received: " . $message->getBody() . "\n";
        }
    }
);

// Subscribe to stream
$connection->sendMessage(new SubscribeRequestV1(
    subscriptionId: 1,
    stream: 'my-stream',
    offsetSpec: OffsetSpec::next(),
    credit: 10
));
$connection->readMessage(5.0);

// Run event loop to receive messages
$connection->readLoop(timeout: 60.0);
```

### Handling Metadata Updates

```php
$connection->onMetadataUpdate(function (MetadataUpdateResponseV1 $update) {
    echo "Stream updated: " . $update->getStream() . "\n";
    echo "Update code: " . $update->getCode() . "\n";
});

// Run event loop to receive updates
$connection->readLoop();
```

### Connection with Custom Logger

```php
use CrazyGoat\RabbitStream\StreamConnection;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

class DebugLogger extends AbstractLogger
{
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($level === LogLevel::DEBUG) {
            echo "[DEBUG] $message\n";
        }
    }
}

$connection = new StreamConnection(
    host: 'localhost',
    port: 5552,
    logger: new DebugLogger()
);
```

### Non-blocking Operations

```php
// Non-blocking frame read
$frame = $connection->readFrame(timeout: 0.0);
if ($frame !== null) {
    // Process frame
}

// Non-blocking message send
$connection->sendMessage($request, timeout: 0.0);
```


## Additional Public Methods

### setHeartbeatInterval()

Set the negotiated heartbeat interval in seconds; zero disables heartbeat sending and missed-heartbeat detection.

```php
public function setHeartbeatInterval(int $seconds): void
```

### getHeartbeatInterval()

Return the negotiated heartbeat interval in seconds.

```php
public function getHeartbeatInterval(): int
```

### setMaxDeliverFrameSize()

Set the incoming Deliver-frame byte limit; zero means unlimited.

```php
public function setMaxDeliverFrameSize(int $maxDeliverFrameSize): void
```

### getMaxDeliverFrameSize()

Return the incoming Deliver-frame byte limit; zero means unlimited.

```php
public function getMaxDeliverFrameSize(): int
```

### setOutgoingMaxFrameSize()

Set the maximum outgoing frame size in bytes; zero means unlimited. Oversized frames are rejected before writing.

```php
public function setOutgoingMaxFrameSize(int $outgoingMaxFrameSize): void
```

### getOutgoingMaxFrameSize()

Return the maximum outgoing frame size in bytes; zero means unlimited.

```php
public function getOutgoingMaxFrameSize(): int
```

### setCommandVersions()

Store the broker-reported per-command version ranges, keyed by protocol command key.

```php
/** @param array<int, CommandVersion> $commandVersions */
public function setCommandVersions(array $commandVersions): void
```

### getCommandVersions()

Return the broker-reported per-command version ranges, keyed by protocol command key.

```php
/** @return array<int, CommandVersion> */
public function getCommandVersions(): array
```

### supportsCommandVersion()

Check whether the broker supports a command version. Version 1 is assumed when the command was not negotiated.

```php
public function supportsCommandVersion(KeyEnum $key, int $version): bool
```

### registerCreditErrorHandler()

Register a handler for a rejected Credit request on a subscription.

A handler that returns `false` ignores the response as stale. The library then logs it at debug level instead of warning level. Any other return value means the error was recorded and is logged as a warning.

If no handler is registered for the subscription, a credit error is logged at debug level only, so a logger at warning level does not show it. Register a handler to observe credit errors.

```php
public function registerCreditErrorHandler(int $subscriptionId, callable $handler): void
```

### registerConsumerUpdateHandler()

Register a per-subscription handler for ConsumerUpdate queries. A handler returning `null` replies with the `none` offset type.

```php
public function registerConsumerUpdateHandler(int $subscriptionId, callable $handler): void
```

### unregisterConsumerUpdateHandler()

Remove the registered per-subscription ConsumerUpdate handler.

```php
public function unregisterConsumerUpdateHandler(int $subscriptionId): void
```

### setConnectionLostObserver()

Register (or clear) a connection-lost observer (#1156 metrics).

```php
public function setConnectionLostObserver(?callable $observer): void
```

It runs once when an established connection fails, never for `close()`, after the
per-id handlers below. It receives the cause of the failure. Unlike those handlers,
it survives losses, runs even when no handler is registered, and its exceptions are
logged and never propagated.

### isLossUnreported()

Internal. `true` while the per-id handlers of a failed connection run, so the
observer has not been told about the failure yet.

```php
public function isLossUnreported(): bool
```

### closeAsFailed()

Internal. Closes the socket because an established connection failed: unlike `close()`,
the connection-lost observer gets the reason. `Connection` calls it when a credential
renewal fails. A throwing connection-lost handler is logged and does not propagate.

```php
public function closeAsFailed(string $reason): void
```

### wasThrownByHandler()

Internal. `true` when the latest exception that left a server-push handler is
`$exception`. `Connection` uses it to tell such an exception from a transport failure.

```php
public function wasThrownByHandler(Throwable $exception): bool
```

### isReplyTimeout()

```php
public function isReplyTimeout(Throwable $exception): bool
```

Internal. The consumer re-subscribe uses it to tell a request without a reply from
a write that could not start.

Not part of the public API; do not call it from application code.

### registerConnectionLostHandler()

Register a handler called with the reason when the connection can no longer carry frames.

```php
public function registerConnectionLostHandler(int $handlerId, callable $handler): void
```

A handler that throws does not stop the others. When the application calls
`close()`, the first handler exception is rethrown. When the library detects a
transport failure itself, it logs that exception at error level and keeps it as
the `previous` exception of the `ConnectionException` it raises, so
`catch (ConnectionException)` reconnect logic still runs (#979).

### unregisterConnectionLostHandler()

Remove a registered connection-loss handler.

```php
public function unregisterConnectionLostHandler(int $handlerId): void
```

### request()

Send a correlated request and return its matching response; responses for other in-flight requests are parked for their matching calls.

```php
public function request(object $request, float $timeout = 30.0): object
```

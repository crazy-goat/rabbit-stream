# Connection API Reference

Complete API reference for the `CrazyGoat\RabbitStream\Client\Connection` class.

## Class Overview

```php
namespace CrazyGoat\RabbitStream\Client;

class Connection
{
    // Static factory method
    public static function create(
        string $host = '127.0.0.1',
        int $port = 5552,
        string $user = 'guest',
        string $password = 'guest',
        string $vhost = '/',
        ?BinarySerializerInterface $serializer = null,
        ?LoggerInterface $logger = null,
        ?int $requestedFrameMax = null,
        ?int $requestedHeartbeat = null,
        ?int $maxDeliverFrameSize = null,
        ?StreamConnection $streamConnection = null,
        ?float $socketTimeout = null,
        ?TlsConfig $tls = null,
        ?int $initialFrameMax = null,
        ?AddressResolverInterface $addressResolver = null,
        ?ReconnectSettings $reconnect = null,
        ?SaslMechanismEnum $saslMechanism = null,
        int $maxPublishers = self::MAX_CONCURRENT_PUBLISHERS,
        int $maxSubscribers = self::MAX_CONCURRENT_SUBSCRIPTIONS,
        ?string $connectionName = null,
        ?callable $credentialsProvider = null,
    ): self;
    
    // Stream management
    public function createStream(string $name, array $arguments = []): void;
    public function deleteStream(string $name): void;
    public function streamExists(string $name): bool;
    public function streamStatus(string $stream): ResponseCodeEnum;
    public function getStreamStats(string $name): array;
    public function getMetadata(array $streams): MetadataResponseV1;
    
    // Offset management
    public function queryOffset(string $reference, string $stream): ?int;
    public function resolveOffsetSpec(string $stream, OffsetSpec $offsetSpec, array $properties = []): int;
    public function storeOffset(string $reference, string $stream, int $offset): void;
    
    // Super streams
    public function createSuperStream(
        string $name,
        array $partitions = [],
        array $bindingKeys = [],
        array $arguments = []
    ): void;
    public function deleteSuperStream(string $name): void;
    public function route(string $routingKey, string $superStream): array;
    public function partitions(string $superStream): array;
    
    // Factory methods
    public function createProducer(
        string $stream,
        ?string $name = null,
        ?callable $onConfirm = null,
        int $maxPendingConfirms = Producer::DEFAULT_MAX_PENDING_CONFIRMS,
        float $redeclareTimeout = Producer::DEFAULT_REDECLARE_TIMEOUT,
        float $closeConfirmDrainTimeout = Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT,
        ?int $batchSize = null,
        ?float $lingerSeconds = null,
        int $maxUncompressedBatchSize = Producer::DEFAULT_MAX_UNCOMPRESSED_BATCH_SIZE,
    ): ProducerInterface;
    
    public function createConsumer(
        string $stream,
        OffsetSpec $offset,
        ?string $name = null,
        int $autoCommit = 0,
        int $initialCredit = 10,
        array $filterValues = [],
        bool $matchUnfiltered = false,
        bool $singleActiveConsumer = false,
        ?string $superStream = null,
        int $creditWindowBytes = Consumer::DEFAULT_CREDIT_WINDOW_BYTES,
        int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH,
        bool $verifyCrc = true,
        int $maxBufferSize = 1000,
        ?callable $postFilter = null,
        ?float $autoCommitIntervalSeconds = null,
        int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
    ): ConsumerInterface;
    
    public function createSuperStreamProducer(
        string $superStream,
        ?RoutingStrategy $strategy = null,
        ?string $name = null,
        ?callable $onConfirm = null,
        int $maxPendingConfirms = Producer::DEFAULT_MAX_PENDING_CONFIRMS,
        float $redeclareTimeout = Producer::DEFAULT_REDECLARE_TIMEOUT,
        float $closeConfirmDrainTimeout = Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT,
        int $maxUncompressedBatchSize = Producer::DEFAULT_MAX_UNCOMPRESSED_BATCH_SIZE,
    ): SuperStreamProducerInterface;
    
    public function createSuperStreamConsumer(
        string $superStream,
        OffsetSpec $offset,
        ?string $name = null,
        int $autoCommit = 0,
        int $initialCredit = 10,
        bool $singleActiveConsumer = false,
        int $creditWindowBytes = Consumer::DEFAULT_CREDIT_WINDOW_BYTES,
        int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH,
        bool $verifyCrc = true,
        int $maxBufferSize = 1000,
        ?callable $postFilter = null,
        ?float $autoCommitIntervalSeconds = null,
        int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
    ): SuperStreamConsumerInterface;
    
    // Lifecycle
    public function readLoop(?int $maxFrames = null, ?float $timeout = null): int;
    public function isConnected(): bool;
    public function close(): void;
    
    // Protocol capabilities
    public function supportsCommandVersion(KeyEnum $key, int $version): bool;
    public function getSupportedCommandVersions(): array;
    public function getAdvertisedHost(): ?string;
    public function getAdvertisedPort(): ?int;
}
```

## Connection::create()

Static factory method to create and establish a connection to RabbitMQ Streams.

```php
public static function create(
    string $host = '127.0.0.1',
    int $port = 5552,
    string $user = 'guest',
    string $password = 'guest',
    string $vhost = '/',
    ?BinarySerializerInterface $serializer = null,
    ?LoggerInterface $logger = null,
    ?int $requestedFrameMax = null,
    ?int $requestedHeartbeat = null,
    ?int $maxDeliverFrameSize = null,
    ?StreamConnection $streamConnection = null,
    ?float $socketTimeout = null,
    ?TlsConfig $tls = null,
    ?int $initialFrameMax = null,
    ?AddressResolverInterface $addressResolver = null,
    ?ReconnectSettings $reconnect = null,
    ?SaslMechanismEnum $saslMechanism = null,
    int $maxPublishers = self::MAX_CONCURRENT_PUBLISHERS,
    int $maxSubscribers = self::MAX_CONCURRENT_SUBSCRIPTIONS,
    ?string $connectionName = null,
    ?callable $credentialsProvider = null,
): self
```

### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$host` | `string` | No | RabbitMQ server hostname or IP; an IPv6 address may be given with or without brackets. Default: `127.0.0.1` |
| `$port` | `int` | No | RabbitMQ Streams port. Default: `5552` |
| `$user` | `string` | No | Username for authentication. Default: `guest` |
| `$password` | `string` | No | Password for authentication. Default: `guest` |
| `$vhost` | `string` | No | Virtual host. Default: `/` |
| `$serializer` | `?BinarySerializerInterface` | No | Custom binary serializer. Default: `PhpBinarySerializer` |
| `$logger` | `?LoggerInterface` | No | PSR-3 logger for debugging. Default: `NullLogger` |
| `$requestedFrameMax` | `?int` | No | Requested control-frame max in bytes. `null` (default) accepts the server value but never raises the effective cap above `StreamConnection::DEFAULT_MAX_FRAME_SIZE`; `0` expresses no client preference, so the server value is used without that safety cap; a non-zero value is a deliberate raise or lower — see [negotiation caveat](#frame_max-negotiation-only-lowers-the-default) below |
| `$requestedHeartbeat` | `?int` | No | Requested heartbeat interval in seconds. `null` (default) accepts the server value; `0` expresses no client preference, so the server value is used as well |
| `$maxDeliverFrameSize` | `?int` | No | Max size in bytes for incoming **Deliver** frames (key `0x0008`), which the broker does not bound by the negotiated `frame_max` — see [Deliver frames need their own cap](#deliver-frames-need-their-own-cap) below. Default: `null` (`StreamConnection::DEFAULT_MAX_DELIVER_FRAME_SIZE`, 64MB) |
| `$streamConnection` | `?StreamConnection` | No | Pre-connected stream connection to reuse (advanced use, principally a test injection seam). Default: `null`. When supplied it is not connected here, but the returned `Connection` still closes it in `close()`. |
| `$socketTimeout` | `?float` | No | Per-I/O-call timeout in seconds, enforced by a non-blocking `stream_select()` deadline — bounds a single read or write so a stalled peer cannot hang the client. With heartbeats on, each received byte restarts the read deadline, so a peer that keeps sending slowly has no total time limit up to the frame cap; see [setSocketTimeout()](stream-connection.md#setsockettimeout). Must be > 0. Not used to build a connection when `$streamConnection` is supplied (configure the injected connection instead), but still validated. Default: `null` (`StreamConnection::DEFAULT_SOCKET_TIMEOUT`, 30 s) |
| `$tls` | `?TlsConfig` | No | TLS transport options (`CrazyGoat\RabbitStream\VO\TlsConfig`); passing one selects the encrypted `ssl://` transport (RabbitMQ stream TLS listener) instead of plaintext `tcp://`, with peer and hostname verification on by default. Ignored when `$streamConnection` is supplied (configure it there). The passphrase is private: read it with `TlsConfig::getPassphrase()`, not `$tls->passphrase` (changed in #948). Default: `null`. Inside the config, `peerName` is the SNI option: one field sets both the TLS SNI host name and the certificate-check name (#936); there is no separate SNI setting. An IP-literal peer name is verified against but never sent as SNI, while a host name sent as `peerName` is sent as SNI even when the connection dials an IP (#1127). |
| `$initialFrameMax` | `?int` | No | Maximum frame size in bytes the client allows on frames it sends **before `Open` completes**. Mirrors the broker's `stream.initial_frame_max` (RabbitMQ 4.3 caps incoming frames at 8192 bytes until Open, regardless of the value later negotiated at Tune). Default: `null`, which applies `StreamConnection::DEFAULT_INITIAL_FRAME_SIZE` (8192). The value is applied to the connection — including a supplied `$streamConnection` — and overrides any pre-Open cap already set on it. Pass `initialFrameMax` to choose a different value, or `0` to disable the client-side pre-Open check. |
| `$addressResolver` | `?AddressResolverInterface` | No | Maps the address the caller names to the address this connection dials — see [Address resolver](#address-resolver). Called once, before the socket opens; `null` (default) dials `$host:$port` unchanged. Ignored when `$streamConnection` is supplied (that connection owns its address). The resolver runs with `$host` and `$port` and returns `[$dialHost, $dialPort]`. |
| `$saslMechanism` | `?SaslMechanismEnum` | No | SASL mechanism to authenticate with. `null` (default) keeps `SaslMechanismEnum::PLAIN` with `$user`/`$password`. `SaslMechanismEnum::EXTERNAL` and `SaslMechanismEnum::ANONYMOUS` send an empty SASL response (the broker derives the EXTERNAL user from the TLS client certificate, or logs ANONYMOUS in as its anonymous user), so `$user`/`$password` are ignored; selecting it without a `TlsConfig` (when this call dials itself) throws `InvalidArgumentException` before the socket opens. See [Security and TLS](../guide/security-and-tls.md#authentication). |
| `$maxPublishers` | `int` | No | Maximum simultaneous live publishers on this connection, between 1 and `Connection::MAX_CONCURRENT_PUBLISHERS` (256, the default). Creating a publisher beyond the cap throws `InvalidArgumentException` before any frame is sent; super-stream partition producers count as they open lazily. See [Publisher and subscription ids are a per-connection resource](#publisher-and-subscription-ids-are-a-per-connection-resource) (#1160). |
| `$maxSubscribers` | `int` | No | Maximum simultaneous live consumers on this connection, between 1 and `Connection::MAX_CONCURRENT_SUBSCRIPTIONS` (256, the default); same failure mode as `$maxPublishers`. A super-stream consumer is checked for its whole partition set before any partition subscribes. |
| `$connectionName` | `?string` | No | Optional connection name sent as the `connection_name` peer property, visible in the management UI connection details. `null` (default) or empty sends nothing (#1162). |
| `$credentialsProvider` | `?callable(): string` | No | Returns the password (for OAuth 2, the token). Called by `create()` and by each reconnect attempt. Replaces `$password`; passing both, or using it with `EXTERNAL`/`ANONYMOUS`, throws `InvalidArgumentException`. See [Credentials provider](../guide/security-and-tls.md#credentials-provider). |
| `$reconnect` | `?ReconnectSettings` | No | Opt-in automatic reconnect — see [Automatic reconnect](#automatic-reconnect). `null` (default) leaves the previous behaviour unchanged: a lost socket is never reopened by the library. A `CrazyGoat\RabbitStream\VO\ReconnectSettings` enables it and bounds the recovery (attempts, wall-clock budget, back-off). |

### Return Value

`Connection` - A fully established and authenticated connection

### Exceptions

- `InvalidArgumentException` - If `requestedFrameMax`, `requestedHeartbeat`, `maxDeliverFrameSize`, or `initialFrameMax` is negative, if `socketTimeout` is not positive, or if the address resolver returns something other than a non-empty host and a port between 1 and 65535. This is `CrazyGoat\RabbitStream\Exception\InvalidArgumentException`, which implements `RabbitStreamExceptionInterface` while still extending the native `\InvalidArgumentException`
- `ProtocolException` - If a request sent before `Open` completes serializes to a payload larger than `initialFrameMax` (the broker enforces `stream.initial_frame_max` until then); the exception names the offending command
- `AuthenticationException` - If the server does not offer the selected SASL mechanism (PLAIN by default). Invalid credentials are not reported as this type: the non-OK `SaslAuthenticate` response code is asserted during deserialization and raises a `ProtocolException` (of which `AuthenticationException` is a subclass)
- `UnexpectedResponseException` - If the server returns an unexpected response during handshake
- `DeserializationException` - If a handshake response frame cannot be deserialized
- `TimeoutException` - If a handshake write does not complete within `$socketTimeout`, or a handshake response does not arrive within the read timeout (30 s)
- `ConnectionException` - If the TCP connection cannot be established, or a read or write fails during the handshake

### Address resolver

`Connection::create(addressResolver: ...)` accepts an
`CrazyGoat\RabbitStream\Contract\AddressResolverInterface`. The resolver maps
the address the caller names to the address this connection dials. It runs
exactly once, before the socket opens, with the `$host` and `$port` arguments of
`create()`, and returns the host and port to dial instead:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Contract\AddressResolverInterface;

$resolver = new class implements AddressResolverInterface {
    public function resolve(string $host, int $port): array
    {
        // Connect to node 2 instead of the load balancer that the caller names.
        return $host === 'streams.example.com' ? ['10.0.1.12', 5552] : [$host, $port];
    }
};

$connection = Connection::create(
    host: 'streams.example.com',
    port: 5552,
    addressResolver: $resolver,
);
```

- **Default:** `null`, which dials `$host:$port` unchanged. An application that
  passes no resolver keeps today's behaviour.
- **Once:** the resolver runs for the initial connection only. Nothing in the
  library follows a broker redirect at runtime, so the connection dials one
  address.
- **Validation:** a result that is not a list of a non-empty host and a port
  between 1 and 65535 raises `InvalidArgumentException` before the socket opens,
  so the resolver — not `stream_socket_client()` — is named as the source of the
  problem.
- **Exceptions:** an exception thrown by `resolve()` is not caught or wrapped.
  It propagates to the caller unchanged, and the socket is not opened, because
  the resolver runs before the `StreamConnection` is built and connected. The
  library's own `InvalidArgumentException` is the only exception it raises for a
  resolver result.
- **Logging:** when the resolver changes the address, `create()` writes one
  `debug` record with the named and the dialed address. `NullLogger` (the
  default) discards it.
- **TLS:** the resolver changes the address that is dialed, not the name the
  certificate must be issued for. When it changes the host and `TlsConfig` does
  not set `peerName`, the caller's host stays the TLS peer name (and the SNI
  value), so a certificate issued for the name the caller used still verifies; an
  IP-literal peer name is never sent as SNI (RFC 6066), verification still uses it.
  An explicit `TlsConfig::peerName` always wins (the library applies that change with `TlsConfig::withPeerName()`; callers can do the same). See
  [Security and TLS](../guide/security-and-tls.md).
- **Advertised address:** after the handshake, `getAdvertisedHost()` and
  `getAdvertisedPort()` return the address the broker advertises. To connect
  there, map the caller's address with a resolver — the client does not follow
  it on its own.

This address resolver is not the super-stream partition resolver. The partition
resolver ([RoutingStrategy](super-stream-producer.md#routing-strategies),
`HashRoutingStrategy`, `KeyRoutingStrategy`) decides which partition of a super
stream a message is published to. The address resolver decides which broker
address the initial socket connects to.

### Automatic reconnect

`Connection::create(reconnect: new ReconnectSettings(...))` opts in to automatic
recovery after a socket loss. The default, `null`, is the previous behaviour: a
lost socket surfaces as `ConnectionException` and the application creates a new
connection. The full story is in the
[Reconnect guide](../guide/reconnect.md#automatic-reconnect-opt-in); the rules
in one place:

- **What is replayed:** the same host, port and TLS options are dialled, and the
  whole handshake runs again — `PeerProperties`, SASL with the selected mechanism, `Tune`, `Open`
  and the optional `ExchangeCommandVersions` — so authentication, frame caps,
  heartbeat and command versions match the first connection.
- **Producers:** every producer is marked stale. The next `send()`,
  `sendBatch()`, `sendBatchCompressed()` or `sendWithFilter()` re-runs `DeclarePublisher` with the same
  name, so a named producer continues above its stored sequence.
- **Consumers:** every subscription is marked lost. The next `read()` or
  `readOne()` re-subscribes from the last processed offset. A `read()` that
  discovers the loss retries the wait on the new socket within its own timeout,
  so a consumer loop keeps working without a new `Consumer` object.
- **In-flight publishes:** they were sent on the lost socket and are never
  resent. Each is reported once through `onConfirm` with
  `Producer::CONNECTION_LOST_ERROR_CODE`. A publish made after the recovery is a
  new publishing id; whether a lost one reached the broker is unknown, so the
  application decides.
- **Lazy, not transparent:** only the consumer read path retries inside the
  failing call. For a producer, the call that discovers the loss throws
  `ConnectionException`; the next call reconnects. This is deliberate — an
  automatic resend of a publish whose outcome is unknown would duplicate
  messages for an anonymous producer.
- **Attempts that end in a Close:** a server `Close` received on a socket the
  recovery opened belongs to that attempt, not to the application's session. It
  is retried like any other transport failure; if the attempt is abandoned, its
  close code is forgotten, so a later operation may dial again and does not
  report the throwaway attempt's close as if the application's session had been
  closed.
- **Bounds:** `ReconnectSettings` limits the attempts, the wall-clock budget
  and the exponential back-off (see [ReconnectSettings](value-objects.md#reconnectsettings)).
  The budget also caps the dial and every handshake read of an attempt, so a
  broker that accepts TCP and then stops answering cannot hold the recovery far
  past it. It is separate from the caller's read timeout, so a recovery can
  outlast that timeout when the budget is larger. There is no unbounded default.
  When the limits are exhausted the call throws `ConnectionException` with the
  last failure as `getPrevious()`.
- **Not recovered:** a server-initiated `Close` on the application's own socket
  is final; its code and reason stay readable on the exception, and the next
  call reports the close instead of redialling. `close()` also ends recovery
  for good and drops the handler, so neither the release requests of its
  producers/consumers nor the Close exchange can redial.
- **Super streams:** partition producers and consumers share the connection, so
  they recover through the same path; a topology change during an outage is
  still reconciled by the next `MetadataUpdate`.

### Deliver frames need their own cap

The broker does not enforce the negotiated `frame_max` on Deliver frames: a
stream chunk is sent whole, however big it grew due to server-side
coalescing (e.g. a fast producer publishing several batches without calling
`waitForConfirms()` between them). `StreamConnection` therefore caps Deliver
frames with a separate, larger limit (`maxDeliverFrameSize`, default 64MB)
instead of the same limit used for every other incoming frame
(`StreamConnection::setMaxFrameSize()` / `DEFAULT_MAX_FRAME_SIZE`, 8MB). See
[Performance Tuning → Frame Size Limits](../advanced/performance-tuning.md#frame-size-limits)
for the full write-up and a reproduction of the underlying broker behavior.

### `frame_max` negotiation only lowers the default

If you don't pass `requestedFrameMax`, a broker advertising a huge `frame_max`
during Tune (including `0xFFFFFFFF`) cannot raise the effective control-frame
cap above `StreamConnection::DEFAULT_MAX_FRAME_SIZE` — the negotiated value is
only ever used to *lower* it. Pass `requestedFrameMax` explicitly to raise (or
lower) the cap deliberately.

### Outgoing frames over the limit fail fast

Two distinct windows apply, with two distinct exceptions:

- **Before `Open` completes**, the broker enforces its own low
  `stream.initial_frame_max` (8192 bytes by default) on every incoming frame,
  regardless of the value negotiated at Tune. A request that serializes above
  the client-side `initialFrameMax` is rejected before anything is written,
  raising `CrazyGoat\RabbitStream\Exception\ProtocolException` naming the
  command (e.g. `SaslAuthenticateRequestV1`), instead of letting the broker
  drop the connection with an opaque "Frame too large".
- **After `Open` completes**, frames are bound by the negotiated `frame_max`.
  An oversized frame is rejected before anything is written, raising
  `CrazyGoat\RabbitStream\Exception\InvalidArgumentException` with the frame
  size and the limit in the message.

In both cases the connection stays connected and usable. Previously the
oversized frame was written, the broker closed the connection, and the failure
surfaced later as an unrelated-looking "Cannot read: socket is not connected".

### Connection Handshake Flow

When `create()` is called, it performs the following protocol handshake:

1. **PeerProperties** - Exchange client/server capabilities
2. **SaslHandshake** - Negotiate authentication mechanism (the selected one must be offered)
3. **SaslAuthenticate** - Authenticate (PLAIN: username/password; EXTERNAL: empty response, user derived from the client certificate)
4. **Tune** - Negotiate frame max and heartbeat settings
5. **Open** - Open the virtual host
6. **ExchangeCommandVersions** - Negotiate per-command versions (best effort; see below)

### Version negotiation

After `Open`, `create()` sends `ExchangeCommandVersions` (`0x001b`) advertising
the per-command versions this client implements, and stores the broker's reply
for the lifetime of the connection. Only commands with more than one version are
advertised — today only Publish (v1–v2) — because a single-version command is
already covered by the v1 baseline, and RabbitMQ terminates the stream connection
process when an advertised command key is one its release does not define.

The step is **best effort**: on a broker that does not implement the command
(RabbitMQ < 3.11, where it is skipped entirely), does not answer within 5
seconds, or rejects it, the connection stays on the v1 baseline and `create()`
succeeds. Check the result with:

```php
use CrazyGoat\RabbitStream\Enum\KeyEnum;

// True only when the broker's reported range includes the version.
$connection->supportsCommandVersion(KeyEnum::PUBLISH, 2);

// The raw broker ranges, keyed by protocol command key (empty on fallback).
$ranges = $connection->getSupportedCommandVersions();
```

`Producer::sendWithFilter()` uses this automatically: a non-null filter value
requires Publish v2 and throws a `ProtocolException` when the broker did not
negotiate it, while a null filter value (and every broker without v2) publishes
with the plain v1 frame.

### Examples

**Basic connection:**
```php
use CrazyGoat\RabbitStream\Client\Connection;

$connection = Connection::create(
    host: 'localhost',
    port: 5552,
    user: 'guest',
    password: 'guest'
);
```

**Connection with an explicit serializer:**
```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;

$connection = Connection::create(
    host: 'rabbitmq.example.com',
    serializer: new PhpBinarySerializer()
);
```

**Connection with PSR-3 logger** (install Monolog first with `composer require monolog/monolog`; the library requires only `psr/log`):
```php
use CrazyGoat\RabbitStream\Client\Connection;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

$logger = new Logger('rabbitmq');
$logger->pushHandler(new StreamHandler('php://stderr'));

$connection = Connection::create(
    host: 'localhost',
    logger: $logger
);
```

**Connection with custom frame size and heartbeat:**
```php
use CrazyGoat\RabbitStream\Client\Connection;

$connection = Connection::create(
    host: 'localhost',
    requestedFrameMax: 1048576,  // 1MB
    requestedHeartbeat: 30         // 30 seconds
);
```

**Connection with a raised Deliver frame cap:**
```php
use CrazyGoat\RabbitStream\Client\Connection;

// Only needed if you expect broker-coalesced chunks bigger than the 64MB
// default (see "Deliver frames need their own cap" above).
$connection = Connection::create(
    host: 'localhost',
    maxDeliverFrameSize: 128 * 1024 * 1024,
);
```

---

## Stream Management Methods

### createStream()

Create a new stream with optional arguments.

```php
/**
 * @param array<string, string> $arguments
 */
public function createStream(string $name, array $arguments = []): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$name` | `string` | Yes | Name of the stream to create |
| `$arguments` | `array<string, string>` | No | Stream configuration arguments (e.g., `max-length-bytes`, `max-age`) |

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If the broker returns a non-OK response code (for example when the stream already exists), or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
// Create a simple stream
$connection->createStream('my-stream');

// Create a stream with retention policy
$connection->createStream('events', [
    'max-length-bytes' => '1073741824',  // 1GB max size
    'max-age' => '7D',                   // 7 days retention
]);
```

---

### deleteStream()

Delete an existing stream.

```php
public function deleteStream(string $name): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$name` | `string` | Yes | Name of the stream to delete |

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If the broker returns a non-OK response code (for example when the stream does not exist), or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
$connection->deleteStream('my-stream');
```

---

### streamExists()

Check if the broker reports a stream with the `OK` code.

```php
public function streamExists(string $name): bool
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$name` | `string` | Yes | Name of the stream to check |

#### Return Value

`bool` - `true` only if the broker reports the stream with the `OK` code. `false` does not prove that the stream is missing: it covers every other code, for example `ACCESS_REFUSED` or `STREAM_NOT_AVAILABLE`. It also covers a reply without an entry for the stream. To create a missing stream, use [streamStatus()](#streamstatus).

#### Exceptions

- `ProtocolException` - If the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
if ($connection->streamExists('my-stream')) {
    echo "The stream exists\n";
}
```

---

### streamStatus()

Return the response code that the broker reports for a stream.

```php
public function streamStatus(string $stream): ResponseCodeEnum
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$stream` | `string` | Yes | Name of the stream to check |

#### Return Value

`ResponseCodeEnum` - the per-stream code from the Metadata response. A non-OK code is a normal result, not an exception:

- `OK` - The stream exists. This does not prove that the leader is available: RabbitMQ 4.4.2 also sends `OK` when the node of the leader is down, with the leader reference 65535 in the metadata.
- `STREAM_NOT_EXIST` - The stream does not exist
- `STREAM_NOT_AVAILABLE` - The stream exists but has no leader at the moment. Wait and try again.
- `ACCESS_REFUSED` - The user has no permission for this stream name. The broker sends this code for a missing stream too.
- Any other code - The broker did not say whether the stream exists. Do not create the stream.

#### Exceptions

- `ProtocolException` - If the response has no entry for the stream, carries a code that `ResponseCodeEnum` does not know, or has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

if ($connection->streamStatus('my-stream') === ResponseCodeEnum::STREAM_NOT_EXIST) {
    $connection->createStream('my-stream');
}
```

---

### getStreamStats()

Get statistics for a stream.

```php
/**
 * @return array<string, int>
 */
public function getStreamStats(string $name): array
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$name` | `string` | Yes | Name of the stream |

#### Return Value

`array<string, int>` - Associative array of statistics. The broker sends these keys:
- `first_chunk_id` - Offset of the first message in the first chunk of the stream
- `last_chunk_id` - Offset of the first message in the last chunk of the stream
- `committed_chunk_id` - ID of the last committed chunk. A chunk ID is the offset of the first message in that chunk. A chunk is committed when a quorum of replicas confirms it.
- `committed_offset` - Offset of the last entry in the committed chunk. This is not a consumer's stored offset. The last entry can be an offset-tracking record, not a user message.

A new stream with no messages returns `-1` for each key.

#### Exceptions

- `ProtocolException` - If the broker returns a non-OK response code (for example when the stream does not exist), or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
$stats = $connection->getStreamStats('my-stream');
echo "First chunk ID: {$stats['first_chunk_id']}\n";
echo "Last chunk ID: {$stats['last_chunk_id']}\n";
echo "Committed offset: {$stats['committed_offset']}\n";
```

---

### getMetadata()

Get metadata for one or more streams.

```php
/**
 * @param array<int, string> $streams
 */
public function getMetadata(array $streams): MetadataResponseV1
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$streams` | `array<int, string>` | Yes | Array of stream names to query |

#### Return Value

`MetadataResponseV1` - Response object containing metadata for each stream:
- `getStreamMetadata()` - Returns array of `StreamMetadata` objects
- Each `StreamMetadata` has:
  - `getStreamName()` - Stream name
  - `getResponseCode()` - Response code (OK or error)
  - `getLeaderReference()` - Leader broker reference; 65535 (0xFFFF) means no leader is available, even when the response code is OK
  - `getReplicasReferences()` - Replica broker references

#### Exceptions

- `ProtocolException` - If the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

$metadata = $connection->getMetadata(['stream1', 'stream2']);

foreach ($metadata->getStreamMetadata() as $streamMeta) {
    $name = $streamMeta->getStreamName();
    $code = $streamMeta->getResponseCode();
    
    if ($code === ResponseCodeEnum::OK->value) {
        echo "Stream {$name} exists\n";
        echo "Leader: broker reference {$streamMeta->getLeaderReference()}\n";
    } else {
        echo "Stream {$name} error: {$code}\n";
    }
}
```

---

## Super Stream Methods

See the [Super Streams Guide](../guide/super-streams.md) for a full walkthrough; this section is the reference for the four `Connection` methods it uses.

### createSuperStream()

Create a super stream: a logical stream backed by several physical partition streams, with broker-side exchange bindings between them.

```php
/**
 * @param string[] $partitions
 * @param string[] $bindingKeys
 * @param array<string, string> $arguments
 */
public function createSuperStream(
    string $name,
    array $partitions = [],
    array $bindingKeys = [],
    array $arguments = []
): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$name` | `string` | Yes | Name of the super stream |
| `$partitions` | `string[]` | No | Names of the physical partition streams to create (e.g. `['orders-0', 'orders-1']`) |
| `$bindingKeys` | `string[]` | No | Exchange binding key per partition, same order as `$partitions` — matched by `route()` |
| `$arguments` | `array<string, string>` | No | Per-partition stream arguments, same keys as `createStream()` (e.g. `max-length-bytes`, `max-age`) |

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If the broker returns a non-OK response code (for example when the super stream already exists or an argument is invalid), or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
$connection->createSuperStream(
    'orders',
    ['orders-0', 'orders-1', 'orders-2'],
    ['0', '1', '2'],
    ['max-age' => '24h']
);
```

---

### deleteSuperStream()

Delete a super stream and all of its partitions.

```php
public function deleteSuperStream(string $name): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$name` | `string` | Yes | Name of the super stream to delete |

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If the broker returns a non-OK response code (for example when the super stream does not exist), or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
$connection->deleteSuperStream('orders');
```

---

### route()

Ask the broker which partition(s) a routing key maps to, via the exchange bindings created with `createSuperStream()`'s `$bindingKeys`.

```php
/** @return string[] */
public function route(string $routingKey, string $superStream): array
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$routingKey` | `string` | Yes | The key to route |
| `$superStream` | `string` | Yes | Name of the super stream |

#### Return Value

`string[]` - The partition stream name(s) matching this routing key. Like the Java client, more than one partition can legitimately be returned for a single key (overlapping binding keys).

#### Exceptions

- `ProtocolException` - If the broker returns a non-OK response code, or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
$streams = $connection->route('customer-123', 'orders');
echo implode(', ', $streams); // e.g. "orders-1"
```

#### Notes

- One broker round trip per call. `KeyRoutingStrategy` (used by `createSuperStreamProducer()`) wraps this with an in-memory per-key cache.

---

### partitions()

Resolve a super stream's partition (physical stream) names.

```php
/** @return list<string> */
public function partitions(string $superStream): array
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$superStream` | `string` | Yes | Name of the super stream |

#### Return Value

`list<string>` - The partition stream names, e.g. `['orders-0', 'orders-1', 'orders-2']`

#### Exceptions

- `ProtocolException` - If the super stream does not exist, it has zero partitions, or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
$partitions = $connection->partitions('orders');
foreach ($partitions as $partition) {
    echo "Partition: {$partition}\n";
}
```

#### Notes

- `createSuperStreamProducer()` and `createSuperStreamConsumer()` call this internally to resolve partitions

---

## Offset Management Methods

### queryOffset()

Query the last stored offset for a named consumer.

```php
public function queryOffset(string $reference, string $stream): ?int
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$reference` | `string` | Yes | Consumer name (reference). Maximum 255 bytes. A longer value throws `InvalidArgumentException`. |
| `$stream` | `string` | Yes | Stream name |

#### Return Value

`int|null` - The offset of the last processed message stored for this consumer
on this stream, or `null` when nothing has been stored yet for the pair (the
broker's `NO_OFFSET`, `0x13`). `null` is a normal first-run outcome, not an
error. Resume at `$stored + 1`. Values written by the high-level consumers of
this library up to 1.x are next offsets; resume from them at the stored
value itself (see the [upgrade notes](../guide/upgrade-notes.md)).

#### Exceptions

- `ProtocolException` - If the broker returns any non-OK response code **other than** `NO_OFFSET` (for example `STREAM_NOT_EXIST`), or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If `$reference` is longer than 255 bytes, or the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Example

```php
$storedOffset = $connection->queryOffset('my-consumer', 'my-stream');

if ($storedOffset === null) {
    echo "No offset stored yet\n";
} else {
    echo "Last processed offset: {$storedOffset}, resume at " . ($storedOffset + 1) . "\n";
}
```

---

### resolveOffsetSpec()

Resolve an offset specification to a concrete offset in a stream, on the
broker, without subscribing.

```php
public function resolveOffsetSpec(
    string $stream,
    OffsetSpec $offsetSpec,
    array $properties = []
): int
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$stream` | `string` | Yes | Stream name |
| `$offsetSpec` | `OffsetSpec` | Yes | Position to resolve: `OffsetSpec::first()`, `last()`, `next()`, `offset($n)` or `timestamp($ms)` |
| `$properties` | `array<string, string>` | No | Optional request properties, sent verbatim. The broker understands `chunk_selector` (`user_data` or `all`), `filter.` keys such as `filter.0`, and `match-unfiltered`. The client does not validate them. Defaults to an empty map |

#### Return Value

`int` - The resolved offset.

The answer is usually a **chunk id**, not a message offset. `first()` answers
with the first chunk id, `last()` with the last chunk id, `offset($n)` with
the id of the chunk that contains offset `n` (the offset of that chunk's first
message), and `timestamp($ms)` with the first chunk whose chunk timestamp is
at or after `$ms`. When the specification points at or past the end of the
stream — `next()`, an offset above the last message, or a timestamp later
than the last chunk's timestamp — the answer is the **next offset to be
written** (the committed offset + 1). On a stream with several chunks an
inside-stream answer can therefore be lower than a requested offset. On an
empty stream, `first()`, `last()` and `next()` all answer `0`, while
`getStreamStats()` reports `-1` for the chunk ids.

#### Exceptions

- `ProtocolException` - If the broker reported no `ResolveOffsetSpec` v1 support (RabbitMQ older than 4.3), returns a non-OK response code (for example `STREAM_NOT_EXIST` or `NO_OFFSET`), or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `InvalidArgumentException` - If the serialized request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected or a write or read fails; a broker whose command versions were not negotiated closes the connection on the unknown frame
- `DeserializationException` - If the response frame cannot be deserialized
- `TimeoutException` - If the response does not arrive in time

#### Notes

- **Requires RabbitMQ 4.3 or later.** The command was added in that release.
  The client sends it as an unadvertised v1 frame: it advertises only Publish
  in `ExchangeCommandVersions`, because advertising `ResolveOffsetSpec`
  (`0x001f`) crashes RabbitMQ releases that never defined the key
  (3.13 to 4.2). When the handshake reported the broker's command versions and
  the list has no `ResolveOffsetSpec` v1 range, the method throws
  `ProtocolException` before writing. When the optional
  `ExchangeCommandVersions` exchange did not complete — RabbitMQ older than
  3.11, a timeout, a non-OK reply or a malformed reply — no range is known and
  the frame is sent; on a broker that predates 4.3 the unknown frame then
  closes the connection.
- The `$properties` map is passed to the broker unchanged and, on the
  resolution path, does not change the returned offset; filtering applies when
  a consumer subscribes.
- Request and response serialization are covered by
  `ResolveOffsetSpecRequestV1` and `ResolveOffsetSpecResponseV1`.

#### Example

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$last = $connection->resolveOffsetSpec('events', OffsetSpec::last());

$fromYesterday = $connection->resolveOffsetSpec(
    'events',
    OffsetSpec::timestamp((time() - 86400) * 1000)
);

$firstImportant = $connection->resolveOffsetSpec(
    'events',
    OffsetSpec::first(),
    ['filter.0' => 'important', 'match-unfiltered' => 'true']
);

echo "Last chunk starts at {$last}, yesterday at {$fromYesterday}\n";
```

---

### storeOffset()

Store an offset for a named consumer.

```php
public function storeOffset(string $reference, string $stream, int $offset): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$reference` | `string` | Yes | Consumer name (reference). Maximum 255 bytes. A longer value throws `InvalidArgumentException`. |
| `$stream` | `string` | Yes | Stream name |
| `$offset` | `int` | Yes | The offset of the last processed message (see `Consumer::storeOffset()`). Resume with `OffsetSpec::offset($stored + 1)` |

#### Return Value

`void`

#### Exceptions

- `ConnectionException` - If the socket is not connected or the write fails
- `InvalidArgumentException` - If `$reference` is longer than 255 bytes, or the serialized request exceeds the negotiated outgoing frame size
- `TimeoutException` - If the frame cannot be written within the socket timeout

#### Notes

- `StoreOffset` is a **one-way** command: the protocol defines no response for it, so no round trip is awaited and a broker error is not reported here.

#### Example

```php
// Store the last processed offset 12345 for consumer 'my-consumer' on stream 'my-stream'
$connection->storeOffset('my-consumer', 'my-stream', 12345);
```

---

## Factory Methods

### Publisher and subscription ids are a per-connection resource

`DeclarePublisher` and `Subscribe` encode their id as a **uint8**, so one
connection holds at most 256 producers and 256 consumers at a time
(`Connection::MAX_CONCURRENT_PUBLISHERS` / `MAX_CONCURRENT_SUBSCRIPTIONS`).

`close()` on a producer or consumer hands its id back and drops the
connection's reference to it, so a long-lived worker that creates and closes
one producer per work unit runs indefinitely. Ids are handed out round-robin,
so a freed id is only reused after the whole range has been used once — that
keeps a late `PublishConfirm`/`Deliver` for a closed publisher/subscription
from landing on a fresh one that shares its id.

Creating a 257th *simultaneous* producer (or consumer) throws
`ConnectionException` naming the exhausted pool: close what you no longer need,
or open another connection.

The caps can be lowered per connection with `Connection::create(maxPublishers: ..., maxSubscribers: ...)` (#1160). Values must be between 1 and 256; creating beyond a configured cap throws `InvalidArgumentException` naming the cap, before any frame is sent. Super-stream partition producers count against `$maxPublishers` as they open lazily on first publish, while a super-stream consumer is checked for its whole partition set against `$maxSubscribers` before any partition subscribes.

```php
foreach ($workUnits as $unit) {
    $producer = $connection->createProducer($unit->stream);
    $producer->send($unit->payload);
    $producer->waitForConfirms();
    $producer->close();   // <- frees the publisher id
}
```

### createProducer()

Create a new producer for publishing messages to a stream.

```php
public function createProducer(
    string $stream,
    ?string $name = null,
    ?callable $onConfirm = null,
    int $maxPendingConfirms = Producer::DEFAULT_MAX_PENDING_CONFIRMS,
    float $redeclareTimeout = Producer::DEFAULT_REDECLARE_TIMEOUT,
    float $closeConfirmDrainTimeout = Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT,
    ?int $batchSize = null,
    ?float $lingerSeconds = null,
    int $maxUncompressedBatchSize = Producer::DEFAULT_MAX_UNCOMPRESSED_BATCH_SIZE,
): ProducerInterface
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$stream` | `string` | Yes | Name of the stream to publish to |
| `$name` | `?string` | No | Unique producer name for deduplication. If provided, the producer reads back its publishing sequence on creation and resumes from it, so a reconnect/restart continues above the broker's stored sequence instead of replaying it. Maximum 255 bytes. A longer name throws `InvalidArgumentException`. |
| `$onConfirm` | `?callable` | No | Callback invoked for each publish confirmation. Receives `ConfirmationStatus`. |
| `$maxPendingConfirms` | `int` | No | Back-pressure cap on outstanding publishes. Default: `Producer::DEFAULT_MAX_PENDING_CONFIRMS`. |
| `$redeclareTimeout` | `float` | No | How long a publish keeps retrying `DeclarePublisher` after a `MetadataUpdate` dropped the publisher. Default: `Producer::DEFAULT_REDECLARE_TIMEOUT` (5.0 s). See [Producer::isStale()](producer.md#isstale). |
| `$closeConfirmDrainTimeout` | `float` | No | How long `close()` waits for in-flight publish confirms before abandoning them. Default: `Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT` (2.0 s). Must be `>= 0`. |
| `$batchSize` | `?int` | No | Buffer `send()` messages and auto-flush one batch when the buffer reaches this size (#1165). `null` (default) sends immediately. Must be at least 1 and no larger than a positive `$maxPendingConfirms`. |
| `$lingerSeconds` | `?float` | No | Flush the buffered sends once the oldest buffered message is this many seconds old (#1154). Requires `$batchSize`; must be greater than 0 when set. |
| `$maxUncompressedBatchSize` | `int` | No | Maximum uncompressed record bytes of one `sendBatchCompressed()` batch. Default: 33 554 432 (32 MiB). Below 1 throws `InvalidArgumentException`. See [Uncompressed size limits](../guide/publishing.md#uncompressed-size-limits). |

#### Return Value

`ProducerInterface` - A producer instance ready to send messages

#### Exceptions

- `ConnectionException` - If the socket is not connected, a write or read fails, or all 256 publisher ids of this connection are in use
- `InvalidArgumentException` - If `$redeclareTimeout` or `$closeConfirmDrainTimeout` is negative, if `$batchSize` is below 1 or above a positive `$maxPendingConfirms`, if `$name` is longer than 255 bytes, or if the serialized `DeclarePublisher` request exceeds the negotiated outgoing frame size
- `ProtocolException` - If the stream does not exist (the `DeclarePublisher` response code is asserted), or the response has an unexpected command or version
- `UnexpectedResponseException` - If a named producer's sequence query receives an unexpected response
- `DeserializationException` - If a response frame cannot be deserialized
- `TimeoutException` - If a response does not arrive in time

#### Example

```php
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;

// Anonymous producer
$producer = $connection->createProducer('my-stream');

// Named producer with confirm callback
$producer = $connection->createProducer(
    'my-stream',
    name: 'my-producer',
    onConfirm: function (ConfirmationStatus $status) {
        if ($status->isConfirmed()) {
            echo "Confirmed: #{$status->getPublishingId()}\n";
        }
    }
);
```

**See Also:** [Producer API Reference](producer.md)

---

### createConsumer()

Create a new consumer for reading messages from a stream.

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

public function createConsumer(
    string $stream,
    OffsetSpec $offset,
    ?string $name = null,
    int $autoCommit = 0,
    int $initialCredit = 10,
    array $filterValues = [],
    bool $matchUnfiltered = false,
    bool $singleActiveConsumer = false,
    ?string $superStream = null,
    int $creditWindowBytes = Consumer::DEFAULT_CREDIT_WINDOW_BYTES,
    int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH,
    bool $verifyCrc = true,
    int $maxBufferSize = 1000,
    ?callable $postFilter = null,
    ?float $autoCommitIntervalSeconds = null,
    int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
): ConsumerInterface
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$stream` | `string` | Yes | Name of the stream to consume from |
| `$offset` | `OffsetSpec` | Yes | Starting offset specification (see `OffsetSpec` factory methods) |
| `$name` | `?string` | No | Consumer name for offset tracking. Required for `storeOffset()`, `queryOffset()`, and `singleActiveConsumer`. Maximum 255 bytes. A longer name throws `InvalidArgumentException` at creation when `$singleActiveConsumer` is set or auto-commit is enabled (`$autoCommit` above 0, or `$autoCommitIntervalSeconds` set), and at `storeOffset()`/`queryOffset()` otherwise. |
| `$autoCommit` | `int` | No | Auto-commit interval (number of messages); each store writes the last processed offset. `0` disables the count trigger. |
| `$initialCredit` | `int` | No | Initial (and minimum) number of chunks in flight, 1–32767. Default: `10` |
| `$filterValues` | `array<int, string>` | No | Broker-side stream filtering values (`filter.0`, `filter.1`, ... properties). Chunk-granular — see the [Consumer API reference](consumer.md). |
| `$matchUnfiltered` | `bool` | No | When `$filterValues` is non-empty, also deliver messages published with no filter value. |
| `$singleActiveConsumer` | `bool` | No | Enables single active consumer for this subscription. Requires `$name`. |
| `$superStream` | `?string` | No | Name of the super stream this partition belongs to. |
| `$creditWindowBytes` | `int` | No | Adaptive credit window in **bytes** (default 8 MiB). The consumer keeps `ceil(creditWindowBytes / observed average chunk size)` chunks in flight, never fewer than `$initialCredit`, never more than 32,767. `0` pins the window to `$initialCredit` chunks. See [Flow Control](../guide/flow-control.md#initial-credit-and-the-adaptive-window). |
| `$maxDecodeDepth` | `int` | No | Maximum AMQP nesting depth accepted when a delivered message is decoded. Default `32`, which is ample for real messages; a deeper frame is rejected with `DeserializationException`. Raise it only for a producer that legitimately nests deeper — each level costs a PHP stack frame. Because decoding is lazy, the limit is enforced by the accessor (`Message::getBody()`), not by `read()`. |
| `$verifyCrc` | `bool` | No | Verify the CRC32 in every chunk header (default `true`). A mismatching chunk is rejected with `DeserializationException`. Disable only where the cost matters or corruption is handled upstream. |
| `$maxBufferSize` | `int` | No | **Message**-granular back-pressure ceiling: the target maximum number of unread messages held in memory (default `1000`). Must be positive. A delivered chunk is atomic and is never split or dropped, so the buffer can overshoot by the chunks already in flight; once the unread count reaches the limit no new credit is granted until `read()`/`readOne()` drains the buffer. See [Consumer Flow Control](consumer.md#flow-control). |
| `$postFilter` | `?callable` | No | Optional client-side predicate called with each delivered `Message` before buffering; returning `false` drops the message (#1155). Null keeps every message. |
| `$autoCommitIntervalSeconds` | `?float` | No | Time-based auto-commit trigger in seconds (#1158): stores the last processed offset when at least this interval elapsed since the last auto-commit store. Must be greater than 0 when set; null disables it. Evaluated when messages are processed (no background timer). Enables auto-commit on its own, so the final offset is also stored by `close()` and on deactivation. |
| `$maxUncompressedChunkSize` | `int` | No | Maximum total uncompressed size of the compressed sub-batches of one chunk. Default: 33 554 432 (32 MiB). A higher value means more memory per chunk. Below 1 throws `InvalidArgumentException`. See [Uncompressed size limits](../guide/publishing.md#uncompressed-size-limits). |

#### OffsetSpec Factory Methods

- `OffsetSpec::first()` - Start from the first message
- `OffsetSpec::last()` - Start from the last chunk of messages, delivered in full
- `OffsetSpec::next()` - Start at the end of the stream; receive messages published after subscription
- `OffsetSpec::offset(int $offset)` - Start from a specific offset (inclusive); if retention has removed it, the broker attaches at the first offset still available
- `OffsetSpec::timestamp(int $timestamp)` - Start at the first chunk with chunk timestamp `>=` the value, delivered in full (chunk-granular). The value is in **milliseconds** since the Unix epoch

#### Return Value

`ConsumerInterface` - A consumer instance ready to read messages

#### Exceptions

- `ConnectionException` - If the socket is not connected, a write or read fails, or all 256 subscription ids of this connection are in use
- `InvalidArgumentException` - If one of these cases occurs:
  - `$maxBufferSize` is not positive, or `$initialCredit` is outside 1 to 32767
  - `$autoCommit` or `$creditWindowBytes` is negative, or `$maxDecodeDepth` is below 1
  - `$singleActiveConsumer` is set without `$name`
  - `$name` is longer than 255 bytes while `$singleActiveConsumer` is set or auto-commit is enabled (`$autoCommit` above 0, or `$autoCommitIntervalSeconds` set)
  - the serialized request exceeds the negotiated outgoing frame size
- `ProtocolException` - If the broker rejects the Subscribe with a non-OK response code, or the response has an unexpected command or version
- `DeserializationException` - If a response frame cannot be deserialized
- `TimeoutException` - If the Subscribe response does not arrive in time

#### Example

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

// Consumer from the beginning
$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::first()
);

// Named consumer with auto-commit
$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::last(),
    name: 'my-consumer',
    autoCommit: 100,  // Auto-commit every 100 messages
    initialCredit: 50
);

// Consumer from specific offset
$consumer = $connection->createConsumer(
    'my-stream',
    OffsetSpec::offset(1000)
);
```

**See Also:** [Consumer API Reference](consumer.md)

---

### createSuperStreamProducer()

Create a producer that publishes to a super stream's partitions, routing each message via a `RoutingStrategy`.

```php
use CrazyGoat\RabbitStream\Client\Routing\RoutingStrategy;

public function createSuperStreamProducer(
    string $superStream,
    ?RoutingStrategy $strategy = null,
    ?string $name = null,
    ?callable $onConfirm = null,
    int $maxPendingConfirms = Producer::DEFAULT_MAX_PENDING_CONFIRMS,
    float $redeclareTimeout = Producer::DEFAULT_REDECLARE_TIMEOUT,
    float $closeConfirmDrainTimeout = Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT,
    int $maxUncompressedBatchSize = Producer::DEFAULT_MAX_UNCOMPRESSED_BATCH_SIZE,
): SuperStreamProducerInterface
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$superStream` | `string` | Yes | Name of the super stream to publish to |
| `$strategy` | `?RoutingStrategy` | No | Routing strategy. Default: `HashRoutingStrategy` — MurmurHash3 x86_32, seed `104729`, matching the Java/.NET clients exactly, so a routing key lands on the same partition regardless of which client language published it. See `KeyRoutingStrategy` for broker-resolved (exchange binding) routing instead. |
| `$name` | `?string` | No | Producer name, used unchanged for every partition's underlying `Producer` (the same convention as the Java, .NET and Node clients). The broker stores a sequence per stream and name, so per-partition resume and deduplication still work, and a PHP producer shares the sequence with a producer of the same name in another language. Maximum 255 bytes; a longer name throws `InvalidArgumentException` before any frame is sent. `''` means an anonymous producer, as in `createProducer()`. Every time a partition's `Producer` is created, it also reads the sequence stored under the old 1.x derived name `"{$name}-{$partition}"` and continues above the higher of the two; the read only ever raises IDs, and it is skipped when that derived name would exceed 255 bytes (1.x cannot have stored a sequence there). |
| `$onConfirm` | `?callable` | No | Confirmation callback, passed through to every partition's `Producer`. |
| `$maxPendingConfirms` | `int` | No | Back-pressure cap, passed through to every partition's `Producer`. Default: `Producer::DEFAULT_MAX_PENDING_CONFIRMS`. |
| `$redeclareTimeout` | `float` | No | Re-declare timeout after a `MetadataUpdate`, passed through to every partition's `Producer`. Default: `Producer::DEFAULT_REDECLARE_TIMEOUT` (5.0 s). |
| `$closeConfirmDrainTimeout` | `float` | No | Time each partition's `Producer::close()` waits for outstanding publish confirms before reporting them as lost. Default: `Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT` (2.0 s). |
| `$maxUncompressedBatchSize` | `int` | No | Maximum uncompressed record bytes of one `sendBatchCompressed()` batch, per partition. Default: 33 554 432 (32 MiB). Below 1 throws `InvalidArgumentException`. See [Uncompressed size limits](../guide/publishing.md#uncompressed-size-limits). |

#### Return Value

`SuperStreamProducerInterface` - resolves the super stream's partitions immediately (one `partitions()` round trip), but opens each partition's `Producer` lazily on first publish to that partition. A `MetadataUpdate` on any partition makes the next publish re-resolve the partition list — see [SuperStreamProducer::refreshPartitions()](super-stream-producer.md#refreshpartitions)

#### Exceptions

- `ProtocolException` - If the super stream does not exist, it has zero partitions, or a response has an unexpected command or version
- `UnexpectedResponseException` - If a `partitions()` response has an unexpected type
- `InvalidArgumentException` - If one of these cases occurs:
  - `$closeConfirmDrainTimeout` is negative (reported lazily, when a partition's `Producer` is first created, not by `createSuperStreamProducer()` itself)
  - `$name` is longer than 255 bytes
  - a `partitions()` request exceeds the negotiated outgoing frame size
- `ConnectionException` - If the socket is not connected, or a write or read fails
- `DeserializationException` - If a response frame cannot be deserialized
- `TimeoutException` - If a response does not arrive in time

#### Example

```php
use CrazyGoat\RabbitStream\Client\Routing\KeyRoutingStrategy;

// Default hash routing
$producer = $connection->createSuperStreamProducer('orders');
$producer->send('Order payload', routingKey: 'customer-123');

// Broker-resolved key routing instead
$producer = $connection->createSuperStreamProducer(
    'orders',
    new KeyRoutingStrategy($connection, 'orders'),
    name: 'order-service',
);
```

#### Notes

- Partition membership is resolved once, at creation time — a topology change (partition leader change, or the super stream's partition set itself changing) is **not** automatically detected; recreate the `SuperStreamProducer` if you need to react to that.

**See Also:** [SuperStreamProducer API Reference](super-stream-producer.md)

---

### createSuperStreamConsumer()

Create a consumer that subscribes to every partition of a super stream, all sharing the same consumer `$name`.

```php
public function createSuperStreamConsumer(
    string $superStream,
    OffsetSpec $offset,
    ?string $name = null,
    int $autoCommit = 0,
    int $initialCredit = 10,
    bool $singleActiveConsumer = false,
    int $creditWindowBytes = Consumer::DEFAULT_CREDIT_WINDOW_BYTES,
    int $maxDecodeDepth = AmqpDecoder::MAX_RECURSION_DEPTH,
    bool $verifyCrc = true,
    int $maxBufferSize = 1000,
    ?callable $postFilter = null,
    ?float $autoCommitIntervalSeconds = null,
    int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
): SuperStreamConsumerInterface
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$superStream` | `string` | Yes | Name of the super stream to consume from |
| `$offset` | `OffsetSpec` | Yes | Starting offset specification, applied to every partition |
| `$name` | `?string` | No | Consumer name, shared by every partition's subscription. Required for `singleActiveConsumer` — the broker groups the per-partition subscriptions into one single-active-consumer group *per partition* using this shared name. Maximum 255 bytes. A longer name throws `InvalidArgumentException` at creation when `$singleActiveConsumer` is set or auto-commit is enabled (`$autoCommit` above 0, or `$autoCommitIntervalSeconds` set), and at `storeOffset()`/`queryOffset()` otherwise. |
| `$autoCommit` | `int` | No | Auto-commit interval (messages), passed through to every partition's `Consumer` |
| `$initialCredit` | `int` | No | Initial flow control credits, passed through to every partition's `Consumer` |
| `$singleActiveConsumer` | `bool` | No | Enables single active consumer per partition. Requires `$name`. |
| `$creditWindowBytes` | `int` | No | Adaptive credit window in **bytes** (default 8 MiB). Passed through to every partition's `Consumer`, which keeps `ceil(creditWindowBytes / observed average chunk size)` chunks in flight, never fewer than `$initialCredit`, never more than 32,767. `0` pins the window to `$initialCredit` chunks. See [Flow Control](../guide/flow-control.md#initial-credit-and-the-adaptive-window). |
| `$maxDecodeDepth` | `int` | No | Maximum AMQP nesting depth accepted when a delivered message is decoded. Default `32`; a deeper frame is rejected with `DeserializationException`. Passed through to every partition's `Consumer`. |
| `$verifyCrc` | `bool` | No | Verify the CRC32 in every chunk header (default `true`). A mismatching chunk is rejected with `DeserializationException`. Disable only where the cost matters or corruption is handled upstream. |
| `$maxBufferSize` | `int` | No | **Message**-granular back-pressure ceiling, passed through to every partition's `Consumer` (default `1000`). Must be positive. See [`createConsumer()`](#createconsumer) for the chunk-vs-message contract. |
| `$postFilter` | `?callable` | No | Client-side predicate passed through to every partition `Consumer` (#1155). |
| `$autoCommitIntervalSeconds` | `?float` | No | Time-based auto-commit interval, passed through to every partition `Consumer` (#1158). Enables auto-commit on its own: `close()` and a deactivation then also store the final offset. |
| `$maxUncompressedChunkSize` | `int` | No | Maximum total uncompressed size of the compressed sub-batches of one chunk, per partition. Default: 33 554 432 (32 MiB). A higher value means more memory per chunk. Below 1 throws `InvalidArgumentException`. See [Uncompressed size limits](../guide/publishing.md#uncompressed-size-limits). |

#### Return Value

`SuperStreamConsumerInterface` - one plain `Consumer` per partition, aggregated

#### Exceptions

- `ProtocolException` - If the super stream does not exist, it has zero partitions, the broker rejects a Subscribe, or a response has an unexpected command or version
- `UnexpectedResponseException` - If a `partitions()` response has an unexpected type
- `ConnectionException` - If the socket is not connected, a write or read fails, or all 256 subscription ids of this connection are in use
- `InvalidArgumentException` - If one of these cases occurs:
  - a Consumer argument is out of range, including a non-positive `$maxBufferSize` or a negative `$autoCommit`
  - `$singleActiveConsumer` is set without `$name`
  - `$name` is longer than 255 bytes while `$singleActiveConsumer` is set or auto-commit is enabled (`$autoCommit` above 0, or `$autoCommitIntervalSeconds` set)
  - a `partitions()` request or a per-partition `Subscribe` request exceeds the negotiated outgoing frame size
- `DeserializationException` - If a response frame cannot be deserialized
- `TimeoutException` - If a response does not arrive in time

#### Example

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

$consumer = $connection->createSuperStreamConsumer('orders', OffsetSpec::first(), name: 'order-processor');

foreach ($consumer->read(timeout: 5.0) as $message) {
    echo "[{$message->getStream()}] {$message->getBody()}\n";
    $consumer->storeOffset($message->getStream(), $message->getOffset());
}
```

#### Notes

- Offset tracking is entirely per-partition — there is no aggregate, super-stream-wide offset. `storeOffset()`/`queryOffset()` on the returned consumer always take the partition name explicitly (`Message::getStream()` names it).

**See Also:** [SuperStreamConsumer API Reference](super-stream-consumer.md)

---

## Lifecycle Methods

### readLoop()

Process incoming server-push frames (deliveries, heartbeats, confirms).

```php
public function readLoop(?int $maxFrames = null, ?float $timeout = null): int
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$maxFrames` | `?int` | No | Maximum number of frames to process. `null` means process indefinitely. |
| `$timeout` | `?float` | No | Timeout in seconds. `null` means block indefinitely. |

#### Return Value

`int` - Number of frames dispatched; `0` means the loop ended on timeout, `stop()` or disconnect without handling a frame

#### Exceptions

- `ConnectionException` - If one of these cases occurs:
  - the socket is not connected, or `stream_select()` fails
  - signal interruptions of `stream_select()` outrun the retry bound (more than 1,000,000 in a row)
  - a read fails, or the peer closes the connection
  - no inbound data arrives for two heartbeat intervals. The connection then closes.
  - a frame is incomplete and its read times out. The connection then closes.
  - a heartbeat write times out during an incomplete frame. The connection then closes.
  - a frame is larger than the maximum frame size. The connection then closes.
- `DeserializationException` - If a frame cannot be deserialized
- `ProtocolException` - If a server-push frame has an unexpected version, or a `ConsumerUpdate` handler or an automatic reconnect fails with a broker error
- `UnexpectedResponseException` - If a `ConsumerUpdate` handler or an automatic reconnect gets a reply of the wrong type
- `InvalidArgumentException` - If a registered `ConsumerUpdate` callback or handler returns an invalid reply, for example an offset type outside 0 to 5
- `TimeoutException` - If a reply this loop must send (a heartbeat echo, a server-close acknowledgement or a ConsumerUpdate reply) cannot be written within the socket timeout, or a request of a handler gets no reply

An exception that a callback throws (publish confirm, publish error, deliver or metadata update) reaches the caller of `readLoop()`. An exception that a `ConsumerUpdate` callback or handler throws also reaches the caller, after the loop sends a `none` reply. For example, a single-active-consumer handler of a `Consumer` can raise `ProtocolException` or `UnexpectedResponseException` from its `queryOffset()` call.

#### Example

```php
// Process one frame (useful in consumer loops)
$connection->readLoop(maxFrames: 1, timeout: 5.0);

// Process frames for up to 10 seconds
$connection->readLoop(timeout: 10.0);

// Run indefinitely (until connection closes)
$connection->readLoop();
```

#### Notes

- Automatically handles heartbeats by echoing them back
- Dispatches deliver frames to registered consumers
- Dispatches confirm/error frames to registered producers
- This method blocks until the specified condition is met

---

### supportsCommandVersion()

Whether the broker reported support for a given version of a command during
the `ExchangeCommandVersions` handshake.

```php
public function supportsCommandVersion(KeyEnum $key, int $version): bool;
```

When the handshake was unavailable (or the broker did not list the command),
the v1 baseline is assumed: `true` for version 1, `false` for anything higher.

The broker never lists `Deliver`. The result for `KeyEnum::DELIVER` and version 2 is
therefore `false`, although RabbitMQ 3.11 and newer send version 2 frames.

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$key` | `KeyEnum` | Yes | Command to check, e.g. `KeyEnum::PUBLISH` |
| `$version` | `int` | Yes | Version to check (1-based) |

#### Return Value

`bool` — `true` when the broker's reported range includes `$version`.

#### Example

```php
use CrazyGoat\RabbitStream\Enum\KeyEnum;

if ($connection->supportsCommandVersion(KeyEnum::PUBLISH, 2)) {
    $producer->sendWithFilter('order created', filterValue: 'region-eu');
}
```

---

### getSupportedCommandVersions()

The per-command version ranges the broker reported during the handshake.

```php
/** @return array<int, CommandVersion> keyed by protocol command key */
public function getSupportedCommandVersions(): array;
```

Empty when `ExchangeCommandVersions` was rejected, unanswered or not
implemented by the broker; callers should then assume v1 for every command.

#### Parameters

None

#### Return Value

`array<int, CommandVersion>` — supported ranges keyed by protocol command key.

#### Example

```php
use CrazyGoat\RabbitStream\Enum\KeyEnum;

$ranges = $connection->getSupportedCommandVersions();
if (isset($ranges[KeyEnum::PUBLISH->value])) {
    echo "Publish up to v{$ranges[KeyEnum::PUBLISH->value]->getMaxVersion()}\n";
}
```

---

### setMetricsCollector()

Set (or clear) the metrics collector for this connection (#1156).

```php
public function setMetricsCollector(?MetricsCollectorInterface $collector): void
```

The collector is passed to every open producer and consumer of this connection
and to those created later, including super-stream partitions. `null` (the
default) disables metrics. A throwing collector is caught and logged at error
level; it never changes publish or consume behaviour. The
[Metrics guide](../guide/metrics.md) says when each hook fires.

---

### getAdvertisedHost()

The host the broker advertised in its Open response (`advertised_host`).

```php
public function getAdvertisedHost(): ?string;
```

The value comes from the handshake of `create()`. A broker behind a load
balancer can name the address a client should use for later connections; the
library reads the value and does not follow it on its own. Pass it to a later
`create(addressResolver: ...)` when the connection should go there — see
[Address resolver](#address-resolver). An automatic reconnect does not refresh
it: the value stays from the first handshake, and a redial targets the address
that was dialed the first time. This is not the super-stream partition
resolver.

#### Parameters

None

#### Return Value

`?string` — the advertised host, or `null` when the broker sent none.

#### Example

```php
$host = $connection->getAdvertisedHost();
$port = $connection->getAdvertisedPort();
if ($host !== null && $port !== null) {
    echo "The broker advertises {$host}:{$port}\n";
}
```

---

### getAdvertisedPort()

The port the broker advertised in its Open response (`advertised_port`).

```php
public function getAdvertisedPort(): ?int;
```

The broker sends the port as a decimal string; this getter returns it as an
`int`. It returns `null` when the property is absent, is not one to five decimal
digits, or is outside 1..65535, exactly like
[`OpenResponseV1::getAdvertisedPort()`](open-response.md#getadvertisedport).

#### Parameters

None

#### Return Value

`?int` — the advertised port, or `null` when the broker sent none or an
unusable value.

---

### isConnected()

Whether the underlying socket is still valid.

```php
public function isConnected(): bool
```

#### Parameters

None

#### Return Value

`bool` - `true` while the underlying stream resource is still valid

#### Notes

- Local check of the stream resource only; it does not probe the broker
- A peer that went away without the socket noticing still reports `true` until the next read or write fails
- A connection-lost handler that throws is logged at error level; it does not make this method throw (#979)

---

### close()

Close the connection and all associated producers and consumers.

```php
public function close(): void
```

#### Parameters

None

#### Return Value

`void`

#### Exceptions

- `ProtocolException` - If the broker returns a non-OK Close response code, or the response has an unexpected command or version
- `UnexpectedResponseException` - If the server returns an unexpected response
- `ConnectionException` - If the socket is not connected, or the Close exchange fails
- `DeserializationException` - If the Close response frame cannot be deserialized
- `TimeoutException` - If the Close response does not arrive in time

#### Example

```php
try {
    // Use connection...
    $producer->send('message');
    $producer->waitForConfirms();
} finally {
    $connection->close();
}
```

#### Notes

- Closes all producers and consumers first
- Sends `Close` command to the server
- Closes the underlying TCP connection
- Safe to call multiple times (idempotent)
- Automatically called in `__destruct()` if not already closed

---

### renewCredentials()

Authenticate the open connection again with a new password or token. RabbitMQ 3.13.0 or later, `PLAIN` only.

```php
public function renewCredentials(string $password, float $timeout = 10.0): void
```

#### Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `$password` | `string` | Yes | The new password or token, not empty. The username of `create()` is used |
| `$timeout` | `float` | No | Seconds to wait for the reply, greater than 0. Default: `10.0`. Not used when the method reconnects a lost connection: `ReconnectSettings` limit that |

#### Return Value

`void`

#### Exceptions

- `AuthenticationException` - The broker rejected the password; the socket is closed
- `InvalidArgumentException` - Empty password, bad timeout, or a mechanism without a password; nothing is sent
- `ProtocolException` - The broker is older than 3.13; nothing is sent
- `ConnectionException` / `TimeoutException` - The connection was closed, or the exchange failed; the socket is closed

See [Renew Credentials](../guide/security-and-tls.md#renew-credentials-oauth-2).

---

## Usage Patterns

### Pattern 1: Basic Connection

Simple connection with automatic cleanup:

```php
use CrazyGoat\RabbitStream\Client\Connection;

$connection = Connection::create('localhost', 5552, 'guest', 'guest');

// Use connection...
$producer = $connection->createProducer('my-stream');
$producer->send('Hello');

// Cleanup
$connection->close();
```

### Pattern 2: Connection with an Explicit Serializer

`Connection::create()` defaults to `PhpBinarySerializer`; pass one explicitly to
make the choice visible. For a custom wire format, implement
`BinarySerializerInterface` (see [Custom Serializer](../advanced/custom-serializer.md)):

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;

$connection = Connection::create(
    host: 'rabbitmq.example.com',
    port: 5552,
    user: 'app',
    password: 'secret',
    vhost: '/app',
    serializer: new PhpBinarySerializer()
);

$producer = $connection->createProducer('events');
$producer->send('{"type":"user_login","user_id":123}');
```

### Pattern 3: Connection with PSR-3 Logger

Enable debug logging for troubleshooting:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

$logger = new Logger('rabbitmq');
$logger->pushHandler(new StreamHandler('php://stderr', Logger::DEBUG));

$connection = Connection::create(
    host: 'localhost',
    logger: $logger
);

// All protocol operations will be logged
```

### Pattern 4: Connection Pool Pattern

Managing multiple connections for high availability:

```php
use CrazyGoat\RabbitStream\Client\Connection;

class ConnectionPool
{
    /** @var Connection[] */
    private array $connections = [];
    private int $currentIndex = 0;
    
    public function __construct(array $hosts)
    {
        foreach ($hosts as $host) {
            $this->connections[] = Connection::create($host);
        }
    }
    
    public function getConnection(): Connection
    {
        $connection = $this->connections[$this->currentIndex];
        $this->currentIndex = ($this->currentIndex + 1) % count($this->connections);
        return $connection;
    }
    
    public function closeAll(): void
    {
        foreach ($this->connections as $conn) {
            $conn->close();
        }
    }
}

// Usage
$pool = new ConnectionPool(['rabbit1.local', 'rabbit2.local', 'rabbit3.local']);
$producer = $pool->getConnection()->createProducer('events');
```

### Pattern 5: Stream Management Workflow

Creating and managing streams programmatically:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

$connection = Connection::create('localhost');

// Ensure stream exists with proper configuration
$streamName = 'events';
if ($connection->streamStatus($streamName) === ResponseCodeEnum::STREAM_NOT_EXIST) {
    $connection->createStream($streamName, [
        'max-length-bytes' => '1073741824',  // 1GB
        'max-age' => '7D',                   // 7 days
    ]);
    echo "Created stream: {$streamName}\n";
}

// Get stream statistics
$stats = $connection->getStreamStats($streamName);
echo "Last chunk ID: {$stats['last_chunk_id']}\n";

// Cleanup when needed
// $connection->deleteStream($streamName);
```

---

## Error Handling

### Common Errors

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;

try {
    $connection = Connection::create(
        host: 'rabbitmq.example.com',
        user: 'invalid',
        password: 'wrong'
    );
} catch (AuthenticationException $e) {
    echo "Authentication failed: {$e->getMessage()}\n";
    exit(1);
} catch (ConnectionException $e) {
    echo "Cannot connect: {$e->getMessage()}\n";
    exit(1);
}

try {
    // Try to create a stream that already exists
    $connection->createStream('existing-stream');
} catch (UnexpectedResponseException $e) {
    echo "Server error: {$e->getMessage()}\n";
}
```

### Connection Recovery

```php
use CrazyGoat\RabbitStream\Client\Connection;

function getConnectionWithRetry(
    string $host,
    int $maxRetries = 3,
    int $retryDelayMs = 1000
): Connection {
    $lastException = null;
    
    for ($i = 0; $i < $maxRetries; $i++) {
        try {
            return Connection::create(host: $host);
        } catch (\Exception $e) {
            $lastException = $e;
            if ($i < $maxRetries - 1) {
                usleep($retryDelayMs * 1000);
            }
        }
    }
    
    throw $lastException;
}

$connection = getConnectionWithRetry('rabbitmq.example.com');
```

---

## See Also

- [Consumer API Reference](consumer.md)
- [Producer API Reference](producer.md)
- [Message API Reference](message.md)
- [SuperStreamProducer API Reference](super-stream-producer.md)
- [SuperStreamConsumer API Reference](super-stream-consumer.md)
- [Publishing Guide](../guide/publishing.md)
- [Consuming Guide](../guide/consuming.md)
- [Super Streams Guide](../guide/super-streams.md)

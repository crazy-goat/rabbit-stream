# Connection Lifecycle

This guide covers the complete lifecycle of a RabbitMQ Stream connection, from initial TCP connection to graceful shutdown.

## Overview

The RabbitMQ Stream protocol requires a 6-step handshake before a connection is ready for use. This handshake establishes capabilities, authenticates the client, negotiates connection parameters, selects a virtual host, and (on RabbitMQ 3.11+) negotiates per-command protocol versions.

## Connection Handshake Sequence

The connection handshake follows this exact sequence:

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                    Connection Handshake Sequence                             │
└─────────────────────────────────────────────────────────────────────────────┘

     Client                                              Server
       │                                                   │
       │  TCP Connect (port 5552)                          │
       │ ═══════════════════════════════════════════════►│
       │                                                   │
       │  1. PeerProperties (0x0011)                       │
       │ ───────────────────────────────────────────────►  │
       │                                                   │
       │     PeerPropertiesResponse (0x8011)               │
       │ ◄───────────────────────────────────────────────  │
       │                                                   │
       │  2. SaslHandshake (0x0012)                        │
       │ ───────────────────────────────────────────────►  │
       │                                                   │
       │     SaslHandshakeResponse (0x8012)                │
       │ ◄───────────────────────────────────────────────  │
       │                                                   │
       │  3. SaslAuthenticate (0x0013)                       │
       │ ───────────────────────────────────────────────►  │
       │                                                   │
       │     SaslAuthenticateResponse (0x8013)             │
       │ ◄───────────────────────────────────────────────  │
       │                                                   │
       │  4. Tune (0x0014)                                   │
       │ ───────────────────────────────────────────────►  │
       │                                                   │
       │     TuneResponse (0x8014)                         │
       │ ◄───────────────────────────────────────────────  │
       │                                                   │
       │  5. Open (0x0015)                                   │
       │ ───────────────────────────────────────────────►  │
       │                                                   │
       │     OpenResponse (0x8015)                         │
       │ ◄───────────────────────────────────────────────  │
       │                                                   │
       │  6. ExchangeCommandVersions (0x001b)  [3.11+]     │
       │ ───────────────────────────────────────────────►  │
       │                                                   │
       │     ExchangeCommandVersionsResponse (0x801b)      │
       │ ◄───────────────────────────────────────────────  │
       │                                                   │
       ▼                                                   ▼
┌─────────────────────────────────────────────────────────────────────────────┐
│                    Connection Established - Ready for Use                    │
└─────────────────────────────────────────────────────────────────────────────┘
```

## Step-by-Step Explanation

### 1. PeerProperties (0x0011 / 0x8011)

The first step exchanges client and server capabilities. The client sends its properties, and the server responds with its capabilities. The client sends three properties, plus a fourth when the caller sets one:

- `product`: `rabbit-stream`
- `version`: the version of the package that Composer installed, or `unknown` when Composer does not provide it
- `platform`: `PHP` followed by the PHP version, for example `PHP 8.5.10`
- `connection_name`: the value of `Connection::create(connectionName: ...)`, when a non-empty name is given (#1162); it appears in the management UI connection details as a client property

**Purpose:**
- Exchange version information
- Advertise supported features
- Establish protocol compatibility

**Key/Response:** `0x0011` / `0x8011`

### 2. SaslHandshake (0x0012 / 0x8012)

The client requests available authentication mechanisms from the server. The server responds with a list of supported SASL mechanisms.

**Purpose:**
- Discover available authentication methods
- Common mechanisms: PLAIN, AMQPLAIN, EXTERNAL

**Key/Response:** `0x0012` / `0x8012`

### 3. SaslAuthenticate (0x0013 / 0x8013)

The client sends credentials using one of the supported mechanisms. For PLAIN authentication, the format is:

```
\0username\0password
```

**Purpose:**
- Authenticate the client with username/password
- Verify access permissions

**Key/Response:** `0x0013` / `0x8013`

### 4. Tune (0x0014 / 0x8014)

Both client and server negotiate connection parameters:
- **frameMax**: Maximum frame size in bytes (0 = unlimited)
- **heartbeat**: Heartbeat interval in seconds (0 = disabled)

The negotiated value is the **minimum** of client and server proposals:
- If either side proposes 0, use the non-zero value
- If both propose 0, result is 0 (unlimited/no heartbeat)
- Otherwise, use `min(clientValue, serverValue)`

> **Caveat (only when you don't pass `requestedFrameMax` to `Connection::create()`):**
> a server proposing an unexpectedly huge `frameMax` (including `0xFFFFFFFF`)
> cannot raise the client's *effective* incoming control-frame cap above
> `StreamConnection::DEFAULT_MAX_FRAME_SIZE` (8MB) — negotiation may only ever
> *lower* it from that default. Pass `requestedFrameMax` explicitly to raise
> the cap deliberately. See
> [Performance Tuning → Frame Size Limits](../advanced/performance-tuning.md#frame-size-limits).

**Purpose:**
- Negotiate maximum frame size
- Establish heartbeat interval for connection health

**Key/Response:** `0x0014` / `0x8014`

### 5. Open (0x0015 / 0x8015)

The final mandatory step selects the virtual host (namespace) to use. The default virtual host is `"/"`.

**Purpose:**
- Select virtual host for stream operations
- Verify access to the requested vhost

**Key/Response:** `0x0015` / `0x8015`

### 6. ExchangeCommandVersions (0x001b / 0x801b) — RabbitMQ 3.11+

An optional step that lets the client advertise the protocol command versions it
implements and learn which ones the broker supports. It advertises only the
commands it implements more than one version of (today only `Publish` v1–v2); a
v1-only command is already covered by the baseline, and advertising a command
key the broker's release does not define terminates the broker's stream
connection process. The broker replies with a per-command
`minVersion`/`maxVersion` range; the client uses it to decide, for example,
whether it may send `Publish` v2 (per-message filter values).

**Purpose:**
- Negotiate per-command protocol versions
- Enable newer command versions only when the broker supports them

**Key/Response:** `0x001b` / `0x801b`

> **Fallback:** the command was added in RabbitMQ 3.11. `Connection::create()`
> reads the broker's `version` from the `PeerProperties` reply and skips the
> exchange entirely below 3.11 (older brokers may answer an unknown frame by
> closing the connection). When the step is skipped, times out, or is rejected,
> the connection falls back to protocol version 1 for every command and setup
> still succeeds.

## High-Level Connection (Connection::create)

For most use cases, use the high-level `Connection::create()` method which handles the entire handshake automatically:

```php
use CrazyGoat\RabbitStream\Client\Connection;

// Simple connection with defaults
$connection = Connection::create();

// Full connection with all parameters
$connection = Connection::create(
    host: '127.0.0.1',
    port: 5552,
    user: 'guest',
    password: 'guest',
    vhost: '/',
    requestedFrameMax: 1048576,  // 1MB max frame size
    requestedHeartbeat: 60       // 60 second heartbeat
);
```

The `Connection::create()` method:
1. Establishes TCP connection to port 5552
2. Performs all 6 handshake steps automatically (the last one is skipped on brokers older than RabbitMQ 3.11)
3. Negotiates frameMax and heartbeat values
4. Returns a ready-to-use Connection object

### Automatic reconnect (opt-in)

By default a connection is single-use: a lost socket surfaces as
`ConnectionException` and the application creates a new connection and new
producers and consumers. Passing a
[`ReconnectSettings`](../api-reference/value-objects.md#reconnectsettings) as the
last argument of `create()` changes that:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;

$connection = Connection::create(
    reconnect: new ReconnectSettings(maxAttempts: 10, maxElapsedSeconds: 60.0),
);
```

When the loss is detected, the next operation dials the same address with the
same TLS options and replays the whole handshake above — SASL, Tune, Open and
the version exchange included — so the new socket has the same credentials,
frame caps, heartbeat and command versions as the first one. Producers are then
marked stale (the next publish re-declares the same name) and consumers
subscription-lost (the next read re-subscribes from the last processed offset).
A consumer `read()` retries inside its own timeout; a publish that meets the
lost socket throws once and is never resent, because its outcome is unknown.
The recovery is bounded by the settings and never runs forever. A
server-initiated `Close` is not recovered. See the
[Reconnect guide](reconnect.md#automatic-reconnect-opt-in) for the full rules.

### Load balancers, the address resolver and the advertised address

A broker behind a load balancer can be reached at an address other than the one
it advertises for later connections. The Open response can carry
`advertised_host` and `advertised_port` for that case, and the client reads
them: `Connection::getAdvertisedHost()` and `Connection::getAdvertisedPort()`
return them, or `null` when the broker sends none. The client does not follow
the advertised address on its own.

To choose the address that the **initial** connection dials, pass an
`AddressResolverInterface` to `Connection::create()`. The resolver runs once,
before the socket opens, with the host and port the caller named, and returns
the host and port to dial instead:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Contract\AddressResolverInterface;

$resolver = new class implements AddressResolverInterface {
    public function resolve(string $host, int $port): array
    {
        // The application names the load balancer; the initial connection goes to one node.
        return $host === 'streams.example.com' ? ['10.0.1.12', 5552] : [$host, $port];
    }
};

$connection = Connection::create(
    host: 'streams.example.com',
    port: 5552,
    addressResolver: $resolver,
);
```

`null` (the default) dials the caller's address unchanged, so an application
that passes no resolver keeps today's behaviour. A resolver that changes the
host leaves the TLS peer name at the caller's host when `TlsConfig` sets no
`peerName`, so the certificate is still checked against the name the caller
used (see [Security and TLS](security-and-tls.md#tls-transport)). A value that is
not a host and a port between 1 and 65535 raises `InvalidArgumentException`
before the socket opens, and a change is logged at `debug` level when the
connection has a logger.

To connect to the address a broker advertised, read it from an existing
connection and use it in the resolver of the next one:

```php
$host = $connection->getAdvertisedHost();
$port = $connection->getAdvertisedPort();
```

Keep this **address resolver** apart from the super-stream **partition
resolver**: the address resolver maps a broker address for the initial socket,
while the partition resolver ([RoutingStrategy](super-streams.md#routing))
decides which partition of a super stream a message goes to. They share no code
and have nothing else in common.

## Low-Level Connection (StreamConnection)

For advanced use cases or protocol debugging, use the low-level `StreamConnection` class to perform the handshake manually:

```php
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Request\PeerPropertiesRequestV1;
use CrazyGoat\RabbitStream\Request\SaslHandshakeRequestV1;
use CrazyGoat\RabbitStream\Request\SaslAuthenticateRequestV1;
use CrazyGoat\RabbitStream\Response\TuneResponseV1;
use CrazyGoat\RabbitStream\Request\OpenRequestV1;
use CrazyGoat\RabbitStream\Request\ExchangeCommandVersionsRequestV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\Response\SaslHandshakeResponseV1;
use CrazyGoat\RabbitStream\Response\SaslAuthenticateResponseV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Response\ExchangeCommandVersionsResponseV1;
use CrazyGoat\RabbitStream\VO\CommandVersion;

// 1. Create and connect
$stream = new StreamConnection('127.0.0.1', 5552);
$stream->connect();

// RabbitMQ caps incoming frames at stream.initial_frame_max (8192 by default)
// for the whole handshake, regardless of what is negotiated at Tune, so seed
// the pre-Open ceiling before the first handshake frame is sent.
$stream->setPreOpenMaxFrameSize(StreamConnection::DEFAULT_INITIAL_FRAME_SIZE);

// 2. PeerProperties
$stream->sendMessage(new PeerPropertiesRequestV1());
$peerResponse = $stream->readMessage();
assert($peerResponse instanceof PeerPropertiesResponseV1);

// 3. SaslHandshake
$stream->sendMessage(new SaslHandshakeRequestV1());
$handshakeResponse = $stream->readMessage();
assert($handshakeResponse instanceof SaslHandshakeResponseV1);

// Verify PLAIN is supported
$mechanisms = $handshakeResponse->getMechanisms();
if (!in_array('PLAIN', $mechanisms, true)) {
    throw new AuthenticationException('PLAIN mechanism not supported');
}

// 4. SaslAuthenticate
$stream->sendMessage(new SaslAuthenticateRequestV1('PLAIN', 'guest', 'guest'));
$authResponse = $stream->readMessage();
assert($authResponse instanceof SaslAuthenticateResponseV1);

// 5. Tune (server sends TuneRequestV1 first)
$tune = $stream->readMessage();
assert($tune instanceof TuneRequestV1);

// Send TuneResponse with negotiated values
$negotiatedFrameMax = min($tune->getFrameMax(), 1048576);
$negotiatedHeartbeat = min($tune->getHeartbeat(), 60);
$stream->sendMessage(new TuneResponseV1($negotiatedFrameMax, $negotiatedHeartbeat));

if ($negotiatedFrameMax > 0) {
    $stream->setMaxFrameSize($negotiatedFrameMax);
}

// Deliver frames (key 0x0008) are NOT bounded by frame_max on the broker
// side — a stream chunk is sent whole. Give them their own, larger cap
// instead of reusing $negotiatedFrameMax (default: 64MB either way).
$stream->setMaxDeliverFrameSize(StreamConnection::DEFAULT_MAX_DELIVER_FRAME_SIZE);

// 6. Open
$stream->sendMessage(new OpenRequestV1('/'));
$openResponse = $stream->readMessage();
assert($openResponse instanceof OpenResponseV1);

// Open completed, so the pre-Open ceiling no longer applies. Outgoing frames
// are now bound by the negotiated frame_max: larger frames fail fast
// (InvalidArgumentException, before anything is written) instead of being
// written and having the broker close the connection.
$stream->setOutgoingMaxFrameSize($negotiatedFrameMax);
// The setters are independent: lift the pre-Open ceiling explicitly now that
// Open has completed.
$stream->setPreOpenMaxFrameSize(0);

// 7. ExchangeCommandVersions (optional, RabbitMQ 3.11+). Skip it on an older
// broker: RabbitMQ <= 3.10 may close the connection on an unknown frame.
$stream->sendMessage(new ExchangeCommandVersionsRequestV1([
    new CommandVersion(key: 0x0002, minVersion: 1, maxVersion: 2), // Publish
]));
$versionsResponse = $stream->readMessage();
if ($versionsResponse instanceof ExchangeCommandVersionsResponseV1) {
    // Store the broker's ranges; StreamConnection::supportsCommandVersion()
    // assumes v1 for anything not listed.
    $ranges = [];
    foreach ($versionsResponse->getCommands() as $command) {
        $ranges[$command->getKey()] = $command;
    }
    $stream->setCommandVersions($ranges);
}

// Connection is now ready!
```

**When to use low-level API:**
- Protocol debugging or learning
- Custom authentication flows
- Fine-grained control over negotiation
- Implementing non-standard connection logic

## Graceful Close

### Client-Initiated Close

To gracefully close a connection, send a `CloseRequestV1` and wait for the server's acknowledgment:

```php
use CrazyGoat\RabbitStream\Request\CloseRequestV1;
use CrazyGoat\RabbitStream\Response\CloseResponseV1;

// Send close request with code and reason
$stream->sendMessage(new CloseRequestV1(0, 'Normal shutdown'));
$response = $stream->readMessage();

if ($response instanceof CloseResponseV1) {
    // Server acknowledged close
    $stream->close();  // Close the socket
}
```

The high-level `Connection` class handles this automatically:

```php
$connection->close();  // Closes producers, consumers, sends CloseRequestV1
```

### Server-Initiated Close

The server can initiate a close at any time by sending a `Close` frame (key `0x0016`). The client must:
1. Read the close request (contains correlationId, code, reason)
2. Send a `CloseResponseV1` with OK status
3. Close the socket

This is handled automatically by `StreamConnection::dispatchServerPush()` when using `readMessage()` or `readLoop()`.

When the server closes the connection, the client throws `ConnectionException`. A `request()` or `readMessage()` call throws it when the Close frame arrives during the call. A `readLoop()` call returns without an exception when the Close frame arrives. The next call on the connection throws it. The message names the code and the reason. Every later call on the closed connection throws the same exception. Call `getServerCloseCode()` and `getServerCloseReason()` on the exception to read the values. Both return `null` when the client did not receive a Close frame.

### Destructor Auto-Cleanup

Both `Connection` and `StreamConnection` have destructors that automatically close the connection if not already closed:

```php
// In Connection::__destruct()
if (!$this->closed) {
    try {
        $this->close();
    } catch (\Throwable $e) {
        // Log error but don't throw from destructor
    }
}

// In StreamConnection::__destruct()
$this->close();
```

**Best practices for cleanup:**
1. Always call `close()` explicitly when done
2. Close producers and consumers before closing the connection
3. Use try/finally to ensure cleanup happens even on errors

## Error Scenarios

### Authentication Failure (0x08)

Occurs when credentials are invalid:

```php
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

// SaslAuthenticate answers a non-OK response code; readMessage() asserts it
// during deserialization and throws ProtocolException, so catch that.
try {
    $response = $stream->readMessage();
} catch (ProtocolException $e) {
    if ($e->getResponseCode() === ResponseCodeEnum::AUTHENTICATION_FAILURE) {
        throw new AuthenticationException('Invalid username or password', previous: $e, responseCode: $e->getResponseCode());
    }
    throw $e;
}
```

**Response Code:** `0x08` (AUTHENTICATION_FAILURE)

### Virtual Host Access Failure (0x0c)

Occurs when the user doesn't have access to the requested virtual host:

```php
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

// Open answers a non-OK response code; readMessage() asserts it during
// deserialization and throws ProtocolException, so catch that.
try {
    $response = $stream->readMessage();
} catch (ProtocolException $e) {
    if ($e->getResponseCode() === ResponseCodeEnum::VIRTUAL_HOST_ACCESS_FAILURE) {
        throw new AuthenticationException('Access denied to virtual host', previous: $e, responseCode: $e->getResponseCode());
    }
    throw $e;
}
```

**Response Code:** `0x0c` (VIRTUAL_HOST_ACCESS_FAILURE)

### Connection Timeout

Socket operations can timeout. The library throws `TimeoutException`:

```php
use CrazyGoat\RabbitStream\Exception\TimeoutException;

try {
    $response = $stream->readMessage(timeout: 30.0);
} catch (TimeoutException $e) {
    // Handle timeout - server may be slow or unresponsive
}
```

### Frame Too Large

#### Broker-reported `FRAME_TOO_LARGE` response (0x0e)

The broker returns this response code when it rejects a frame sent by the client because it exceeds the negotiated `frameMax`:

```php
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

// The broker reports a rejected frame with a non-OK response code; the client
// raises it as a ProtocolException during deserialization.
try {
    $response = $stream->readMessage();
} catch (ProtocolException $e) {
    if ($e->getResponseCode() === ResponseCodeEnum::FRAME_TOO_LARGE) {
        throw new ProtocolException('Frame size exceeded maximum allowed', previous: $e, responseCode: $e->getResponseCode());
    }
    throw $e;
}
```

**Response Code:** `0x0e` (FRAME_TOO_LARGE)

#### Client-side: oversized incoming frame

Separately, the client throws `ConnectionException` when it receives an
oversized *incoming* frame. The exception ("Frame size N exceeds maximum
allowed M") comes from `readFrame()`/`readLoop()` and closes the connection —
except for Deliver frames (key `0x0008`), which the broker does not bound by
`frame_max` at all (a stream chunk is sent whole) and which are therefore
checked against the separate, larger `maxDeliverFrameSize` instead of
`maxFrameSize`. See
[Performance Tuning → Deliver frames need their own cap](../advanced/performance-tuning.md#setmaxdeliverframesize--deliver-frames-need-a-separate-larger-cap).

#### Client-side: oversized outgoing frame

The client also rejects an oversized *outgoing* frame up front in `sendFrame()`
with `CrazyGoat\RabbitStream\Exception\InvalidArgumentException`, before
anything is written to the socket — the connection is left connected and
usable, so there is no need to reconnect after catching it.

### Socket Errors

Connection errors throw `ConnectionException`:

```php
use CrazyGoat\RabbitStream\Exception\ConnectionException;

try {
    $stream->connect();
} catch (ConnectionException $e) {
    // Handle connection failure
    echo $e->getMessage();  // "Cannot connect to 127.0.0.1:5552: ..."
}
```

## Server-Push Frames

During the connection lifecycle, the server may send unsolicited frames:

### Heartbeat (0x0017)

The server sends periodic heartbeat frames to check connection health. The client must echo them back immediately:

```
Server → Client: Heartbeat (0x0017)
Client → Server: Heartbeat (0x0017)  [echo]
```

This is handled **transparently** by `StreamConnection::readMessage()` - you never see heartbeat frames in your code.

### Transparent Handling

The `readMessage()` method uses an internal loop to handle server-push frames:

```
readMessage():
    while (true):
        wait for data via stream_select()
        frame = readFrame()
        if frame.key is server-push (0x0003/0x0004/0x0008/0x0010/0x0016/0x0017/0x001a):
            dispatch(frame) → handle heartbeat, close, etc.
            continue        → keep reading
        else:
            return frame    → give caller the response
```

This means:
- Heartbeats are automatically echoed
- Server-initiated closes are handled
- Publish confirms/errors are dispatched to callbacks
- Your code only sees the responses it expects

## Connection State Summary

| State | Description | Transitions |
|-------|-------------|-------------|
| START | Initial state | → CONNECTED (TCP connect) |
| CONNECTED | TCP established | → PROPERTIES (PeerProperties) |
| PROPERTIES | Capabilities exchanged | → SASL_HANDSHAKE (SaslHandshake) |
| SASL_HANDSHAKE | Mechanisms known | → AUTHENTICATED (SaslAuthenticate) |
| AUTHENTICATED | User authenticated | → TUNED (Tune) |
| TUNED | Parameters negotiated | → OPEN (Open) |
| OPEN | Ready for use | → START (opt-in reconnect after a socket loss), → CLOSED (Close) |
| CLOSED | Connection terminated | - (a server-initiated Close and `close()` are final; a socket loss is not) |

## See Also

- [Connection & Authentication Protocol](../protocol/connection-auth.md) - Detailed protocol reference
- [Connection Management Commands](../protocol/connection-management-commands.md) - Command reference
- [Low-Level Protocol Example](../examples/low-level-protocol.md) - Working code example

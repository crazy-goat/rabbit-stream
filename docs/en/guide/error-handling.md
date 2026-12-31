# Error Handling

RabbitStream provides comprehensive error handling through response codes, a structured exception hierarchy, and clear patterns for handling failures. This guide covers all aspects of error handling in the library.

## Overview

The RabbitMQ Stream protocol communicates errors through:

1. **Response Codes** - Numeric codes in every server response indicating success or failure
2. **Exceptions** - PHP exceptions thrown for protocol errors, connection failures, and invalid operations
3. **Confirmation Status** - Asynchronous publish confirmations that may contain error information

Understanding these mechanisms is essential for building robust stream applications.

## Response Code Reference

Every response from the server includes a response code. See the [ResponseCodeEnum reference](../api-reference/enums.md#response-codes-table) for the complete, authoritative list and descriptions.

### Working with Response Codes

```php
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

// Check if a code represents success
$code = ResponseCodeEnum::OK;
if ($code->isSuccess()) {
    echo "Operation successful!";
}

// Check if a code represents an error
$code = ResponseCodeEnum::STREAM_NOT_EXIST;
if ($code->isError()) {
    echo "Error: " . $code->getMessage(); // "Stream does not exist"
}

// Convert integer to enum
$code = ResponseCodeEnum::fromInt(0x02); // Returns STREAM_NOT_EXIST
```

## Exception Hierarchy

RabbitStream uses a structured exception hierarchy that allows precise error handling:

```
RabbitStreamExceptionInterface (interface, extends \Throwable)
├── RabbitStreamException (extends \RuntimeException; never thrown directly)
│   ├── ProtocolException (has ResponseCodeEnum)
│   │   ├── AuthenticationException
│   │   └── UnexpectedResponseException (has expected/actual class info)
│   ├── ConnectionException
│   │   └── TimeoutException
│   ├── DeserializationException
│   ├── NoRouteForKeyException
│   └── UnsupportedPlatformException
├── InvalidArgumentException (extends \InvalidArgumentException)
└── LengthException (extends \LengthException)
```

Every throwable the library raises implements `RabbitStreamExceptionInterface`,
so a single `catch (RabbitStreamExceptionInterface $e)` around a publish or
consume loop is enough — `src/` never throws a *bare* native class
(`\Exception`, `\ValueError`, `\LengthException`); the only native classes it
raises are its own `InvalidArgumentException` and `LengthException`, which
extend the native ones and implement the interface. A unit test enforces that
(`tests/Exception/ExceptionHierarchyTest.php`).

> **Important — the two native-shadowing exceptions are not
> `RabbitStreamException`s.** `InvalidArgumentException` extends the native
> `\InvalidArgumentException` and `LengthException` extends the native
> `\LengthException`; both only implement `RabbitStreamExceptionInterface`.
> A `catch (RabbitStreamException $e)` therefore does **not** catch either of
> them, and a malformed argument or an oversize payload can slip past a handler
> that looks like it covers the library. Catch them explicitly, or catch the
> interface for one clause that covers everything:
>
> ```php
> use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
> use CrazyGoat\RabbitStream\Exception\LengthException;
> use CrazyGoat\RabbitStream\Exception\RabbitStreamException;
> use CrazyGoat\RabbitStream\Exception\RabbitStreamExceptionInterface;
>
> // One clause for every library failure — including the two below.
> try {
>     $producer->send($message);
> } catch (RabbitStreamExceptionInterface $e) {
>     // ...
> }
>
> // Or catch specific types. The base class alone is not enough:
> try {
>     $producer->send($message);
> } catch (InvalidArgumentException | LengthException $e) {
>     // argument / payload-size error
> } catch (RabbitStreamException $e) {
>     // every runtime failure
> }
> ```

`InvalidArgumentException` and `LengthException` extend their native namesakes
on purpose: joining the hierarchy is not a BC break, so code that already
catches `\InvalidArgumentException` (or `\LogicException`) keeps working.

### Base Exception: `RabbitStreamException`

The base class for every exception the library throws. It is never thrown
directly — a concrete subclass is — and it does **not** cover the two
native-shadowing exceptions above. Catching it handles any other RabbitStream
error:

```php
use CrazyGoat\RabbitStream\Exception\RabbitStreamException;

try {
    $producer->send($message);
    $producer->waitForConfirms(timeout: 5.0);
} catch (RabbitStreamException $e) {
    // Handle any RabbitStream error
    error_log("RabbitStream error: " . $e->getMessage());
}
```

### ProtocolException

Thrown when the server returns an error response code. Contains the response code for programmatic handling:

> A non-OK response code is normally thrown during deserialization rather than
> returned as a response value. The exception is `SASL_CHALLENGE`:
> `SaslAuthenticateResponseV1` returns it as a response object for
> challenge-response SASL mechanisms; see the
> [authentication challenge flow](../protocol/connection-auth.md#3-saslauthenticate-0x0013).
> For the correlated request/response methods whose reply carries a top-level
> response code, that code is asserted **during deserialization** — by
> `SimpleCorrelatedResponseV1::fromStreamBuffer()` for the shared response
> classes and by `CommandTrait::assertResponseCodeOk()` in the hand-written
> ones — which throws `ProtocolException` before the response object reaches
> your code. That is why you will not find
> `$response->getResponseCode()` on those responses: most response classes do
> not define it, and a check such as
> `if ($response->getResponseCode() !== ResponseCodeEnum::OK)` could never run.
> Catch the exception and read the code from `$e->getResponseCode()` instead.
> (A few correlated replies have no single top-level code — e.g. `Metadata`
> reports a per-stream code through `StreamMetadata::getResponseCode()`, an
> `int` you check after the call.) The rule is documented as
> `@throws ProtocolException` on the
> [`Connection`](../api-reference/connection.md) methods that send a request
> and read a correlated response.

```php
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

try {
    $connection->createProducer('non-existent-stream'); // declares the publisher
} catch (ProtocolException $e) {
    $code = $e->getResponseCode();
    
    if ($code === ResponseCodeEnum::STREAM_NOT_EXIST) {
        // Create the stream first
        $connection->createStream('non-existent-stream');
    } elseif ($code === ResponseCodeEnum::ACCESS_REFUSED) {
        // Log permission error
        error_log("Permission denied for stream");
    }
}
```

`ProtocolException` is also raised for a frame whose 2-byte command key matches
no known command — junk on the wire, or a command introduced by a newer
RabbitMQ. `getResponseCode()` returns `null` in that case, because the frame was
never decoded far enough to have one:

```php
use CrazyGoat\RabbitStream\Exception\ProtocolException;

try {
    $consumer->read();
} catch (ProtocolException $e) {
    // e.g. "Unknown stream protocol command code: 0x8099"
    if ($e->getResponseCode() === null) {
        error_log('Undecodable frame: ' . $e->getMessage());
    }
}
```

#### AuthenticationException

Specialized `ProtocolException` thrown in two cases. `Connection::renewCredentials()`
throws it when the broker rejects the new password: `getResponseCode()` returns the
code and the socket is closed, see [Renew Credentials](security-and-tls.md#renew-credentials-oauth-2).
`Connection::create()` throws it when the broker's SASL handshake does not advertise
the selected mechanism (`PLAIN` by default). The client then aborts before sending
credentials:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;

try {
    // Connection::create() performs the full handshake, including SASL
    $connection = Connection::create(
        host: '127.0.0.1',
        port: 5552,
        user: $username,
        password: $password,
    );
} catch (AuthenticationException $e) {
    // "PLAIN SASL mechanism not supported by server" — server misconfiguration
    echo "Authentication unavailable: " . $e->getMessage();
}
```

Wrong credentials at `create()` are **not** this exception. The broker answers a bad SASL
authenticate with `AUTHENTICATION_FAILURE`, which surfaces as a
`ProtocolException` carrying that `ResponseCodeEnum` — catch it explicitly to
tell "bad password" apart from "the server cannot authenticate us at all":

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

try {
    $connection = Connection::create(
        host: '127.0.0.1',
        port: 5552,
        user: $username,
        password: $password,
    );
} catch (AuthenticationException $e) {
    // Handshake does not offer PLAIN at all.
} catch (ProtocolException $e) {
    if ($e->getResponseCode() === ResponseCodeEnum::AUTHENTICATION_FAILURE) {
        // Wrong username or password.
    } else {
        throw $e;
    }
}
```

#### UnexpectedResponseException

Thrown when the response type doesn't match expectations. Useful for debugging protocol issues:

```php
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;

try {
    // Thrown when the server answers a request with an unexpected
    // response class (e.g. after a protocol version mismatch)
    $connection->deleteStream('my-stream');
} catch (UnexpectedResponseException $e) {
    echo "Expected: " . $e->getExpectedClass();
    echo "Got: " . $e->getActualClass();
}
```

### ConnectionException

Thrown for TCP connection failures, socket errors, and connection state issues:

```php
use CrazyGoat\RabbitStream\Exception\ConnectionException;

try {
    $connection = new StreamConnection('invalid.host', 5552);
    $connection->connect();
} catch (ConnectionException $e) {
    // Handle connection failure
    echo "Cannot connect: " . $e->getMessage();
}
```

#### A connection closed mid-frame cannot be retried

Every read and write is driven by a non-blocking `stream_select()` with a
deadline (the `socketTimeout` of `Connection::create()`, 30 s by default). With
heartbeats on, each received byte restarts the read deadline. When
the deadline expires with **part of a frame** already read or written, the
client closes the connection and throws `ConnectionException` — the consumed
bytes cannot be put back on the socket, and the peer cannot resynchronise
mid-frame, so continuing would mean parsing payload as framing.

```php
try {
    $messages = $consumer->read(timeout: 5.0);
} catch (TimeoutException $e) {
    // Nothing was in flight: the connection is still usable, just retry.
} catch (ConnectionException $e) {
    // Framing was lost (or the peer went away): re-establish the connection
    // with Connection::create() and re-create producers/consumers.
}
```

Catch order matters: `TimeoutException` extends `ConnectionException`.

#### A socket with a descriptor number of 1024 or higher

The client waits for I/O with `stream_select()`. The `select(2)` system call
cannot wait on a socket whose descriptor number is at or above `FD_SETSIZE`
(1024 on the tested builds). An application that keeps about 1023 or more files
and sockets open reaches this number. No error follows: such a connection works,
and no extension is needed.

When `stream_select()` reports the limit, the connection switches once, for the
life of that socket, to polling: it tries the non-blocking read or write and
sleeps between the tries. The sleep grows from 50 µs to 10 ms and returns to
50 µs after progress. A reconnect decides again for the new socket. The client
logs one `notice`, and your error handler receives the PHP warning of the first
failed `stream_select()` once per socket.

Polling costs more than `stream_select()`:

- **CPU:** a connection that waits idle uses 0.2% to 0.5% of one core.
- **Latency:** after an idle stretch, data can be noticed up to 10 ms late.

Exceptions, heartbeats, `socketTimeout` and the other timeouts stay as they are,
with one difference on TLS. When a write timeout expires while the socket accepts
nothing, the client closes the connection and throws `ConnectionException`, not
`TimeoutException`, because a part of the frame can already be in an encrypted
record. This applies to the `sendFrame()` timeout and to `socketTimeout`, so
also to a publish or a heartbeat without a timeout of its own. With
`stream_select()` the same expiry, before the write starts, gives
`TimeoutException` and keeps the connection. To avoid polling, keep the number of open
descriptors low, or connect before the application opens many files.

#### Server-initiated close

The broker can close the connection with a Close frame. The frame carries a
code and a reason text. The client throws `ConnectionException` and keeps both
values. Its message has the form `Connection closed by server: code=<code>,
reason=<reason>`.

```php
try {
    $response = $stream->readMessage();
} catch (ConnectionException $e) {
    if ($e->getServerCloseCode() !== null) {
        error_log(sprintf(
            'Broker closed the connection: code=%d, reason=%s',
            $e->getServerCloseCode(),
            $e->getServerCloseReason()
        ));
        // Re-establish the connection with Connection::create().
    }
}
```

`getServerCloseCode()` returns `null` for a `ConnectionException` that the
client did not get from a Close frame.

#### TLS peer rejection

With TLS 1.3, `connect()` can succeed before the broker checks the client certificate.
The broker then sends a TLS alert and closes the connection. The first read fails. The
exception message starts with `TLS peer rejected the connection:` and names the alert,
for example `alert certificate required`.

```php
try {
    $connection->connect();
    $connection->readFrame(5.0);
} catch (ConnectionException $e) {
    if (str_starts_with($e->getMessage(), 'TLS peer rejected the connection:')) {
        // The broker rejected the client certificate. Check the certificate and its key.
    }
}
```

#### Publisher/subscription id exhaustion

`ConnectionException` is also thrown when all 256 publisher (or subscription)
ids of a connection are taken — the ids are a uint8 on the wire. Closing a
producer or consumer hands its id back, so this only happens with 256 of them
alive at once. See [Connection](../api-reference/connection.md#publisher-and-subscription-ids-are-a-per-connection-resource).

#### TimeoutException

Specialized `ConnectionException` for timeout scenarios:

```php
use CrazyGoat\RabbitStream\Exception\TimeoutException;

// Low-level API: readMessage() throws TimeoutException when no response
// frame arrives in time
$response = $stream->readMessage(timeout: 5.0);
```

> The high-level API surfaces timeouts through `Producer::waitForConfirms()`
> — it throws `TimeoutException` when confirmations do not arrive within
> the given timeout (see [Publishing Guide](publishing.md)).
>
> **Reading does not throw on an elapsed timeout.** `Consumer::read()`
> returns an empty array and `Consumer::readOne()` returns `null` when their
> `$timeout` expires. `readLoop()` (`Connection` and `StreamConnection`)
> returns the number of frames dispatched, `0` when none arrived. None of
> them throws `TimeoutException` for the elapsed timeout. They throw it only
> when a reply they must send cannot be written within the socket timeout
> (heartbeat echo, server-close acknowledgement and ConsumerUpdate reply for
> all three; credit and auto-commit `StoreOffset` for `read()`/`readOne()`
> only), or, for `read()`/`readOne()`, when a re-subscribe request gets no
> reply in time. An empty result is therefore not an error and not
> end-of-stream.
>
> **Other sources of `TimeoutException`:**
>
> - `Connection::create()`: the handshake gets no reply in time.
> - Every request/response method of `Connection`: the response does not
>   arrive in time.
> - `Producer::send()`, `sendBatch()`, `sendBatchCompressed()`, `sendWithFilter()`: a write or
>   back-pressure drain times out. `Producer::waitForConfirms()` and
>   `Producer::close()` can time out too.
> - `Consumer::storeOffset()` and `Consumer::close()`: the write or the
>   reply times out.
>   `Consumer::queryOffset()` times out when the response does not arrive,
>   and `Consumer::drain()` when a withheld credit frame cannot be written.
> - `Producer::querySequence()`: the response does not arrive in time.
> - `SuperStreamConsumer` and `SuperStreamProducer` methods throw it in the
>   same cases as the per-partition method they delegate to.

A `send()` that throws does **not** count the message as pending, so a later
`waitForConfirms()` is not blocked by a message the broker never received.

### DeserializationException

Thrown when frame parsing fails, indicating protocol corruption or version mismatch.
It also covers a malformed AMQP payload inside an otherwise valid frame — a
message body the decoder refuses rather than silently repairs:

| Message | Meaning |
|---------|---------|
| `List8/List32/Map8/Map32 size mismatch: declared N bytes, elements consumed M` | The compound's `size` field disagrees with its elements. A lying size used to be accepted, leaving the cursor in the wrong place for whatever came next. |
| `Map8/Map32 count must be even ...` | An AMQP map counts keys and values separately, so an odd count cannot describe whole pairs. |
| `... declares N content bytes but only M remain in the frame` | The compound claims more bytes than the entry holds. |
| `Data section (0x75) must carry binary data, got array` | A Data section holding something other than binary. Previously dropped silently, leaving an empty body. |
| `Expected described type marker (0x00) ...` | The entry is not AMQP-framed at all — typically a raw body published before #413. Such entries can only be read as raw bytes, via `OsirisChunkParser::parseEntries()` and `ChunkEntry::getData()`. |
| `AMQP recursion depth limit exceeded (max N)` | Nesting deeper than the consumer's `maxDecodeDepth` (default 32). |

Because message decoding is lazy, these are thrown by the **accessor**
(`Message::getBody()`, `getApplicationProperties()`, ...), not by `read()`.

```php
use CrazyGoat\RabbitStream\Exception\DeserializationException;

try {
    // Low-level API
    $response = $stream->readMessage();
} catch (DeserializationException $e) {
    // Protocol error - connection may be corrupted
    error_log("Protocol deserialization error: " . $e->getMessage());
    $stream->close();
}
```

### NoRouteForKeyException

Thrown by the key routing strategy when the broker's Route response for a
routing key lists no partitions — no exchange binding matches the key. The
routing key and super stream that failed are carried on the exception:

```php
use CrazyGoat\RabbitStream\Exception\NoRouteForKeyException;

try {
    $producer->send($message, $routingKey);
} catch (NoRouteForKeyException $e) {
    error_log(sprintf(
        'No partition for key "%s" on super stream "%s"',
        $e->getRoutingKey(),
        $e->getSuperStream()
    ));
}
```

### UnsupportedPlatformException

Thrown when the library is loaded on a 32-bit PHP build. The protocol carries
uint32 and int64/uint64 fields — offsets, timestamps, chunk sizes — and
`unpack('N')`/`unpack('J')` return a float above `PHP_INT_MAX` there, which
would hand back offsets that are quietly wrong. Every entry point that decodes
wire data refuses to run instead; a 64-bit build is required.

### InvalidArgumentException

Thrown for invalid method arguments — an out-of-range integer, a non-UTF-8
string, an unknown partition or option. Catch it explicitly: because it extends
the native `\InvalidArgumentException` and not `RabbitStreamException`, a
`catch (RabbitStreamException)` will not see it (see the note in the hierarchy
above).

```php
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\RabbitStreamExceptionInterface;

$producer = $connection->createProducer('my-stream'); // unnamed producer

try {
    // Querying the sequence requires a named producer
    $producer->querySequence();
} catch (InvalidArgumentException $e) {
    echo "Invalid argument: " . $e->getMessage();
}

// Or widen the catch to every library throwable in one clause:
try {
    $producer->querySequence();
} catch (RabbitStreamExceptionInterface $e) {
    echo "RabbitStream argument error: " . $e->getMessage();
}
```

### LengthException

Thrown when a value is too long to be represented on the wire. Today that is a
single case: a payload larger than the AMQP 1.0 `vbin32` limit of 4294967295
bytes, whose 32-bit length prefix would wrap modulo 2^32 and corrupt framing.

```php
use CrazyGoat\RabbitStream\Exception\LengthException;

try {
    $producer->send($hugePayload);
} catch (LengthException $e) {
    // "AMQP 1.0 Data section payload exceeds the 4294967295-byte vbin32 limit"
}
```

Practical payloads hit the broker's frame-size limit long before this one; the
guard exists so oversize data fails loudly instead of silently.

## Common Error Scenarios

### Connection Establishment Errors

Errors during the 5-step connection handshake (TCP, PeerProperties, SASL, Tune, Open). The high-level `Connection::create()` performs all steps and throws on failure:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

function connectWithRetry(string $host, int $port, string $user, string $pass): ?Connection
{
    $maxRetries = 3;
    $retryDelay = 1; // seconds
    
    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
        try {
            return Connection::create(
                host: $host,
                port: $port,
                user: $user,
                password: $pass,
                vhost: '/'
            );
        } catch (ConnectionException $e) {
            // Network error - retryable
            if ($attempt < $maxRetries) {
                sleep($retryDelay);
                continue;
            }
            throw $e;
        } catch (AuthenticationException $e) {
            // Auth failure - not retryable
            error_log("Authentication failed: " . $e->getMessage());
            return null;
        } catch (ProtocolException $e) {
            $code = $e->getResponseCode();
            if ($code === ResponseCodeEnum::VIRTUAL_HOST_ACCESS_FAILURE) {
                error_log("Cannot access virtual host");
                return null;
            }
            throw $e;
        }
    }
    
    return null;
}
```

### Authentication Failures

Handle various authentication scenarios:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

try {
    // Authentication happens inside Connection::create()
    $connection = Connection::create(
        host: '127.0.0.1',
        port: 5552,
        user: $username,
        password: $password,
    );
} catch (AuthenticationException $e) {
    // Server's SASL handshake does not offer PLAIN at all
    echo "Authentication unavailable: " . $e->getMessage();
} catch (ProtocolException $e) {
    $code = $e->getResponseCode();
    
    switch ($code) {
        case ResponseCodeEnum::AUTHENTICATION_FAILURE:
            echo "Login failed. Please check your username and password.";
            break;
        case ResponseCodeEnum::SASL_MECHANISM_NOT_SUPPORTED:
            echo "Authentication mechanism not supported by server";
            break;
        case ResponseCodeEnum::VIRTUAL_HOST_ACCESS_FAILURE:
            echo "User cannot access this virtual host";
            break;
        case ResponseCodeEnum::ACCESS_REFUSED:
            echo "Access refused - check user permissions";
            break;
        default:
            throw $e;
    }
}
```

### Stream Operation Errors

Handle stream creation and deletion errors:

```php
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

function ensureStreamExists($connection, string $streamName): void
{
    try {
        $connection->createStream($streamName);
    } catch (ProtocolException $e) {
        $code = $e->getResponseCode();
        
        if ($code === ResponseCodeEnum::STREAM_ALREADY_EXISTS) {
            // Stream already exists - this is fine
            return;
        }
        
        if ($code === ResponseCodeEnum::PRECONDITION_FAILED) {
            // Stream exists with different parameters
            error_log("Stream exists with different configuration");
            throw $e;
        }
        
        if ($code === ResponseCodeEnum::ACCESS_REFUSED) {
            error_log("Permission denied creating stream");
            throw $e;
        }
        
        throw $e;
    }
}
```

### Publishing Errors

Handle producer creation and publish errors:

```php
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

// Creating a producer (declares the publisher)
try {
    $producer = $connection->createProducer('my-stream');
} catch (ProtocolException $e) {
    $code = $e->getResponseCode();
    
    if ($code === ResponseCodeEnum::STREAM_NOT_EXIST) {
        // Create stream first, then retry
        $connection->createStream('my-stream');
        $producer = $connection->createProducer('my-stream');
    } elseif ($code === ResponseCodeEnum::ACCESS_REFUSED) {
        error_log("No permission to publish to this stream");
    }
}

// Publishing (async errors surface in the onConfirm callback)
$producer = $connection->createProducer(
    'my-stream',
    onConfirm: function (ConfirmationStatus $status) {
        if (!$status->isConfirmed()) {
            $errorCode = $status->getErrorCode();
            $publishingId = $status->getPublishingId();
            error_log("Publish $publishingId failed with code: $errorCode");
        }
    }
);
```

### Consuming Errors

Handle subscription and consumer errors:

```php
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

// Creating a consumer (subscribes to the stream)
//
// Note: createConsumer() throws ProtocolException at subscribe time for any
// non-OK response code — the high-level Connection does not expose the raw
// response object. Inspect the code via $e->getResponseCode().
$consumer = null;
try {
    $consumer = $connection->createConsumer(
        'my-stream',
        OffsetSpec::first(),
        name: 'my-consumer-group'
    );
} catch (ProtocolException $e) {
    $code = $e->getResponseCode();

    if ($code === ResponseCodeEnum::SUBSCRIPTION_ID_ALREADY_EXISTS) {
        // A previous consumer still holds this subscription id on the broker.
        // The thrown createConsumer() never returned a Consumer object, so
        // there is nothing on this side to close. Re-subscribe with a fresh
        // subscription id (the high-level Connection allocates ids itself,
        // so simply retry createConsumer() — or, if the name collides with a
        // long-lived consumer, pick a unique consumer name).
        $consumer = $connection->createConsumer('my-stream', OffsetSpec::first(), name: 'my-consumer-group-2');
    } elseif ($code === ResponseCodeEnum::STREAM_NOT_EXIST) {
        error_log("Cannot subscribe - stream does not exist");
    } elseif ($code === ResponseCodeEnum::ACCESS_REFUSED) {
        error_log("No permission to consume from this stream");
    }
}

if ($consumer === null) {
    // STREAM_NOT_EXIST or ACCESS_REFUSED — nothing to consume from.
    return;
}

// Handling a missing offset on first consumer run
// (queryOffset() returns null rather than throwing — #467)
$storedOffset = $consumer->queryOffset();

if ($storedOffset === null) {
    // First time consuming - start from beginning or latest
    $consumer = $connection->createConsumer('my-stream', OffsetSpec::first()); // or OffsetSpec::last()
} else {
    // Resume one past the stored last processed offset (#930)
    $consumer = $connection->createConsumer('my-stream', OffsetSpec::offset($storedOffset + 1));
}
```

### Timeout Handling

Handle operation timeouts gracefully:

```php
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;

// High-level: waitForConfirms() throws TimeoutException when
// confirmations do not arrive in time
try {
    $producer->waitForConfirms(timeout: 10.0); // 10 second timeout
} catch (TimeoutException $e) {
    // Operation took too long
    // Decide: retry, reconnect, or fail
    
    // Option 1: Retry once
    try {
        $producer->waitForConfirms(timeout: 10.0);
    } catch (TimeoutException $e) {
        // Second timeout - give up
        throw new \RuntimeException("Operation timed out twice");
    }
} catch (ConnectionException $e) {
    // Connection lost - re-establish it (Connection::create) and
    // re-create the producer before continuing
}
```

For a reconnect pattern for a producer and a consumer, see [Reconnect](reconnect.md).

## Best Practices

### 1. Catch Specific Exceptions First

Always catch most specific exceptions before general ones:

```php
// Good
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\RabbitStreamException;

try {
    // operation
} catch (TimeoutException $e) {
    // Handle timeout specifically
} catch (ConnectionException $e) {
    // Handle connection error
} catch (RabbitStreamException $e) {
    // Handle any other RabbitStream error
}
```

### 2. Check ConfirmationStatus in Publish Callbacks

Always verify publish confirmations:

```php
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;

$producer = $connection->createProducer(
    'my-stream',
    onConfirm: function (ConfirmationStatus $status) {
        if (!$status->isConfirmed()) {
            // Handle publish failure
            $errorCode = $status->getErrorCode();
            $publishingId = $status->getPublishingId();
            
            // Log or retry
            error_log("Message $publishingId failed: code $errorCode");
        }
    }
);
```

### 3. Handle a Missing Offset Gracefully

First-time consumers need special handling. `queryOffset()` returns `null`
instead of throwing when nothing has been stored (`NO_OFFSET`, `0x13`):

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

function createConsumerWithOffsetFallback(
    Connection $connection,
    string $stream,
    string $consumerName
): \CrazyGoat\RabbitStream\Client\Consumer {
    // A temporary named consumer is enough to query the stored offset. It
    // returns null when nothing has been stored yet, so no exception handling
    // is needed.
    $probe = $connection->createConsumer($stream, OffsetSpec::first(), name: $consumerName);
    $stored = $probe->queryOffset();
    $probe->close();

    return $connection->createConsumer(
        $stream,
        $stored === null ? OffsetSpec::first() : OffsetSpec::offset($stored + 1),
        name: $consumerName
    );
}
```

### 4. Implement Graceful Shutdown

Always close connections properly:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Exception\RabbitStreamException;

function shutdown(Connection $connection, ?Producer $producer = null, ?Consumer $consumer = null): void
{
    try {
        $consumer?->close();
        $producer?->close();
        $connection->close();
    } catch (RabbitStreamException $e) {
        // Log but don't throw - we're shutting down anyway
        error_log("Error during shutdown: " . $e->getMessage());
    }
}
```

### 5. Log Exception Details

Include response codes and context in logs:

```php
try {
    $connection->createProducer($stream);
} catch (ProtocolException $e) {
    $code = $e->getResponseCode();
    $codeName = $code ? $code->name : 'UNKNOWN';
    $codeValue = $code ? $code->value : 'N/A';
    
    error_log(sprintf(
        "Failed to create producer for stream %s: %s (code: %d)",
        $stream,
        $codeName,
        $codeValue
    ));
}
```

### 6. Use Retry with Exponential Backoff

For transient errors, implement retry logic:

```php
function withRetry(callable $operation, int $maxRetries = 3, int $baseDelay = 1)
{
    $lastException = null;
    
    for ($i = 0; $i < $maxRetries; $i++) {
        try {
            return $operation();
        } catch (TimeoutException $e) {
            $lastException = $e;
            // Exponential backoff
            usleep($baseDelay * 1000000 * (2 ** $i));
        } catch (ConnectionException $e) {
            $lastException = $e;
            // Connection lost - re-establish it before retrying
            // (e.g. $connection = Connection::create(...))
        }
    }
    
    throw $lastException;
}
```

### 7. Distinguish Retryable vs Non-Retryable Errors

Some errors should not be retried:

```php
function isRetryableError(RabbitStreamException $e): bool
{
    if ($e instanceof AuthenticationException) {
        return false; // Auth failure won't fix itself
    }
    
    if ($e instanceof ProtocolException) {
        $code = $e->getResponseCode();
        
        // Non-retryable codes
        $nonRetryable = [
            ResponseCodeEnum::AUTHENTICATION_FAILURE,
            ResponseCodeEnum::ACCESS_REFUSED,
            ResponseCodeEnum::STREAM_ALREADY_EXISTS,
            ResponseCodeEnum::PRECONDITION_FAILED,
        ];
        
        if (in_array($code, $nonRetryable, true)) {
            return false;
        }
    }
    
    return true;
}
```

## Related Documentation

- [Connection Lifecycle](connection-lifecycle.md) - Understanding connection states and errors
- [Publishing](publishing.md) - Publisher creation and publish confirmations
- [Consuming](consuming.md) - Subscription management and offset handling
- [Error Handling Patterns Example](../examples/error-handling-patterns.md) - Complete working examples

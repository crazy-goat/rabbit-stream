# Reconnect

This guide shows how to recover a producer and a consumer after the connection to the broker is lost. The default is unchanged: the library does not reconnect by itself, and the application opens a new connection and creates the producers and consumers again. An opt-in mode lets the library do that work instead; the section [Automatic reconnect](#automatic-reconnect-opt-in) describes it, and the rest of this page keeps the manual pattern for the default connection.

## Automatic reconnect (opt-in)

Pass a [`ReconnectSettings`](../api-reference/value-objects.md#reconnectsettings) as the
last argument of `Connection::create()` and the library reopens a lost socket
itself. Nothing else in the application changes: the same `Connection`,
`Producer` and `Consumer` objects keep working.

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;

$connection = Connection::create(
    host: 'localhost',
    port: 5552,
    reconnect: new ReconnectSettings(
        maxAttempts: 10,
        maxElapsedSeconds: 60.0,
        initialBackoffSeconds: 0.2,
        maxBackoffSeconds: 2.0,
    ),
);
```

`null` (the default) means no automatic reconnect. Supplying the settings turns
it on, and the settings bound every recovery: at most `maxAttempts`
dial-and-handshake attempts, with exponential back-off from
`initialBackoffSeconds` up to `maxBackoffSeconds`, all inside a
`maxElapsedSeconds` wall-clock budget. The budget is enforced, not merely
checked between attempts: no attempt starts after it, and the dial and every
handshake read of the current attempt are capped by the time that is left, so
a broker that accepts TCP and then stops answering cannot hold the recovery far
past the budget (one I/O call already in progress may overshoot it). There is
no unbounded default; when the limits are exhausted the operation throws
`ConnectionException` with the last attempt's failure as `getPrevious()` and
the measured elapsed time in the message.

The settings cover a connection that was already open. The first
`Connection::create()` is not retried. A `createProducer()`, `createConsumer()` or
`queryOffset()` call made while the broker is still starting can throw
`ProtocolException`; see
[What Happens on Connection Loss](#what-happens-on-connection-loss). Producers and
consumers that already exist retry `STREAM_NOT_AVAILABLE` when they recover.

The budget is separate from the timeout of the call that triggered the
recovery. A `read(timeout: 2)` can therefore wait longer than two seconds if
`maxElapsedSeconds` is larger; size the budget for the latency the caller can
tolerate.

### What is replayed

A recovery dials the same host, port and TLS options and runs the whole
handshake again — `PeerProperties`, SASL PLAIN, `Tune`, `Open` and the
optional `ExchangeCommandVersions`. Authentication therefore runs again with
the same credentials, and the frame caps, heartbeat interval and command
versions are negotiated for the new socket.

A redial reuses the address resolved for the initial connection: the
`AddressResolverInterface` runs exactly once, when `Connection::create()`
opens the first socket, and is not called again for a recovery. A
load-balanced application that wants a fresh choice of node has to create a
new `Connection`.

Then the application state on that connection is repaired lazily, through the
same paths that already handle a `MetadataUpdate`:

- **Producers** are marked stale. The next `send()`, `sendBatch()`,
  `sendBatchCompressed()` or `sendWithFilter()` re-runs `DeclarePublisher` with the same name, so a
  named producer continues above the sequence stored by the broker.
- **Consumers** are marked subscription-lost. The next `read()` or `readOne()`
  re-subscribes from the last processed offset. A `read()` that discovers the
  loss retries its wait on the new socket within its own timeout, so a
  consumer loop keeps running without a new `Consumer` object. Unread chunks
  that were still buffered are dropped and delivered again from the resumed
  offset, so consumption stays at-least-once.
- **Super-stream producers and consumers** use the same connection, so their
  partition producers and consumers recover through the same path. The
  reconnect also marks their partition lists stale: the next publish or read
  re-resolves the topology on the new socket, subscribing new partitions and
  dropping vanished ones, because a change made during the outage never
  arrives as a `MetadataUpdate` on the new socket (#1131).

### Replicated streams

Use `ReconnectSettings` for consumers of replicated streams. A leader election
drops their subscriptions, and the recovery sends `StreamStats` and `Subscribe`
requests while the election can still run. RabbitMQ 4.4.2 closes the client
connection when such a request meets a stopping stream member. The probe that
runs after the `MetadataUpdate` does not report that error; the next operation
finds the closed socket. With `ReconnectSettings` that operation reconnects and
the consumer resumes. Without it, the operation throws `ConnectionException`.

The library sends one probe per stream for each `MetadataUpdate`, not one per
consumer, which lowers the number of requests during an election. It does not
remove the risk. See
[Consuming → Stream Deleted or Leader Moved](consuming.md#9-stream-deleted-or-leader-moved-metadataupdate).

### Lazy, not transparent

Recovery happens on the next operation, not in the middle of the call that
discovers the loss. The choice is deliberate:

- A **consumer read** is safe to retry: nothing is resent to the broker, and the
  re-subscribe resumes at the last processed offset. `read()` and `readOne()`
  therefore reconnect and retry within the timeout the caller gave them.
- A **publish** is not safe to retry. If the write reached the broker and only
  the confirm was lost, resending would store the message twice (an anonymous
  producer has no deduplication). The call that meets the dead socket throws
  `ConnectionException`; the *next* call reconnects and publishes normally.

So a producer loop should still catch `ConnectionException` once per loss, and
can simply retry the next message. Every publish that was in flight when the
socket went away is reported once through `onConfirm` with
`Producer::CONNECTION_LOST_ERROR_CODE` (`0x10000`), and is never resent by the
library.

### What is not recovered

- A **server-initiated `Close` on the application's own socket** is final. The
  broker ended the session on purpose; the stored code and reason stay readable
  through `ConnectionException::getServerCloseCode()` and
  `getServerCloseReason()`, and the next call reports the close instead of
  redialling. A Close frame that arrives on a socket opened by a *recovery
  attempt* is different: it belongs to that throwaway attempt, is retried like
  any other transport failure, and if the recovery gives up, its close code is
  forgotten so a later operation may dial again. A broker shutdown that sends
  `CONNECTION_FORCED` (`320`) to the application's socket is therefore not
  recovered by the library; a plain TCP drop is.
- `Connection::close()` ends recovery for good. It also drops the reconnect
  handler, so closing a producer or consumer on that connection cannot redial;
  operations after it throw `ConnectionException`; create a new connection
  instead. A standalone `Producer::close()` or `Consumer::close()` on a socket
  that is already known to be lost also never redials: it releases the local id
  and skips the broker release request, and a named consumer with auto-commit
  skips its final `StoreOffset` too. That last partial auto-commit batch is then
  not persisted, so a resume redelivers from the last stored offset
  (at-least-once, the same model as the rest of the consumer).
- A stream that was **deleted while the connection was down** is handled by the
  normal `MetadataUpdate` recovery on the new socket
  ([Consuming → Stream Deleted or Leader Moved](consuming.md#9-stream-deleted-or-leader-moved-metadataupdate)),
  not by the reconnect itself.

### Producer example

```php
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;

$connection = Connection::create(
    host: 'localhost',
    port: 5552,
    reconnect: new ReconnectSettings(maxAttempts: 10, maxElapsedSeconds: 60.0),
);
$producer = $connection->createProducer(
    'orders',
    name: 'order-writer',
    onConfirm: function (ConfirmationStatus $status): void {
        if (!$status->isConfirmed()) {
            // The publish outcome is unknown; decide whether to resend it.
            echo "publish {$status->getPublishingId()} failed: {$status->getErrorCode()}\n";
        }
    },
);

foreach ($orders as $order) {
    try {
        $producer->send($order);
    } catch (ConnectionException) {
        // The loss was discovered here; the next send() reconnects and
        // re-declares the same producer name. This message was not sent.
        $producer->send($order);
    }
}
$connection->close();
```

A named producer is strongly recommended: the broker then resumes the
publishing sequence, so a redelivery decision stays with the application.

### Consumer example

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;

$connection = Connection::create(
    host: 'localhost',
    port: 5552,
    reconnect: new ReconnectSettings(maxAttempts: 10, maxElapsedSeconds: 60.0),
);
$consumer = $connection->createConsumer('orders', OffsetSpec::first());

// processMessage() is a placeholder for your application code.
while (true) {
    // A lost socket is reopened inside read(); the subscription resumes from
    // the last processed offset, so no new Consumer object is needed.
    foreach ($consumer->read(timeout: 5.0) as $message) {
        processMessage($message);
    }
}
```

Add `storeOffset()` with a consumer name if the process can restart, so the
resume point survives the process as well as the socket.

## Credentials on a Reconnect

A reconnect uses the password of the last successful [`renewCredentials()`](security-and-tls.md#renew-credentials-oauth-2), or the password given to `create()`. With `credentialsProvider`, each attempt asks the provider.

## What Happens on Connection Loss

- A call that uses the lost connection throws `ConnectionException`.
- Each publish that is not confirmed yet fails once. Its `onConfirm` callback gets `Producer::CONNECTION_LOST_ERROR_CODE` (`0x10000`). (Tested: `tests/Client/ProducerTest.php`.)
- The broker keeps the stored offset of a named consumer and the stored sequence of a named producer. A new connection reads them back. The sequence resume is tested in `tests/E2E/NamedProducerResumeTest.php`. The consumer example below resumed from the stored offset after a broker restart in a manual check. It has no automated test.
- A message that was sent before the loss can be stored twice when the broker stored it but the confirm got lost. Make the consumer handle a repeated message. (Not tested.)

`TimeoutException` extends `ConnectionException`. Catch `TimeoutException` first when you handle a timeout in a different way. A timeout does not always mean that the connection is lost.

While the broker starts, `Connection::create()` fails with `ConnectionException`. Shortly after it succeeds, `queryOffset()`, `createProducer()` and `createConsumer()` can still throw `ProtocolException` with the response code `ResponseCodeEnum::STREAM_NOT_AVAILABLE`, because the stream is not ready yet. The snippets below retry this code and stop on any other `ProtocolException`.

This was checked by hand on a single RabbitMQ 4.4.2 node, with a stream that holds data, across `docker restart`, `docker kill` and `rabbitmqctl stop_app`/`start_app`. `Connection::create()` threw only `ConnectionException`. `streamStatus()` and `streamExists()` answered `OK` and `true` on every connection that opened. It has no automated test, and a cluster was not checked.

## Rules

1. Do not use the old `Connection` again after `ConnectionException`.
2. Call `Connection::create()` to open a new connection.
3. Create each producer and consumer again on the new connection.
4. Use the same `name` for a producer or a consumer, so that the broker keeps its state.
5. Create the stream once, outside the retry loop. Create it only when `streamStatus()` returns `STREAM_NOT_EXIST`. `streamExists()` also returns `false` for other codes, such as `STREAM_NOT_AVAILABLE` for a stream that exists.

## Reconnect a Producer

A named producer reads the last stored sequence when it starts. It continues from that value. See [Querying Sequence After Reconnect](publishing.md#querying-sequence-after-reconnect).

The `onConfirm` callback gets one `ConfirmationStatus` for each publish. A broker error, such as a `PublishError`, gives a status that is not confirmed. The snippet records that body and does not retry it. Decide in your application how to handle such a body.

```php
use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;

// Create the stream once, outside the retry loop.
$setup = Connection::create(host: 'localhost', port: 5552, user: 'guest', password: 'guest');
if ($setup->streamStatus('orders') === ResponseCodeEnum::STREAM_NOT_EXIST) {
    $setup->createStream('orders');
}
$setup->close();

$connection = null;
$producer = null;
$rejected = [];
foreach (['order-1', 'order-2'] as $body) {
    $lastStatus = null;
    while (true) {
        try {
            $connection ??= Connection::create(host: 'localhost', port: 5552, user: 'guest', password: 'guest');
            $producer ??= $connection->createProducer(
                'orders',
                name: 'order-writer',
                onConfirm: function (ConfirmationStatus $status) use (&$lastStatus): void {
                    $lastStatus = $status;
                },
            );
            $producer->send($body);
            $producer->waitForConfirms(timeout: 5.0);
            if ($lastStatus === null || !$lastStatus->isConfirmed()) {
                $rejected[] = $body;
            }
            break;
        } catch (ConnectionException) {
            // The connection is lost. A timeout is handled here too. A timeout does not always mean a loss.
            // The next attempt opens a new connection.
            $connection = null;
            $producer = null;
            sleep(1);
        } catch (ProtocolException $e) {
            if ($e->getResponseCode() !== ResponseCodeEnum::STREAM_NOT_AVAILABLE) {
                throw $e;
            }
            // The stream is not ready yet. The next attempt creates the producer again.
            $producer = null;
            sleep(1);
        }
    }
}

$connection?->close();
```

The `while` loop has no limit. Add a retry limit for your application.

## Reconnect a Consumer

A named consumer stores the offset of its last processed message with `storeOffset()`. After a reconnect, `Connection::queryOffset()` returns that offset. Pass `$stored + 1` to `OffsetSpec::offset()` to resume. See [Offset Tracking](offset-tracking.md).

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

// Create the stream once, outside the retry loop.
$setup = Connection::create(host: 'localhost', port: 5552, user: 'guest', password: 'guest');
if ($setup->streamStatus('orders') === ResponseCodeEnum::STREAM_NOT_EXIST) {
    $setup->createStream('orders');
}
$setup->close();

while (true) {
    try {
        $connection = Connection::create(host: 'localhost', port: 5552, user: 'guest', password: 'guest');
        $stored = $connection->queryOffset('order-reader', 'orders');
        $offset = $stored === null ? OffsetSpec::first() : OffsetSpec::offset($stored + 1);
        $consumer = $connection->createConsumer('orders', $offset, name: 'order-reader');
        while (true) {
            foreach ($consumer->read(timeout: 5.0) as $message) {
                echo $message->getOffset(), "\n";
                $consumer->storeOffset($message->getOffset());
            }
        }
    } catch (ConnectionException) {
        // The connection is lost. Wait, then open a new connection.
        sleep(1);
    } catch (ProtocolException $e) {
        if ($e->getResponseCode() !== ResponseCodeEnum::STREAM_NOT_AVAILABLE) {
            throw $e;
        }
        // The stream is not ready yet. Wait, then try again.
        sleep(1);
    }
}
```

The loop never ends. It reads the messages of the `orders` stream, and it starts again after a connection loss. The consumer reads from the stored offset, so a message after the last stored offset can arrive again.

## Retry and back-off inside the client

Every retry loop inside the client is bounded and backs off between attempts (#1164):

- Producer re-declare after the broker drops a publisher: exponential back-off from 0.05s doubling to 1.0s, bounded by the publish re-declare timeout. A response code other than stream-not-exist or stream-not-available stops at once.
- Consumer re-subscribe after the broker drops a subscription: attempts are scheduled with the same 0.05s-to-1.0s exponential back-off. Between attempts, reads service the socket until the next attempt is due or the caller deadline passes. A re-subscribe request without a reply is retried the same way (see [the wait bounds](consuming.md#a-re-subscribe-without-a-reply)).
- Automatic reconnect: the attempt count, wall-clock budget and back-off come from the reconnect settings, and every handshake read is capped by the remaining budget.
- Socket waits (reads, writes, confirm drains, back-pressure): a signal interruption retries with whatever is left of the caller deadline; the unbounded frame loop counts consecutive interruptions and fails loudly instead of spinning.

One path is caller-driven instead: while a super-stream topology is stale, each publish or read makes exactly one partitions attempt and surfaces the broker error synchronously, so the attempt rate is the caller loop rate. Throttling it inside the client would change the failure mode of those calls, so it stays unthrottled.
## Related Pages

- [Error Handling](error-handling.md) - Exception types and retry choices
- [PHP Runtime Model](php-runtime-model.md) - When to call `close()`
- [Consuming](consuming.md) - Consumer patterns
- [Publishing](publishing.md) - Producer patterns and named producers

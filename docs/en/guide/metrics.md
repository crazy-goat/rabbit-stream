# Metrics

The library does not ship a metrics backend. It calls a collector that you write, a
`MetricsCollectorInterface` ([example](#example-collector)), and you forward the numbers to
Prometheus, StatsD, OpenTelemetry or a log. Without a collector nothing changes.

`Connection::setMetricsCollector()` passes the collector to the open producers and
consumers, including the partitions of super streams, and to those created later. Call it
again to replace the collector, or with `null` to remove it. The `Producer` and `Consumer`
classes also have a `setMetricsCollector()` method; it is not part of `ProducerInterface`
or `ConsumerInterface`.

Events that happened before the collector was set are not replayed.

## Example collector

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;

final class CountingCollector implements MetricsCollectorInterface
{
    /** @var array<string, int> */
    public array $counters = [];

    public function messagePublished(int $publishingId): void
    {
        $this->count('published');
    }

    public function messageConfirmed(int $publishingId): void
    {
        $this->count('confirmed');
    }

    public function publishFailed(int $publishingId, int $errorCode, string $errorMessage): void
    {
        $this->count('failed');
    }

    public function messageDelivered(int $offset): void
    {
        $this->count('delivered');
    }

    public function connectionLost(string $reason): void
    {
        $this->count('connection_lost');
    }

    public function connectionReconnected(): void
    {
        $this->count('reconnected');
    }

    private function count(string $name): void
    {
        $this->counters[$name] = ($this->counters[$name] ?? 0) + 1;
    }
}

$connection = Connection::create(host: 'localhost', port: 5552);
$connection->setMetricsCollector(new CountingCollector());
```

The hooks run synchronously inside publishing, confirm handling, delivery and reconnect,
so keep them fast. An exception from a hook is caught and logged at error level with the
logger of the connection; it never changes publishing or consuming.

## When each hook fires

| Hook | Rule |
|---|---|
| `messagePublished()` | Once per message, after its Publish frame was written. A buffered message counts when its batch is flushed. |
| `messageConfirmed()` | At most once per published message. |
| `publishFailed()` | A broker publish error, or a confirm that can no longer arrive (connection or publisher loss, `close()` drain). A published message gets at most one of `messageConfirmed()` and `publishFailed()`. |
| `messageDelivered()` | Once per message that enters the consumer buffer, before the application reads it. |
| `connectionLost()` | Once when an established connection fails, after publishers reported their lost confirms. The reason names the cause; it is not a stable code. Not for `close()`, not for failed reconnect attempts. |
| `connectionReconnected()` | Once per successful automatic reconnect. Never without `ReconnectSettings`. |

Details:

- A message rejected before the write (too large, more than `maxPendingConfirms`, a failed
  or timed-out write) is not counted.
- Every message of a batch or of a compressed sub-batch has its own publishing id and is
  counted by itself.
- The library never sends a message again. When the application publishes a lost message
  again, that is a new publish and counts again, also when a named producer gets the same
  publishing id and the broker discards the duplicate.
- Messages removed by the offset filter or by `postFilter`, and chunks dropped because the
  subscription is lost or inactive, are not counted as delivered. A buffered message that is
  discarded later (lost subscription, `close()`, or the demotion of a single active
  consumer) stays counted and counts again if the broker delivers it again.
- Publishing ids are per producer and offsets are per stream, so they are not unique keys
  across one connection.
- Frames that you send with the low-level `StreamConnection` API are not counted.

## Calling the client from a hook

The library updates its own state before it calls a hook, so a hook may publish, read, or
close its producer or consumer. Some limits:

- Do not call `Connection::close()` from a hook.
- In `connectionLost()`, a publish or read reconnects when `ReconnectSettings` are set.
  `connectionReconnected()` then runs before `connectionLost()` returns. Without the
  settings, or after the broker sent Close, the call throws a `ConnectionException`.
- A hook that publishes or reads frames gets the events of that work before it returns.
  For example, `messageConfirmed()` for a later message of a batch can arrive before its
  `messagePublished()`, and the offsets of a newer chunk before the rest of the current
  one. The order of the messages in the consumer buffer does not change.
- A publish inside `messagePublished()` calls the hook again. Stop that recursion yourself.

## See also

- [Reconnect](reconnect.md)
- [Error Handling](error-handling.md)

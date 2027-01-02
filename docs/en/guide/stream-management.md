# Stream Management

This guide covers creating, managing, and monitoring RabbitMQ Streams using the high-level Connection API and low-level protocol commands.

## Overview

RabbitMQ Streams are persistent, replicated message logs. Unlike traditional queues, streams:
- Store messages durably until retention policies delete them
- Support multiple consumers reading from different positions
- Scale horizontally with partitioning (super streams)
- Provide at-least-once delivery guarantees

## Creating Streams

### Basic Stream Creation

Create a simple stream with just a name:

```php
use CrazyGoat\RabbitStream\Client\Connection;

$connection = Connection::create();

// Create a basic stream
$connection->createStream('my-stream');
```

### Stream with Arguments

Configure streams with retention policies and other options:

```php
$connection->createStream('my-stream', [
    'max-length-bytes' => '1073741824',     // 1 GB max size
    'max-age' => '24h',                      // 24 hour retention
    'stream-max-segment-size-bytes' => '500000000',  // 500 MB segments
    'initial-cluster-size' => '3',           // 3 replicas
    'queue-leader-locator' => 'balanced',    // Balanced leader placement
]);
```

### Available Stream Arguments

| Argument | Type | Description | Example |
|----------|------|-------------|---------|
| `max-length-bytes` | string | Maximum total size of stream in bytes | `'1000000000'` (1 GB) |
| `max-age` | string | Maximum age of messages | `'24h'`, `'7D'` |
| `stream-max-segment-size-bytes` | string | Maximum size of segment files | `'500000000'` (500 MB) |
| `initial-cluster-size` | string | Initial number of replicas | `'3'` |
| `queue-leader-locator` | string | Policy for leader placement | `'client-local'`, `'balanced'` |

The `max-age` unit is case-sensitive: days are written `D` (for example `'7D'`); the broker rejects lowercase `'7d'`.

### Error Handling: STREAM_ALREADY_EXISTS

Handle the case when a stream already exists — the high-level API throws `ProtocolException` when the server answers with an error code:

```php
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

try {
    $connection->createStream('my-stream', ['max-age' => '1h']);
    echo "Stream created successfully\n";
} catch (ProtocolException $e) {
    if ($e->getResponseCode() === ResponseCodeEnum::STREAM_ALREADY_EXISTS) {
        echo "Stream already exists - continuing\n";
    } else {
        throw $e;
    }
}
```

## Deleting Streams

### Basic Deletion

Delete a stream and all its data:

```php
$connection->deleteStream('my-stream');
```

### Error Handling: STREAM_NOT_EXIST

Handle the case when the stream doesn't exist:

```php
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

try {
    $connection->deleteStream('my-stream');
    echo "Stream deleted successfully\n";
} catch (ProtocolException $e) {
    if ($e->getResponseCode() === ResponseCodeEnum::STREAM_NOT_EXIST) {
        echo "Stream does not exist - nothing to delete\n";
    } else {
        throw $e;
    }
}
```

## Checking Stream Existence

### Using streamExists()

The high-level API provides a simple boolean check:

```php
if ($connection->streamExists('my-stream')) {
    echo "The stream exists\n";
}
```

`true` means that the broker reports the stream with the `OK` code. `false` does not prove that the stream is missing. It covers every other code, for example `ACCESS_REFUSED` when the user has no permission, or `STREAM_NOT_AVAILABLE` for a stream that exists but has no leader.

### Using streamStatus()

`streamStatus()` returns the code itself. Use it to create a missing stream, and create the stream only on `STREAM_NOT_EXIST`:

```php
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

if ($connection->streamStatus('my-stream') === ResponseCodeEnum::STREAM_NOT_EXIST) {
    $connection->createStream('my-stream');
}
```

The method throws `ProtocolException` when the reply has no entry for the stream, or when the client does not know the code. See [streamStatus()](../api-reference/connection.md#streamstatus).

### How It Works Internally

The `streamExists()` method queries stream metadata and checks the response code:

```php
// Equivalent low-level implementation — StreamConnection is the raw
// protocol connection, used here directly (low-level API).
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Request\MetadataRequestV1;

// Create a raw StreamConnection and complete the handshake on it:
$stream = new StreamConnection($host, $port);
$stream->connect();
$connection = Connection::create(host: $host, port: $port, streamConnection: $stream);

$stream->sendMessage(new MetadataRequestV1(['my-stream']));
$response = $stream->readMessage();

$exists = false;
foreach ($response->getStreamMetadata() as $meta) {
    if ($meta->getStreamName() === 'my-stream') {
        $exists = $meta->getResponseCode() === ResponseCodeEnum::OK->value;
        break;
    }
}
```

## Stream Statistics

### Getting Statistics

Retrieve metrics about a stream:

```php
$stats = $connection->getStreamStats('my-stream');

foreach ($stats as $key => $value) {
    echo "$key: $value\n";
}
```

### Available Statistics

The broker sends these keys:

| Statistic | Description |
|-----------|-------------|
| `first_chunk_id` | Offset of the first message in the first chunk of the stream |
| `last_chunk_id` | Offset of the first message in the last chunk of the stream |
| `committed_chunk_id` | ID of the last committed chunk. A chunk ID is the offset of the first message in that chunk. A chunk is committed when a quorum of replicas confirms it. |
| `committed_offset` | Offset of the last entry in the committed chunk. This is not a consumer's stored offset. The last entry can be an offset-tracking record, not a user message. |

A new stream with no messages returns `-1` for each key.

### Message Count

A chunk ID is the offset of the first message in that chunk. A chunk holds one or more messages, so `last_chunk_id` is not the offset of the last message. The broker does not send a message count. Do not calculate a message count from these values.

## Stream Metadata

### Querying Metadata

Get detailed topology information about streams:

```php
use CrazyGoat\RabbitStream\Response\MetadataResponseV1;

// Query single stream
$metadata = $connection->getMetadata(['my-stream']);

// Query multiple streams at once
$metadata = $connection->getMetadata(['stream1', 'stream2', 'stream3']);
```

### Response Structure

The `MetadataResponseV1` contains two main sections:

```php
// Broker information
foreach ($metadata->getBrokers() as $broker) {
    echo "Broker {$broker->getReference()}: ";
    echo "{$broker->getHost()}:{$broker->getPort()}\n";
}

// Stream metadata
foreach ($metadata->getStreamMetadata() as $streamMeta) {
    echo "Stream: {$streamMeta->getStreamName()}\n";
    echo "  Response Code: {$streamMeta->getResponseCode()}\n";
    $leader = $streamMeta->getLeaderReference();
    echo $leader === 65535
        ? "  Leader: none available\n"
        : "  Leader: Broker {$leader}\n";
    echo "  Replicas: " . implode(', ', $streamMeta->getReplicasReferences()) . "\n";
}
```

### Multi-Stream Queries

Querying multiple streams in a single request is more efficient:

```php
$streamNames = ['orders', 'events', 'logs'];
$metadata = $connection->getMetadata($streamNames);

foreach ($metadata->getStreamMetadata() as $streamMeta) {
    $name = $streamMeta->getStreamName();
    $code = $streamMeta->getResponseCode();
    
    if ($code === ResponseCodeEnum::OK->value) {
        $leader = $streamMeta->getLeaderReference();
        $replicas = $streamMeta->getReplicasReferences();
        echo "$name: leader=$leader, replicas=" . count($replicas) . "\n";
    } else {
        echo "$name: error - " . ResponseCodeEnum::from($code)->getMessage() . "\n";
    }
}
```

## Low-Level Commands

### When to Use Low-Level API

Use the low-level protocol classes when:
- Debugging protocol issues
- Learning the RabbitMQ Stream protocol
- Implementing custom connection logic
- Need fine-grained error handling

### Available Classes

**Request Classes:**
- `CreateRequestV1` - Create a stream
- `DeleteStreamRequestV1` - Delete a stream
- `MetadataRequestV1` - Query stream metadata
- `StreamStatsRequestV1` - Get stream statistics

**Response Classes:**
- `CreateResponseV1` - Create operation result
- `DeleteStreamResponseV1` - Delete operation result
- `MetadataResponseV1` - Metadata query result
- `StreamStatsResponseV1` - Statistics query result

### Low-Level Example

```php
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Request\CreateRequestV1;
use CrazyGoat\RabbitStream\Request\MetadataRequestV1;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Request\DeleteStreamRequestV1;

// Create a raw StreamConnection and complete the handshake on it:
$stream = new StreamConnection($host, $port);
$stream->connect();
$connection = Connection::create(host: $host, port: $port, streamConnection: $stream);

// Create
$stream->sendMessage(new CreateRequestV1('my-stream'));
$createResponse = $stream->readMessage();

// Get metadata
$stream->sendMessage(new MetadataRequestV1(['my-stream']));
$metadata = $stream->readMessage();

// Get stats
$stream->sendMessage(new StreamStatsRequestV1('my-stream'));
$stats = $stream->readMessage();

// Delete
$stream->sendMessage(new DeleteStreamRequestV1('my-stream'));
$deleteResponse = $stream->readMessage();
```

## Complete Working Example

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

$connection = Connection::create(
    host: '127.0.0.1',
    port: 5552,
    user: 'guest',
    password: 'guest',
    vhost: '/'
);

try {
    $streamName = 'events-stream';
    
    // 1. Create stream with retention policy
    echo "Creating stream...\n";
    $connection->createStream($streamName, [
        'max-length-bytes' => '1073741824',  // 1 GB
        'max-age' => '24h',                   // 24 hours
    ]);
    echo "Stream created\n";
    
    // 2. Check existence
    if ($connection->streamExists($streamName)) {
        echo "Stream exists: yes\n";
    }
    
    // 3. Get metadata
    $metadata = $connection->getMetadata([$streamName]);
    foreach ($metadata->getStreamMetadata() as $meta) {
        echo "Leader: Broker {$meta->getLeaderReference()}\n";
        echo "Replicas: " . implode(', ', $meta->getReplicasReferences()) . "\n";
    }
    
    // 4. Get statistics
    $stats = $connection->getStreamStats($streamName);
    echo "First chunk ID: {$stats['first_chunk_id']}\n";
    echo "Last chunk ID: {$stats['last_chunk_id']}\n";
    echo "Committed offset: {$stats['committed_offset']}\n";
    
    // 5. Delete stream
    echo "Deleting stream...\n";
    $connection->deleteStream($streamName);
    echo "Stream deleted\n";
    
} finally {
    $connection->close();
}
```

## Best Practices

### Idempotent Creation Pattern

Make your code resilient to stream already existing:

```php
function ensureStreamExists(Connection $connection, string $name, array $args = []): void
{
    try {
        $connection->createStream($name, $args);
    } catch (\Exception $e) {
        // Check if it's already exists error
        if (strpos($e->getMessage(), 'already exists') !== false) {
            return; // Stream exists, that's fine
        }
        throw $e;
    }
}

// Usage
ensureStreamExists($connection, 'my-stream', ['max-age' => '7D']);
```

### Proper Error Handling

Always handle specific error codes:

```php
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;

function handleStreamError(ResponseCodeEnum $code, string $operation): void
{
    match ($code) {
        ResponseCodeEnum::OK => null, // Success, no action needed
        ResponseCodeEnum::STREAM_ALREADY_EXISTS => 
            throw new \RuntimeException("Stream already exists during $operation"),
        ResponseCodeEnum::STREAM_NOT_EXIST => 
            throw new \RuntimeException("Stream not found during $operation"),
        ResponseCodeEnum::ACCESS_REFUSED => 
            throw new \RuntimeException("Access denied during $operation"),
        ResponseCodeEnum::PRECONDITION_FAILED => 
            throw new \RuntimeException("Invalid arguments during $operation"),
        default => throw new \RuntimeException("Stream $operation failed: " . $code->getMessage()),
    };
}
```

### Metadata Caching

Cache metadata to reduce server load:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\StreamMetadata;

class StreamMetadataCache
{
    private array $cache = [];
    private int $ttl;
    
    public function __construct(private Connection $connection, int $ttlSeconds = 60)
    {
        $this->ttl = $ttlSeconds;
    }
    
    public function getMetadata(string $stream): ?StreamMetadata
    {
        $key = $stream;
        $now = time();
        
        if (isset($this->cache[$key]) && $this->cache[$key]['expires'] > $now) {
            return $this->cache[$key]['data'];
        }
        
        $response = $this->connection->getMetadata([$stream]);
        foreach ($response->getStreamMetadata() as $meta) {
            if ($meta->getStreamName() === $stream) {
                $this->cache[$key] = [
                    'data' => $meta,
                    'expires' => $now + $this->ttl,
                ];
                return $meta;
            }
        }
        
        return null;
    }
}
```

### Cleanup in Finally Blocks

Always ensure streams are cleaned up:

```php
$streamName = 'temp-stream-' . uniqid();

try {
    $connection->createStream($streamName);
    // ... use the stream ...
} finally {
    // Always clean up, even on error
    try {
        $connection->deleteStream($streamName);
    } catch (\Exception $e) {
        // Log but don't throw from cleanup
        error_log("Failed to delete stream: " . $e->getMessage());
    }
}
```

## See Also

- [Stream Management Commands](../protocol/stream-management-commands.md) - Protocol reference
- [Stream Management Examples](../examples/stream-management.md) - Working code examples
- [Super Streams Guide](./super-streams.md) - Partitioned streams
- [Connection Lifecycle](./connection-lifecycle.md) - Connection management

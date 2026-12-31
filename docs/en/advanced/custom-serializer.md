# Custom Serializer

> Implementing custom serialization for testing and debugging

## Overview

The RabbitStream library uses a pluggable serializer architecture. By default, it uses `PhpBinarySerializer` which implements the `BinarySerializerInterface`. You can create custom serializers for testing and debugging.

The broker accepts only the binary protocol. On a broker connection, a custom serializer must produce the same bytes as `PhpBinarySerializer`.

## BinarySerializerInterface

### Interface Definition

```php
namespace CrazyGoat\RabbitStream\Serializer;

interface BinarySerializerInterface
{
    /**
     * Converts a Request object to the binary frame content, without the 4-byte size prefix.
     * The default implementation calls ToStreamBufferInterface::toStreamBuffer() and returns its bytes.
     */
    public function serialize(object $request): string;

    /**
     * Converts a binary frame to a Response object.
     * The method returns an object. It does not return an array.
     */
    public function deserialize(string $frame): object;
}
```

### Key Responsibilities

1. **Serialization** — Convert request objects to binary wire format
2. **Deserialization** — Convert binary responses to typed objects
3. **Protocol Compliance** — Maintain RabbitMQ Stream Protocol compatibility

## PhpBinarySerializer (Default)

### How It Works

The default serializer uses the protocol's native binary format:

```php
namespace CrazyGoat\RabbitStream\Serializer;

use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Buffer\ToStreamBufferInterface;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\ResponseBuilder;

class PhpBinarySerializer implements BinarySerializerInterface
{
    public function serialize(object $request): string
    {
        if (!$request instanceof ToStreamBufferInterface) {
            throw new InvalidArgumentException(
                'Request must implement ToStreamBufferInterface'
            );
        }

        return $request->toStreamBuffer()->getContents();
    }

    public function deserialize(string $frame): object
    {
        return ResponseBuilder::fromResponseBuffer(new ReadBuffer($frame));
    }
}
```

### Usage with StreamConnection

```php
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;

$connection = new StreamConnection(
    host: '127.0.0.1',
    port: 5552,
    logger: new NullLogger(),
    serializer: new PhpBinarySerializer(),  // Default, explicit here
);
```

## Array Conversion Interfaces

The request, response and value objects can convert to and from PHP arrays. Use these interfaces for logs, tests and debugging. They are not a wire format: `StreamConnection` never sends an array, and the broker does not accept one.

### ToArrayInterface

Converts an object to an array:

```php
namespace CrazyGoat\RabbitStream\Buffer;

interface ToArrayInterface
{
    /** @return array<string, mixed> */
    public function toArray(): array;
}
```

### FromArrayInterface

Creates an object from an array:

```php
namespace CrazyGoat\RabbitStream\Buffer;

interface FromArrayInterface
{
    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static;
}
```

## Creating a Custom Serializer

### Example: Counting Decorator

The serializer converts protocol frames, not message bodies, so a custom serializer must produce the same bytes as `PhpBinarySerializer`.

This example wraps `PhpBinarySerializer` and counts each frame:

```php
<?php

namespace MyApp\Serializer;

use CrazyGoat\RabbitStream\Serializer\BinarySerializerInterface;
use Psr\Log\LoggerInterface;

class CountingSerializer implements BinarySerializerInterface
{
    private int $serialized = 0;
    private int $deserialized = 0;

    public function __construct(
        private BinarySerializerInterface $inner,
        private LoggerInterface $logger,
    ) {
    }

    public function serialize(object $request): string
    {
        $frame = $this->inner->serialize($request);
        $this->serialized++;
        $this->logger->debug('Serialized frame', [
            'class' => $request::class,
            'bytes' => strlen($frame),
            'total' => $this->serialized,
        ]);

        return $frame;
    }

    public function deserialize(string $frame): object
    {
        $response = $this->inner->deserialize($frame);
        $this->deserialized++;
        $this->logger->debug('Deserialized frame', [
            'class' => $response::class,
            'bytes' => strlen($frame),
            'total' => $this->deserialized,
        ]);

        return $response;
    }
}
```

The decorator wraps `PhpBinarySerializer` and passes the same bytes through. Use it as follows:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;
use MyApp\Serializer\CountingSerializer;
use Psr\Log\NullLogger;

// Wrap the default serializer. Pass a PSR-3 logger, such as Monolog, instead of NullLogger.
$connection = Connection::create(
    serializer: new CountingSerializer(new PhpBinarySerializer(), new NullLogger()),
);
```

### Example: Debug Serializer (Hex Dump)

```php
<?php

namespace MyApp\Serializer;

use CrazyGoat\RabbitStream\Serializer\BinarySerializerInterface;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class DebugSerializer implements BinarySerializerInterface
{
    private BinarySerializerInterface $inner;
    private LoggerInterface $logger;
    
    public function __construct(
        ?BinarySerializerInterface $inner = null,
        ?LoggerInterface $logger = null
    ) {
        $this->inner = $inner ?? new PhpBinarySerializer();
        $this->logger = $logger ?? new NullLogger();
    }
    
    public function serialize(object $request): string
    {
        $binary = $this->inner->serialize($request);
        
        $this->logger->debug(sprintf(
            "Serializing %s:\n%s",
            get_class($request),
            $this->hexDump($binary)
        ));
        
        return $binary;
    }
    
    public function deserialize(string $frame): object
    {
        $this->logger->debug(sprintf(
            "Deserializing frame:\n%s",
            $this->hexDump($frame)
        ));
        
        return $this->inner->deserialize($frame);
    }
    
    private function hexDump(string $data): string
    {
        $output = '';
        $length = strlen($data);
        
        for ($i = 0; $i < $length; $i += 16) {
            $chunk = substr($data, $i, 16);
            $hex = implode(' ', str_split(bin2hex($chunk), 2));
            $ascii = preg_replace('/[^\x20-\x7E]/', '.', $chunk);
            $output .= sprintf("%08x  %-48s  %s\n", $i, $hex, $ascii);
        }
        
        return $output;
    }
}
```

### Example: MessagePack Serializer

This sketch does not work against a RabbitMQ broker. The broker reads the protocol frame format, so a MessagePack output is not accepted. Use this pattern only for a different wire format that you control.

```php
<?php

namespace MyApp\Serializer;

use CrazyGoat\RabbitStream\Serializer\BinarySerializerInterface;

class MessagePackSerializer implements BinarySerializerInterface
{
    public function serialize(object $request): string
    {
        if (!$request instanceof ToArrayInterface) {
            throw new \InvalidArgumentException(
                'Request must implement ToArrayInterface'
            );
        }
        
        return msgpack_pack($request->toArray());
    }
    
    public function deserialize(string $frame): object
    {
        $data = msgpack_unpack($frame);
        
        // Determine class and reconstruct
        // Implementation depends on your protocol
        return $this->reconstructObject($data);
    }
}
```

## Use Cases

### Testing and Debugging

**Problem:** Binary protocol is hard to inspect during tests

**Solution:** Use DebugSerializer to log all frames. Install Monolog first with `composer require monolog/monolog`. The library requires only `psr/log`.

```php
use MyApp\Serializer\DebugSerializer;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

$logger = new Logger('debug');
$logger->pushHandler(new StreamHandler('php://stdout'));

$connection = new StreamConnection(
    host: '127.0.0.1',
    port: 5552,
    serializer: new DebugSerializer(logger: $logger),
);
```

### Alternative Wire Formats

**Problem:** Need to integrate with non-RabbitMQ systems

**Solution:** Create a serializer that speaks your custom protocol

```php
class CustomWireFormatSerializer implements BinarySerializerInterface
{
    public function serialize(object $request): string
    {
        // Convert to your custom format
        // e.g., gRPC, Thrift, or proprietary format
    }
    
    public function deserialize(string $frame): object
    {
        // Parse from your custom format
    }
}
```

### Protocol Version Bridging

**Problem:** Migrating between protocol versions

**Solution:** Create a version-adapter serializer

```php
class V1ToV2AdapterSerializer implements BinarySerializerInterface
{
    public function serialize(object $request): string
    {
        // Convert V1 requests to V2 format
        if ($request instanceof V1Request) {
            $request = $this->convertToV2($request);
        }
        return $request->toStreamBuffer()->getContents();
    }
    
    // ... deserialize similarly
}
```

## Best Practices

### 1. Always Validate Input

```php
public function serialize(object $request): string
{
    if (!$request instanceof ToStreamBufferInterface) {
        throw new InvalidArgumentException(
            'Expected ToStreamBufferInterface, got ' . get_class($request)
        );
    }
    // ... proceed with serialization
}
```

### 2. Handle Errors Gracefully

```php
public function deserialize(string $frame): object
{
    try {
        // Attempt deserialization
    } catch (\Exception $e) {
        throw new DeserializationException(
            'Failed to deserialize frame: ' . $e->getMessage(),
            0,
            $e
        );
    }
}
```

### 3. Test Against the Default Serializer

Do not deserialize a request that you serialized: `deserialize()` reads broker responses, so it does not return the request. Compare the serialized bytes with `PhpBinarySerializer`, and deserialize a response frame:

```php
use CrazyGoat\RabbitStream\Request\OpenRequestV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;

public function testSerializesLikeTheDefault(): void
{
    $request = new OpenRequestV1('/');
    $request->withCorrelationId(1);

    $this->assertSame(
        (new PhpBinarySerializer())->serialize($request),
        $this->serializer->serialize($request)
    );
}

public function testDeserializesResponseFrame(): void
{
    $frame = "\x80\x15"         // key: OpenResponse
        . "\x00\x01"            // version: 1
        . "\x00\x00\x00\x01"    // correlation ID: 1
        . "\x00\x01"            // response code: OK
        . "\x00\x00\x00\x00";   // no connection properties

    $response = $this->serializer->deserialize($frame);

    $this->assertInstanceOf(OpenResponseV1::class, $response);
    $this->assertSame(1, $response->getCorrelationId());
}
```

## See Also

- [Binary Serialization](./binary-serialization.md)
- [WriteBuffer API Reference](../api-reference/write-buffer.md)
- [PSR Logging](./psr-logging.md)
- [Protocol Overview](../protocol/overview.md)

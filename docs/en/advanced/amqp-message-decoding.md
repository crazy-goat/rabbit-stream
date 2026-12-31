# AMQP Message Decoding

> Understanding AMQP 1.0 message format and the decoding pipeline

## Overview

RabbitMQ Streams stores messages in AMQP 1.0 format. This section covers the AMQP 1.0 type system, message sections, and how the library decodes messages from binary format.

## AMQP 1.0 Type System

### Type Encoding Format

AMQP 1.0 uses a type-tag system where each value is prefixed with a format code:

```
[1 byte: format code] [type-specific data]
```

### Supported Types Table

| Format Code | Type | Description | Size |
|-------------|------|-------------|------|
| 0x40 | null | Null value | 0 bytes |
| 0x41 | bool | Boolean true | 0 bytes |
| 0x42 | bool | Boolean false | 0 bytes |
| 0x43 | uint | Unsigned int zero | 0 bytes |
| 0x44 | ulong | Unsigned long zero | 0 bytes |
| 0x45 | list0 | Empty list | 0 bytes |
| 0x50 | ubyte | Unsigned byte | 1 byte |
| 0x51 | byte | Signed byte | 1 byte |
| 0x52 | smalluint | Small unsigned int | 1 byte |
| 0x53 | smallulong | Small unsigned long | 1 byte |
| 0x54 | smallint | Small signed int | 1 byte |
| 0x55 | smalllong | Small signed long | 1 byte |
| 0x56 | boolean | Boolean with value | 1 byte |
| 0x60 | ushort | Unsigned short | 2 bytes |
| 0x61 | short | Signed short | 2 bytes |
| 0x70 | uint | Unsigned int | 4 bytes |
| 0x71 | int | Signed int | 4 bytes |
| 0x72 | float | IEEE 754 float | 4 bytes |
| 0x73 | char | Unicode code point (uint32), decoded to a UTF-8 string (#1166) | 4 bytes |
| 0x74 | decimal32 | IEEE 754 decimal (BID), decoded to a string | 4 bytes |
| 0x80 | ulong | Unsigned long | 8 bytes |
| 0x81 | long | Signed long | 8 bytes |
| 0x82 | double | IEEE 754 double | 8 bytes |
| 0x83 | timestamp | Milliseconds since epoch | 8 bytes |
| 0x84 | decimal64 | IEEE 754 decimal (BID), decoded to a string | 8 bytes |
| 0x94 | decimal128 | IEEE 754 decimal (BID), decoded to a string | 16 bytes |
| 0x98 | uuid | UUID (16 bytes) | 16 bytes |
| 0xa0 | vbin8 | Binary data (8-bit length) | 1 byte + data |
| 0xa1 | str8-utf8 | UTF-8 string (8-bit length) | 1 byte + data |
| 0xa3 | sym8 | Symbol (8-bit length) | 1 byte + data |
| 0xb0 | vbin32 | Binary data (32-bit length) | 4 bytes + data |
| 0xb1 | str32-utf8 | UTF-8 string (32-bit length) | 4 bytes + data |
| 0xb3 | sym32 | Symbol (32-bit length) | 4 bytes + data |
| 0xc0 | list8 | List (8-bit length) | 1 byte header + items |
| 0xc1 | map8 | Map (8-bit length) | 1 byte header + pairs |
| 0xd0 | list32 | List (32-bit length) | 4 bytes header + items |
| 0xd1 | map32 | Map (32-bit length) | 4 bytes header + pairs |
| 0x00 | described | Described type | descriptor + value |

### Decimal Types

`decimal32`, `decimal64` and `decimal128` are IEEE 754-2008 decimals in the Binary
Integer Decimal (BID) encoding. They decode to an **exact PHP string**, never to a
`float`, because a float would change values such as `0.1`.

```php
// decimal32 1.00: coefficient 100, exponent -2
[$value] = AmqpDecoder::decodeValue("\x74\x31\x80\x00\x64", 0);
// $value = "1.00"
```

The string is the "to-scientific-string" form of the
[General Decimal Arithmetic](https://speleotrove.com/decimal/daconvs.html#reftostr)
specification. A value is a sign, a coefficient (an integer) and an exponent:

- A negative value starts with `-`. There is never a leading `+`. Negative zero
  keeps its sign: `-0`, `-0.00`.
- Trailing zeros are kept, because the exponent is part of the value: `1`, `1.0`
  and `1.00` are different strings.
- Let *adjusted* be `exponent + number of coefficient digits - 1`. If the exponent
  is 0 or less and *adjusted* is -6 or more, the string has no `E`: `123`,
  `1.23`, `0.000001`, `0.00`.
- Otherwise the string is in scientific notation: one digit, then `.` and the
  other digits if there are any, then `E`, a sign (always `+` or `-`) and
  *adjusted*: `1E+3`, `1.234567E+9`, `1E-7`, `0E+3`.
- Infinity is `Infinity` or `-Infinity`.
- A quiet NaN is `NaN` and a signalling NaN is `sNaN`, with `-` if the sign bit
  is set. A non-zero payload follows as decimal digits: `NaN123`, `-sNaN7`.
- A non-canonical encoding decodes as IEEE 754 defines it: a coefficient above
  the maximum of the type (7, 16 or 34 digits) is zero (the exponent and the sign
  stay), and a NaN payload above the maximum (6, 15 or 33 digits) is dropped.

The result is a plain string, like the result for a `char`, a `symbol` or a
`string`: the decoder does not mark the AMQP type. A caller must know from the
message contract which fields are decimals. A decimal is not accepted as the
value of a Data section.

`(float) $value` gives an approximate number. A finite value outside the range of a
PHP float (possible with `decimal64` and `decimal128`) becomes `INF` or `0.0`. The cast
does **not** work for the special values: `(float) "Infinity"` and `(float) "NaN"` are `0.0`.
For exact arithmetic, pass the string to a decimal library such as `ext-bcmath`
(which does not accept the `E` notation) or `brick/math`.

`AmqpMessageEncoder` does not encode decimals. If you pass a decoded decimal back
to `encodeValue()`, it is sent as an AMQP string.

### Fixed-Width Types

Types with no additional length prefix:

```php
// Boolean true (0x41)
$data = "\x41";
[$value, $pos] = AmqpDecoder::decodeValue($data, 0);
// $value = true

// Unsigned int 42 (0x52 = smalluint)
$data = "\x52\x2a";
[$value, $pos] = AmqpDecoder::decodeValue($data, 0);
// $value = 42

// Double (0x82)
$data = "\x82" . pack('d', 3.14159);
[$value, $pos] = AmqpDecoder::decodeValue($data, 0);
// $value = 3.14159
```

### Variable-Width Types

Types with length prefix:

```php
// UTF-8 string "Hi" (0xa1 = str8)
$data = "\xa1\x02Hi";
[$value, $pos] = AmqpDecoder::decodeValue($data, 0);
// $value = "Hi"

// Binary data (0xa0 = vbin8)
$data = "\xa0\x04\x00\x01\x02\x03";
[$value, $pos] = AmqpDecoder::decodeValue($data, 0);
// $value = "\x00\x01\x02\x03"
```

### Compound Types

Lists and maps with count:

```php
// List8 with 3 items (0xc0)
// Format: [size] [count] [items...]
// size covers the count byte plus the content bytes: 1 + 6 = 7
$data = "\xc0\x07\x03\x52\x01\x52\x02\x52\x03";  // [1, 2, 3]
[$value, $pos] = AmqpDecoder::decodeValue($data, 0);
// $value = [1, 2, 3]

// Map8 with 1 pair (0xc1)
// Format: [size] [count*2] [key] [value]
// size = 1 (count byte) + 5 (content bytes) = 6
$data = "\xc1\x06\x02\xa1\x01a\x52\x01";  // {"a": 1}
[$value, $pos] = AmqpDecoder::decodeValue($data, 0);
// $value = ["a" => 1]
```

The `size` field is validated, not trusted: the decoder rejects a compound whose
elements do not consume exactly the declared content, one whose declared content
does not fit in the frame, and a map whose `count` is odd (keys and values are
counted separately, so an odd count cannot describe whole pairs). See
[Validation Limits](#validation-limits).

Map keys are validated too. AMQP 1.0 (§1.6.23) allows a key of any type, but PHP
arrays accept only `int` and `string` keys and retype the rest, so a lossy
conversion would silently collapse distinct entries (`null`, a list, a map and
`false` all become `''`; a symbol and a string of equal characters become one key;
`true`, `1.0` and `'1'` all become the int `1`). The decoder rejects such a key
with a `DeserializationException` naming its type, so no entry is lost silently.
It rejects a key that is not an `int` or `string`: a non-scalar key (null, list,
map, …), or a float/bool key that PHP would retype to int. It also rejects a key
that lands on the same PHP array key as an earlier key: a symbol and a string of
equal characters, an int and its numeric-string spelling, or an exact duplicate,
which AMQP 1.0 forbids anyway. Maps of distinct `int` and `string` keys —
including an empty string — decode unchanged.

### Described Types

AMQP uses described types for message sections:

```
[0x00] [descriptor] [value]
```

Descriptor can be:
- Small ulong (0x53): `0x53 0x70` = descriptor 0x70 (Header)
- Symbol: `0xa3 0x10 "amqp:header:list"`, where `0x10` is the length of the name (16 bytes)

## AMQP 1.0 Message Sections

### Section Overview

An AMQP message consists of multiple sections, each with a descriptor:

| Descriptor | Symbolic descriptor | Section | Description |
|------------|---------------------|---------|-------------|
| 0x70 | `amqp:header:list` | Header | Message header (durable, priority, ttl) |
| 0x71 | `amqp:delivery-annotations:map` | DeliveryAnnotations | Delivery-specific annotations |
| 0x72 | `amqp:message-annotations:map` | MessageAnnotations | Message metadata annotations |
| 0x73 | `amqp:properties:list` | Properties | Message properties (13 fields) |
| 0x74 | `amqp:application-properties:map` | ApplicationProperties | Application-defined properties |
| 0x75 | `amqp:data:binary` | Data | Binary body content |
| 0x76 | `amqp:amqp-sequence:list` | AmqpSequence | Body as AMQP sequence |
| 0x77 | `amqp:amqp-value:*` | AmqpValue | AMQP-typed body value |
| 0x78 | `amqp:footer:map` | Footer | Message footer (annotations) |

A symbolic descriptor decodes the same as its numeric code. A section with an
unknown descriptor is skipped.

### Section Binary Format

Each section follows this pattern:

```
[0x00] [descriptor] [value]
```

**Example - Properties section:**
```
0x00                    # Described type marker
0x53 0x73               # Descriptor: smallulong 0x73 (Properties)
0xc0 0x1e 0x07          # List8: size=30 (1 count byte + 29 content bytes), count=7
  0xa1 0x0a message-id  # Field 0: message-id = "message-id"
  0x40 x5               # Fields 1-5: null (user-id, to, subject, reply-to, correlation-id)
  0xa1 0x0a text/plain  # Field 6: content-type = "text/plain"
```

The fields are **positional**, so reaching `content-type` (index 6) means
encoding the five fields before it as null. `size` counts the count byte plus
every content byte, and the decoder now checks that the elements consume it
exactly.

### Properties Field Mapping

The Properties section (0x73) contains 13 ordered fields:

| Index | Field Name | Type | Description |
|-------|------------|------|-------------|
| 0 | message-id | * | Unique message identifier |
| 1 | user-id | binary | User ID of the sender |
| 2 | to | string | Destination address |
| 3 | subject | string | Message subject/topic |
| 4 | reply-to | string | Reply address |
| 5 | correlation-id | * | Correlation identifier |
| 6 | content-type | string | MIME content type |
| 7 | content-encoding | string | Content encoding |
| 8 | absolute-expiry-time | timestamp | Expiration time |
| 9 | creation-time | timestamp | Creation timestamp |
| 10 | group-id | string | Group identifier |
| 11 | group-sequence | uint | Group sequence number |
| 12 | reply-to-group-id | string | Reply-to group ID |

*Note: Fields are positional in the list. Null values are skipped.*

The Properties section must be a list (list0, list8 or list32). A map, a scalar or
a described value raises a `DeserializationException`. A null value decodes as no properties.

### Complete Message Example

Every `size` below is the count byte plus the content bytes — the exact values
the decoder requires (a mismatch is rejected, see [Validation
Limits](#validation-limits)):

```
# Header section (0x70)
00 53 70                    # Described type, descriptor 0x70
C0 02 01 42                 # List8: size=2, count=1, boolean false
                            # Header: durable=false

# Properties section (0x73)
00 53 73                    # Described type, descriptor 0x73
C0 24 08                    # List8: size=36, count=8 (fields are positional)
  A1 09 6D6573736167652D31  # Field 0:   message-id = "message-1"
  40 40 40 40 40            # Fields 1-5: null
  A1 0A 746578742F706C61696E # Field 6:  content-type = "text/plain"
  A1 05 7574662D38          # Field 7:   content-encoding = "utf-8"

# ApplicationProperties section (0x74)
00 53 74                    # Described type, descriptor 0x74
C1 1E 04                    # Map8: size=30, count=4 (2 pairs)
  A1 07 636F756E747279      # key: "country"
  A1 02 5553                # value: "US"
  A1 04 63697479            # key: "city"
  A1 08 4E657720596F726B    # value: "New York"

# Data section (0x75)
00 53 75                    # Described type, descriptor 0x75
A0 0D                       # Vbin8: length=13
  48656C6C6F2C20576F726C6421  # "Hello, World!"
```

## AmqpDecoder

### Decoding Single Values

```php
use CrazyGoat\RabbitStream\Client\AmqpDecoder;

$data = "\x52\x2a";  # smalluint 42
[$value, $newPosition] = AmqpDecoder::decodeValue($data, 0);
// $value = 42
// $newPosition = 2
```

### Decoding Complete Messages

```php
use CrazyGoat\RabbitStream\Client\AmqpDecoder;

$binaryMessage = /* ... AMQP message bytes ... */;
$sections = AmqpDecoder::decodeMessage($binaryMessage);

// Returns:
// [
//   'header' => ['durable' => false, 'priority' => 4],
//   'deliveryAnnotations' => null,
//   'messageAnnotations' => ['x-opt-sequence-number' => 12345],
//   'properties' => [
//     'message-id' => 'msg-001',
//     'content-type' => 'application/json',
//   ],
//   'applicationProperties' => ['tenant' => 'acme'],
//   'body' => '{"order": 123}',
//   'footer' => null,
// ]
```

### Validation Limits

`decodeValue()` and `decodeMessage()` both take an optional `int $maxDepth`
(default `AmqpDecoder::MAX_RECURSION_DEPTH`, 32) and reject anything nested
deeper. On the consume path the limit comes from the consumer instead — see
`maxDecodeDepth` in the [Consumer API reference](../api-reference/consumer.md) —
and is applied where the lazy decode actually happens, inside `Message`.

Beyond depth, a payload is rejected (with `DeserializationException`) when:

| Rule | Why |
|------|-----|
| A compound declares at most 131,072 elements | A truthful `count` of millions of 1-byte elements would build a multi-hundred-MB PHP array from a small frame — an uncatchable OOM fatal |
| A compound's `count` fits the bytes actually available | Same, for a `count` that simply lies |
| A compound's elements consume exactly its declared `size` | A lying `size` otherwise desynchronises everything decoded after it |
| A map's `count` is even | Keys and values are counted separately |
| A map key is an int or string that does not collide with an earlier key | A non-scalar or float/bool key would be lost or retyped, and a colliding key would overwrite an earlier entry silently |
| A Data section (0x75) carries a PHP string | Any other value (a list, a map, a number) throws. Before #452 it was dropped silently, leaving an empty body. A `str8` or `sym8` string is tolerated, see below |
| A Properties section (0x73) is a list (list0, list8 or list32), or null | A map, a scalar or a described value used to give empty properties, or shifted keys read as field indexes, with no error |
| Every variable-width length fits the frame | Bounds are compared as subtractions, so a 32-bit length cannot overflow the check |

### Tolerated Malformed Input

Some malformed input decodes without an error. The decoder keeps this behaviour,
so existing consumers do not break. Do not rely on a body from such a message
being valid AMQP 1.0.

| Input | Result |
|-------|--------|
| A Properties section (0x73) whose value is null (0x40) | No properties (`[]`) |
| A Data section (0x75) whose value is `str8` or `sym8`, not binary | The string bytes become the body |
| A string AmqpValue (0x77) followed by a Data section | The Data bytes are joined to the AmqpValue string, for example `XY` |
| An AmqpSequence (0x76) or a non-string AmqpValue (0x77) followed by a Data section | The Data body replaces the earlier body, with no error. For example, an AmqpSequence `[42]` then Data `Y` gives `Y` |
| A Data section followed by an AmqpValue (0x77) | The AmqpValue replaces the Data body, for example `X` |
| Two or more AmqpSequence sections (0x76) | Valid AMQP 1.0: their elements are concatenated in order, for example `[42]` then `[43]` gives `[42, 43]` (#1052) |
| A Data section (0x75) followed by an AmqpSequence (0x76) | The sequence replaces the Data body, for example Data `Y` then `[42]` gives `[42]` |
| Two AmqpValue sections (0x77) | The last one wins |

Osiris chunks have two more tolerated forms. See
[Error Handling](./osiris-chunk-format.md#error-handling).

### Section Access

```php
$sections = AmqpDecoder::decodeMessage($data);

// Access specific sections
$properties = $sections['properties'] ?? [];
$body = $sections['body'] ?? null;
$appProps = $sections['applicationProperties'] ?? [];

// Common property access
$messageId = $properties['message-id'] ?? null;
$contentType = $properties['content-type'] ?? 'application/octet-stream';
```

## AmqpMessageDecoder

### ChunkEntry to Message Pipeline

The `AmqpMessageDecoder` bridges Osiris chunks to high-level Message objects:

```
┌─────────────┐     ┌─────────────┐     ┌─────────────┐
│ ChunkEntry  │────▶│ AmqpDecoder │────▶│   Message   │
│  (binary)   │     │  (sections) │     │  (object)   │
└─────────────┘     └─────────────┘     └─────────────┘
```

### Decoding a Single Entry

```php
use CrazyGoat\RabbitStream\Client\AmqpMessageDecoder;
use CrazyGoat\RabbitStream\Client\ChunkEntry;

$entry = new ChunkEntry(
    offset: 12345,
    data: $amqpBinaryData,
    timestamp: 1699999999000
);

$message = AmqpMessageDecoder::decode($entry);

// Access message properties
echo $message->getOffset();      // 12345
echo $message->getTimestamp();   // 1699999999000
echo $message->getBody();        // Decoded body content
print_r($message->getProperties()); // AMQP properties
```

### Decoding Multiple Entries

```php
use CrazyGoat\RabbitStream\Client\AmqpMessageDecoder;

/** @var ChunkEntry[] $entries */
$entries = /* ... from OsirisChunkParser ... */;

$messages = AmqpMessageDecoder::decodeAll($entries);

foreach ($messages as $message) {
    echo "Offset: {$message->getOffset()}\n";
    echo "Body: {$message->getBody()}\n";
}
```

### Message Object Structure

```php
class Message
{
    public function __construct(
        private int $offset,
        private int $timestamp,
        private mixed $body,
        private array $properties,
        private array $applicationProperties,
        private array $messageAnnotations,
    )
    
    public function getOffset(): int;
    public function getTimestamp(): int;
    public function getBody(): mixed;
    public function getProperties(): array;
    public function getApplicationProperties(): array;
    public function getMessageAnnotations(): array;
}
```

## Working with Message Properties

### Common Property Patterns

```php
$message = AmqpMessageDecoder::decode($entry);
$props = $message->getProperties();

// Message identification
$messageId = $props['message-id'] ?? null;
$correlationId = $props['correlation-id'] ?? null;

// Routing information
$to = $props['to'] ?? null;
$replyTo = $props['reply-to'] ?? null;
$subject = $props['subject'] ?? null;

// Content metadata
$contentType = $props['content-type'] ?? 'application/octet-stream';
$contentEncoding = $props['content-encoding'] ?? null;

// Timestamps
$creationTime = $props['creation-time'] ?? null;
$expiryTime = $props['absolute-expiry-time'] ?? null;

// Grouping
$groupId = $props['group-id'] ?? null;
$groupSequence = $props['group-sequence'] ?? null;
```

### Application Properties

```php
$appProps = $message->getApplicationProperties();

// Access custom application metadata
$tenantId = $appProps['tenant-id'] ?? 'default';
$eventType = $appProps['event-type'] ?? 'unknown';
$version = $appProps['schema-version'] ?? '1.0';
```

### Message Annotations

```php
$annotations = $message->getMessageAnnotations();

// RabbitMQ-specific annotations
$sequenceNumber = $annotations['x-opt-sequence-number'] ?? null;
$offset = $annotations['x-opt-offset'] ?? null;
$partition = $annotations['x-opt-partition-key'] ?? null;
```

## Error Handling

### Decoding Errors

```php
use CrazyGoat\RabbitStream\Exception\DeserializationException;

try {
    $sections = AmqpDecoder::decodeMessage($data);
} catch (DeserializationException $e) {
    // Handle malformed AMQP data
    echo "Failed to decode: " . $e->getMessage();
}
```

### Common Error Cases

1. **Unexpected end of data** — Truncated message
2. **Unsupported type** — Unknown format code
3. **Invalid described type** — Missing 0x00 marker
4. **List/map count mismatch** — Corrupted compound type
5. **Map key cannot be represented** — A non-scalar, float/bool or colliding map key; the message names the key type

## Performance Considerations

### Lazy Decoding

For high-throughput scenarios, decode only needed sections:

```php
$sections = AmqpDecoder::decodeMessage($data);

// Only access what you need
if (isset($sections['applicationProperties']['priority'])) {
    // Process high-priority messages
}
```

### Body Handling

The body can be:
- **Data (0x75, `amqp:data:binary`):** Binary string — most common
- **AmqpSequence (0x76, `amqp:amqp-sequence:list`):** Array of AMQP values
- **AmqpValue (0x77, `amqp:amqp-value:*`):** Any AMQP type

```php
$body = $sections['body'];

if (is_string($body)) {
    // Binary data section
    $json = json_decode($body, true);
} elseif (is_array($body)) {
    // AmqpSequence or AmqpValue array
    foreach ($body as $item) {
        // Process each item
    }
}
```

## See Also

- [Osiris Chunk Format](./osiris-chunk-format.md)
- [Consuming Guide](../guide/consuming.md)
- [Message API Reference](../api-reference/message.md)
- [AMQP 1.0 Specification](https://docs.oasis-open.org/amqp/core/v1.0/os/amqp-core-overview-v1.0-os.html)

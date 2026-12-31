# Osiris Chunk Format

> Understanding RabbitMQ's internal stream storage format

## Overview

Osiris is RabbitMQ's internal stream storage engine. Messages are stored in "chunks" — binary blocks that contain multiple entries. This section explains the chunk format and how the library parses it.

## What is OsirisChunk

When consuming messages from RabbitMQ Streams, the server sends chunks of data via the `Deliver` (0x0008) command. Each chunk contains:

- **Chunk header** — Metadata about the chunk
- **Entries** — Individual messages (or sub-batches of messages)

The `OsirisChunkParser` class decodes these chunks: `parse()` and
`parseEntries()` return `ChunkEntry` objects, while `parseMessages()` returns
zero-copy `Message` views (see [Memory Usage](#memory-usage)).

## Chunk Structure

### Binary Layout

```
ON DISK (a user-data chunk):
┌─────────────────────────────────────────────────────────────┐
│                  CHUNK HEADER (48 bytes)                    │
├─────────────────────────────────────────────────────────────┤
│  Byte 0     │ Magic (4 bits) + Version (4 bits)              │
│  Byte 1     │ Chunk Type                                     │
│  Bytes 2-3  │ Number of Entries (uint16)                     │
│  Bytes 4-7  │ Number of Records (uint32)                     │
│  Bytes 8-15 │ Timestamp (int64, ms since Unix epoch)         │
│  Bytes 16-23│ Epoch (uint64)                                 │
│  Bytes 24-31│ Chunk First Offset / ChunkId (uint64)          │
│  Bytes 32-35│ Chunk CRC (uint32, CRC-32 of the data section) │
│  Bytes 36-39│ Data Length (uint32)                           │
│  Bytes 40-43│ Trailer Length (uint32)                        │
│  Byte 44    │ Bloom Size (uint8)                             │
│  Bytes 45-47│ Reserved (3 bytes)                             │
├─────────────────────────────────────────────────────────────┤
│  BLOOM FILTER (Bloom Size bytes)                            │
├─────────────────────────────────────────────────────────────┤
│  DATA SECTION (Data Length bytes)                           │
│  Entry 1    │ [Header] [Data]                                │
│  Entry 2    │ [Header] [Data]                                │
│  ...        │ ...                                            │
│  Entry N    │ [Header] [Data]                                │
├─────────────────────────────────────────────────────────────┤
│  TRAILER (Trailer Length bytes)                             │
└─────────────────────────────────────────────────────────────┘
```

The bloom filter sits **between** the header and the data section on disk
(`osiris_log.erl`: `DataPos = Pos + HEADER_SIZE_B + FilterSize`), and the trailer
follows the data.

On the stream-protocol wire a `Deliver` (0x0008) frame carries the header and the
data section **only** for user-data chunks — the bloom filter and trailer bytes
are not transmitted. The header still declares their on-disk sizes (`Trailer
Length`, `Bloom Size`), so those two fields are informational in a delivered
chunk and a nonzero value with no bytes behind it is legitimate.
`OsirisChunkParser` bounds entry parsing to exactly `Data Length` bytes and
never reads past them.

### Header Details

**Magic and Version (Byte 0):**
```
Bits 7-4: Magic number (must be 5)
Bits 3-0: Version (must be 0)

Example: 0x50 = Magic 5, Version 0
```

**Chunk Type (Byte 1):**
```
0: User data chunk (normal messages)
1: Offset tracking chunk
2: Snapshot chunk
```

**Number of Entries (Bytes 2-3):**
- Unsigned 16-bit integer
- Count of entries in the data section (not messages — a sub-batch counts as 1 entry)

**Number of Records (Bytes 4-7):**
- Unsigned 32-bit integer
- Total records across all entries; a sub-batch contributes its inner record count, not 1
- Verified against the records parsed from the data section; a mismatch is rejected

**Timestamp (Bytes 8-15):**
- Signed 64-bit integer (milliseconds since Unix epoch)
- Applied to all entries in the chunk

**Epoch (Bytes 16-23):**
- Unsigned 64-bit integer
- Leader epoch that wrote the chunk; used by the broker for replication and recovery

**Chunk First Offset (Bytes 24-31):**
- Unsigned 64-bit integer
- Offset of the first record in this chunk

**Chunk CRC (Bytes 32-35):**
- Unsigned 32-bit integer
- CRC-32 of the data section that follows the header (the same standard
  CRC-32 as `erlang:crc32` / PHP's `crc32()`)
- Verified by `OsirisChunkParser` on every delivered chunk since #403;
  see the `verifyCrc` option on `Consumer` to disable it

**Data Length (Bytes 36-39):**
- Unsigned 32-bit integer
- Length in bytes of the data section (the entries) that follows the header

**Trailer Length (Bytes 40-43):**
- Unsigned 32-bit integer
- On-disk length of the trailer section
- Informational only: a `Deliver` frame for a user-data chunk omits the trailer
  bytes, so the field can be nonzero with no bytes behind it. The parser never
  reads it.

**Bloom Size (Byte 44):**
- Unsigned 8-bit integer
- On-disk size of the bloom filter section (used for stream filtering)
- Informational only for the same reason as `Trailer Length`; the parser never
  reads the bloom bytes

**Reserved (Bytes 45-47):**
- 3 bytes reserved for future extensions (alignment to 4 bytes)

## Entry Types

### Simple Entry

A single message entry:

```
┌────────────────────────────────────────┐
│  Header (4 bytes)                      │
│  ├─ Bit 31: 0 (simple entry flag)      │
│  └─ Bits 30-0: Entry size (31 bits)    │
├────────────────────────────────────────┤
│  Data (N bytes)                        │
│  └─ Raw AMQP 1.0 message bytes         │
└────────────────────────────────────────┘
```

**Header format:**
```
0xxx xxxx xxxx xxxx xxxx xxxx xxxx xxxx
└┬┘ └────────── size (31 bits) ─────────┘
 │
 └─ 0 = simple entry
```

**Example:**
```
Header: 0x00 0x00 0x01 0xF4  (size = 500 bytes)
Data:   [500 bytes of AMQP message]
```

### Sub-Batch Entry

A sub-batch packs multiple messages into one entry. The entry header is a single
byte, followed by a uint16 record count, the uncompressed and compressed sizes,
and then the sub-batch body:

```
┌────────────────────────────────────────┐
│  Header (1 byte)                       │
│  ├─ Bit 7: 1 (sub-batch flag)          │
│  ├─ Bits 6-4: Codec (3 bits)           │
│  └─ Bits 3-0: Reserved (0)             │
├────────────────────────────────────────┤
│  Number of Records (uint16, 2 bytes)   │
├────────────────────────────────────────┤
│  Uncompressed Size (uint32, 4 bytes)   │
├────────────────────────────────────────┤
│  Compressed Size (uint32, 4 bytes)     │
├────────────────────────────────────────┤
│  Sub-Batch Data (Compressed Size bytes)│
└────────────────────────────────────────┘
```

**Header format:**
```
1ccc rrrr
└┬┘ └─┬┘
 │    └─ Reserved bits (0)
 │
 └─ Codec (3 bits): 0=none, 1=gzip, 2=snappy, 3=lz4, 4=zstd
```

The record count is the uint16 that immediately follows the header byte; it is
**not** packed into the header. Each inner record is a uint32 length prefix
followed by that many bytes of raw AMQP message data.

**Example:**
```
Header:            0x80             (sub-batch, codec=0, reserved=0)
Number of records: 0x00 0x64        (100)
Uncompressed:      0x00 0x01 0x00 0x00  (65536 bytes)
Compressed:        0x00 0x00 0x80 0x00  (32768 bytes)
Data:              [32768 bytes of uncompressed message data]
```

## Compression Support

### Current Status

The parser decodes all five codecs that the Java client defines. Publishing is gzip only:
`Producer::sendBatchCompressed()` cannot write snappy, lz4 or zstd.

The library currently supports:
- ✅ Simple entries (uncompressed single messages)
- ✅ Sub-batches with codec = 0 (no compression)
- ✅ Decoding sub-batches with codecs 1 to 4, when the PHP extension of the codec is loaded
- ✅ Publishing gzip sub-batches with `Producer::sendBatchCompressed()` (ext-zlib)
- ❌ Publishing snappy, lz4 or zstd sub-batches

### Codec Values

The codec numbers match the `Compression` enum of the RabbitMQ Stream Java client
(`NONE=0, GZIP=1, SNAPPY=2, LZ4=3, ZSTD=4`).

| Codec | Value | Format of the body | PHP extension needed to decode |
|-------|-------|--------------------|--------------------------------|
| None | 0 | Records | none |
| Gzip | 1 | gzip stream (RFC 1952) | ext-zlib |
| Snappy | 2 | [Snappy framing format](https://github.com/google/snappy/blob/main/framing_format.txt) | ext-snappy |
| LZ4 | 3 | [LZ4 frame](https://github.com/lz4/lz4/blob/dev/doc/lz4_Frame_format.md) | ext-lz4 |
| Zstd | 4 | One [zstd frame](https://www.rfc-editor.org/rfc/rfc8878) | ext-zstd 0.15.0 or later |

The codec field has 3 bits. Values 5 to 7 are not defined, and the parser does not support them.

### Decoding Gzip Sub-Batches

The gzip body is a gzip stream (RFC 1952), as the Java client writes it.
The parser inflates the body and reads the records from the result. Each record has
the same offset and timestamp as a record in a simple entry.

The parser follows these rules:
1. It adds the `uncompressedSize` of each compressed sub-batch to a total for its chunk.
2. It throws `DeserializationException` before it inflates that sub-batch, if the total is more than `maxUncompressedChunkSize` bytes (default 32 MiB, 33 554 432). The `parse*()` methods take it as the last argument, and `createConsumer()` has the same option. A value below 1 throws `InvalidArgumentException`.
3. It inflates the body to no more than `uncompressedSize` bytes.
4. It throws `DeserializationException` if the body is corrupt or inflates to more than `uncompressedSize` bytes.
5. It throws `DeserializationException` if the inflated size is not exactly `uncompressedSize`.
6. It throws `DeserializationException` if ext-zlib is not loaded.

Rules 1 and 2 apply to all compressed codecs.

The sender sets `uncompressedSize`, so the declared size does not limit memory by itself. The per-chunk budget limits it. A chunk can use up to about that many bytes for inflated records, so a higher budget means more memory per chunk.

Install the ext-zlib extension to read gzip sub-batches.

### Decoding Snappy, LZ4 and Zstd Sub-Batches

The bodies are the formats that the Java and Go clients write. These PHP extensions cannot
read such a body safely with one call, so the parser reads the framing itself and gives the
extension one block at a time:

| Codec | Why one call is not enough | What the extension decodes |
|-------|----------------------------|----------------------------|
| Snappy | `snappy_uncompress()` reads only a raw block, not the framing format | each chunk, `snappy_uncompress()` |
| LZ4 | `lz4_uncompress_frame()` has no output limit | each block, `lz4_uncompress()` with a maximum size |
| Zstd | `zstd_uncompress()` has no output limit for a frame without a content size | each block, `zstd_uncompress_add()` |

The budget is checked first. Then the parser checks every size that the data declares (the
snappy block length, the LZ4 and zstd content size, the zstd window) before the extension
allocates memory. A frame without a content size is accepted, as the Java and Go clients
write such frames; the block-by-block decoding limits its output. The result must be exactly
`uncompressedSize` bytes. Checksums in the data are verified.

`DeserializationException` is thrown for a missing extension (the message names the codec and
the extension), for corrupt or truncated data, and for these unsupported features:

- LZ4 dependent (linked) blocks, dictionaries, legacy and skippable frames, and bytes after the frame
- Zstd dictionaries, skippable frames, more than one frame, and a window above 8 MiB (or above `uncompressedSize`, if larger)

The Java and Go clients use none of these with their default codecs. A custom LZ4 codec (.NET, Python)
must write independent blocks.

### Handling Unsupported Codecs

If a sub-batch uses codec 5, 6 or 7, the parser throws a `DeserializationException`.

## OsirisChunkParser

### Parsing a Chunk

```php
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Client\ChunkEntry;

$chunkBytes = /* ... from Deliver response ... */;

/** @var ChunkEntry[] $entries */
$entries = OsirisChunkParser::parse($chunkBytes);

foreach ($entries as $entry) {
    echo "Offset: {$entry->getOffset()}\n";
    echo "Timestamp: {$entry->getTimestamp()}\n";
    echo "Data size: " . strlen($entry->getData()) . " bytes\n";
}
```

### ChunkEntry Object

```php
class ChunkEntry
{
    public function __construct(
        private readonly int $offset,
        private readonly string $data,
        private readonly int $timestamp,
    ) {
    }

    public function getOffset(): int;
    public function getData(): string;      // Raw AMQP bytes
    public function getTimestamp(): int;    // Milliseconds since epoch
}
```

### Integration with Consumer

The `Consumer` class automatically uses `OsirisChunkParser`:

```php
use CrazyGoat\RabbitStream\VO\OffsetSpec;

// $connection is a high-level CrazyGoat\RabbitStream\Client\Connection
$consumer = $connection->createConsumer(
    stream: 'my-stream',
    offset: OffsetSpec::next(),
);

// Internally, the Consumer:
// 1. Receives a Deliver frame with chunk bytes
// 2. Calls OsirisChunkParser::parseMessages() to build zero-copy Message views
// 3. Buffers messages for consumption

$messages = $consumer->read();
```

## Complete Parsing Example

### Manual Chunk Parsing

```php
<?php

use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Client\AmqpDecoder;

// Raw chunk bytes from Deliver response
$chunkBytes = $deliverResponse->getChunkBytes();

// Step 1: Parse chunk into entries
$entries = OsirisChunkParser::parse($chunkBytes);

echo "Parsed " . count($entries) . " entries from chunk\n";

// Step 2: Decode each entry as AMQP message
foreach ($entries as $entry) {
    echo "\n--- Entry at offset {$entry->getOffset()} ---\n";
    
    // Raw AMQP data
    $amqpData = $entry->getData();
    
    // Decode AMQP sections
    $sections = AmqpDecoder::decodeMessage($amqpData);
    
    // Access message properties
    $props = $sections['properties'] ?? [];
    echo "Message ID: " . ($props['message-id'] ?? 'N/A') . "\n";
    echo "Content-Type: " . ($props['content-type'] ?? 'N/A') . "\n";
    
    // Access body
    $body = $sections['body'] ?? null;
    echo "Body: " . (is_string($body) ? substr($body, 0, 100) : json_encode($body)) . "\n";
}
```

### Using High-Level API

```php
// Simpler approach using AmqpMessageDecoder
$entries = OsirisChunkParser::parse($chunkBytes);
$messages = AmqpMessageDecoder::decodeAll($entries);

foreach ($messages as $message) {
    echo "Offset: {$message->getOffset()}\n";
    echo "Body: {$message->getBody()}\n";
    print_r($message->getProperties());
}
```

## Chunk Offset Calculation

### Offset Assignment

Offsets are assigned sequentially within a chunk. `ChunkId` (the Chunk First
Offset at header bytes 24-31) is the offset of the first record; every record
after it — including each inner record of a sub-batch — advances the cursor by
one:

```php
// ChunkId (Chunk First Offset) is header bytes 24-31
$chunkFirstOffset = $buffer->getUint64();
$currentOffset = $chunkFirstOffset;

foreach ($entries as $data) {
    // Each record gets the current offset, then the cursor advances
    $entry = new ChunkEntry($currentOffset, $data, $timestamp);
    $currentOffset++;
}
```

### Sub-Batch Offset Handling

For a sub-batch, each inner record gets its own offset. The record count is the
uint16 that follows the 1-byte entry header (see [Sub-Batch
Entry](#sub-batch-entry)):

```php
if ($isSubBatch) {
    $recordCount = $buffer->getUint16();       // Number of records (uint16)
    $uncompressedSize = $buffer->getUint32();
    $compressedSize = $buffer->getUint32();

    for ($j = 0; $j < $recordCount; $j++) {
        // Each inner record is a uint32 length prefix + that many bytes
        $entries[] = new ChunkEntry($currentOffset, $innerData, $timestamp);
        $currentOffset++;
    }
}
```

## Error Handling

### Invalid Magic

```php
$magic = ($magicVersion >> 4) & 0x0F;
if ($magic !== 5) {
    throw new DeserializationException(sprintf(
        'Invalid chunk magic: expected 5, got %d (raw byte: 0x%02x)',
        $magic,
        $magicVersion
    ));
}
```

### Unsupported Version

```php
$version = $magicVersion & 0x0F;
if ($version !== 0) {
    throw new DeserializationException(sprintf(
        'Unsupported chunk version: expected 0, got %d',
        $version
    ));
}
```

### Unsupported Chunk Type

```php
$chunkType = $buffer->getUint8();
if ($chunkType !== 0) {
    throw new DeserializationException(
        sprintf('Unsupported chunk type: expected 0 (user data), got %d', $chunkType)
    );
}
```

### Tolerated Extra Bytes

The parser reads only the declared entry count and the declared sub-batch record
count. Bytes inside the data section that come after them are ignored, and no
exception is thrown. The chunk CRC covers those bytes, so the CRC does not flag
them. Both forms below are tolerated malformed input. Do not rely on them in a
valid chunk.

- A chunk declares one entry, and extra bytes follow it inside `dataLength`.
- A sub-batch declares one record, and extra bytes follow it inside `compressedSize`.

## Performance Considerations

### Memory Usage

Chunks can be large (up to several MB). How much the parser copies depends on
the entry point:

- `parseMessages()` builds each `Message` as a zero-copy view
  (`Message::fromChunkView()`), sharing the chunk buffer. PHP strings are
  refcounted, so every message from one chunk just bumps that one buffer's
  refcount instead of copying its own payload out — including sub-batch inner
  records. The entry bytes are copied only once, later, when a message is
  actually decoded.
- `parse()` / `parseEntries()` return `ChunkEntry` objects that hold real byte
  strings: each entry's payload is copied out of the chunk (`substr()`), and a
  sub-batch payload is copied as well before its inner records are split. Use
  this path only when you need `ChunkEntry` instances.
- AMQP decoding is deferred on both paths until a `Message` accessor (or
  `AmqpMessageDecoder`) actually needs the sections.

Entry parsing is always bounded to the header's `Data Length`; the parser never
reads into the bloom filter or trailer.

### Batch Processing

For high-throughput scenarios, batch the zero-copy `Message` views yielded by
`parseMessages()`. This keeps only the current batch of views in the batch array;
there is no need to parse and copy every `ChunkEntry` first or call
`AmqpMessageDecoder::decodeAll()`:

```php
// processMessage() is a placeholder for your application code.
// $chunkBytes: the chunk bytes from the Deliver response, as in the first snippet.
$batchSize = 100;
$batch = [];
$processBatch = static function (array $messages): void {
    foreach ($messages as $message) {
        processMessage($message);
    }
};

foreach (OsirisChunkParser::parseMessages($chunkBytes) as $message) {
    $batch[] = $message;

    if (count($batch) === $batchSize) {
        $processBatch($batch);
        $batch = [];
    }
}

// Process the final batch when it contains fewer than $batchSize messages.
if ($batch !== []) {
    $processBatch($batch);
}
```

## See Also

- [AMQP Message Decoding](./amqp-message-decoding.md)
- [Consuming Guide](../guide/consuming.md)
- [Consumer API Reference](../api-reference/consumer.md)
- [RabbitMQ Streams Documentation](https://www.rabbitmq.com/docs/streams)

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Contract;

use CrazyGoat\RabbitStream\Client\AmqpDecoder;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\OsirisChunkParser;
use CrazyGoat\RabbitStream\Client\Producer;
use CrazyGoat\RabbitStream\Client\Routing\RoutingStrategy;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Response\MetadataResponseV1;
use CrazyGoat\RabbitStream\VO\CommandVersion;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use SensitiveParameter;

/**
 * A connection to a RabbitMQ stream broker: stream and super-stream
 * management, offset tracking, and factories for producers and consumers.
 *
 * This is the seam {@see \CrazyGoat\RabbitStream\Client\Connection}
 * implements; it is the public API of the library, so a test double only has
 * to satisfy this contract.
 *
 * Unless a method says otherwise, a correlated response carrying a non-OK
 * response code is asserted during deserialization and raises a
 * {@see ProtocolException} rather than being returned (see #424); inspect
 * `ProtocolException::getResponseCode()` to branch on the exact code.
 */
interface ConnectionInterface
{
    /**
     * Create a stream on the broker.
     *
     * @param string $name Stream name.
     * @param array<string, string> $arguments Optional stream arguments such as
     *                                 `max-length-bytes` or `max-age`.
     * @throws ProtocolException If the broker returns a non-OK response code (for example
     *                                 the stream already exists), or the response has an
     *                                 unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Create response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function createStream(string $name, array $arguments = []): void;

    /**
     * Delete a stream from the broker.
     *
     * A stream that does not exist is reported as a {@see ProtocolException}
     * (the broker's non-OK response code is asserted during deserialization),
     * not as a return value.
     *
     * @param string $name Stream name.
     * @throws ProtocolException If the broker returns a non-OK response code (for example
     *                                 the stream does not exist), or the response has an
     *                                 unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 DeleteStream response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function deleteStream(string $name): void;

    /**
     * Create a super stream: a logical stream backed by physical partition
     * streams, with broker-side exchange bindings between them.
     *
     * The broker applies $arguments to every partition stream it creates.
     *
     * @param string $name Super stream name.
     * @param string[] $partitions Partition (physical stream) names to create.
     * @param string[] $bindingKeys Exchange binding key per partition, same order as
     *                                 $partitions, matched by route().
     * @param array<string, string> $arguments Per-partition stream arguments, same keys as
     *                                 createStream().
     * @throws ProtocolException If the broker returns a non-OK response code (for example
     *                                 the super stream already exists or an argument is
     *                                 invalid), or the response has an unexpected command or
     *                                 version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 CreateSuperStream response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function createSuperStream(
        string $name,
        array $partitions = [],
        array $bindingKeys = [],
        array $arguments = []
    ): void;

    /**
     * Delete a super stream and all of its partition streams.
     *
     * A super stream that does not exist is reported as a {@see ProtocolException}
     * (the broker's non-OK response code is asserted during deserialization), not
     * as a return value.
     *
     * @param string $name Super stream name.
     * @throws ProtocolException If the broker returns a non-OK response code (for example
     *                                 the super stream does not exist), or the response has
     *                                 an unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 DeleteSuperStream response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function deleteSuperStream(string $name): void;

    /**
     * Ask the broker which partition stream(s) a routing key maps to, using the
     * exchange bindings created by createSuperStream().
     *
     * More than one partition can legitimately match a single key when binding
     * keys overlap. A broker error does not produce an empty array; it raises a
     * {@see ProtocolException}.
     *
     * @param string $routingKey Routing key to resolve.
     * @param string $superStream Super stream name.
     * @return string[] Matching partition stream names.
     * @throws ProtocolException If the broker returns a non-OK response code, or the
     *                                 response has an unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Route response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function route(string $routingKey, string $superStream): array;

    /**
     * Resolve a super stream's partition (physical stream) names.
     *
     * @param string $superStream Super stream name.
     * @return list<string> Partition stream names.
     * @throws ProtocolException If the super stream does not exist (the broker's Partitions
     *                                 response code is asserted during deserialization), exists
     *                                 but currently has zero partitions, or the response has an
     *                                 unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Partitions response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function partitions(string $superStream): array;

    /**
     * Check whether a stream exists on the broker.
     *
     * `false` means "not reported as OK", not "does not exist". It covers every other
     * per-stream code (for example ACCESS_REFUSED or STREAM_NOT_AVAILABLE), an unknown code
     * and a reply without an entry for the stream. Do not create a stream because this
     * method returned `false`; use {@see self::streamStatus()} for that.
     *
     * @param string $name Stream name.
     * @return bool True only if the broker reports the stream with an OK response code.
     * @throws ProtocolException If the response has an unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Metadata response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function streamExists(string $name): bool;

    /**
     * Return the response code that the broker reports for a stream.
     *
     * A non-OK code is a normal result, not an exception. Create a missing stream only
     * when the result is STREAM_NOT_EXIST. OK means that the stream exists, not that its
     * leader is available.
     *
     * @param string $stream Stream name.
     * @return ResponseCodeEnum The per-stream code from the Metadata response.
     * @throws ProtocolException If the response has no entry for the stream, carries a code
     *                                 that ResponseCodeEnum does not know, or has an
     *                                 unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Metadata response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function streamStatus(string $stream): ResponseCodeEnum;

    /**
     * Fetch the broker's statistics for a stream.
     *
     * @param string $name Stream name.
     * @return array<string, int> Statistic key => value. The broker sends `first_chunk_id`,
     *                                 `last_chunk_id`, `committed_chunk_id` and `committed_offset`.
     * @throws ProtocolException If the broker returns a non-OK response code (for example
     *                                 the stream does not exist), or the response has an
     *                                 unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 StreamStats response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function getStreamStats(string $name): array;

    /**
     * Fetch metadata for one or more streams in a single round trip.
     *
     * The Metadata response has no top-level response code; each returned
     * StreamMetadata carries its own, so a non-existent stream is represented in
     * the result rather than raised.
     *
     * @param array<int, string> $streams Stream names to query.
     * @return MetadataResponseV1 Brokers and per-stream metadata.
     * @throws ProtocolException If the response has an unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Metadata response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function getMetadata(array $streams): MetadataResponseV1;

    /**
     * Query the offset last stored for a named consumer on a stream.
     *
     * The returned value is the offset of the last processed message. Resume
     * with `OffsetSpec::offset($stored + 1)`, because `OffsetSpec::offset()`
     * is inclusive. Values written by the high-level consumers of this library
     * up to 1.x are next offsets; see the upgrade notes before resuming from
     * one. `null` means nothing has been stored for this reference/stream pair
     * yet (the broker answered `NO_OFFSET`, `0x13`) — a normal first-run
     * outcome, not an error (#467). Any other non-OK response code still raises
     * a {@see ProtocolException}.
     *
     * @param string $reference Consumer name the offset was stored under.
     * @param string $stream Stream name.
     * @return int|null The stored offset of the last processed message, or null when no offset is stored.
     * @throws ProtocolException If the broker returns a non-OK response code other than
     *                                 NO_OFFSET, or the response has an unexpected command or
     *                                 version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 QueryOffset response.
     * @throws InvalidArgumentException If $reference is longer than 255 bytes, or the
     *                                 serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function queryOffset(string $reference, string $stream): ?int;

    /**
     * Resolve an offset specification to a concrete offset in a stream.
     *
     * The answer is usually a chunk id, not a message offset. `first()` answers
     * with the first chunk id, `last()` with the last chunk id, `offset($n)`
     * with the id of the chunk that contains offset `n` (the offset of that
     * chunk's first message), and `timestamp($ms)` with the first chunk whose
     * chunk timestamp is at or after `$ms`. When the specification points at or
     * past the end of the stream — `next()`, an offset above the last message,
     * or a timestamp later than the last chunk's timestamp — the answer is the
     * next offset to be written (the committed offset + 1). On a stream with
     * several chunks an inside-stream answer can therefore be lower than a
     * requested offset. On an empty stream, `first()`, `last()` and `next()`
     * all answer `0`.
     *
     * The command was added in RabbitMQ 4.3. The client sends it without
     * advertising it in ExchangeCommandVersions, because advertising
     * `RESOLVE_OFFSET_SPEC` (`0x001f`) crashes RabbitMQ 3.13–4.2, which
     * never defined the key. When the handshake reported the broker's command
     * versions and the list has no ResolveOffsetSpec v1 range, this method
     * throws a ProtocolException before writing, so an old broker does not lose
     * the connection. When the optional ExchangeCommandVersions exchange did
     * not complete — RabbitMQ older than 3.11, a timeout, a non-OK reply or a
     * malformed reply — no range is known and the frame is sent; on a broker
     * that predates 4.3 its unknown-frame close then surfaces as a
     * ConnectionException.
     *
     * @param string $stream Stream name.
     * @param OffsetSpec $offsetSpec Position to resolve.
     * @param array<string, string> $properties Optional ResolveOffsetSpec request
     *                                 properties, sent verbatim. The broker understands `chunk_selector`
     *                                 (`user_data` or `all`), `filter.` keys such as `filter.0`,
     *                                 and `match-unfiltered`; the client does not validate them.
     * @return int The resolved offset: a chunk id, or the next offset to be written for a
     *                                 specification at or past the end of the stream.
     * @throws ProtocolException If the broker reported no ResolveOffsetSpec v1 support
     *                                 (RabbitMQ < 4.3), returns a non-OK response code (for
     *                                 example STREAM_NOT_EXIST or NO_OFFSET), or the response
     *                                 has an unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 ResolveOffsetSpec response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails; a
     *                                 broker whose command versions were not negotiated closes
     *                                 the connection on the unknown frame.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function resolveOffsetSpec(string $stream, OffsetSpec $offsetSpec, array $properties = []): int;

    /**
     * Close the connection and every producer and consumer it owns.
     *
     * Idempotent: after the first call the method returns immediately. A
     * failure while closing an individual producer or consumer is logged and
     * does not abort the shutdown; the broker Close exchange is still performed,
     * and the underlying socket is closed even if that exchange fails.
     *
     * @throws ProtocolException If the broker returns a non-OK Close response code, or the
     *                                 response has an unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Close response.
     * @throws ConnectionException If the socket is not connected or the Close exchange fails.
     * @throws DeserializationException If the Close response frame cannot be deserialized.
     * @throws TimeoutException If the Close response does not arrive in time.
     */
    public function close(): void;

    /**
     * Authenticate the open connection again with a new password or token.
     *
     * A rejected password closes the socket. Needs RabbitMQ 3.13.0 or later.
     *
     * @param string $password New password or token.
     * @param float $timeout Seconds to wait for the reply.
     * @throws AuthenticationException If the broker rejects the password.
     * @throws InvalidArgumentException If an argument is invalid or the
     *                                 mechanism has no password.
     * @throws ProtocolException If the broker is older than 3.13.
     * @throws UnexpectedResponseException If the reply has another type.
     * @throws ConnectionException If the connection is closed or fails.
     * @throws DeserializationException If the reply cannot be read.
     * @throws TimeoutException If the reply does not arrive in time.
     * @see \CrazyGoat\RabbitStream\Client\Connection::renewCredentials() for the full rules.
     */
    public function renewCredentials(#[SensitiveParameter] string $password, float $timeout = 10.0): void;

    /**
     * Whether the underlying socket is still valid.
     *
     * This is a local check of the stream resource; it does not probe the broker,
     * so a peer that has gone away without the socket noticing still reports
     * `true` until the next read or write fails.
     *
     * @return bool True while the underlying stream resource is still valid.
     */
    public function isConnected(): bool;

    /**
     * Create a producer for publishing to a stream.
     *
     * Declares the publisher eagerly, so a missing stream is reported here as a
     * {@see ProtocolException} rather than on the first publish. The publisher id
     * is reserved for the connection until the returned producer is closed.
     *
     * @param string $stream Stream to publish to.
     * @param string|null $name Optional producer name; assigning one enables
     *                                 server-side deduplication and makes the producer read back
     *                                 its publishing sequence on creation.
     * @param callable|null $onConfirm Optional callback invoked with a ConfirmationStatus
     *                                 for each confirmed or failed publish.
     * @param int $maxPendingConfirms Maximum outstanding unconfirmed publishes
     *                                 before send() back-pressures.
     * @param float $redeclareTimeout Seconds a stale publisher keeps retrying
     *                                 DeclarePublisher after a MetadataUpdate before
     *                                 ensureDeclared() gives up.
     * @param int|null $batchSize Buffer send() messages and auto-flush one batch when the
     *                                 buffer reaches this size (#1165). Null (the default) sends
     *                                 immediately. Must be at least 1 and no larger than a positive
     *                                 $maxPendingConfirms.
     * @param float|null $lingerSeconds Flush the buffered sends once the oldest buffered
     *                                 message is this many seconds old (#1154). Requires $batchSize.
     * @param float $closeConfirmDrainTimeout Seconds close() waits for outstanding
     *                                 publish confirms before abandoning them; defaults to
     *                                 Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT. Must be >= 0.
     * @param int $maxUncompressedBatchSize Maximum uncompressed record bytes of one
     *                                 sendBatchCompressed() batch
     *                                 (default 32 MiB). A value below 1 throws
     *                                 InvalidArgumentException.
     * @return ProducerInterface A declared producer whose publisher id stays reserved by
     *                                 this connection until the producer is closed.
     * @throws ConnectionException If the socket is not connected, a write or read fails, or
     *                                 all publisher ids are in use.
     * @throws InvalidArgumentException If the connection already has maxPublishers live
     *                                 publishers, $redeclareTimeout or
     *                                 $closeConfirmDrainTimeout is negative, $name is longer
     *                                 than 255 bytes, or the serialized DeclarePublisher
     *                                 request exceeds the negotiated outgoing frame size.
     * @throws ProtocolException If the stream does not exist (the DeclarePublisher response
     *                                 code is asserted), or the response has an unexpected
     *                                 command or version.
     * @throws UnexpectedResponseException If a named producer's sequence query receives an
     *                                 unexpected response type.
     * @throws DeserializationException If a response frame cannot be deserialized.
     * @throws TimeoutException If a response does not arrive in time.
     */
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

    /**
     * Create a consumer that subscribes to a stream.
     *
     * Subscribes eagerly, so a missing stream is reported here as a
     * {@see ProtocolException} rather than on the first read. The subscription id
     * is reserved for the connection until the returned consumer is closed.
     *
     * @param string $stream Stream to consume from.
     * @param OffsetSpec $offset Where the subscription starts.
     * @param string|null $name Optional consumer name; required for offset tracking
     *                                 (storeOffset()/queryOffset()) and for
     *                                 $singleActiveConsumer.
     * @param int $autoCommit Number of messages between automatic offset commits;
     *                                 `0` disables the count trigger.
     * @param int $initialCredit Initial (and minimum) number of chunks in flight,
     *                                 1..Consumer::MAX_CREDIT.
     * @param array<int, string> $filterValues Stream filtering values, sent as
     *                                 `filter.0`, `filter.1`, ... properties (broker-side,
     *                                 chunk-granular filtering — see Consumer's docblock).
     * @param bool $matchUnfiltered When $filterValues is non-empty, also deliver
     *                                 messages published with no filter value.
     * @param bool $singleActiveConsumer Join the broker's single-active-consumer
     *                                 group for this $name; requires $name.
     * @param string|null $superStream Name of the super stream this partition
     *                                 belongs to, if any.
     * @param int $creditWindowBytes Target bytes in flight for the adaptive credit
     *                                 window; `0` pins the window to $initialCredit chunks.
     * @param int $maxDecodeDepth Maximum AMQP nesting depth accepted when a delivered
     *                                 message is decoded — see Consumer's constructor (#450).
     * @param bool $verifyCrc Verify every delivered chunk's CRC-32 against its header
     *                                 — see Consumer's constructor (#403).
     * @param int $maxBufferSize Message-bound back-pressure ceiling on unread
     *                                 messages; must be positive — see Consumer's constructor.
     * @param callable|null $postFilter Optional client-side predicate called with each
     *                                 delivered Message before buffering; returning false drops the
     *                                 message. Null keeps every message (#1155).
     * @param float|null $autoCommitIntervalSeconds Time-based auto-commit trigger in seconds (#1158).
     *                                 Enables auto-commit on its own: close() and a deactivation then
     *                                 also store the final offset.
     * @param int $maxUncompressedChunkSize Maximum total uncompressed size of the compressed
     *                                 sub-batches of one delivered chunk
     *                                 (default 32 MiB). A higher value allows more memory per
     *                                 chunk. A value below 1 throws InvalidArgumentException.
     * @return ConsumerInterface A subscribed consumer whose subscription id stays reserved
     *                                 by this connection until the consumer is closed.
     * @throws ConnectionException If the socket is not connected, a write or read fails, or
     *                                 all subscription ids are in use.
     * @throws InvalidArgumentException If the connection already has maxSubscribers live
     *                                 consumers, $maxBufferSize is not positive, $initialCredit is
     *                                 outside 1..Consumer::MAX_CREDIT, $autoCommit or $creditWindowBytes is
     *                                 negative, $maxDecodeDepth is below 1,
     *                                 $singleActiveConsumer is set without $name, $name is
     *                                 longer than 255 bytes while $singleActiveConsumer is set
     *                                 or auto-commit is enabled, or the serialized request
     *                                 exceeds the negotiated outgoing frame size.
     * @throws ProtocolException If the broker rejects the Subscribe with a non-OK response
     *                                 code, or the response has an unexpected command or version.
     * @throws DeserializationException If a response frame cannot be deserialized.
     * @throws TimeoutException If the Subscribe response does not arrive in time.
     */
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
        int $maxBufferSize = Consumer::DEFAULT_MAX_BUFFER_SIZE,
        ?callable $postFilter = null,
        ?float $autoCommitIntervalSeconds = null,
        int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
    ): ConsumerInterface;

    /**
     * Create a producer that publishes to a super stream's partitions,
     * routing each message via $strategy (default: hash routing — see
     * {@see \CrazyGoat\RabbitStream\Client\Routing\HashRoutingStrategy}).
     *
     * Resolves the partition list immediately (one partitions() round trip) but
     * opens each partition's Producer lazily on first publish to it. A
     * MetadataUpdate on any partition makes the next publish re-resolve the
     * topology.
     *
     * A named producer uses $name unchanged on every partition, like the Java,
     * .NET and Node clients: the broker stores a publishing sequence per stream
     * and reference, so the same name still resumes per partition. Every time a
     * partition's Producer is created — on the first start after an upgrade from
     * 1.x and on every later start — it also reads the sequence stored under the
     * old derived name "<name>-<partition>" and continues above the higher of
     * the two (GitHub #931). The read only ever raises ids and is skipped when
     * that derived name would exceed 255 bytes. An empty $name means an
     * anonymous producer, as in createProducer().
     *
     * @param string $superStream Super stream to publish to.
     * @param RoutingStrategy|null $strategy Routing strategy; defaults to HashRoutingStrategy.
     * @param string|null $name Optional producer name, used unchanged for every
     *                                 partition's Producer.
     * @param callable|null $onConfirm Optional confirmation callback, passed through
     *                                 to every partition's Producer.
     * @param int $maxPendingConfirms Back-pressure cap, passed through to every
     *                                 partition's Producer.
     * @param float $redeclareTimeout Re-declare timeout, passed through to every
     *                                 partition's Producer.
     * @param float $closeConfirmDrainTimeout Close-confirm drain timeout, passed
     *                                 through to every partition's Producer.
     * @param int $maxUncompressedBatchSize Maximum uncompressed record bytes of one
     *                                 sendBatchCompressed() batch, on every partition
     *                                 (default 32 MiB). A value below 1 throws
     *                                 InvalidArgumentException.
     * @return SuperStreamProducerInterface A producer that resolves partitions up front
     *                                 and opens one underlying Producer per partition lazily.
     * @throws ProtocolException If the super stream does not exist or has zero partitions,
     *                                 or a response has an unexpected command or version.
     * @throws UnexpectedResponseException If a partitions() response has an unexpected type.
     * @throws InvalidArgumentException If $name is longer than 255 bytes or a
     *                                 partitions() request exceeds the negotiated outgoing
     *                                 frame size. A negative $closeConfirmDrainTimeout is
     *                                 reported by a partition's Producer when it is created
     *                                 (the first publish to that partition), not here.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If a response frame cannot be deserialized.
     * @throws TimeoutException If a response does not arrive in time.
     */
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

    /**
     * Create a consumer that subscribes to every partition of a super stream,
     * all sharing the same consumer $name (required for single active
     * consumer to group them server-side).
     *
     * Offset tracking is per-partition; there is no super-stream-wide offset.
     *
     * @param string $superStream Super stream to consume from.
     * @param OffsetSpec $offset Starting offset, applied to every partition.
     * @param string|null $name Optional shared consumer name; required for
     *                                 $singleActiveConsumer and for offset tracking.
     * @param int $autoCommit Auto-commit interval, passed through to every
     *                                 partition's Consumer.
     * @param int $initialCredit Initial credit, passed through to every
     *                                 partition's Consumer.
     * @param bool $singleActiveConsumer Enable single active consumer per partition.
     * @param int $creditWindowBytes Adaptive credit window in bytes, passed through
     *                                 to every partition's Consumer.
     * @param int $maxDecodeDepth Maximum AMQP nesting depth, passed through to
     *                                 every partition's Consumer.
     * @param bool $verifyCrc Verify delivered chunk CRCs, passed through to every
     *                                 partition's Consumer (#403).
     * @param int $maxBufferSize Message-bound back-pressure ceiling passed through
     *                                 to every partition's Consumer; must be positive.
     * @param callable|null $postFilter Client-side predicate passed through to every
     *                                 partition Consumer (#1155).
     * @param float|null $autoCommitIntervalSeconds Time-based auto-commit interval in seconds, passed
     *                                 through to every partition Consumer (#1158).
     *                                 Enables auto-commit on its own: close() and a deactivation then
     *                                 also store the final offset.
     * @param int $maxUncompressedChunkSize Maximum total uncompressed size of the compressed
     *                                 sub-batches of one delivered chunk, on every partition
     *                                 (default 32 MiB). A higher value allows more memory per
     *                                 chunk. A value below 1 throws InvalidArgumentException.
     * @return SuperStreamConsumerInterface A consumer aggregating one plain Consumer per
     *                                 partition.
     * @throws ProtocolException If the super stream does not exist or has zero partitions,
     *                                 the broker rejects a Subscribe, or a response has an
     *                                 unexpected command or version.
     * @throws UnexpectedResponseException If a partitions() response has an unexpected type.
     * @throws ConnectionException If the socket is not connected, a write or read fails, or
     *                                 all subscription ids are in use.
     * @throws InvalidArgumentException If the connection would exceed maxSubscribers live
     *                                 consumers (counting every partition), or a Consumer argument is out of range
     *                                 (including a non-positive $maxBufferSize or a negative $autoCommit),
     *                                 $singleActiveConsumer is set without $name, $name is
     *                                 longer than 255 bytes while $singleActiveConsumer is set
     *                                 or auto-commit is enabled, or a partitions() request
     *                                 or a per-partition Subscribe request exceeds the
     *                                 negotiated outgoing frame size.
     * @throws DeserializationException If a response frame cannot be deserialized.
     * @throws TimeoutException If a response does not arrive in time.
     */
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
        int $maxBufferSize = Consumer::DEFAULT_MAX_BUFFER_SIZE,
        ?callable $postFilter = null,
        ?float $autoCommitIntervalSeconds = null,
        int $maxUncompressedChunkSize = OsirisChunkParser::DEFAULT_MAX_UNCOMPRESSED_CHUNK_SIZE,
    ): SuperStreamConsumerInterface;

    /**
     * Drive the incoming-frame loop, dispatching server-push frames.
     *
     * Deliveries, publish confirms/errors, heartbeats, MetadataUpdate and
     * ConsumerUpdate frames are handed to the callbacks registered by the
     * producers and consumers on this connection; heartbeats are echoed
     * automatically. Blocks until one of the stop conditions is met.
     *
     * @param int|null $maxFrames Stop after this many frames have been dispatched;
     *                                 `null` means no frame-count limit.
     * @param float|null $timeout Stop after this many seconds; `null` means no
     *                                 wall-clock limit. If both are null the loop runs until
     *                                 the connection closes or the socket is stopped.
     * @return int Number of frames dispatched; 0 means the loop ended on timeout, stop or
     *                                 disconnect without handling a frame.
     * @throws ConnectionException If the socket is not connected, a select, read or write fails, the
     *                                  peer closes the connection or sends nothing for two heartbeat
     *                                  intervals, an incomplete frame times out (also on its heartbeat
     *                                  write), a frame is over the size limit, or signal interruptions
     *                                  outrun StreamConnection::readLoop()'s retry bound.
     * @throws DeserializationException If a frame cannot be deserialized.
     * @throws ProtocolException If a server-push frame has an unexpected version, or a
     *                                  ConsumerUpdate handler or reconnect fails with a broker error.
     * @throws UnexpectedResponseException If a ConsumerUpdate handler or reconnect gets a reply of
     *                                  the wrong type.
     * @throws InvalidArgumentException If a ConsumerUpdate callback or handler returns an invalid reply.
     * @throws TimeoutException If a reply this loop must send (heartbeat echo, server-close
     *                                  acknowledgement, ConsumerUpdate reply) cannot be written in
     *                                  time, or a handler request gets no reply.
     */
    public function readLoop(?int $maxFrames = null, ?float $timeout = null): int;

    /**
     * Whether the broker reported support for a given command version during
     * the handshake (see Connection::supportsCommandVersion()).
     *
     * @param KeyEnum $key Command to check (for example KeyEnum::PUBLISH).
     * @param int $version Version to check (1-based).
     * @return bool True when the broker's reported range includes $version.
     */
    public function supportsCommandVersion(KeyEnum $key, int $version): bool;

    /**
     * The per-command version ranges the broker reported, keyed by command key.
     *
     * Empty when ExchangeCommandVersions was rejected, unanswered or not
     * implemented by the broker — callers should then assume v1 for every
     * command (see {@see self::supportsCommandVersion()}).
     *
     * @return array<int, CommandVersion> Supported ranges keyed by protocol command key.
     */
    public function getSupportedCommandVersions(): array;

    /**
     * The host the broker advertised in its Open response (`advertised_host`).
     *
     * A broker behind a load balancer can name the address a client should use
     * for later connections. The library reads the value during the handshake
     * of {@see \CrazyGoat\RabbitStream\Client\Connection::create()} and never
     * follows it on its own: pass it to a later `create(addressResolver: ...)`
     * when the connection should go there. This is not the super-stream
     * partition resolver.
     *
     * @return string|null The advertised host, or null when the broker sent none.
     */
    public function getAdvertisedHost(): ?string;

    /**
     * Set (or clear) the metrics collector reported to by this connection (#1156).
     *
     * @param MetricsCollectorInterface|null $collector The collector, or null to disable.
     * A throwing collector is caught and logged; it never changes behaviour.
     */
    public function setMetricsCollector(?MetricsCollectorInterface $collector): void;

    /**
     * The port the broker advertised in its Open response (`advertised_port`).
     *
     * The broker sends the port as a decimal string; this returns it as an
     * `int`, or null when the property is absent or outside 1..65535.
     *
     * @return int|null The advertised port, or null when the broker sent none or an
     *                  unusable value.
     */
    public function getAdvertisedPort(): ?int;

    /**
     * Store the offset for a named consumer on a stream.
     *
     * This is a one-way command: the protocol defines no StoreOffset response,
     * so no round trip is performed and no broker error is awaited here. The
     * supplied value is the offset of the last processed message; resume with
     * `OffsetSpec::offset($stored + 1)`, because `OffsetSpec::offset()` is
     * inclusive. Values written by the high-level consumers of this library up
     * to 1.x are next offsets; see the upgrade notes before resuming from one.
     *
     * @param string $reference Consumer name the offset is stored under.
     * @param string $stream Stream name.
     * @param int $offset Offset of the last processed message.
     * @throws ConnectionException If the socket is not connected or the write fails.
     * @throws InvalidArgumentException If $reference is longer than 255 bytes, or the
     *                                 serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws TimeoutException If the frame cannot be written within the socket timeout.
     */
    public function storeOffset(string $reference, string $stream, int $offset): void;
}

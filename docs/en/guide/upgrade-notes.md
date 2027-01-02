# Upgrade Notes

This guide explains how to upgrade the library. It lists the incompatible changes of each release. The full release notes are in [CHANGELOG.md](../../../CHANGELOG.md).

## Check the Requirements

Check the requirements of the new version before you upgrade. The library needs PHP 8.1 or later and a 64-bit PHP build. See [Requirements](../getting-started/requirements.md) and [Installation](../getting-started/installation.md).

## Upgrade Steps

1. Open [CHANGELOG.md](../../../CHANGELOG.md).
2. Read every release section between your current version and the target version.
3. Find the entries under `### Added (BREAKING)` and `### Changed (BREAKING)`. Each entry can break your code.
4. Change your code for each breaking entry. Use the table below as a list.
5. Run your application tests. See [Application Tests](application-tests.md).

## Incompatible Changes by Release

| Release | Change | Action |
|---|---|---|
| 2.1.0 | `ConnectionInterface` declares `setMetricsCollector()`. (#1156) | If your own class implements `ConnectionInterface`, add the method. |
| 2.1.0 | `ConnectionInterface` declares `renewCredentials()`, and `Connection::create()` appends the optional `?callable $credentialsProvider`. (#1157) | If your own class implements `ConnectionInterface`, add `renewCredentials()` to it. Callers of `Connection::create()` need no change. |
| 2.1.0 | `ProducerInterface` declares `flush()`. (#1165) | If your own class implements the interface, add `flush()` to it. It can do nothing when the class does not buffer. |
| 2.1.0 | `ConnectionInterface` declares `streamStatus()`. (#1103) | If your own class implements the interface, add `streamStatus()` to it. |
| 2.1.0 | `SuperStreamProducerInterface` declares `sendBatchCompressed()`. (#1134) | If your own class implements the interface, add `sendBatchCompressed()` to it. |
| 2.1.0 | `SuperStreamConsumerInterface` declares `markPartitionsStale()`, `isPartitionsStale()` and `refreshPartitions()`. (#1131) | If your own class implements the interface, add the three methods to it. |
| 2.1.0 | `createProducer()` of `Connection` and `ConnectionInterface` appends the optional `$batchSize`, `$lingerSeconds` and `$maxUncompressedBatchSize`, and `createSuperStreamProducer()` appends `$maxUncompressedBatchSize`. (#1165, #1154, #1069) | Callers need no change. If your own class implements the interface or overrides the methods, add the parameters. |
| 2.1.0 | `createConsumer()` and `createSuperStreamConsumer()` of `Connection` and `ConnectionInterface` append the optional `$postFilter`, `$autoCommitIntervalSeconds` and `$maxUncompressedChunkSize`. (#1155, #1158, #1069) | Callers need no change. If your own class implements the interface or overrides the methods, add the parameters. |
| 2.1.0 | `Connection::create()` appends the optional `$saslMechanism`, `$maxPublishers`, `$maxSubscribers` and `$connectionName`. (#1153, #1160, #1162) | Callers need no change: the new arguments are last, and their defaults keep the behaviour. If your own class overrides `create()`, add the parameters. |
| 2.1.0 | `OsirisChunkParser::parse()`, `parseEntries()` and `parseMessages()` append the optional `$maxUncompressedChunkSize`. (#1069) | Callers need no change. If your own class overrides the methods, add the parameter. |
| 2.1.0 | `Message::getContentType()`, `getSubject()` and `getGroupId()` return `null` for a value that is not an AMQP string. They returned the value cast to a string. (#1008) | Read a value of another type with `getProperties()`. |
| 2.1.0 | The publish methods of `Producer` throw `ClosedProducerException` after `close()`. They wrote a frame for a deleted publisher. (#1100) | Do not publish after `close()`, or catch the exception. |
| 2.1.0 | `StreamConnection::connect()` throws `ConnectionException` when the connection is already open. It opened a second socket. (#1130) | Call `close()` before you connect again. |
| 2.1.0 | `Producer::sendBatchCompressed()` throws `InvalidArgumentException` for a producer with a name. The broker cannot deduplicate the messages inside a compressed batch. (#1135) | Use a producer without a name for compressed batches, or use `sendBatch()`. |
| 2.1.0 | `StreamConnection::abandonCorrelation()` is private. (#1198) | Remove the call. The library does this itself. |
| 2.0.0 | `ConnectionInterface` declares `getAdvertisedHost()` and `getAdvertisedPort()`, and `Connection::create()` appends the optional `?AddressResolverInterface $addressResolver`. (#914) | If your own class implements `ConnectionInterface`, add both getters. Callers of `Connection::create()` need no change: the new argument is last and defaults to `null`, which dials the address you pass unchanged. |
| 2.0.0 | `Connection::create()` appends the optional `?ReconnectSettings $reconnect`. (#916) | Callers need no change: the new argument is last and defaults to `null`, which keeps the previous single-use connection. Pass a `ReconnectSettings` to opt in to automatic reconnect; see [Reconnect](reconnect.md#automatic-reconnect-opt-in). |
| 2.0.0 | `ConnectionInterface` declares `resolveOffsetSpec()`. (#922) | If your own class implements `ConnectionInterface`, add `resolveOffsetSpec()` to it. |
| 2.0.0 | A named super-stream producer uses the plain producer name on every partition instead of the derived `"{$name}-{$partition}"`. Publishing sequences move to the plain name, and `name: ''` now means an anonymous producer. (#931) | Nothing to change for a non-empty `name:`: every partition-producer creation reads the 1.x derived sequence and continues above the higher of the two; stop 1.x producers before starting 2.0.0 ones. For `name: ''`, expect an anonymous producer with no sequence. See [Super-Stream Producer Names Changed in 2.0.0](#super-stream-producer-names-changed-in-200). |
| 2.0.0 | `Consumer` auto-commit, `close()` and single-active-consumer deactivation store the offset of the last processed message, not `lastProcessedOffset + 1`. Resume at `stored + 1`. (#930) | Resume new values with `OffsetSpec::offset($stored + 1)`. For a value written by 1.x, subscribe at the stored value itself once (do not add 1), because no version marker exists. See [Offset Semantics Changed in 2.0.0](#offset-semantics-changed-in-200). |
| 1.14.0 | A name or offset reference over 255 bytes throws `InvalidArgumentException` before the client sends a frame. (#932) | Shorten the name to 255 bytes or less, or catch `InvalidArgumentException`. |
| 1.14.0 | `CreditRequestV1` throws an exception for a credit outside 0 to 32767. A larger credit was sent as a negative value. (#923) | Send a credit from 0 to 32767. |
| 1.13.1 | `TlsConfig::$passphrase` is private. (#948) | Replace `$tls->passphrase` with `$tls->getPassphrase()`. The constructor argument `passphrase:` does not change. |
| 1.9.0 | `ProducerInterface`, `ConsumerInterface` and `SuperStreamProducerInterface` declare new recovery and lifecycle methods. (#592) | If your own class implements one of these interfaces, add the new methods to it. |
| 1.6.0 | `ConnectionInterface` declares `isConnected(): bool`. (#547) | If your own class implements `ConnectionInterface`, add `isConnected()` to it. |
| 1.6.0 | `OffsetSpec::TYPE_INTERVAL` and `OffsetSpec::interval()` are removed. Offset type 6 is not in the protocol. (#468) | Use another factory, such as `OffsetSpec::offset()` or `OffsetSpec::timestamp()`. |
| 1.5.0 | `ConnectionInterface::createConsumer()` and `createSuperStreamConsumer()` gain the optional parameter `maxBufferSize`. (#435) | If your own class implements `ConnectionInterface`, update both method signatures. |
| 1.4.0 | `queryOffset()` returns `null` when no offset is stored. The broker answer `NO_OFFSET` was an error before. (#467) | Treat a `null` result as "no stored offset". |
| 1.3.0 | `KeyEnum::fromStreamCode()` no longer maps an unknown response code of `0x8000` or more to a request key. (#347) | Do not rely on the old mapping for unknown codes. |
| 1.3.0 | `Connection::create()` throws the library's `InvalidArgumentException` for an invalid argument, not the global `\InvalidArgumentException`. (#465) | No action for code that catches the global `\InvalidArgumentException`. The library class extends it. To catch only the library class, catch `CrazyGoat\RabbitStream\Exception\InvalidArgumentException`. |
| 1.2.0 | `OpenRequest` is renamed to `OpenRequestV1`. (#195) | Change the class name in your code. |
| 1.1.0 | `CommandTrait::assertResponseCodeOk()` replaces `isResponseCodeOk()`. (#109) | No action for code outside the library. The trait method is private. |
| 1.0.0 | `ReadBuffer::gatString()` is renamed to `getString()`. | Replace the old method name. |
| 1.0.0 | `StreamClient`, `StreamClientConfig` and `ProducerConfig` are removed. | Use `Connection::create()` and `Connection::createProducer()`. |
| 1.0.0 | `CrazyGoat\StreamyCarrot\Trait\CorrelationInterface` moves to `CrazyGoat\StreamyCarrot\Contract\CorrelationInterface`. | Change the `use` statement that imports the interface. |
| 1.0.0 | `CrazyGoat\StreamyCarrot\Trait\KeyVersionInterface` moves to `CrazyGoat\StreamyCarrot\Contract\KeyVersionInterface`. | Change the `use` statement that imports the interface. |
| 1.0.0 | The error messages of `WriteBuffer` are in English. They were in Polish. | Do not match the old message text in your code. |
| 1.0.0 | Methods are declared `public static` instead of `static public`. | No action for code that only calls the methods. |

The 1.0.0 rows use the namespace of the package before its rename. The old namespace is `CrazyGoat\StreamyCarrot`. The current namespace is `CrazyGoat\RabbitStream`.

The table lists the entries that the changelog marks as breaking. It also lists other changes that remove or rename a public name, change a signature, add a method to an interface, or change a return value or an exception type. It is not a full list of every change. Read the changelog sections between your version and the target version.

## Offset Semantics Changed in 2.0.0

The high-level consumers now store the offset of the **last processed
message** — the same convention as the Java, Go and .NET clients. Before, they
stored the next offset (`lastProcessedOffset + 1`). The change covers
auto-commit, `Consumer::close()` and single-active-consumer deactivation.
Manual `storeOffset()` keeps its signature and wire format; only the meaning
of the value changes. Resume with `OffsetSpec::offset($stored + 1)`, because
`OffsetSpec::offset()` is inclusive.

The broker stores a bare integer, with no marker of the client version that
wrote it. The client therefore cannot tell a value written by 1.x (a
next offset) from a value written by 2.0.0 or later (a last
processed offset).

Migration rule:

1. Before the upgrade, note whether the consumer has a stored offset. If it
   does, that value is a next offset.
2. On the first resume after the upgrade, pass that one value to
   `OffsetSpec::offset()` **unchanged**. It subscribes at the stored value,
   which is the next unprocessed message.
3. After that first resume, use the new convention: `storeOffset($lastProcessed)`
   and `OffsetSpec::offset($stored + 1)`.

A single-active-consumer group's default activation handler applies step 3
automatically, so application code cannot apply step 2 to it. If its stored
value was written by 1.x, the first activation under 2.0.0 skips one message
unless you rewrite the value before starting: read it with
`Connection::queryOffset()` and store `max(0, $stored - 1)` under the same
reference with `Connection::storeOffset()`. The deactivation store then writes
a new-convention value, so later handovers are correct. The edge case
`$stored === 0` (a next offset of 0, so no message was processed) still resumes
at offset 1 after the rewrite; return `OffsetSpec::first()` from
`onConsumerUpdate()` for that first activation if offset 0 matters.

A rolling upgrade that keeps the group running is a separate case. Upgrade all
members of a single-active-consumer group together: stop the group, upgrade
every member, then restart it. While a 1.x member and a 2.0.0 member share the
group, a handover between them stores and reads different conventions. A 1.x
member's deactivation stores a next offset (N+1) and the 2.0.0 member's
activation adds 1 and resumes at N+2, skipping one message; the reverse
handover redelivers one. If the group cannot be stopped, accept one bounded
skip or redelivery per handover and partition during the mixed-version
rollout.

The failure modes are one-time and bounded:

- Adding 1 to a pre-upgrade value makes that first resume skip the message at
  the stored value (one message).
- Keeping the old pattern for a value written by 2.0.0 or later makes the
  first resume redeliver the last processed message (one message).
- After that resume the consumer writes a new-convention value, so later
  resumes are correct.

The upgrade cannot detect the old convention, and does not try.

## Super-Stream Producer Names Changed in 2.0.0

A named super-stream producer used to give each partition's producer the
derived name `"{$name}-{$partition}"`. It now uses `$name` unchanged on every
partition, as the Java, .NET and Node clients do. The broker stores the
publishing sequence per stream and producer name, so each partition still has
its own sequence, and a producer of the same name in another language now
shares it.

No code change is needed for `createSuperStreamProducer(..., name: 'x')`.
Migration rule:

1. Every time a partition's producer is created — on the first start after
   the upgrade and on every later start — it reads the sequence the 1.x client
   stored under `"x-<partition>"` as well as the plain-name sequence, and
   continues above the higher of the two. Publishing IDs are therefore not
   reused, and the repeated read only ever raises them.
2. The old name is never written. A 1.x write that happens after a given
   producer is created is not seen by that producer, but the next start
   re-reads the old sequence and sees it.
3. Stop 1.x producers of the same super stream before starting 2.0.0
   producers, so the two references do not advance independently. No message
   is lost either way, because deduplication is per reference, but the
   publishing IDs of the two references can overlap.
4. The read is skipped when `"x-<partition>"` would exceed 255 bytes. That is
   safe: the broker rejects a longer reference, so 1.x cannot have stored a
   sequence under it. `$name` itself may be up to 255 bytes, because the
   derived name is no longer sent; the old "partition producer name is longer
   than 255 bytes" error is gone.
5. `name: ''` now means an anonymous producer, as in `createProducer()`: no
   name is sent and no sequence is read. 1.x used the literal name
   `"-<partition>"` with its own sequence.

## Release Lines

The 1.x and 2.0 lines take fixes that keep the public API. A 2.x minor release, for example 2.1.0, can contain incompatible changes. The table lists them. Some past 1.x releases contain a change that breaks a call, for example 1.13.1 and 1.14.0. The table lists them too. Read the changelog heading of your target version before you upgrade.

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Request\ExchangeCommandVersionsRequestV1;
use CrazyGoat\RabbitStream\Response\ExchangeCommandVersionsResponseV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\CommandVersion;
use Psr\Log\LoggerInterface;

/**
 * Stateless helpers for the negotiation steps of the connection handshake:
 * the Tune negotiated-max rule, and the ExchangeCommandVersions gate, exchange
 * and advertised version ranges. Moved verbatim from
 * {@see \CrazyGoat\RabbitStream\Client\Connection} (#917 stage 3);
 * Connection::handshake() keeps the sequencing, the reconnect deadline
 * timeouts and storing the result on the StreamConnection.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class HandshakeNegotiation
{
    /**
     * Whether the broker's advertised version is new enough to implement
     * ExchangeCommandVersions.
     *
     * The command was added in RabbitMQ 3.11. Older brokers do not merely
     * ignore an unknown frame — RabbitMQ <= 3.10 answers it with a Close frame,
     * which would leave create() holding a connection the broker is tearing
     * down. The reference Go client skips the exchange unless the broker
     * reports >= 3.11, and so do we. A missing or unparseable version is treated
     * as "not supported", which keeps the fallback safe.
     *
     * @param PeerPropertiesResponseV1 $peerResponse Reply to the PeerProperties
     *                                 step, which carries the broker's version.
     * @return bool True when the broker reports RabbitMQ >= 3.11.
     */
    public static function brokerSupportsCommandVersions(PeerPropertiesResponseV1 $peerResponse): bool
    {
        foreach ($peerResponse->getPeerProperty() as $property) {
            if ($property->getKey() !== 'version') {
                continue;
            }

            $version = $property->getValue();
            if ($version === null) {
                return false;
            }

            // RabbitMQ reports e.g. "4.1.2"; the patch part is irrelevant to the
            // 3.11 gate, so a missing one ("4.1") is accepted too. Anything
            // without a numeric major.minor core is treated as "too old".
            $parts = explode('.', $version);
            if (count($parts) < 2 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
                return false;
            }

            $major = (int) $parts[0];
            $minor = (int) $parts[1];

            return $major > 3 || ($major === 3 && $minor >= 11);
        }

        return false;
    }

    /**
     * Ask the broker which versions of each command it supports.
     *
     * Runs after Open, so the negotiated outgoing frame cap is in force. This
     * step is advisory: a time-out, a non-OK response code (asserted as a
     * {@see ProtocolException} while the reply is deserialized), a malformed
     * reply or a reply for a different command all leave the caller on the v1
     * baseline. A genuinely broken socket ({@see \CrazyGoat\RabbitStream\Exception\ConnectionException}) is NOT
     * swallowed — there is no connection left to fall back on.
     *
     * @param StreamConnection $streamConnection Open connection to negotiate on.
     * @param LoggerInterface $logger Logger for the fallback path.
     * @return array<int, CommandVersion> Supported ranges keyed by protocol command key,
     *                                    empty when negotiation is unavailable.
     */
    public static function negotiateCommandVersions(
        StreamConnection $streamConnection,
        LoggerInterface $logger,
        float $timeout
    ): array {
        $request = new ExchangeCommandVersionsRequestV1(self::clientCommandVersions());

        try {
            $response = $streamConnection->request($request, $timeout);
        } catch (ProtocolException | DeserializationException | TimeoutException $e) {
            $logger->warning(
                'ExchangeCommandVersions failed; assuming protocol version 1 for every command',
                ['exception' => $e]
            );

            return [];
        }

        if (!$response instanceof ExchangeCommandVersionsResponseV1) {
            $logger->warning(
                'ExchangeCommandVersions received an unexpected response; assuming protocol version 1',
                ['response' => $response::class]
            );

            return [];
        }

        $versions = [];
        foreach ($response->getCommands() as $command) {
            $versions[$command->getKey()] = $command;
        }

        return $versions;
    }

    /**
     * The per-command version ranges this client advertises to the broker.
     *
     * Only commands the client implements more than one version of are
     * advertised. For a v1-only command the advertisement buys nothing — the v1
     * baseline already covers it — while it can actively break the connection:
     * RabbitMQ's stream reader feeds every advertised key through
     * `rabbit_stream_core:parse_command_id/1`, which has no clause for a key the
     * running release never defined, and terminates the connection process with
     * `error:function_clause`. Advertising `CREATE_SUPER_STREAM` /
     * `DELETE_SUPER_STREAM` (`0x001d` / `0x001e`) crashes RabbitMQ 3.11–3.12 and
     * `RESOLVE_OFFSET_SPEC` (`0x001f`) crashes 3.13–4.2; only 4.3+ tolerates the
     * full list, which is why the single modern CI image did not catch it (R2-1).
     * The reference Go client advertises only Publish for exactly this reason.
     *
     * ResolveOffsetSpec is implemented ({@see \CrazyGoat\RabbitStream\Client\Connection::resolveOffsetSpec()})
     * but v1-only, so it is sent unadvertised like every other v1 command. A
     * broker needs no advertisement for a key it already knows, and on a
     * release that predates 4.3 the advertisement itself is what crashes the
     * connection process. tests/E2E/ResolveOffsetSpecE2ETest.php proves the
     * unadvertised frame works on a broker that supports the command.
     *
     * Publish and Deliver are the multi-version commands. Publish v2 adds the per-message
     * filter value and was introduced in RabbitMQ 3.13. Every broker the version
     * gate admits (>= 3.11) already knows the Publish key (`0x0002`), so
     * advertising v1–v2 is safe everywhere — 3.11 and 3.12 simply answer with a
     * Publish range of 1–1 and the client stays on v1.
     *
     * Deliver v2 adds CommittedChunkId (RabbitMQ 3.11). The broker never lists
     * Deliver in its own reply, so supportsCommandVersion() cannot gate it: the
     * version gate of this exchange is the guard. Every admitted release parses
     * the Deliver key (`0x0008`) and switches the connection to version 2 when
     * the advertised range ends at 2 (early 3.11 releases also require that it starts at 1).
     *
     * @return list<CommandVersion> Ranges to advertise.
     */
    public static function clientCommandVersions(): array
    {
        return [
            new CommandVersion(KeyEnum::PUBLISH->value, 1, 2),
            new CommandVersion(KeyEnum::DELIVER->value, 1, 2),
        ];
    }

    /**
     * The negotiated Tune value: 0 on either side means no preference, so the
     * other side wins; otherwise the smaller value wins.
     */
    public static function negotiatedMaxValue(int $clientValue, int $serverValue): int
    {
        return match (true) {
            $clientValue === 0 || $serverValue === 0 => max($clientValue, $serverValue),
            default => min($clientValue, $serverValue),
        };
    }
}

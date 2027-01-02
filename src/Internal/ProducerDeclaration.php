<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use Closure;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Request\DeclarePublisherRequestV1;
use CrazyGoat\RabbitStream\Request\QueryPublisherSequenceRequestV1;
use CrazyGoat\RabbitStream\Response\MetadataUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;

/**
 * Declaration and re-declaration of one publisher: the DeclarePublisher
 * exchange, the MetadataUpdate/connection-lost handlers that mark the
 * publisher stale, the re-declaration retry after the broker dropped it, and
 * the publishing-sequence query behind the initial publishing id. Moved from
 * {@see \CrazyGoat\RabbitStream\Client\Producer} (#917 stage 4); the Producer
 * keeps its public API and delegates to one instance of this class.
 *
 * This class owns only the declaration state (stale flag, stale code and
 * re-declaration count). Pending-confirm accounting stays in the Producer:
 * the confirm/error callbacks registered through registerPublisher() and
 * failAllPending() operate on the Producer's pending sets, so those stay
 * there and this class reaches failAllPending() through the injected
 * callable. The initial publishing id flows back as the return value of
 * initializePublishingId()/ensureDeclared() (null when nothing changes, for
 * an anonymous producer); the Producer assigns it to its own counter.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class ProducerDeclaration
{
    private const REDECLARE_INITIAL_BACKOFF = 0.05;
    private const REDECLARE_MAX_BACKOFF = 1.0;

    /** Set by a MetadataUpdate for our stream (or a fatal PublishError): the broker no longer knows this publisher. */
    private bool $stale = false;
    private ?int $staleCode = null;
    private int $redeclareCount = 0;

    /**
     * @param StreamConnection $connection Connection the producer publishes on.
     * @param string $stream Stream to publish to.
     * @param int $publisherId Publisher id already reserved on $connection.
     * @param string|null $name Unique producer name for broker-side
     *                          deduplication; null (or "") for an anonymous
     *                          producer.
     * @param int|null $sequenceFloor Lowest broker sequence to continue above, or
     *                          null for none (see Producer's $sequenceFloor).
     * @param float $redeclareTimeout Seconds a publish keeps retrying
     *                          DeclarePublisher after a MetadataUpdate dropped
     *                          the publisher; 0 fails on the first attempt.
     * @param int $connectionLostErrorCode Client-side code Producer assigns to
     *                          publishes lost with the connection.
     * @param Closure $failAllPending Producer's pending-loss reporter, called
     *                          as ($code, $reason) when marking stale.
     */
    public function __construct(
        private readonly StreamConnection $connection,
        private readonly string $stream,
        private readonly int $publisherId,
        private readonly ?string $name,
        private readonly ?int $sequenceFloor,
        private readonly float $redeclareTimeout,
        private readonly int $connectionLostErrorCode,
        private readonly Closure $failAllPending,
    ) {
    }

    /**
     * Whether the broker has dropped this publisher (MetadataUpdate / fatal
     * PublishError) and the next publish will re-declare it first.
     *
     * @return bool True while the publisher is stale and the next publish will
     *              re-run DeclarePublisher before sending.
     */
    public function isStale(): bool
    {
        return $this->stale;
    }

    /**
     * Number of successful re-declarations after a MetadataUpdate.
     *
     * @return int Count of successful re-declarations since construction; a
     *             number that keeps growing means the stream is flapping.
     */
    public function getRedeclareCount(): int
    {
        return $this->redeclareCount;
    }

    /**
     * Mark the publisher as forgotten by the broker and report every
     * outstanding publish as lost through the Producer, with $reason as the
     * cause.
     */
    public function markStale(int $code, string $reason = 'the broker forgot the publisher'): void
    {
        $this->stale = true;
        $this->staleCode = $code;
        // Reporting only outstanding ids avoids replaying confirms already handled.
        ($this->failAllPending)($code, $reason);
    }

    /**
     * Mark the publisher stale without reporting pending publishes. The
     * reconnect re-arm path in the Producer reports them itself, with its own
     * reason, when it calls this.
     */
    public function setStale(int $code): void
    {
        $this->stale = true;
        $this->staleCode = $code;
    }

    /**
     * Arm the MetadataUpdate and connection-lost handlers, then run the
     * DeclarePublisher exchange. The Producer registers its confirm/error
     * callbacks (registerPublisher()) before calling this, exactly as the
     * single declare() it replaces did.
     */
    public function declare(): void
    {
        $this->connection->registerMetadataUpdateHandler(
            $this->stream,
            "publisher-{$this->publisherId}",
            function (MetadataUpdateResponseV1 $update): void {
                $this->markStale($update->getCode());
            }
        );
        $this->registerConnectionLostHandler();

        $this->connection->request(new DeclarePublisherRequestV1(
            $this->publisherId,
            $this->name,
            $this->stream
        ));
    }

    /**
     * Arm the handler that reports every unconfirmed publish when the socket goes away.
     *
     * The handler is consumed by StreamConnection::notifyConnectionLost(), so
     * it is registered again after every successful reconnect. Its reason is
     * not logged twice: the handler logs the lost ids once.
     */
    public function registerConnectionLostHandler(): void
    {
        $this->connection->registerConnectionLostHandler(
            $this->publisherId,
            function (string $reason): void {
                if ($this->connection->isReconnectEnabled()) {
                    // The publisher was declared on the lost socket, so the
                    // broker forgot it. Marking it stale reports every
                    // unconfirmed publish with CONNECTION_LOST_ERROR_CODE (once),
                    // makes the next publish re-declare the same name, and keeps
                    // close() from redialling just to delete a publisher the
                    // broker no longer knows. Nothing is resent here.
                    $this->markStale($this->connectionLostErrorCode, 'the connection was lost: ' . $reason);

                    return;
                }

                // Without automatic reconnect the connection is single-use;
                // keep the previous behaviour byte for byte.
                ($this->failAllPending)($this->connectionLostErrorCode, $reason);
            }
        );
    }

    /**
     * Re-declare the publisher after the broker dropped it. Retries with
     * exponential back-off while the stream does not exist / is not available
     * (it is typically being recreated), for up to $redeclareTimeout seconds.
     *
     * @return int|null The publishing id to resume from after a successful
     *                  re-declaration of a named producer, or null when the
     *                  Producer's publishing id must not change (not stale, or
     *                  anonymous producer).
     *
     * @throws ProtocolException with the broker's last response code when the stream is still gone
     */
    public function ensureDeclared(): ?int
    {
        // With opt-in automatic reconnect this reopens a socket that was already
        // found dead, and marks this producer stale through the owning
        // Connection, so the declare below runs on a live connection (#916).
        $this->connection->ensureConnected();
        if (!$this->stale) {
            return null;
        }

        $deadline = microtime(true) + $this->redeclareTimeout;
        $backoff = self::REDECLARE_INITIAL_BACKOFF;
        while (true) {
            try {
                $this->connection->request(new DeclarePublisherRequestV1(
                    $this->publisherId,
                    $this->name,
                    $this->stream
                ));
                break;
            } catch (ProtocolException $e) {
                $retryable = in_array(
                    $e->getResponseCode(),
                    [ResponseCodeEnum::STREAM_NOT_EXIST, ResponseCodeEnum::STREAM_NOT_AVAILABLE],
                    true
                );
                if (!$retryable || microtime(true) + $backoff > $deadline) {
                    throw new ProtocolException(
                        sprintf(
                            'Publisher %d on stream "%s" was dropped by the broker (code 0x%04x) and could not be '
                            . 're-declared within %.1fs: %s',
                            $this->publisherId,
                            $this->stream,
                            $this->staleCode ?? 0,
                            $this->redeclareTimeout,
                            $e->getMessage()
                        ),
                        previous: $e,
                        responseCode: $e->getResponseCode()
                    );
                }
                usleep((int) ($backoff * 1_000_000));
                $backoff = min($backoff * 2, self::REDECLARE_MAX_BACKOFF);
            }
        }

        $this->stale = false;
        $this->staleCode = null;
        $this->redeclareCount++;
        // A recreated stream starts its dedup sequence from scratch; a leader
        // move keeps it. Either way the broker knows best, except for the
        // migration floor of a super-stream partition producer, which only
        // ever raises the ids (#931).
        return $this->initializePublishingId();
    }

    /**
     * The publishing id a named producer resumes from.
     *
     * @return int|null sequence + 1, raised to the migration floor when one is
     *                  set, or null for an anonymous producer (no sequence to
     *                  query; the Producer's publishing id stays unchanged).
     */
    public function initializePublishingId(): ?int
    {
        if ($this->name !== null && $this->name !== '') {
            $sequence = $this->querySequence();
            // A super-stream partition producer may have a 1.x sequence stored
            // under a different reference; continue above both (#931).
            if ($this->sequenceFloor !== null && $this->sequenceFloor > $sequence) {
                $sequence = $this->sequenceFloor;
            }
            return $sequence + 1;
        }

        return null;
    }

    /**
     * Query the broker for this named producer's last confirmed publishing id.
     *
     * @return int Highest publishing id the broker has confirmed for this
     *             producer's name on its stream (0 when nothing was stored).
     *
     * @throws InvalidArgumentException If this is an anonymous producer (a
     *                          `null` or `""` name), for which there is no
     *                          sequence to query.
     * @throws UnexpectedResponseException If the reply is not a
     *                          QueryPublisherSequenceResponseV1.
     */
    public function querySequence(): int
    {
        if ($this->name === null || $this->name === '') {
            throw new InvalidArgumentException('Cannot query sequence for unnamed producer');
        }
        $response = $this->connection->request(
            new QueryPublisherSequenceRequestV1($this->name, $this->stream)
        );
        if (!$response instanceof QueryPublisherSequenceResponseV1) {
            throw UnexpectedResponseException::create(QueryPublisherSequenceResponseV1::class, $response);
        }
        return $response->getSequence();
    }
}

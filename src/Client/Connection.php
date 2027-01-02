<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Client;

use Closure;
use Composer\InstalledVersions;
use CrazyGoat\RabbitStream\Client\Routing\HashRoutingStrategy;
use CrazyGoat\RabbitStream\Client\Routing\RoutingStrategy;
use CrazyGoat\RabbitStream\Contract\AddressResolverInterface;
use CrazyGoat\RabbitStream\Contract\ConnectionInterface;
use CrazyGoat\RabbitStream\Contract\ConsumerInterface;
use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;
use CrazyGoat\RabbitStream\Contract\ProducerInterface;
use CrazyGoat\RabbitStream\Contract\SuperStreamConsumerInterface;
use CrazyGoat\RabbitStream\Contract\SuperStreamProducerInterface;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Enum\SaslMechanismEnum;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Exception\DeserializationException;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Exception\UnexpectedResponseException;
use CrazyGoat\RabbitStream\Internal\Credentials;
use CrazyGoat\RabbitStream\Internal\HandshakeNegotiation;
use CrazyGoat\RabbitStream\Internal\ResponseListeners;
use CrazyGoat\RabbitStream\Request\CloseRequestV1;
use CrazyGoat\RabbitStream\Request\CreateRequestV1;
use CrazyGoat\RabbitStream\Request\CreateSuperStreamRequestV1;
use CrazyGoat\RabbitStream\Request\DeleteStreamRequestV1;
use CrazyGoat\RabbitStream\Request\DeleteSuperStreamRequestV1;
use CrazyGoat\RabbitStream\Request\MetadataRequestV1;
use CrazyGoat\RabbitStream\Request\OpenRequestV1;
use CrazyGoat\RabbitStream\Request\PartitionsRequestV1;
use CrazyGoat\RabbitStream\Request\PeerPropertiesRequestV1;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\QueryPublisherSequenceRequestV1;
use CrazyGoat\RabbitStream\Request\ResolveOffsetSpecRequestV1;
use CrazyGoat\RabbitStream\Request\RouteRequestV1;
use CrazyGoat\RabbitStream\Request\SaslAuthenticateRequestV1;
use CrazyGoat\RabbitStream\Request\SaslHandshakeRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Request\TuneRequestV1;
use CrazyGoat\RabbitStream\Response\CloseResponseV1;
use CrazyGoat\RabbitStream\Response\CreateResponseV1;
use CrazyGoat\RabbitStream\Response\CreateSuperStreamResponseV1;
use CrazyGoat\RabbitStream\Response\DeleteStreamResponseV1;
use CrazyGoat\RabbitStream\Response\DeleteSuperStreamResponseV1;
use CrazyGoat\RabbitStream\Response\MetadataResponseV1;
use CrazyGoat\RabbitStream\Response\OpenResponseV1;
use CrazyGoat\RabbitStream\Response\PartitionsResponseV1;
use CrazyGoat\RabbitStream\Response\PeerPropertiesResponseV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;
use CrazyGoat\RabbitStream\Response\QueryPublisherSequenceResponseV1;
use CrazyGoat\RabbitStream\Response\ResolveOffsetSpecResponseV1;
use CrazyGoat\RabbitStream\Response\RouteResponseV1;
use CrazyGoat\RabbitStream\Response\SaslAuthenticateResponseV1;
use CrazyGoat\RabbitStream\Response\SaslHandshakeResponseV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\Response\TuneResponseV1;
use CrazyGoat\RabbitStream\Serializer\BinarySerializerInterface;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Util\ReferenceLength;
use CrazyGoat\RabbitStream\VO\CommandVersion;
use CrazyGoat\RabbitStream\VO\KeyValue;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;
use CrazyGoat\RabbitStream\VO\Secret;
use CrazyGoat\RabbitStream\VO\TlsConfig;
use OutOfBoundsException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Throwable;
use WeakReference;

class Connection implements ConnectionInterface
{
    /**
     * DeclarePublisher and Subscribe encode their id as a uint8, so a connection
     * can hold at most 256 publishers and 256 subscriptions at a time. Ids of
     * closed producers/consumers are handed back (GitHub #388).
     */
    public const MAX_CONCURRENT_PUBLISHERS = 256;
    public const MAX_CONCURRENT_SUBSCRIPTIONS = 256;

    /**
     * Seconds to wait for the optional ExchangeCommandVersions reply.
     *
     * The exchange is the last handshake step and is not required for the
     * connection to work: a broker that does not implement the command (or
     * answers it with an error) must not hang connection setup, so the reply is
     * read under this shorter bound and any failure falls back to protocol v1.
     */
    private const COMMAND_VERSION_EXCHANGE_TIMEOUT = 5.0;

    /**
     * Next id to try. Allocation walks forward from here and wraps, so a freed
     * id is only reused after the whole range has been handed out once — that
     * keeps a late PublishConfirm/Deliver for a closed publisher/subscription
     * from landing on a fresh one that happens to share its id.
     */
    private int $publisherIdCursor = 0;
    private int $subscriptionIdCursor = 0;
    private bool $closed = false;

    /** @var array<int, Producer> Live producers, keyed by publisher id — also the id allocation map */
    private array $producers = [];

    /** @var array<int, Consumer> Live consumers, keyed by subscription id — also the id allocation map */
    private array $consumers = [];
    private ?MetricsCollectorInterface $metricsCollector = null;

    /** True while reconnect() dials: the loss of an attempt's socket is not a lost session (#1156). */
    private bool $dialing = false;

    /** True when a reconnect happened before the loss before it was reported (#1156). */
    private bool $reconnectedUnreported = false;

    /** @var array<int, WeakReference<SuperStreamProducer>> Super-stream producers to mark partition-stale after a reconnect (#1131) */
    private array $superStreamProducers = [];

    /** @var array<int, WeakReference<SuperStreamConsumer>> Super-stream consumers to mark partition-stale after a reconnect (#1131) */
    private array $superStreamConsumers = [];

    private function __construct(
        private readonly StreamConnection $streamConnection,
        private readonly LoggerInterface $logger,
        private readonly ?string $advertisedHost = null,
        private readonly ?int $advertisedPort = null,
        private readonly int $maxPublishers = self::MAX_CONCURRENT_PUBLISHERS,
        private readonly int $maxSubscribers = self::MAX_CONCURRENT_SUBSCRIPTIONS,
        private readonly ?Credentials $credentials = null,
    ) {
    }

    /**
     * Connect to a broker, run the full handshake and return a ready connection.
     *
     * The handshake exchanges PeerProperties, negotiates SASL (the selected mechanism,
     * authenticates, negotiates frame max and heartbeat at Tune, opens the
     * virtual host, and finally exchanges supported command versions (best
     * effort — skipped on brokers older than RabbitMQ 3.11, which do not
     * implement the command, and otherwise a broker that does not answer or
     * rejects it leaves the connection on the v1 baseline). It is kept out of
     * the constructor so a connection is never observable half-initialised.
     *
     * @param string $host Broker hostname or IP; an IPv6 address may be given
     *                             with or without brackets.
     * @param int $port Broker stream-protocol port.
     * @param string $user SASL username.
     * @param string $password SASL password.
     * @param string $vhost Virtual host to open.
     * @param BinarySerializerInterface|null $serializer Frame serializer; defaults to
     *                                 PhpBinarySerializer.
     * @param LoggerInterface|null $logger PSR-3 logger; defaults to NullLogger.
     * @param int|null $requestedFrameMax Requested control-frame max in bytes. `null`
     *                                 (default) accepts the server value but never raises the
     *                                 effective cap above StreamConnection::DEFAULT_MAX_FRAME_SIZE;
     *                                 `0` expresses no client preference, so the server value is
     *                                 used without that safety cap; a non-zero value is a
     *                                 deliberate raise or lower.
     * @param int|null $requestedHeartbeat Requested heartbeat interval in seconds. `null`
     *                                 (default) accepts the server value; `0` expresses no client
     *                                 preference, so the server value is used as well.
     * @param int|null $maxDeliverFrameSize Max bytes for incoming Deliver frames, which the
     *                                 broker does not bound by frame_max; `null` uses
     *                                 StreamConnection::DEFAULT_MAX_DELIVER_FRAME_SIZE.
     * @param StreamConnection|null $streamConnection Pre-connected connection to reuse,
     *                                 principally an injection seam for tests. When supplied,
     *                                 $host/$port/$serializer/$socketTimeout/$tls are not used
     *                                 to build one and connect() is not called, but this
     *                                 Connection still closes it in close(). The caller owns
     *                                 how it is constructed and connected.
     * @param float|null $socketTimeout Per-I/O-call timeout in seconds (> 0); `null` uses
     *                                 StreamConnection::DEFAULT_SOCKET_TIMEOUT. Not used to
     *                                 build a connection when $streamConnection is supplied,
     *                                 but still validated.
     * @param TlsConfig|null $tls TLS options; a non-null value selects the encrypted `ssl://`
     *                                 transport. Ignored when $streamConnection is supplied.
     * @param int|null $initialFrameMax Max frame size allowed before Open completes; `null`
     *                                 uses StreamConnection::DEFAULT_INITIAL_FRAME_SIZE, `0`
     *                                 disables the client-side pre-Open check.
     * @param AddressResolverInterface|null $addressResolver Maps the address the caller named to
     *                                 the address to dial for this connection; `null` (default)
     *                                 dials $host:$port unchanged. Called once, before the socket
     *                                 opens, and never for a redirect: the connection dials one
     *                                 address. Not used when $streamConnection is supplied. A TLS
     *                                 peer name stays $host unless $tls sets its own; see
     *                                 {@see dialTlsConfig()}. An exception it throws propagates to
     *                                 the caller unchanged, before the socket is opened.
     * @param int $maxPublishers Maximum simultaneous live publishers on this connection,
     *                                 between 1 and MAX_CONCURRENT_PUBLISHERS. Creating a publisher
     *                                 beyond the cap throws InvalidArgumentException before any frame
     *                                 is sent; super-stream partition producers count as they open
     *                                 lazily (#1160).
     * @param int $maxSubscribers Maximum simultaneous live consumers on this connection,
     *                                 between 1 and MAX_CONCURRENT_SUBSCRIPTIONS; same failure
     *                                 mode as $maxPublishers.
     * @param string|null $connectionName Optional connection name sent as the
     *                                 connection_name peer property (visible in the management
     *                                 UI connection details). Null or empty sends nothing (#1162).
     * @param SaslMechanismEnum|null $saslMechanism SASL mechanism to authenticate with;
     *                                 null (the default) keeps PLAIN with $user/$password.
     *                                 EXTERNAL and ANONYMOUS send an empty SASL response; the broker derives
     *                                 the user from the TLS client certificate, so $user/$password
     *                                 are ignored; it requires $tls (with a client certificate)
     *                                 when this call dials itself (#1153).
     * @param ReconnectSettings|null $reconnect Opt-in automatic reconnect; null (the default) keeps
     *                                 the previous behaviour, in which a lost socket is never reopened
     *                                 by the library and the application opens a new connection itself.
     *                                 A supplied value enables it and bounds every recovery: the client
     *                                 redials the same address with the same TLS options, replays the
     *                                 handshake (SASL, Tune, Open, version exchange) and marks every
     *                                 producer stale and every consumer subscription lost, so the next
     *                                 publish re-declares the same producer name and the next read
     *                                 re-subscribes from the last processed offset. A publish that was in
     *                                 flight is reported through onConfirm with
     *                                 Producer::CONNECTION_LOST_ERROR_CODE and is never resent. Recovery is
     *                                 lazy: the operation that discovers the loss throws ConnectionException
     *                                 (Consumer::read()/readOne() retries within its timeout instead), and
     *                                 the next operation reconnects. A server-initiated Close on the
     *                                 application's own socket is not recovered, but a Close that arrives on a
     *                                 socket opened by a recovery attempt belongs to that attempt, is
     *                                 retried, and is forgotten when the recovery gives up, so it cannot
     *                                 poison later attempts. The wall-clock budget caps the dial and every
     *                                 handshake read, not only the start of an attempt. With an injected
     *                                 $streamConnection the handler is installed on that connection, and a
     *                                 redial uses its own address.
     * @param (callable(): string)|null $credentialsProvider Returns the SASL password (for OAuth 2, the
     *                                 token) for $user. It is called once by this method and once by each
     *                                 attempt of an automatic reconnect, and replaces $password, which must
     *                                 then be left at its default. Only for PLAIN. An exception it throws
     *                                 propagates unchanged and is not retried, except a ConnectionException
     *                                 during a reconnect (#1157).
     * @return self A fully established and authenticated connection.
     * @throws InvalidArgumentException If $requestedFrameMax, $requestedHeartbeat,
     *                                 $maxDeliverFrameSize or $initialFrameMax is negative,
     *                                 $socketTimeout is not greater than 0, $credentialsProvider comes with
     *                                 a $password or a mechanism other than PLAIN, or returns anything but
     *                                 a non-empty string, $maxPublishers or
     *                                 $maxSubscribers is outside its 1..256 range, or $addressResolver
     *                                 returns something other than a non-empty host and a port
     *                                 between 1 and 65535.
     * @throws ConnectionException If the TCP connection cannot be established, or a read
     *                                 or write fails during the handshake.
     * @throws AuthenticationException If the server does not offer the selected SASL mechanism.
     * @throws ProtocolException If a pre-Open request exceeds $initialFrameMax, a handshake
     *                                 response carries a non-OK code (for example invalid
     *                                 credentials), or a frame has an unexpected command or
     *                                 version.
     * @throws DeserializationException If a handshake response frame cannot be deserialized.
     * @throws UnexpectedResponseException If a handshake step receives an unexpected response
     *                                 type.
     * @throws TimeoutException If a handshake write does not complete within
     *                                 $socketTimeout, or a handshake response does not arrive
     *                                 within the read timeout (30 s).
     */
    public static function create(
        string $host = '127.0.0.1',
        int $port = 5552,
        string $user = 'guest',
        #[SensitiveParameter] string $password = 'guest',
        string $vhost = '/',
        ?BinarySerializerInterface $serializer = null,
        ?LoggerInterface $logger = null,
        ?int $requestedFrameMax = null,
        ?int $requestedHeartbeat = null,
        ?int $maxDeliverFrameSize = null,
        ?StreamConnection $streamConnection = null,
        ?float $socketTimeout = null,
        #[SensitiveParameter] ?TlsConfig $tls = null,
        ?int $initialFrameMax = null,
        ?AddressResolverInterface $addressResolver = null,
        ?ReconnectSettings $reconnect = null,
        ?SaslMechanismEnum $saslMechanism = null,
        int $maxPublishers = self::MAX_CONCURRENT_PUBLISHERS,
        int $maxSubscribers = self::MAX_CONCURRENT_SUBSCRIPTIONS,
        ?string $connectionName = null,
        #[SensitiveParameter] ?callable $credentialsProvider = null,
    ): self {
        $mechanism = $saslMechanism ?? SaslMechanismEnum::PLAIN;
        if ($credentialsProvider !== null && $mechanism !== SaslMechanismEnum::PLAIN) {
            throw new InvalidArgumentException('credentialsProvider works only with the PLAIN SASL mechanism');
        }
        if ($credentialsProvider !== null && $password !== 'guest') {
            throw new InvalidArgumentException('Pass either password or credentialsProvider, not both');
        }
        if ($requestedFrameMax !== null && $requestedFrameMax < 0) {
            throw new InvalidArgumentException('requestedFrameMax must not be negative');
        }
        if ($requestedHeartbeat !== null && $requestedHeartbeat < 0) {
            throw new InvalidArgumentException('requestedHeartbeat must not be negative');
        }
        if ($maxDeliverFrameSize !== null && $maxDeliverFrameSize < 0) {
            throw new InvalidArgumentException('maxDeliverFrameSize must not be negative');
        }
        if ($socketTimeout !== null && $socketTimeout <= 0) {
            throw new InvalidArgumentException('socketTimeout must be greater than 0');
        }
        if ($initialFrameMax !== null && $initialFrameMax < 0) {
            throw new InvalidArgumentException('initialFrameMax must not be negative');
        }
        if ($maxPublishers < 1 || $maxPublishers > self::MAX_CONCURRENT_PUBLISHERS) {
            throw new InvalidArgumentException(sprintf(
                'maxPublishers must be between 1 and %d',
                self::MAX_CONCURRENT_PUBLISHERS
            ));
        }
        if ($maxSubscribers < 1 || $maxSubscribers > self::MAX_CONCURRENT_SUBSCRIPTIONS) {
            throw new InvalidArgumentException(sprintf(
                'maxSubscribers must be between 1 and %d',
                self::MAX_CONCURRENT_SUBSCRIPTIONS
            ));
        }

        $logger ??= new NullLogger();
        $serializer ??= new PhpBinarySerializer();
        $credentials = new Credentials(
            $user,
            $mechanism,
            $password,
            $credentialsProvider === null ? null : Closure::fromCallable($credentialsProvider),
        );
        // Asked before the dial, so a failing provider opens nothing.
        $firstPassword = $credentials->password();

        if (!$streamConnection instanceof StreamConnection) {
            if ($mechanism === SaslMechanismEnum::EXTERNAL && !$tls instanceof TlsConfig) {
                throw new InvalidArgumentException(
                    'SaslMechanismEnum::EXTERNAL requires a TLS configuration with a client certificate'
                );
            }
            [$dialHost, $dialPort] = self::resolveDialAddress($addressResolver, $host, $port, $logger);
            $streamConnection = new StreamConnection(
                $dialHost,
                $dialPort,
                $logger,
                $serializer,
                $socketTimeout ?? StreamConnection::DEFAULT_SOCKET_TIMEOUT,
                self::dialTlsConfig($tls, $host, $dialHost),
            );
            $streamConnection->connect();
        }

        $openResponse = self::handshake(
            $streamConnection,
            $logger,
            $credentials,
            $firstPassword,
            $connectionName,
            $vhost,
            $requestedFrameMax,
            $requestedHeartbeat,
            $maxDeliverFrameSize,
            $initialFrameMax ?? StreamConnection::DEFAULT_INITIAL_FRAME_SIZE,
        );

        $connection = new self(
            $streamConnection,
            $logger,
            $openResponse->getAdvertisedHost(),
            $openResponse->getAdvertisedPort(),
            $maxPublishers,
            $maxSubscribers,
            $credentials,
        );
        // Metrics (#1156): a weak observer so the StreamConnection does not
        // keep this Connection alive through the closure.
        $connectionRef = WeakReference::create($connection);
        $streamConnection->setConnectionLostObserver(
            static function (string $reason) use ($connectionRef): void {
                $target = $connectionRef->get();
                if ($target !== null) {
                    $target->notifyMetricsConnectionLost($reason);
                }
            }
        );

        // Opt-in automatic reconnect (#916): the handler redials this very
        // StreamConnection, because every Producer and Consumer holds it
        // directly. The handshake closure captures the same construction
        // options as create(), so a redial negotiates the same session.
        if ($reconnect instanceof ReconnectSettings) {
            $handshake = static fn (float $deadline): OpenResponseV1 => self::handshake(
                $streamConnection,
                $logger,
                $credentials,
                $credentials->password(),
                $connectionName,
                $vhost,
                $requestedFrameMax,
                $requestedHeartbeat,
                $maxDeliverFrameSize,
                $initialFrameMax ?? StreamConnection::DEFAULT_INITIAL_FRAME_SIZE,
                $deadline,
            );
            $streamConnection->setReconnectHandler(
                static function () use ($connection, $handshake, $reconnect): void {
                    $connection->reconnect($handshake, $reconnect);
                }
            );
        }

        return $connection;
    }

    /**
     * Replay the protocol handshake on an open socket and return the Open response.
     *
     * Shared by {@see create()} and the opt-in automatic reconnect of #916, so
     * a redial negotiates exactly what the first connection did: PeerProperties,
     * SASL with the selected mechanism, Tune, Open and the optional ExchangeCommandVersions. It also
     * restores the frame caps, the heartbeat interval and the command versions
     * that the handshake negotiated, because a new socket starts from the
     * StreamConnection defaults.
     *
     * @param StreamConnection $streamConnection Open socket to handshake on.
     * @param LoggerInterface $logger Logger for the version-exchange record.
     * @param Credentials $credentials User and mechanism selected in create(); EXTERNAL and
     *                                 ANONYMOUS ignore user and password. Receives the broker version.
     * @param string $password SASL password.
     * @param string|null $connectionName Sent as the connection_name peer property when non-empty.
     * @param string $vhost Virtual host to open.
     * @param int|null $requestedFrameMax Requested control-frame max in bytes.
     * @param int|null $requestedHeartbeat Requested heartbeat interval in seconds.
     * @param int|null $maxDeliverFrameSize Max bytes for incoming Deliver frames.
     * @param int $initialFrameMax Max frame size allowed before Open completes (0 disables).
     * @param float|null $deadline Absolute microtime() by which every handshake read must
     *                                 finish; null (the default for the initial connection)
     *                                 keeps the documented per-read timeout of 30 s. A
     *                                 reconnect passes its own deadline, so a broker that
     *                                 accepts TCP and then stops answering cannot outlast the
     *                                 recovery budget by more than one I/O call (#916).
     * @return OpenResponseV1 The Open response, which carries the advertised address.
     * @throws ConnectionException If a read or write fails during the handshake.
     * @throws AuthenticationException If the server does not offer the selected SASL mechanism.
     * @throws ProtocolException If a pre-Open request exceeds $initialFrameMax, a handshake
     *                                 response carries a non-OK code, or a frame has an
     *                                 unexpected command or version.
     * @throws DeserializationException If a handshake response frame cannot be deserialized.
     * @throws UnexpectedResponseException If a handshake step receives an unexpected response.
     * @throws TimeoutException If a handshake response does not arrive in time.
     */
    private static function handshake(
        StreamConnection $streamConnection,
        LoggerInterface $logger,
        Credentials $credentials,
        #[SensitiveParameter] string $password,
        ?string $connectionName,
        string $vhost,
        ?int $requestedFrameMax,
        ?int $requestedHeartbeat,
        ?int $maxDeliverFrameSize,
        int $initialFrameMax,
        ?float $deadline = null,
    ): OpenResponseV1 {
        // Until Open completes, RabbitMQ 4.3 caps incoming frames at
        // stream.initial_frame_max (8192 by default) regardless of the value
        // later negotiated at Tune, so seed the pre-Open ceiling before the first
        // handshake frame is sent (see #379). It is lifted once OpenResponseV1
        // succeeds.
        $streamConnection->setPreOpenMaxFrameSize($initialFrameMax);

        // 1. PeerProperties: product, version and platform identify this client to the broker;
        // the optional connection_name names this connection in the management UI (#1162).
        $peerProperties = [
            new KeyValue('product', 'rabbit-stream'),
            new KeyValue('version', self::installedVersion('crazy-goat/rabbit-stream')),
            new KeyValue('platform', 'PHP ' . PHP_VERSION),
        ];
        if ($connectionName !== null && $connectionName !== '') {
            $peerProperties[] = new KeyValue('connection_name', $connectionName);
        }
        $streamConnection->sendMessage(new PeerPropertiesRequestV1(...$peerProperties));
        $peerResponse = $streamConnection->readMessage(self::handshakeReadTimeout($deadline));
        if (!$peerResponse instanceof PeerPropertiesResponseV1) {
            throw UnexpectedResponseException::create(PeerPropertiesResponseV1::class, $peerResponse);
        }
        $credentials->brokerVersion = null;
        foreach ($peerResponse->getPeerProperty() as $property) {
            if ($property->getKey() === 'version') {
                $credentials->brokerVersion = $property->getValue();
            }
        }

        // 2. SaslHandshake
        $streamConnection->sendMessage(new SaslHandshakeRequestV1());
        $handshakeResponse = $streamConnection->readMessage(self::handshakeReadTimeout($deadline));
        if (!$handshakeResponse instanceof SaslHandshakeResponseV1) {
            throw UnexpectedResponseException::create(SaslHandshakeResponseV1::class, $handshakeResponse);
        }
        // Verify the selected mechanism is available; PLAIN keeps its
        // historical failure message, EXTERNAL names itself the same way (#1153).
        $mechanism = $credentials->mechanism;
        $mechanisms = $handshakeResponse->getMechanisms();
        if (!in_array($mechanism->value, $mechanisms, true)) {
            throw new AuthenticationException($mechanism->value . ' SASL mechanism not supported by server');
        }

        // 3. SaslAuthenticate
        $streamConnection->sendMessage(new SaslAuthenticateRequestV1(
            $mechanism->value,
            $mechanism === SaslMechanismEnum::PLAIN ? $credentials->user : '',
            $mechanism === SaslMechanismEnum::PLAIN ? $password : ''
        ));
        $authResponse = $streamConnection->readMessage(self::handshakeReadTimeout($deadline));
        if (!$authResponse instanceof SaslAuthenticateResponseV1) {
            throw UnexpectedResponseException::create(SaslAuthenticateResponseV1::class, $authResponse);
        }
        // Stored as soon as the OK is read, so that a renewal made later (for example by a
        // callback of this reconnect) is not overwritten with this older password (#1157).
        $credentials->accept($password);

        // 4. Tune (server sends TuneRequestV1)
        $tune = $streamConnection->readMessage(self::handshakeReadTimeout($deadline));
        if (!$tune instanceof TuneRequestV1) {
            throw UnexpectedResponseException::create(TuneRequestV1::class, $tune);
        }

        // 5. TuneResponse (negotiate values with server)
        $negotiatedFrameMax = HandshakeNegotiation::negotiatedMaxValue(
            $requestedFrameMax ?? $tune->getFrameMax(),
            $tune->getFrameMax()
        );
        $negotiatedHeartbeat = HandshakeNegotiation::negotiatedMaxValue(
            $requestedHeartbeat ?? $tune->getHeartbeat(),
            $tune->getHeartbeat()
        );
        $streamConnection->setHeartbeatInterval($negotiatedHeartbeat);
        $streamConnection->sendMessage(new TuneResponseV1($negotiatedFrameMax, $negotiatedHeartbeat));

        // Negotiation must only ever LOWER the incoming control-frame cap from its
        // safe default: a broker sending frameMax = 0xFFFFFFFF (or any huge value)
        // when the caller didn't explicitly request one must not blow the cap open
        // (see GH #398). If the caller explicitly passed requestedFrameMax, that is
        // a deliberate raise (or lower) and is honored as-is.
        if ($negotiatedFrameMax > 0) {
            $streamConnection->setMaxFrameSize(
                $requestedFrameMax !== null
                    ? $negotiatedFrameMax
                    : min($negotiatedFrameMax, StreamConnection::DEFAULT_MAX_FRAME_SIZE)
            );
        }

        // The broker does not enforce frame_max on Deliver frames (0x0008) — a
        // stream chunk is sent whole — so Deliver frames get their own, separately
        // sized cap rather than being bound by the negotiated control-frame max.
        $streamConnection->setMaxDeliverFrameSize(
            $maxDeliverFrameSize ?? StreamConnection::DEFAULT_MAX_DELIVER_FRAME_SIZE
        );

        // 6. Open
        $streamConnection->sendMessage(new OpenRequestV1($vhost));
        $openResponse = $streamConnection->readMessage(self::handshakeReadTimeout($deadline));
        if (!$openResponse instanceof OpenResponseV1) {
            throw UnexpectedResponseException::create(OpenResponseV1::class, $openResponse);
        }

        // Open completed, so the broker's pre-Open ceiling no longer applies:
        // frames we send are now bound by the actual negotiated frame_max.
        // Writing a larger frame would just get the connection closed by the
        // broker, so reject it fast and clearly instead (see sendFrame()).
        $streamConnection->setOutgoingMaxFrameSize($negotiatedFrameMax);
        // The pre-Open window has ended; lift its ceiling explicitly.
        $streamConnection->setPreOpenMaxFrameSize(0);

        // 7. ExchangeCommandVersions — optional, and only sent to a broker new
        // enough to implement it. RabbitMQ < 3.11 does not know the command and
        // may answer an unknown frame by closing the connection; the reference
        // Go/Java clients gate on the broker version for exactly this reason.
        // Reading the version from the PeerProperties reply we already hold
        // avoids that failure mode (and the 5 s wait against a broker that would
        // silently ignore the frame). Never fails connection setup.
        if (HandshakeNegotiation::brokerSupportsCommandVersions($peerResponse)) {
            $streamConnection->setCommandVersions(
                HandshakeNegotiation::negotiateCommandVersions(
                    $streamConnection,
                    $logger,
                    $deadline === null
                        ? self::COMMAND_VERSION_EXCHANGE_TIMEOUT
                        : min(self::COMMAND_VERSION_EXCHANGE_TIMEOUT, self::handshakeReadTimeout($deadline))
                )
            );
        } else {
            $logger->debug(
                'Broker is older than 3.11; skipping ExchangeCommandVersions and assuming v1'
            );
            $streamConnection->setCommandVersions([]);
        }

        return $openResponse;
    }

    /**
     * The timeout for one handshake read.
     *
     * Without a deadline this is readMessage()'s documented 30 s default. A
     * reconnect passes its own deadline, and every read then gets exactly the
     * time that is left, never less than one millisecond so an expired budget
     * raises TimeoutException instead of waiting forever (#916).
     *
     * @param float|null $deadline Absolute microtime() deadline, or null for the default.
     * @return float Seconds to allow this read.
     */
    private static function handshakeReadTimeout(?float $deadline): float
    {
        if ($deadline === null) {
            // Keep this in step with readMessage()'s default. It has no named
            // constant, and changing that default expression would be reported
            // as a public API break by api-signature even though the value is
            // unchanged.
            return 30.0;
        }

        return max(0.001, $deadline - microtime(true));
    }

    /**
     * Set (or clear) the metrics collector for this connection (#1156).
     *
     * @param MetricsCollectorInterface|null $collector The collector, or null to disable.
     *
     * The collector is propagated to every producer and consumer this
     * connection has already created and to those created later (including
     * super-stream partitions). Calls are synchronous; a throwing collector
     * is caught and logged and never changes publish/consume behaviour.
     */
    public function setMetricsCollector(?MetricsCollectorInterface $collector): void
    {
        $this->metricsCollector = $collector;
        foreach ($this->producers as $producer) {
            $producer->setMetricsCollector($collector);
        }
        foreach ($this->consumers as $consumer) {
            $consumer->setMetricsCollector($collector);
        }
    }

    private function notifyMetricsConnectionLost(string $reason): void
    {
        if ($this->dialing) {
            return;
        }
        // A loss handler reconnected before this loss was reported.
        $reconnected = $this->reconnectedUnreported;
        $this->reconnectedUnreported = false;
        if ($this->metricsCollector instanceof MetricsCollectorInterface) {
            try {
                $this->metricsCollector->connectionLost($reason);
            } catch (Throwable $exception) {
                $this->logger->error('Metrics collector failed on connectionLost', [
                    'exception' => $exception,
                ]);
            }
        }
        if ($reconnected) {
            $this->notifyMetricsReconnected();
        }
    }

    private function notifyMetricsReconnected(): void
    {
        if ($this->streamConnection->isLossUnreported()) {
            $this->reconnectedUnreported = true;
            return;
        }
        if (!$this->metricsCollector instanceof MetricsCollectorInterface) {
            return;
        }
        try {
            $this->metricsCollector->connectionReconnected();
        } catch (Throwable $exception) {
            $this->logger->error('Metrics collector failed on connectionReconnected', [
                'exception' => $exception,
            ]);
        }
    }

    /**
     * Reopen the socket and replay the handshake after an opt-in automatic reconnect.
     *
     * Runs from the handler that {@see create()} installs on the
     * StreamConnection when $reconnect is not null, and only after the loss is
     * already confirmed. Each attempt dials the same host, port and TLS
     * options, then replays {@see handshake()}, so authentication, the Tune
     * negotiation, the frame caps and the command versions match the first
     * connection.
     *
     * The limits are a real wall-clock bound, not only a bound on attempt
     * starts: an attempt never starts once ReconnectSettings::$maxElapsedSeconds
     * have passed, the dial and every handshake read are capped by the time
     * that is left, and the previous socket timeout is restored afterwards.
     * The only overshoot is one I/O call that was already in progress when the
     * budget ran out. A dial or handshake failure that is a ConnectionException
     * (including a read timeout) is retried; any other failure — a rejected
     * credential, an unexpected frame — is permanent and propagates after the
     * half-open socket is closed.
     *
     * A Close frame received on an attempt socket belongs to that throwaway
     * attempt, not to the session the application was using (#941 protects the
     * latter). It is retried like any other transport failure, and on the
     * give-up path the stored close code is cleared through
     * {@see StreamConnection::resetServerClose()}, so a later operation may
     * dial again and does not report the attempt's close as a deliberate close
     * of the application's session.
     *
     * A successful reconnect does not replay application state itself. It marks
     * every producer stale and every consumer subscription lost, so the lazy
     * recovery that already exists for a MetadataUpdate re-declares the same
     * named publisher and re-subscribes from the last processed offset on the
     * next publish/read. Publishes that were in flight were reported through
     * onConfirm with Producer::CONNECTION_LOST_ERROR_CODE by the
     * connection-lost handler before this method runs; they are never resent.
     *
     * @param Closure(float): OpenResponseV1 $handshake Handshake to replay on the new
     *                                 socket. It receives the absolute microtime() deadline.
     * @param ReconnectSettings $settings Attempt, wall-clock and back-off limits.
     * @throws ConnectionException If every allowed attempt failed within the budget, or
     *                                 the connection was closed explicitly.
     * @throws AuthenticationException If the broker rejects the credentials on the redial.
     * @throws ProtocolException If the broker rejects a handshake step on the redial.
     * @throws DeserializationException If a handshake response cannot be deserialized.
     * @throws UnexpectedResponseException If a handshake step receives an unexpected response.
     * @throws TimeoutException If a handshake write does not complete within the socket timeout.
     */
    private function reconnect(Closure $handshake, ReconnectSettings $settings): void
    {
        if ($this->closed) {
            throw new ConnectionException('Cannot reconnect: the connection was closed explicitly');
        }

        // A select error marks the connection dead without closing the stream,
        // so free the descriptor before dialing again.
        try {
            $this->streamConnection->close();
        } catch (Throwable $exception) {
            $this->logger->warning(
                'Failed to close the lost socket before reconnecting',
                ['exception' => $exception]
            );
        }

        $startedAt = microtime(true);
        $deadline = $startedAt + $settings->maxElapsedSeconds;
        $observedSocketTimeout = $this->streamConnection->getSocketTimeout();
        $backoff = $settings->initialBackoffSeconds;
        $attempt = 0;
        $lastFailure = null;

        // An absolute limit for the handshake reads: with heartbeats on, a peer
        // that sends slowly would otherwise restart the read timeout (#1000).
        $this->streamConnection->setReadDeadline($deadline);
        $this->dialing = true;

        try {
            while ($attempt < $settings->maxAttempts) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    // The budget was spent before this attempt could start.
                    break;
                }

                $attempt++;
                // Bound the dial and every per-I/O wait of this attempt by what
                // is left of the wall-clock budget. The handshake reads get the
                // deadline too, so a broker that accepts TCP and then stops
                // answering cannot hold the recovery far past the budget.
                $this->streamConnection->setSocketTimeout(min($observedSocketTimeout, $remaining));

                try {
                    $this->streamConnection->connect();
                    $handshake($deadline);
                } catch (ConnectionException $exception) {
                    // ConnectionException also covers TimeoutException: a broker
                    // that accepts TCP but does not answer is worth another try.
                    $lastFailure = $exception;
                    $this->logger->warning('Reconnect attempt failed', [
                        'attempt' => $attempt,
                        'maxAttempts' => $settings->maxAttempts,
                        'exception' => $exception,
                    ]);
                    try {
                        $this->streamConnection->close();
                    } catch (Throwable $closeFailure) {
                        $this->logger->warning(
                            'Failed to close a half-open reconnect attempt',
                            ['exception' => $closeFailure]
                        );
                    }

                    if ($attempt >= $settings->maxAttempts) {
                        break;
                    }

                    $remaining = $deadline - microtime(true);
                    if ($remaining <= 0) {
                        break;
                    }

                    usleep((int) round(min($backoff, $remaining) * 1_000_000));
                    $backoff = min($backoff * 2, $settings->maxBackoffSeconds);

                    continue;
                } catch (Throwable $exception) {
                    // Not a transport failure, so retrying cannot help (bad
                    // credentials, an unexpected frame). Leave no half-handshaken
                    // socket behind.
                    try {
                        $this->streamConnection->close();
                    } catch (Throwable $closeFailure) {
                        $this->logger->warning(
                            'Failed to close a rejected reconnect attempt',
                            ['exception' => $closeFailure]
                        );
                    }

                    throw $exception;
                }

                $this->dialing = false;
                $this->logger->info('Connection re-established', [
                    'attempt' => $attempt,
                    'maxAttempts' => $settings->maxAttempts,
                ]);

                // The handshake succeeded, so the reduced per-attempt timeout is
                // no longer needed. Restore it before the repair loop: its
                // lost-confirm callbacks are application code and may re-enter
                // the library (for example with a publish) and must not inherit
                // the recovery budget as their socket timeout.
                $this->streamConnection->setSocketTimeout($observedSocketTimeout);
                $this->streamConnection->setReadDeadline(null);

                // The new socket knows neither the publishers nor the
                // subscriptions of the old one. Marking them stale/lost routes
                // them through the lazy paths that already exist for
                // MetadataUpdate: the next publish re-declares the same name,
                // the next read re-subscribes from the last processed offset.
                // Publishes in flight were reported lost by the connection-lost
                // handler and are not resent here.
                foreach ($this->producers as $producer) {
                    $producer->onConnectionReestablished();
                }
                foreach ($this->consumers as $consumer) {
                    $consumer->onConnectionReestablished();
                }
                // Super streams keep the partition list from creation time, and no
                // MetadataUpdate arrives for a change made while the socket was
                // down: mark them stale so the next publish/read re-resolves the
                // topology on the new socket (#1131).
                foreach ($this->superStreamProducers as $index => $reference) {
                    $superProducer = $reference->get();
                    if ($superProducer === null) {
                        unset($this->superStreamProducers[$index]);
                        continue;
                    }
                    $superProducer->markPartitionsStale();
                }
                foreach ($this->superStreamConsumers as $index => $reference) {
                    $superConsumer = $reference->get();
                    if ($superConsumer === null) {
                        unset($this->superStreamConsumers[$index]);
                        continue;
                    }
                    $superConsumer->markPartitionsStale();
                }

                $this->notifyMetricsReconnected();

                return;
            }

            // A Close frame received on an attempt socket must not become the
            // final state of the application's connection: clear it so a later
            // ensureConnected() may dial again and the next operation does not
            // report the throwaway attempt's close as if the session had been
            // closed by the broker.
            $this->streamConnection->resetServerClose();

            throw new ConnectionException(
                sprintf(
                    'Could not reconnect after %d attempt(s) in %.1f second(s)',
                    $attempt,
                    microtime(true) - $startedAt
                ),
                0,
                $lastFailure
            );
        } finally {
            $this->dialing = false;
            $this->streamConnection->setSocketTimeout($observedSocketTimeout);
            $this->streamConnection->setReadDeadline(null);
        }
    }

    /**
     * The address to dial, after the optional address resolver has run.
     *
     * The resolver runs exactly once and only for the initial connection: the
     * client may only ever open one socket, and nothing in this library follows
     * a broker redirect at runtime. An identity result is accepted; the mapping
     * is logged at debug level only when it changes the address, so a resolver
     * that is a no-op stays silent.
     *
     * @param AddressResolverInterface|null $addressResolver Resolver to run; `null` keeps the address.
     * @param string $host Host the caller named.
     * @param int $port Port the caller named.
     * @param LoggerInterface $logger Logger for the mapping record.
     * @return array{string, int} Host and port to dial, in that order.
     * @throws InvalidArgumentException If the resolver returns something other than a
     *                                 non-empty host and a port between 1 and 65535.
     */
    private static function resolveDialAddress(
        ?AddressResolverInterface $addressResolver,
        string $host,
        int $port,
        LoggerInterface $logger,
    ): array {
        $resolution = $addressResolver?->resolve($host, $port);
        if ($resolution === null) {
            return [$host, $port];
        }

        [$dialHost, $dialPort] = self::validatedResolution($resolution);

        if ($dialHost !== $host || $dialPort !== $port) {
            $logger->debug('Address resolver mapped the connection target', [
                'host' => $host,
                'port' => $port,
                'dialHost' => $dialHost,
                'dialPort' => $dialPort,
            ]);
        }

        return [$dialHost, $dialPort];
    }

    /**
     * Check what a resolver returned before the socket is opened.
     *
     * A resolver is application code, so the `array{string, int}` return type of
     * {@see AddressResolverInterface::resolve()} is a promise that this method
     * turns into a guarantee. Validating here — rather than handing a bad value
     * to stream_socket_client() and reporting its warning as a connect failure
     * — names the resolver as the source of the problem.
     *
     * @param mixed $resolution Value the resolver returned.
     * @return array{string, int} The validated host and port.
     * @throws InvalidArgumentException If the value is not a list of a non-empty string and a
     *                                 port between 1 and 65535.
     */
    private static function validatedResolution(mixed $resolution): array
    {
        $dialHost = is_array($resolution) ? ($resolution[0] ?? null) : null;
        $dialPort = is_array($resolution) ? ($resolution[1] ?? null) : null;

        if (!is_string($dialHost) || $dialHost === '') {
            throw new InvalidArgumentException(
                'The address resolver must return a non-empty host as the first element'
            );
        }
        if (!is_int($dialPort) || $dialPort < 1 || $dialPort > 65535) {
            throw new InvalidArgumentException(
                'The address resolver must return a port between 1 and 65535 as the second element'
            );
        }

        return [$dialHost, $dialPort];
    }

    /**
     * The TLS options that dial the resolved address.
     *
     * The resolver changes the address that is dialed, not the name the
     * certificate must be issued for. PHP verifies the certificate against the
     * peer name, which defaults to the host it dials — the resolved one. When
     * the resolver changes the host and the caller did not choose a peer name,
     * the caller's host therefore becomes the peer name (and, as with an
     * explicit TlsConfig::$peerName, the SNI value — GitHub #929; when that name
     * is an IP literal no SNI is sent at all, GitHub #1127), so a
     * certificate issued for the name the caller asked for still verifies.
     *
     * @param TlsConfig|null $tls Caller's TLS options, or `null` for plaintext.
     * @param string $host Host the caller named.
     * @param string $dialHost Host that is actually dialed.
     * @return TlsConfig|null Options to dial with; the same instance when nothing changes.
     */
    private static function dialTlsConfig(?TlsConfig $tls, string $host, string $dialHost): ?TlsConfig
    {
        if ($dialHost === $host || $tls?->peerName !== null) {
            return $tls;
        }

        return $tls?->withPeerName($host);
    }

    /**
     * The version Composer installed for a package. Composer writes it, so a release
     * needs no manual change. A version lookup never fails the connection: the result is
     * `unknown` when Composer metadata is missing or does not list the package.
     */
    private static function installedVersion(string $packageName): string
    {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled($packageName)) {
            return 'unknown';
        }

        try {
            return InstalledVersions::getPrettyVersion($packageName) ?? 'unknown';
        } catch (OutOfBoundsException) {
            return 'unknown';
        }
    }

    /**
     * Authenticate the open connection again with a new password, for example a new
     * OAuth 2 token before the old one expires.
     *
     * The client sends SaslAuthenticate with PLAIN and the username given to create().
     * Publishers and subscriptions stay, and server-push frames that arrive meanwhile are
     * dispatched as usual. The library does not schedule renewals: call this from the
     * application's own loop. It needs RabbitMQ 3.13.0 or later.
     *
     * The new password is stored only after the broker accepted it, and a later automatic
     * reconnect uses it. With a credentialsProvider, a reconnect asks the provider instead.
     * On a connection that is known to be lost and has ReconnectSettings, the method
     * reconnects with the new password.
     *
     * A rejected password closes the socket. So do a timeout and a transport failure,
     * because the broker's verdict is then unknown. The connection counts as failed, not
     * as closed by the application: the metrics collector gets connectionLost(). With
     * ReconnectSettings the next operation reconnects with the last accepted password, or
     * asks the provider; a rejection there is not retried. An exception thrown by a
     * server-push handler that runs during this call, of any class, propagates and leaves
     * the connection open; the new password is stored only if the broker accepts it and
     * its reply is read by this or by a nested call.
     *
     * Permissions that the new token no longer grants are not reported here: they show
     * up at the publisher or consumer. A broker in a disk alarm cannot renew.
     *
     * @param string $password New password or token.
     * @param float $timeout Seconds to wait for the reply (> 0). The broker reports a
     *                                 rejected password only after about 3 seconds. Not used
     *                                 when the method reconnects: ReconnectSettings limit that.
     * @throws AuthenticationException If the broker rejects the password; getResponseCode()
     *                                 returns the broker's code.
     * @throws InvalidArgumentException If $password is empty, $timeout is not greater than 0,
     *                                 or the SASL mechanism of the connection is not PLAIN.
     *                                 Nothing is sent.
     * @throws ProtocolException If the broker is older than 3.13 (nothing is sent).
     * @throws ConnectionException If the connection was closed, or a read or write fails.
     * @throws TimeoutException If the reply does not arrive in time.
     * @throws UnexpectedResponseException If the server replies with another response type.
     * @throws DeserializationException If the reply cannot be deserialized.
     */
    public function renewCredentials(#[SensitiveParameter] string $password, float $timeout = 10.0): void
    {
        // create() always passes them.
        $credentials = $this->credentials ?? throw new ConnectionException('No credentials to renew');
        $mechanism = $credentials->mechanism;
        if ($mechanism !== SaslMechanismEnum::PLAIN) {
            throw new InvalidArgumentException(sprintf(
                'Credentials cannot be renewed: the %s SASL mechanism has no password',
                $mechanism->value
            ));
        }
        if ($password === '') {
            throw new InvalidArgumentException('password must not be empty');
        }
        if ($timeout <= 0) {
            throw new InvalidArgumentException('timeout must be greater than 0');
        }
        if ($this->closed) {
            throw new ConnectionException('Cannot renew credentials: the connection was closed explicitly');
        }
        // Checked before sending: an older broker closes the connection on this frame.
        if (!$credentials->supportsRenewal()) {
            throw new ProtocolException(sprintf(
                'Renewing credentials needs RabbitMQ 3.13.0 or later; the broker is %s',
                $credentials->brokerVersion
            ));
        }

        if ($this->streamConnection->isReconnectEnabled() && !$this->streamConnection->isConnected()) {
            $this->renewByReconnect($credentials, $password);
            // Still down only after a server-initiated Close, which is never
            // redialled: the request below reports it.
            if ($this->streamConnection->isConnected()) {
                return;
            }
        }

        $request = new SaslAuthenticateRequestV1($mechanism->value, $credentials->user, $password);
        // Stored when the OK is read, not when request() returns: replies arrive in the order
        // of the requests, so a renewal made by a handler during this call stays the last one.
        // The connection holds the listener meanwhile, so a dump would show a plain string.
        $secret = new Secret($password);
        $verdict = null;
        ResponseListeners::listen($request, function (object $result) use (&$verdict, $credentials, $secret): void {
            $verdict = $result;
            if ($result instanceof SaslAuthenticateResponseV1) {
                $credentials->accept($secret->reveal());
            }
        });

        try {
            $response = $this->streamConnection->request($request, $timeout);
            if (!$response instanceof SaslAuthenticateResponseV1) {
                throw UnexpectedResponseException::create(SaslAuthenticateResponseV1::class, $response);
            }
        } catch (Throwable $exception) {
            if ($verdict instanceof ProtocolException) {
                $this->streamConnection->closeAsFailed('The broker rejected the new credentials');
                throw self::renewalRejected($verdict);
            }
            // ConnectionException includes TimeoutException: the verdict is unknown. One that
            // a handler of the application threw says nothing about this connection.
            if (
                $verdict instanceof DeserializationException
                || ($exception instanceof ConnectionException
                    && !$this->streamConnection->wasThrownByHandler($exception))
            ) {
                $this->streamConnection->closeAsFailed('Credential renewal failed');
            }

            throw $exception;
        }
    }

    /** Renew on a lost connection: the handshake of the reconnect authenticates with the new password. */
    private function renewByReconnect(
        Credentials $credentials,
        #[SensitiveParameter] string $password
    ): void {
        $credentials->offer($password);
        try {
            $this->streamConnection->ensureConnected();
        } catch (ProtocolException $exception) {
            $rejections = [
                ResponseCodeEnum::AUTHENTICATION_FAILURE,
                ResponseCodeEnum::SASL_ERROR,
                ResponseCodeEnum::SASL_AUTHENTICATION_FAILURE_LOOPBACK,
            ];
            if (in_array($exception->getResponseCode(), $rejections, true)) {
                throw self::renewalRejected($exception);
            }

            throw $exception;
        } finally {
            $credentials->discard();
        }
    }

    private static function renewalRejected(ProtocolException $reply): AuthenticationException
    {
        return new AuthenticationException(
            'The broker rejected the new credentials: ' . $reply->getMessage(),
            0,
            $reply,
            $reply->getResponseCode()
        );
    }

    /**
     * Create a stream on the broker.
     *
     * A stream that already exists, or invalid $arguments, is not reported
     * through a return value: the broker's non-OK response code is asserted
     * while the response is deserialized and surfaces as a ProtocolException.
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
    public function createStream(string $name, array $arguments = []): void
    {
        $response = $this->streamConnection->request(new CreateRequestV1($name, $arguments));
        if (!$response instanceof CreateResponseV1) {
            throw UnexpectedResponseException::create(CreateResponseV1::class, $response);
        }
    }

    /**
     * Delete a stream from the broker.
     *
     * A stream that does not exist is reported as a ProtocolException (the
     * broker's non-OK response code is asserted during deserialization), not as
     * a return value.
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
    public function deleteStream(string $name): void
    {
        $response = $this->streamConnection->request(new DeleteStreamRequestV1($name));
        if (!$response instanceof DeleteStreamResponseV1) {
            throw UnexpectedResponseException::create(DeleteStreamResponseV1::class, $response);
        }
    }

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
    ): void {
        $response = $this->streamConnection->request(new CreateSuperStreamRequestV1(
            $name,
            $partitions,
            $bindingKeys,
            $arguments
        ));
        if (!$response instanceof CreateSuperStreamResponseV1) {
            throw UnexpectedResponseException::create(CreateSuperStreamResponseV1::class, $response);
        }
    }

    /**
     * Delete a super stream and all of its partition streams.
     *
     * A super stream that does not exist is reported as a ProtocolException (the
     * broker's non-OK response code is asserted during deserialization), not as
     * a return value.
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
    public function deleteSuperStream(string $name): void
    {
        $response = $this->streamConnection->request(new DeleteSuperStreamRequestV1($name));
        if (!$response instanceof DeleteSuperStreamResponseV1) {
            throw UnexpectedResponseException::create(DeleteSuperStreamResponseV1::class, $response);
        }
    }

    /**
     * Ask the broker which partition stream(s) a routing key maps to, using the
     * exchange bindings created by createSuperStream().
     *
     * More than one partition can legitimately match a single key when binding
     * keys overlap. A broker error does not produce an empty array; it raises a
     * ProtocolException.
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
    public function route(string $routingKey, string $superStream): array
    {
        $response = $this->streamConnection->request(new RouteRequestV1($routingKey, $superStream));
        if (!$response instanceof RouteResponseV1) {
            throw UnexpectedResponseException::create(RouteResponseV1::class, $response);
        }
        return $response->getStreams();
    }

    /**
     * Resolve a super stream's partition (physical stream) names.
     *
     * @param string $superStream Super stream name.
     * @return list<string> Partition stream names.
     * @throws ProtocolException If the super stream does not exist (the broker's Partitions
     *                                 response code is asserted before this method is reached
     *                                 — see PartitionsResponseV1), exists but currently has
     *                                 zero partitions, or the response has an unexpected
     *                                 command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Partitions response.
     * @throws InvalidArgumentException If the serialized request exceeds the negotiated
     *                                 outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function partitions(string $superStream): array
    {
        $response = $this->streamConnection->request(new PartitionsRequestV1($superStream));
        if (!$response instanceof PartitionsResponseV1) {
            throw UnexpectedResponseException::create(PartitionsResponseV1::class, $response);
        }
        $streams = $response->getStreams();
        if ($streams === []) {
            throw new ProtocolException("Super stream \"{$superStream}\" has no partitions");
        }
        return array_values($streams);
    }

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
    public function streamExists(string $name): bool
    {
        return $this->queryStreamCode($name) === ResponseCodeEnum::OK->value;
    }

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
    public function streamStatus(string $stream): ResponseCodeEnum
    {
        $code = $this->queryStreamCode($stream);
        if ($code === null) {
            throw new ProtocolException("Metadata response has no entry for stream \"{$stream}\"");
        }

        return ResponseCodeEnum::tryFrom($code) ?? throw new ProtocolException(
            sprintf('Unexpected response code for stream "%s": 0x%04x (unknown)', $stream, $code)
        );
    }

    /**
     * The raw per-stream Metadata code, or null when the reply has no entry for the stream.
     */
    private function queryStreamCode(string $stream): ?int
    {
        foreach ($this->getMetadata([$stream])->getStreamMetadata() as $meta) {
            if ($meta->getStreamName() === $stream) {
                return $meta->getResponseCode();
            }
        }

        return null;
    }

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
    public function getStreamStats(string $name): array
    {
        $response = $this->streamConnection->request(new StreamStatsRequestV1($name));
        if (!$response instanceof StreamStatsResponseV1) {
            throw UnexpectedResponseException::create(StreamStatsResponseV1::class, $response);
        }
        $result = [];
        foreach ($response->getStats() as $stat) {
            $result[$stat->getKey()] = $stat->getValue();
        }
        return $result;
    }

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
    public function getMetadata(array $streams): MetadataResponseV1
    {
        $response = $this->streamConnection->request(new MetadataRequestV1($streams));
        if (!$response instanceof MetadataResponseV1) {
            throw UnexpectedResponseException::create(MetadataResponseV1::class, $response);
        }
        return $response;
    }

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
     * a ProtocolException.
     *
     * @param string $reference Consumer name the offset was stored under.
     * @param string $stream Stream name.
     * @return int|null The stored offset of the last processed message, or null when no offset is stored.
     * @throws ProtocolException If the broker returns a non-OK response code other than
     *                                 NO_OFFSET, or the response has an unexpected command or
     *                                 version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 QueryOffset response.
     * @throws InvalidArgumentException If the reference is longer than 255 bytes, or the
     *                                 serialized request exceeds the negotiated outgoing frame size.
     * @throws ConnectionException If the socket is not connected or a write or read fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws TimeoutException If the response does not arrive in time.
     */
    public function queryOffset(string $reference, string $stream): ?int
    {
        ReferenceLength::assertValid($reference, 'consumer reference');
        $response = $this->streamConnection->request(new QueryOffsetRequestV1($reference, $stream));
        if (!$response instanceof QueryOffsetResponseV1) {
            throw UnexpectedResponseException::create(QueryOffsetResponseV1::class, $response);
        }
        return $response->getOffset();
    }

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
    public function resolveOffsetSpec(string $stream, OffsetSpec $offsetSpec, array $properties = []): int
    {
        $brokerVersions = $this->streamConnection->getCommandVersions();
        $range = $brokerVersions[KeyEnum::RESOLVE_OFFSET_SPEC->value] ?? null;
        $v1Supported = $range !== null && $range->getMinVersion() <= 1 && $range->getMaxVersion() >= 1;
        if ($brokerVersions !== [] && !$v1Supported) {
            throw new ProtocolException(
                'The broker does not support ResolveOffsetSpec v1; RabbitMQ 4.3 or later is required'
            );
        }

        $response = $this->streamConnection->request(
            new ResolveOffsetSpecRequestV1($stream, $offsetSpec, $properties)
        );
        if (!$response instanceof ResolveOffsetSpecResponseV1) {
            throw UnexpectedResponseException::create(ResolveOffsetSpecResponseV1::class, $response);
        }
        return $response->getOffset();
    }

    /**
     * Close the connection and every producer and consumer it owns.
     *
     * Idempotent: after the first call the method returns immediately, so a
     * producer/consumer close triggered here frees its id exactly once. A
     * failure while closing an individual producer or consumer is logged and
     * does not abort the shutdown; the broker Close exchange is still performed,
     * and the underlying socket is closed in a `finally` even if that exchange
     * fails.
     *
     * Automatic reconnect ends here: the handler is dropped before any producer,
     * consumer or Close exchange runs, so none of them can redial. After this
     * call an operation reports the natural "not connected" or server-close
     * failure, and dropping the last reference to this object closes the socket
     * immediately again instead of waiting for a reference cycle to be
     * collected.
     *
     * @throws ProtocolException If the broker returns a non-OK Close response code, or the
     *                                 response has an unexpected command or version.
     * @throws UnexpectedResponseException If the server replies with something other than a
     *                                 Close response.
     * @throws ConnectionException If the socket is not connected or the Close exchange fails.
     * @throws DeserializationException If the Close response frame cannot be deserialized.
     * @throws TimeoutException If the Close response does not arrive in time.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        // Drop the reconnect hook before anything else: close() must never
        // redial (neither a consumer/producer release request nor the Close
        // exchange may trigger it), a later operation must report the natural
        // "not connected"/server-close error instead of "closed explicitly",
        // and the Connection -> StreamConnection -> Closure -> Connection
        // cycle no longer keeps the socket open until the next GC pass (#916).
        if ($this->streamConnection->isReconnectEnabled()) {
            $this->streamConnection->setReconnectHandler(null);
        }

        foreach ($this->consumers as $subscriptionId => $consumer) {
            try {
                $consumer->close();
            } catch (Throwable $e) {
                $this->logger->warning('Failed to close consumer during connection close', [
                    'subscriptionId' => $subscriptionId,
                    'exception' => $e,
                ]);
            }
        }
        $this->consumers = [];

        foreach ($this->producers as $publisherId => $producer) {
            try {
                $producer->close();
            } catch (Throwable $e) {
                $this->logger->warning('Failed to close producer during connection close', [
                    'publisherId' => $publisherId,
                    'exception' => $e,
                ]);
            }
        }
        $this->producers = [];

        try {
            $response = $this->streamConnection->request(new CloseRequestV1(0, 'OK'));
            if (!$response instanceof CloseResponseV1) {
                throw UnexpectedResponseException::create(CloseResponseV1::class, $response);
            }
        } finally {
            // A throwing connection-lost handler inside the socket close must
            // never replace an in-flight Close exchange exception (#979, #1115).
            try {
                $this->streamConnection->close();
            } catch (Throwable $e) {
                $this->logger->warning('Failed to close the underlying stream connection during connection close', [
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Whether the underlying socket is still valid.
     *
     * This is a local check of the stream resource; it does not probe the broker,
     * so a peer that has gone away without the socket noticing still reports
     * `true` until the next read or write fails.
     *
     * @return bool True while the underlying stream resource is still valid.
     */
    public function isConnected(): bool
    {
        return $this->streamConnection->isConnected();
    }

    /**
     * Whether the broker reported support for a given version of a command.
     *
     * The result comes from the ExchangeCommandVersions handshake run during
     * {@see create()}. When the broker did not implement the command, rejected
     * it, or did not answer it in time, the connection falls back to the v1
     * baseline: this returns true for version 1 and false for anything higher.
     *
     * @param KeyEnum $key Command to check (for example KeyEnum::PUBLISH).
     * @param int $version Version to check (1-based).
     * @return bool True when the broker's reported range includes $version.
     */
    public function supportsCommandVersion(KeyEnum $key, int $version): bool
    {
        return $this->streamConnection->supportsCommandVersion($key, $version);
    }

    /**
     * The per-command version ranges the broker reported during the handshake.
     *
     * Empty when ExchangeCommandVersions was rejected, unanswered or not
     * implemented by the broker — callers should then assume v1 for every
     * command (see {@see supportsCommandVersion()}).
     *
     * @return array<int, CommandVersion> Supported ranges keyed by protocol command key.
     */
    public function getSupportedCommandVersions(): array
    {
        return $this->streamConnection->getCommandVersions();
    }

    /**
     * The host the broker advertised in its Open response (`advertised_host`).
     *
     * The value comes from the handshake of {@see create()}. A broker behind a
     * load balancer can use it to name the address a client should use for
     * later connections; this library does not follow it on its own. To connect
     * there next time, map the caller's address with an
     * {@see AddressResolverInterface} — see the connection guide. This is not
     * the super-stream partition resolver.
     *
     * @return string|null The advertised host, or null when the broker sent none.
     */
    public function getAdvertisedHost(): ?string
    {
        return $this->advertisedHost;
    }

    /**
     * The port the broker advertised in its Open response (`advertised_port`).
     *
     * The value comes from the handshake of {@see create()}; the broker sends it
     * as a decimal string and this getter returns it as an `int`. A broker
     * behind a load balancer can use it to name the address a client should use
     * for later connections; this library does not follow it on its own.
     *
     * @return int|null The advertised port, or null when the broker sent none or a
     *                  value outside 1..65535.
     */
    public function getAdvertisedPort(): ?int
    {
        return $this->advertisedPort;
    }

    /**
     * Best-effort close on garbage collection.
     *
     * Calls close() when the connection was not closed explicitly. Every
     * throwable is caught and logged, because an exception raised from a
     * destructor during PHP shutdown is fatal, so this never propagates an
     * error.
     */
    public function __destruct()
    {
        if (!$this->closed) {
            try {
                $this->close();
            } catch (Throwable $e) {
                $this->logger->error('Failed to close connection in destructor', [
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Create a producer for publishing to a stream.
     *
     * Declares the publisher eagerly, so a missing stream is reported here as a
     * ProtocolException rather than on the first publish. The publisher id is
     * reserved for the connection until the returned producer is closed.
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
     *                                 publish confirms before abandoning them; defaults
     *                                 to Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT.
     * @param float|null $lingerSeconds Time-based flush: flush the send() buffer once its oldest
     *                                 message is this many seconds old (#1154). Requires $batchSize.
     * @param int $maxUncompressedBatchSize Maximum uncompressed record bytes of one
     *                                 sendBatchCompressed() batch
     *                                 (default 32 MiB). A value below 1 throws
     *                                 InvalidArgumentException.
     * @return ProducerInterface A declared producer whose publisher id stays reserved by
     *                                 this connection until the producer is closed.
     * @throws ConnectionException If the socket is not connected, a write or read fails, or
     *                                 all MAX_CONCURRENT_PUBLISHERS publisher ids are in use.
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
    ): ProducerInterface {
        return $this->newProducer(
            $stream,
            $name,
            $onConfirm,
            $maxPendingConfirms,
            $redeclareTimeout,
            $closeConfirmDrainTimeout,
            null,
            $batchSize,
            $lingerSeconds,
            $maxUncompressedBatchSize
        );
    }

    /**
     * Allocate a publisher id, build the Producer and keep it in $producers
     * until it is closed (which frees both the id and the reference).
     *
     * @param int|null $sequenceFloor Migration floor for a super-stream partition
     *                    producer: the sequence a 1.x client stored under the old
     *                    derived name (see legacyPartitionSequence()).
     * @throws ConnectionException If all publisher ids are in use
     */
    private function newProducer(
        string $stream,
        ?string $name,
        ?callable $onConfirm,
        int $maxPendingConfirms,
        float $redeclareTimeout,
        float $closeConfirmDrainTimeout = Producer::DEFAULT_CLOSE_CONFIRM_DRAIN_TIMEOUT,
        ?int $sequenceFloor = null,
        ?int $batchSize = null,
        ?float $lingerSeconds = null,
        int $maxUncompressedBatchSize = Producer::DEFAULT_MAX_UNCOMPRESSED_BATCH_SIZE,
    ): Producer {
        if (
            $this->maxPublishers < self::MAX_CONCURRENT_PUBLISHERS
            && count($this->producers) >= $this->maxPublishers
        ) {
            throw new InvalidArgumentException(sprintf(
                'Cannot create a publisher: this connection already has %d live publishers (maxPublishers = %d). ' .
                'Close a producer you no longer need, or open another connection',
                count($this->producers),
                $this->maxPublishers
            ));
        }
        $publisherId = $this->allocateId(
            $this->publisherIdCursor,
            $this->producers,
            self::MAX_CONCURRENT_PUBLISHERS,
            'publisher'
        );
        $producer = new Producer(
            $this->streamConnection,
            $stream,
            $publisherId,
            $name,
            $onConfirm,
            $maxPendingConfirms,
            $redeclareTimeout,
            onClose: function (int $id): void {
                unset($this->producers[$id]);
            },
            logger: $this->logger,
            closeConfirmDrainTimeout: $closeConfirmDrainTimeout,
            sequenceFloor: $sequenceFloor,
            batchSize: $batchSize,
            lingerSeconds: $lingerSeconds,
            maxUncompressedBatchSize: $maxUncompressedBatchSize,
            metricsCollector: $this->metricsCollector,
        );
        $this->producers[$publisherId] = $producer;
        return $producer;
    }

    /**
     * Highest publishing sequence a 1.x super-stream producer stored for this
     * partition under the derived name "{$name}-{$partition}", or null when the
     * derived name cannot have a sequence.
     *
     * 2.0.0 names every partition's Producer with the plain $name, so the
     * broker's per-(stream, reference) sequence moves to the plain name. Reading
     * the old sequence when the partition's Producer is created — every
     * creation, not only the first start after the upgrade — lets that Producer
     * continue above both sequences, so publishing ids are not reused across
     * the upgrade (GitHub #931). The old name is never written. A 1.x write
     * that happens after a given creation is not seen by that Producer, but the
     * next creation re-reads the old sequence and sees it, which only raises
     * ids.
     *
     * @param string $name      Plain producer name used on every partition.
     * @param string $partition Partition stream the producer will publish to.
     * @return int|null The stored sequence, or null when the derived name is
     *                  longer than the broker accepts (no sequence can exist).
     * @throws ConnectionException If the socket is not connected or the read or write fails.
     * @throws DeserializationException If the response frame cannot be deserialized.
     * @throws ProtocolException If the broker answers with a non-OK response code.
     * @throws TimeoutException If the response does not arrive in time.
     * @throws UnexpectedResponseException If the reply is not a
     *                  QueryPublisherSequenceResponseV1.
     */
    private function legacyPartitionSequence(string $name, string $partition): ?int
    {
        $legacyName = "{$name}-{$partition}";
        if (strlen($legacyName) > ReferenceLength::MAX_BYTES) {
            // The broker rejects a longer reference, so 1.x cannot have stored
            // a sequence under it (and #932 stopped 1.14+ clients from sending it).
            return null;
        }
        $response = $this->streamConnection->request(
            new QueryPublisherSequenceRequestV1($legacyName, $partition)
        );
        if (!$response instanceof QueryPublisherSequenceResponseV1) {
            throw UnexpectedResponseException::create(QueryPublisherSequenceResponseV1::class, $response);
        }

        return $response->getSequence();
    }

    /**
     * Find a free id in [0, $limit), starting at $cursor and wrapping.
     *
     * The live-object map doubles as the allocation map, so the two can never
     * drift apart: an id is free exactly while no object holds it.
     *
     * @param int              $cursor Advanced past the returned id (by reference)
     * @param array<int, object> $inUse  Live objects keyed by id
     * @param int              $limit  Number of ids the protocol allows (uint8: 256)
     * @param string           $what   Noun used in the exhaustion message
     * @throws ConnectionException If every id is taken
     */
    private function allocateId(int &$cursor, array $inUse, int $limit, string $what): int
    {
        for ($i = 0; $i < $limit; $i++) {
            $id = ($cursor + $i) % $limit;
            if (!isset($inUse[$id])) {
                $cursor = ($id + 1) % $limit;
                return $id;
            }
        }

        throw new ConnectionException(sprintf(
            'Cannot allocate a %s id: all %d ids of this connection are in use. '
            . 'Close the %ss you no longer need, or open another connection.',
            $what,
            $limit,
            $what
        ));
    }

    /**
     * Create a consumer that subscribes to a stream.
     *
     * Subscribes eagerly, so a missing stream is reported here as a
     * ProtocolException rather than on the first read. The subscription id is
     * reserved for the connection until the returned consumer is closed.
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
     * @param array<int, string> $filterValues Stream filtering values, sent as `filter.0`,
     *                                 `filter.1`, ... properties. Filtering is broker-side and
     *                                 chunk-granular (a bloom filter per chunk) — see
     *                                 Producer::sendWithFilter() and Consumer's class docblock
     *                                 for the caveats.
     * @param bool $matchUnfiltered When $filterValues is non-empty, also deliver
     *                                 messages published with no filter value.
     * @param bool $singleActiveConsumer Join the broker's single-active-consumer
     *                                 group for this $name; requires $name.
     * @param string|null $superStream Name of the super stream this partition
     *                                 belongs to, if any.
     * @param int $creditWindowBytes Target bytes in flight for the adaptive credit
     *                                 window; `0` pins the window to $initialCredit chunks.
     * @param int $maxDecodeDepth Maximum AMQP nesting depth accepted when a delivered
     *                                 message is decoded.
     * @param bool $verifyCrc Verify every delivered chunk's CRC-32 against its
     *                                 header (disable only if corruption is handled upstream).
     * @param int $maxBufferSize Message-bound back-pressure ceiling: the target
     *                                 maximum number of unread messages held in memory. A
     *                                 delivered chunk is atomic and never split or dropped, so
     *                                 no new credit is granted once the buffer is full yet every
     *                                 chunk already granted still lands in full (the buffer can
     *                                 overshoot by the chunks in flight, not by a single chunk).
     *                                 Must be positive. See Consumer's constructor and class
     *                                 docblock for the full chunk-vs-message contract.
     * @param callable|null $postFilter Optional client-side predicate called with each
     *                                 delivered Message before buffering; returning false drops the
     *                                 message. Null keeps every message (#1155).
     * @param float|null $autoCommitIntervalSeconds Time-based auto-commit trigger in seconds,
     *                                 passed through from createConsumer() (#1158).
     *                                 Enables auto-commit on its own: close() and a deactivation then
     *                                 also store the final offset.
     * @param int $maxUncompressedChunkSize Maximum total uncompressed size of the compressed
     *                                 sub-batches of one delivered chunk
     *                                 (default 32 MiB). A higher value allows more memory per
     *                                 chunk. A value below 1 throws InvalidArgumentException.
     * @return ConsumerInterface A subscribed consumer whose subscription id stays reserved
     *                                 by this connection until the consumer is closed.
     * @throws ConnectionException If the socket is not connected, a write or read fails, or
     *                                 all MAX_CONCURRENT_SUBSCRIPTIONS subscription ids are in
     *                                 use.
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
    ): ConsumerInterface {
        if (
            $this->maxSubscribers < self::MAX_CONCURRENT_SUBSCRIPTIONS
            && count($this->consumers) >= $this->maxSubscribers
        ) {
            throw new InvalidArgumentException(sprintf(
                'Cannot create a consumer: this connection ' .
                'already has %d live consumers (maxSubscribers = %d). ' .
                'Close a consumer you no longer need, or open another connection',
                count($this->consumers),
                $this->maxSubscribers
            ));
        }
        $subscriptionId = $this->allocateId(
            $this->subscriptionIdCursor,
            $this->consumers,
            self::MAX_CONCURRENT_SUBSCRIPTIONS,
            'subscription'
        );
        $consumer = new Consumer(
            $this->streamConnection,
            $stream,
            $subscriptionId,
            $offset,
            $name,
            $autoCommit,
            $initialCredit,
            maxBufferSize: $maxBufferSize,
            filterValues: $filterValues,
            matchUnfiltered: $matchUnfiltered,
            singleActiveConsumer: $singleActiveConsumer,
            superStream: $superStream,
            creditWindowBytes: $creditWindowBytes,
            maxDecodeDepth: $maxDecodeDepth,
            onClose: function (int $id): void {
                unset($this->consumers[$id]);
            },
            verifyCrc: $verifyCrc,
            postFilter: $postFilter,
            autoCommitIntervalSeconds: $autoCommitIntervalSeconds,
            logger: $this->logger,
            maxUncompressedChunkSize: $maxUncompressedChunkSize,
            metricsCollector: $this->metricsCollector,
        );
        $this->consumers[$subscriptionId] = $consumer;
        return $consumer;
    }

    /**
     * Create a producer that publishes to a super stream's partitions, routing
     * each message through $strategy.
     *
     * Resolves the partition list immediately (one partitions() round trip) but
     * opens each partition's Producer lazily on first publish to it. A
     * MetadataUpdate on any partition makes the next publish re-resolve the
     * topology.
     *
     * A named producer uses $name unchanged on every partition, like the Java,
     * .NET and Node clients. The broker stores a publishing sequence per stream
     * and reference, so the same name still resumes and deduplicates per
     * partition, and it shares that state with producers in other languages.
     * Every time a partition's Producer is created — on the first start after
     * an upgrade from 1.x and on every later start — it also reads the sequence
     * the old client stored under "{$name}-{$partition}" and continues above the
     * higher of the two, so publishing ids are not reused (GitHub #931). The
     * read only ever raises ids, and it is skipped when that derived name would
     * exceed 255 bytes (1.x cannot have stored a sequence there). An empty
     * $name means an anonymous producer, as in createProducer().
     *
     * @param string $superStream Super stream to publish to.
     * @param RoutingStrategy|null $strategy Routing strategy; defaults to
     *                                 HashRoutingStrategy.
     * @param string|null $name Optional producer name, used unchanged for every
     *                                 partition's Producer.
     * @param callable|null $onConfirm Optional confirmation callback, passed through
     *                                 to every partition's Producer.
     * @param int $maxPendingConfirms Back-pressure cap, passed through to every
     *                                 partition's Producer.
     * @param float $redeclareTimeout Re-declare timeout, passed through to every
     *                                 partition's Producer.
     * @param float $closeConfirmDrainTimeout Seconds each partition's Producer waits
     *                                 for outstanding confirms when it closes.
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
    ): SuperStreamProducerInterface {
        if ($name !== null && $name !== '') {
            // Partition producers are opened lazily on send(); check the name now,
            // before any frame goes out. An empty name means an anonymous producer,
            // as in createProducer().
            ReferenceLength::assertValid($name, 'producer name');
        }
        if ($maxUncompressedBatchSize < 1) {
            // Partition producers are opened lazily; fail before any frame goes out.
            throw new InvalidArgumentException('maxUncompressedBatchSize must be at least 1');
        }
        $partitions = $this->partitions($superStream);
        $strategy ??= new HashRoutingStrategy();

        $factory = function (string $partition) use (
            $name,
            $onConfirm,
            $maxPendingConfirms,
            $redeclareTimeout,
            $closeConfirmDrainTimeout,
            $maxUncompressedBatchSize
        ): ProducerInterface {
            // The plain name on every partition: the broker stores the sequence
            // per stream and reference, so this keeps per-partition resume and
            // matches the Java, .NET and Node clients (#931).
            $sequenceFloor = $name !== null && $name !== ''
                ? $this->legacyPartitionSequence($name, $partition)
                : null;

            return $this->newProducer(
                $partition,
                $name,
                $onConfirm,
                $maxPendingConfirms,
                $redeclareTimeout,
                $closeConfirmDrainTimeout,
                sequenceFloor: $sequenceFloor,
                maxUncompressedBatchSize: $maxUncompressedBatchSize,
            );
        };

        $producer = new SuperStreamProducer(
            $partitions,
            $strategy,
            Closure::fromCallable($factory),
            fn(): array => $this->partitions($superStream),
        );
        $this->superStreamProducers[] = WeakReference::create($producer);

        // A MetadataUpdate on any partition makes the producer re-resolve the
        // topology before its next publish. WeakReference: the handler must not
        // keep a closed producer alive.
        $ref = WeakReference::create($producer);
        $handlerId = 'super-stream-producer-' . spl_object_id($producer);
        foreach ($partitions as $partition) {
            $this->streamConnection->registerMetadataUpdateHandler(
                $partition,
                $handlerId,
                static function () use ($ref): void {
                    $ref->get()?->markPartitionsStale();
                }
            );
        }

        return $producer;
    }

    /**
     * Create a consumer that subscribes to every partition of a super stream.
     *
     * Every partition's Consumer shares the same $name, which is what lets the
     * broker group the per-partition subscriptions into single-active-consumer
     * groups. Offset tracking is per-partition; there is no super-stream-wide
     * offset.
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
     *                                 partition's Consumer.
     * @param int $maxBufferSize Message-bound back-pressure ceiling, passed through
     *                                 to every partition's Consumer. Must be positive.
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
     *                                 all MAX_CONCURRENT_SUBSCRIPTIONS subscription ids are in
     *                                 use.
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
    ): SuperStreamConsumerInterface {
        $partitions = $this->partitions($superStream);
        if (
            $this->maxSubscribers < self::MAX_CONCURRENT_SUBSCRIPTIONS
            && count($this->consumers) + count($partitions) > $this->maxSubscribers
        ) {
            throw new InvalidArgumentException(sprintf(
                'Cannot create a super-stream consumer: it needs %d subscriptions but this connection ' .
                'already has %d live consumers (maxSubscribers = %d). ' .
                'Close a consumer you no longer need, or open another connection',
                count($partitions),
                count($this->consumers),
                $this->maxSubscribers
            ));
        }

        $makeConsumer = (fn(string $partition): ConsumerInterface => $this->createConsumer(
            $partition,
            $offset,
            $name,
            $autoCommit,
            $initialCredit,
            singleActiveConsumer: $singleActiveConsumer,
            superStream: $superStream,
            creditWindowBytes: $creditWindowBytes,
            maxDecodeDepth: $maxDecodeDepth,
            verifyCrc: $verifyCrc,
            maxBufferSize: $maxBufferSize,
            postFilter: $postFilter,
            autoCommitIntervalSeconds: $autoCommitIntervalSeconds,
            maxUncompressedChunkSize: $maxUncompressedChunkSize,
        ));

        /** @var array<string, ConsumerInterface> $consumers partition stream name => Consumer */
        $consumers = [];
        foreach ($partitions as $partition) {
            $consumers[$partition] = $makeConsumer($partition);
        }

        $readLoop = function (float $timeout): int {
            try {
                return $this->streamConnection->readLoop(maxFrames: 1, timeout: $timeout);
            } catch (ConnectionException $exception) {
                if (
                    $exception instanceof TimeoutException
                    || !$this->streamConnection->isReconnectEnabled()
                ) {
                    throw $exception;
                }
                // Opt-in reconnect (#916): reopen the socket. It marks every
                // partition consumer lost, and the caller's next iteration
                // re-subscribes them through resubscribeIfLost().
                $this->streamConnection->ensureConnected();
                if (!$this->streamConnection->isConnected()) {
                    throw $exception;
                }

                // Report progress so the wait loop runs another iteration
                // instead of treating this as an idle timeout.
                return 1;
            }
        };

        $superConsumer = new SuperStreamConsumer(
            $partitions,
            $consumers,
            Closure::fromCallable($readLoop),
            fn(): array => $this->partitions($superStream),
            Closure::fromCallable($makeConsumer),
        );
        $this->superStreamConsumers[] = WeakReference::create($superConsumer);

        return $superConsumer;
    }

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
    public function readLoop(?int $maxFrames = null, ?float $timeout = null): int
    {
        return $this->streamConnection->readLoop($maxFrames, $timeout);
    }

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
     * @throws InvalidArgumentException If the reference is longer than 255 bytes, or the
     *                                 serialized request exceeds the negotiated outgoing frame size.
     * @throws TimeoutException If the frame cannot be written within the socket timeout.
     */
    public function storeOffset(string $reference, string $stream, int $offset): void
    {
        ReferenceLength::assertValid($reference, 'consumer reference');
        $this->streamConnection->sendMessage(new StoreOffsetRequestV1($reference, $stream, $offset));
    }
}

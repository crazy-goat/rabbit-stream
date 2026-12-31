<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\VO;

use JsonSerializable;
use SensitiveParameter;

/**
 * TLS transport options for a StreamConnection (GitHub #400).
 *
 * Peer and hostname verification are enabled by default: disabling them must
 * be a deliberate act by the caller, never an implicit fallback. Pass an
 * instance to Connection::create(tls: ...) or new StreamConnection(tls: ...) to
 * use the encrypted transport (RabbitMQ stream listener on port 5551).
 */
final class TlsConfig implements JsonSerializable
{
    /**
     * The passphrase lives in a Secret holder, not in a string property, so that
     * var_export(), serialize(), json_encode(), the (array) cast, print_r() and
     * the trace of any object that holds this config do not show it (#948).
     * Read it with getPassphrase().
     */
    private readonly ?Secret $passphrase;

    /**
     * @param string|null $peerName The TLS peer name: the name the certificate
     *                              must be issued for and, unless it is an IP literal, the
     *                              TLS SNI host name sent to the server (#936, #1127). There is
     *                              no separate SNI option: this one field sets both. Null falls
     *                              back to the host being dialed (the caller host, when an
     *                              address resolver changes the dialed address). An IP literal
     *                              is never sent as SNI (RFC 6066 forbids it in a HostName) but
     *                              is still used for the certificate check, so set a host name
     *                              here to send SNI while dialing by IP.
     */
    public function __construct(
        public readonly ?string $cafile = null,
        public readonly ?string $localCert = null,
        public readonly ?string $localPk = null,
        #[SensitiveParameter] ?string $passphrase = null,
        public readonly ?string $peerName = null,
        public readonly bool $verifyPeer = true,
        public readonly bool $verifyPeerName = true,
    ) {
        $this->passphrase = $passphrase === null ? null : new Secret($passphrase);
    }

    /** The private-key passphrase, or null when none is set. */
    public function getPassphrase(): ?string
    {
        return $this->passphrase?->reveal();
    }

    /**
     * Return a copy with another TLS peer name, or this instance when the name does not change.
     *
     * Used by the address resolver of Connection::create() to keep the caller's
     * host as the peer name when the resolver changes the address that is dialed
     * (GitHub #914). Every other field, including the private-key passphrase,
     * is kept, and the passphrase stays private: read it with getPassphrase().
     *
     * @param string|null $peerName Host name for the SNI extension and the certificate
     *                              check, or null to fall back to the dialed host.
     * @return self A copy with $peerName; the same instance when it already matches.
     */
    public function withPeerName(?string $peerName): self
    {
        if ($peerName === $this->peerName) {
            return $this;
        }

        return new self(
            cafile: $this->cafile,
            localCert: $this->localCert,
            localPk: $this->localPk,
            passphrase: $this->getPassphrase(),
            peerName: $peerName,
            verifyPeer: $this->verifyPeer,
            verifyPeerName: $this->verifyPeerName,
        );
    }

    /**
     * Return the configuration fields with the private-key passphrase masked.
     *
     * @return array<string, bool|string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'cafile' => $this->cafile,
            'localCert' => $this->localCert,
            'localPk' => $this->localPk,
            'passphrase' => $this->passphrase instanceof Secret ? '***' : null,
            'peerName' => $this->peerName,
            'verifyPeer' => $this->verifyPeer,
            'verifyPeerName' => $this->verifyPeerName,
        ];
    }

    /**
     * Return the configuration fields without the private-key passphrase.
     *
     * @return array<string, bool|string|null>
     */
    public function jsonSerialize(): array
    {
        return [
            'cafile' => $this->cafile,
            'localCert' => $this->localCert,
            'localPk' => $this->localPk,
            'peerName' => $this->peerName,
            'verifyPeer' => $this->verifyPeer,
            'verifyPeerName' => $this->verifyPeerName,
        ];
    }

    /**
     * Return the state for serialize() without the private-key passphrase.
     * An unserialized instance has a null passphrase.
     *
     * @return array<string, bool|string|null>
     */
    public function __serialize(): array
    {
        return $this->jsonSerialize();
    }

    /** @param array<string, bool|string|null> $data */
    public function __unserialize(array $data): void
    {
        $this->cafile = is_string($data['cafile'] ?? null) ? $data['cafile'] : null;
        $this->localCert = is_string($data['localCert'] ?? null) ? $data['localCert'] : null;
        $this->localPk = is_string($data['localPk'] ?? null) ? $data['localPk'] : null;
        $this->passphrase = null;
        $this->peerName = is_string($data['peerName'] ?? null) ? $data['peerName'] : null;
        $this->verifyPeer = ($data['verifyPeer'] ?? true) !== false;
        $this->verifyPeerName = ($data['verifyPeerName'] ?? true) !== false;
    }

    /**
     * Options array for stream_context_create() on an ssl:// transport.
     *
     * @return array<string, array<string, mixed>>
     */
    public function toStreamContext(): array
    {
        $ssl = [
            'verify_peer' => $this->verifyPeer,
            'verify_peer_name' => $this->verifyPeerName,
        ];

        if ($this->cafile !== null) {
            $ssl['cafile'] = $this->cafile;
        }
        if ($this->localCert !== null) {
            $ssl['local_cert'] = $this->localCert;
        }
        if ($this->localPk !== null) {
            $ssl['local_pk'] = $this->localPk;
        }
        $passphrase = $this->getPassphrase();
        if ($passphrase !== null) {
            $ssl['passphrase'] = $passphrase;
        }
        if ($this->peerName !== null) {
            $ssl['peer_name'] = $this->peerName;
        }

        return ['ssl' => $ssl];
    }
}

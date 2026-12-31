<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Internal;

use Closure;
use CrazyGoat\RabbitStream\Enum\SaslMechanismEnum;
use CrazyGoat\RabbitStream\Exception\InvalidArgumentException;
use CrazyGoat\RabbitStream\VO\Secret;
use SensitiveParameter;

/**
 * The credentials of one Connection: what a handshake or a renewal authenticates with (#1157).
 *
 * The password is held in a Secret. With a provider, every handshake asks the provider
 * and the stored password is not used.
 *
 * @internal Not part of the public API; may change in any release.
 */
final class Credentials
{
    /** Version of the broker of the latest handshake, or null when it did not report one. */
    public ?string $brokerVersion = null;

    private Secret $password;

    /** A password that is being tried by a reconnect and is not accepted yet. */
    private ?Secret $candidate = null;

    public function __construct(
        public readonly string $user,
        public readonly SaslMechanismEnum $mechanism,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] private readonly ?Closure $provider = null,
    ) {
        $this->password = new Secret($password);
    }

    /**
     * The password for the next handshake. Exceptions of the provider are not caught.
     *
     * @throws InvalidArgumentException If the provider returns anything but a non-empty string.
     */
    public function password(): string
    {
        if ($this->candidate instanceof Secret) {
            return $this->candidate->reveal();
        }
        if (!$this->provider instanceof Closure) {
            return $this->password->reveal();
        }

        $password = ($this->provider)();
        if (!is_string($password) || $password === '') {
            throw new InvalidArgumentException('The credentials provider must return a non-empty password string');
        }

        return $password;
    }

    /** Make the next handshake use this password, until discard(). */
    public function offer(#[SensitiveParameter] string $password): void
    {
        $this->candidate = new Secret($password);
    }

    public function discard(): void
    {
        $this->candidate = null;
    }

    /** Store a password that the broker accepted. It ends an offer(). */
    public function accept(#[SensitiveParameter] string $password): void
    {
        $this->password = new Secret($password);
        $this->candidate = null;
    }

    /**
     * Whether the broker accepts a new SaslAuthenticate on an open connection
     * (RabbitMQ 3.13.0 and later). An unknown version counts as supported.
     */
    public function supportsRenewal(): bool
    {
        if ($this->brokerVersion === null || !preg_match('/^(\d+)\.(\d+)/', $this->brokerVersion, $matches)) {
            return true;
        }

        return [(int) $matches[1], (int) $matches[2]] >= [3, 13];
    }

    /** @return array<string, string|null> */
    public function __debugInfo(): array
    {
        return [
            'user' => $this->user,
            'mechanism' => $this->mechanism->value,
            'brokerVersion' => $this->brokerVersion,
            'password' => '***',
        ];
    }
}

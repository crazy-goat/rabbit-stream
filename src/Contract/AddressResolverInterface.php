<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Contract;

/**
 * Maps the broker address a caller asks for to the address the client dials (GitHub #914).
 *
 * A broker behind a load balancer can be reached at an address other than the
 * one the caller names, and an operator can want the initial connection to go
 * to one specific node while the application keeps the name it knows. Pass an
 * implementation to {@see \CrazyGoat\RabbitStream\Client\Connection::create()}
 * with the `addressResolver` argument and the client calls it once, before it
 * opens the socket, then dials what it returns.
 *
 * This resolver maps a broker address. It is not the super-stream partition
 * resolver that decides which partition of a super stream a message is
 * published to; that one is
 * {@see \CrazyGoat\RabbitStream\Client\Routing\RoutingStrategy}.
 *
 * The resolver does not change the name the TLS certificate is verified
 * against: without an explicit {@see \CrazyGoat\RabbitStream\VO\TlsConfig::$peerName}
 * the caller's host stays the peer name.
 */
interface AddressResolverInterface
{
    /**
     * Return the host and port to dial instead of the given host and port.
     *
     * The client calls this once, with the `$host` and `$port` arguments of
     * {@see \CrazyGoat\RabbitStream\Client\Connection::create()}, and connects
     * to the returned address. Return the arguments unchanged to keep the
     * caller's address.
     *
     * @param string $host Host the caller passed to Connection::create().
     * @param int $port Port the caller passed to Connection::create().
     * @return array{string, int} Host to dial and port to dial, in that order; the host
     *                            must not be empty and the port must be between 1 and 65535.
     */
    public function resolve(string $host, int $port): array;
}

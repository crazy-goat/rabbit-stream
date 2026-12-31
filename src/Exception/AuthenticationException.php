<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Exception;

/**
 * Authentication could not happen, or a credential renewal failed.
 *
 * Thrown in two cases:
 *
 * - {@see \CrazyGoat\RabbitStream\Client\Connection::create()} finds that the broker
 *   does not offer the selected SASL mechanism. Nothing was sent to authenticate.
 * - {@see \CrazyGoat\RabbitStream\Client\Connection::renewCredentials()} gets a
 *   rejection. getResponseCode() returns the broker's code.
 *
 * Wrong credentials given to create() are not this class: the broker answers with
 * `AUTHENTICATION_FAILURE`, which surfaces as a {@see ProtocolException} whose
 * `getResponseCode()` is
 * {@see \CrazyGoat\RabbitStream\Enum\ResponseCodeEnum::AUTHENTICATION_FAILURE}.
 *
 * ```php
 * use CrazyGoat\RabbitStream\Client\Connection;
 * use CrazyGoat\RabbitStream\Exception\AuthenticationException;
 *
 * try {
 *     $connection->renewCredentials($newToken);
 * } catch (AuthenticationException $e) {
 *     // The broker rejected the token and the socket is closed.
 * }
 * ```
 */
class AuthenticationException extends ProtocolException
{
}

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Enum;

/**
 * SASL mechanisms this client can use to authenticate (#1153).
 *
 * The broker decides which mechanisms it offers in the SaslHandshake
 * reply; the client must pick one of those. PLAIN sends the configured
 * username and password. EXTERNAL sends an empty response and lets the
 * broker derive the user from the TLS client certificate, so it needs
 * a TlsConfig with a client certificate. ANONYMOUS also sends an empty
 * response; the broker logs the connection in as its anonymous user.
 */
enum SaslMechanismEnum: string
{
    /** Username and password, sent with the PLAIN SASL profile. */
    case PLAIN = 'PLAIN';

    /** Client-certificate login over TLS; the broker derives the user from the certificate. */
    case EXTERNAL = 'EXTERNAL';

    /** Empty response; the broker logs in as its anonymous user (guest by default). */
    case ANONYMOUS = 'ANONYMOUS';
}

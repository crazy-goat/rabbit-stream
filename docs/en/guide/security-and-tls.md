# Security and TLS

This guide covers the security settings of the client. It describes the SASL mechanism, the broker permissions that a stream user needs, and the TLS transport.

## Authentication

The client authenticates with SASL `PLAIN` by default: `Connection::create()` checks that the broker offers `PLAIN`. If the broker does not offer the selected mechanism, the method throws `AuthenticationException` naming it.

Pass `saslMechanism: SaslMechanismEnum::ANONYMOUS` to log in as the broker anonymous user (guest by default): the client sends an empty SASL response and the configured user and password are ignored, over plaintext or TLS. The broker must offer `ANONYMOUS`.

Pass `saslMechanism: SaslMechanismEnum::EXTERNAL` to log in with the TLS client certificate instead. The client sends an empty SASL response and the broker derives the username from the certificate, so the configured user and password are ignored. EXTERNAL needs a `TlsConfig` with a client certificate; selecting it for a connection this call dials itself, without one, throws `InvalidArgumentException` before the socket opens. The broker must offer `EXTERNAL` in its SaslHandshake reply; not every broker build does. Automatic reconnect replays the selected mechanism.


`PLAIN` sends the password as plain text. Use TLS when the network is not trusted. (Not tested.)

For the other exceptions of a failed connection, see [Error Handling](error-handling.md).

## Renew Credentials (OAuth 2)

With the OAuth 2 backend of the broker, the password is a token (JWT) that expires. The broker closes the socket when the token expires, without a `Close` frame. Send a new token on the open connection before that with `Connection::renewCredentials()`. Publishers and subscriptions stay. It needs RabbitMQ 3.13.0 or later and the `PLAIN` mechanism.

The library does not schedule renewals, because PHP has no background thread. Call the method from your own loop, and leave a margin that is longer than the longest step of the loop:

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

/** Your code: ask the identity provider for a token and its expiry time. */
function fetchToken(): array
{
    return ['token' => (string) getenv('STREAM_TOKEN'), 'expiresAt' => time() + 3600];
}

$current = fetchToken();

$connection = Connection::create(user: 'app', password: $current['token']);
$consumer = $connection->createConsumer('orders', OffsetSpec::next());

while (true) {
    if (time() >= $current['expiresAt'] - 60) {
        $current = fetchToken();
        // Throws AuthenticationException when the broker rejects the token.
        $connection->renewCredentials($current['token']);
    }

    foreach ($consumer->read(timeout: 1.0) as $message) {
        echo $message->getBody(), "\n";
    }
}
```

### Credentials provider

Pass `credentialsProvider` instead of `password` to have `Connection::create()` and every attempt of an [automatic reconnect](reconnect.md) ask for the current token. It gets no arguments and returns the password as a non-empty string. The username is always `user`.

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;

$connection = Connection::create(
    user: 'app',
    reconnect: new ReconnectSettings(),
    credentialsProvider: fn (): string => (string) getenv('STREAM_TOKEN'),
);
```

- Passing both `password` and `credentialsProvider` throws `InvalidArgumentException`. One exception: `password: 'guest'` is the default value, so the client cannot see that you passed it, and it uses the provider. `InvalidArgumentException` is also thrown for a provider with `EXTERNAL` or `ANONYMOUS`, and a provider result that is not a non-empty string.
- An exception of the provider propagates unchanged. During a reconnect only a `ConnectionException` is retried; its run time counts against `maxElapsedSeconds`.
- The provider does not renew an open connection. Call `renewCredentials()` for that.

### When a renewal fails

| Case | Result |
|---|---|
| The broker rejects the password (wrong, expired, another user) | `AuthenticationException` with the broker's code. The socket is closed. The broker answers after about 3 seconds. |
| No reply within `$timeout` (default 10 seconds), the reply cannot be read, or the socket fails | `TimeoutException`, `DeserializationException` or `ConnectionException`. The socket is closed. |
| Broker older than 3.13 | `ProtocolException`. Nothing is sent and the connection stays open. |
| `EXTERNAL`, `ANONYMOUS` or an empty password | `InvalidArgumentException`. Nothing is sent. |

An exception that your own handler (for example `onConfirm`) throws during the call propagates and leaves the connection open, whatever its class.

A closed socket counts as a lost connection, so a [metrics collector](metrics.md) gets `connectionLost()`. It reports the unconfirmed publishes as lost, as every connection loss does. With `ReconnectSettings`, the next operation reconnects with the last accepted password, or asks the provider. If the broker rejects that too, the operation throws a `ProtocolException` and the client does not retry it. The next operation tries once again. A rejected token is never stored.

If the connection is already lost and has `ReconnectSettings`, `renewCredentials()` reconnects with the new password. `$timeout` is not used then: `ReconnectSettings` limit the reconnect.

### Limitations

- **Disk alarm:** while the broker has a disk alarm, a renewal fails: the broker closes the connection or does not answer. A connection with an expiring token can then be lost.
- **Lost permissions:** `renewCredentials()` does not report them. If the new token grants less, the errors show up later at the publisher or the consumer.

## Broker Permissions

The broker checks every permission. The client does not check them. A stream user needs these permissions. (Not tested.)

- `configure` on a stream, for `createStream()` and `deleteStream()`.
- `write` on a stream, for `createProducer()` and `send()`.
- `read` on a stream, for `createConsumer()`.

The user also needs access to the virtual host that `Connection::create()` names with `vhost`.

Run these commands on the broker to create a user with these permissions for the streams that start with `orders`. (Not tested.)

```bash
rabbitmqctl add_user app 'use-a-long-password'
rabbitmqctl set_permissions -p / app '^orders' '^orders' '^orders'
```

The three patterns set `configure`, `write` and `read` in this order. Replace `^orders` with a pattern for your streams.

## TLS Transport

Pass a `TlsConfig` to `Connection::create()` to use the encrypted transport. The TLS stream listener of the broker uses port 5551 by default. The plain transport uses port 5552.

```php
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\TlsConfig;

$connection = Connection::create(
    host: 'rabbitmq.internal',
    port: 5551,
    user: 'app',
    password: 'use-a-long-password',
    tls: new TlsConfig(
        cafile: '/etc/ssl/ca.pem',
        localCert: '/etc/ssl/client.crt',
        localPk: '/etc/ssl/client.key',
        passphrase: 'key-passphrase',
    ),
);
```

The client completes the TLS handshake, with the client certificate and the key passphrase, within `socketTimeout`. After the handshake, the client sends the SASL messages over the encrypted connection. The E2E test `tests/E2E/TlsConnectionE2ETest.php` checks this flow against a broker with mutual TLS.

With PLAIN, the client certificate does not replace the login: the broker checks the certificate in the TLS handshake, then checks the PLAIN login. With `SaslMechanismEnum::EXTERNAL` it does replace it, as described under Authentication above. The E2E test `testPublishAndConsumeOverMutualTls` in `tests/E2E/TlsConnectionE2ETest.php` covers both checks.

With TLS 1.3, `connect()` can succeed when the broker rejects the client certificate. The rejection shows on the first read. The client then throws `ConnectionException`. Its message starts with `TLS peer rejected the connection:` and names the TLS alert. [TLS peer rejection](error-handling.md#tls-peer-rejection) shows an example.

### TlsConfig Options

| Option | Default | Meaning |
|---|---|---|
| `cafile` | `null` | CA bundle that checks the broker certificate. |
| `localCert` | `null` | Client certificate for mutual TLS. |
| `localPk` | `null` | Private key of the client certificate. |
| `passphrase` | `null` | Passphrase of the private key. Read it with `getPassphrase()`. |
| `peerName` | `null` | Host name for the SNI extension and for the certificate name check. Set it when the host is an IP address; an IP-literal peer name is verified against but never sent as SNI. |
| `verifyPeer` | `true` | Check the broker certificate. |
| `verifyPeerName` | `true` | Check that the certificate matches the host name. |

The passphrase is a private property. `getPassphrase()` returns it. The passphrase does not appear in `var_export()`, `serialize()`, `json_encode()`, the `(array)` cast, debug output or stack traces. Debug output shows `***` instead.

`TlsConfig::withPeerName($peerName)` returns a copy with another peer name, keeping every other field (including the private passphrase, still read with `getPassphrase()`); it returns the same instance when the name does not change. Use it to vary the peer name per broker without rebuilding the whole config by hand.

Verification is on by default. Set `verifyPeer` and `verifyPeerName` to `false` only for a local test broker with a self-signed certificate. Do not do this in production.

When the effective peer name is an IP address - the host, an explicitly set `peerName`, or the caller host an address resolver mapped from - the client sends no SNI host name, because an IP literal is not a valid SNI HostName (RFC 6066 section 3); the certificate check still uses the peer name. Set `peerName` to a host name to send one. (Tested: `tests/Client/TlsSniTest.php`.)

When an [address resolver](connection-lifecycle.md#load-balancers-the-address-resolver-and-the-advertised-address) changes the host that is dialed, the caller's host stays the peer name (and the SNI value) unless `peerName` sets another one, so a certificate issued for the name the caller used still verifies. An explicit `peerName` always wins.

The API reference for [Connection](../api-reference/connection.md) lists the `tls` parameter.

### Broker Side: Mutual TLS

The broker needs a TLS stream listener. This `rabbitmq.conf` block starts a listener on port 5551 and requires a client certificate. It is the file that the E2E tests use: [`docker/rabbitmq-tls.conf`](../../../docker/rabbitmq-tls.conf).

```ini
stream.listeners.ssl.default = 5551
ssl_options.cacertfile = /certs/ca.pem
ssl_options.certfile = /certs/server.pem
ssl_options.keyfile = /certs/server.key
ssl_options.verify = verify_peer
ssl_options.fail_if_no_peer_cert = true
```

Replace the paths with the files of your broker. `fail_if_no_peer_cert = true` makes the broker refuse a client that sends no certificate.

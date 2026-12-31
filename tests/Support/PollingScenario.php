<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Support;

use Closure;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\TlsConfig;
use RuntimeException;

/**
 * The reads and writes of GitHub #1061 against {@see tests/Support/PollingPeer.php}. The same
 * results are expected with stream_select() and with the polling fallback.
 */
final class PollingScenario
{
    public const EXPECTED = [
        'echo' => 'echo hello',
        'idle' => 'null',
        'late' => 'late',
        'bulk' => '4194304',
        'slow' => '8388608',
        'eof' => 'Failed to read from socket: connection closed by peer',
    ];

    /**
     * Start the peer, connect, run every step and return its result.
     *
     * @param (Closure(StreamConnection): void)|null $prepare Runs after connect()
     * @return array<string, string>
     */
    public static function run(bool $tls, ?Closure $prepare = null): array
    {
        $pem = $tls ? self::certificate() : null;
        $command = [PHP_BINARY, __DIR__ . '/PollingPeer.php'];
        if ($pem !== null) {
            $command[] = $pem;
        }
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('Cannot start the peer');
        }

        try {
            $port = (int) fgets($pipes[1]);
            $connection = new StreamConnection(
                '127.0.0.1',
                $port,
                socketTimeout: 10.0,
                tls: $tls ? new TlsConfig(verifyPeer: false, verifyPeerName: false) : null
            );
            $connection->connect();
            if ($prepare instanceof Closure) {
                $prepare($connection);
            }

            return self::steps($connection);
        } finally {
            fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
            if ($pem !== null) {
                unlink($pem);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function steps(StreamConnection $connection): array
    {
        $send = static function (string $body) use ($connection): void {
            $connection->sendFrame(pack('N', strlen($body)) . $body, 5.0);
        };
        $receive = static function (float $timeout = 10.0) use ($connection): string {
            $frame = $connection->readFrame($timeout);

            return $frame?->getRemainingBytes() ?? 'null';
        };

        $results = [];
        $send('echo hello');
        $results['echo'] = $receive();
        $results['idle'] = $receive(0.05);
        $send('late');
        $results['late'] = $receive();
        $send('bulk');
        $results['bulk'] = (string) strlen($receive());
        $send('slow');
        $send(str_repeat('y', 8 * 1024 * 1024));
        $results['slow'] = $receive();
        $send('quit');
        try {
            $results['eof'] = $receive();
        } catch (ConnectionException $exception) {
            $results['eof'] = $exception->getMessage();
        }

        return $results;
    }

    private static function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = $key === false ? false : openssl_csr_new(['commonName' => 'localhost'], $key);
        $certificate = $csr === false || $csr === true
            ? false
            : openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        if (
            $certificate === false
            || !openssl_x509_export($certificate, $certificatePem)
            || !openssl_pkey_export($key, $keyPem)
        ) {
            throw new RuntimeException('Cannot create a test certificate');
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'rs-peer');
        file_put_contents($path, $certificatePem . $keyPem);

        return $path;
    }
}

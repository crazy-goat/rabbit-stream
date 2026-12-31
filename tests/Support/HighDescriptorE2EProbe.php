<?php

declare(strict_types=1);

// Child process for tests/E2E/HighDescriptorE2ETest.php (GitHub #1061). It must run with a raised
// open file limit. It holds 1100 descriptors open, then publishes to and consumes from a real
// broker. The host, port and, for TLS, the certificate directory and passphrase are arguments.
//
// Exit codes: 0 = JSON result on stdout, 1 = failed (message on stdout), 78 = descriptors
// could not be opened.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\TlsConfig;
use Psr\Log\AbstractLogger;

if (!isset($argv[2])) {
    echo "Usage: host port [certificate-directory passphrase]\n";
    exit(1);
}

$held = [];
for ($i = 0; $i < 1100; $i++) {
    $handle = @fopen('/dev/null', 'r');
    if ($handle === false) {
        exit(78);
    }
    $held[] = $handle;
}

$logger = new class extends AbstractLogger {
    public bool $polled = false;

    public function log(mixed $level, mixed $message, array $context = []): void
    {
        $this->polled = $this->polled || (is_string($message) && str_contains($message, 'FD_SETSIZE'));
    }
};

try {
    $tls = isset($argv[3])
        ? new TlsConfig(
            cafile: $argv[3] . '/ca.pem',
            localCert: $argv[3] . '/client.pem',
            localPk: $argv[3] . '/client.key',
            passphrase: $argv[4] ?? null,
        )
        : null;
    $connection = Connection::create(
        host: $argv[1],
        port: (int) $argv[2],
        logger: $logger,
        socketTimeout: 10.0,
        tls: $tls,
    );
    $stream = 'test-high-descriptor-' . uniqid();
    $connection->createStream($stream);
    try {
        $sent = [];
        $producer = $connection->createProducer($stream);
        for ($i = 0; $i < 100; $i++) {
            $sent[] = $body = "message $i " . str_repeat('x', 10000);
            $producer->send($body);
        }
        $producer->waitForConfirms(timeout: 10);
        $producer->close();

        $consumer = $connection->createConsumer($stream, OffsetSpec::first());
        $received = [];
        $deadline = microtime(true) + 10;
        while (count($received) < count($sent) && microtime(true) < $deadline) {
            foreach ($consumer->read(timeout: 0.5) as $message) {
                $received[] = $message->getBody();
            }
        }
        $consumer->close();
    } finally {
        $connection->deleteStream($stream);
        $connection->close();
    }
    echo json_encode(['polled' => $logger->polled, 'intact' => $received === $sent], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    echo $e::class, ': ', $e->getMessage(), "\n";
    exit(1);
}
exit(0);

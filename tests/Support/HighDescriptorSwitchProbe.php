<?php

declare(strict_types=1);

// Child process for tests/Repro/Issue1061Test.php. It must run with a raised open file limit.
// It switches a connection to polling while html_errors and docref_root change the PHP warning
// and the error handler turns that warning into an exception.
//
// Exit codes: 0 = JSON result on stdout, 1 = failed (message on stdout), 78 = descriptors could
// not be opened.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use CrazyGoat\RabbitStream\StreamConnection;
use Psr\Log\AbstractLogger;

$held = [];
for ($i = 0; $i < 1100; $i++) {
    $handle = @fopen('/dev/null', 'r');
    if ($handle === false) {
        exit(78);
    }
    $held[] = $handle;
}

$logger = new class extends AbstractLogger {
    /** @var list<mixed> */
    public array $levels = [];

    public function log(mixed $level, mixed $message, array $context = []): void
    {
        if (is_string($message) && str_contains($message, 'FD_SETSIZE')) {
            $this->levels[] = $level;
        }
    }
};

try {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot create a socket pair');
    }
    [$socket, $peer] = $pair;
    stream_set_blocking($socket, false);
    fwrite($peer, "\x00\x00\x00\x02ab");

    $connection = new StreamConnection(logger: $logger);
    (new ReflectionProperty($connection, 'stream'))->setValue($connection, $socket);
    (new ReflectionProperty($connection, 'connected'))->setValue($connection, true);

    ini_set('html_errors', '1');
    ini_set('docref_root', 'http://localhost/manual/');
    $htmlWarning = false;
    set_error_handler(static function (int $number, string $message) use (&$htmlWarning): bool {
        $htmlWarning = str_contains($message, '<a href=');
        throw new ErrorException($message);
    });
    $frame = $connection->readFrame(1.0);
    restore_error_handler();

    echo json_encode([
        'frame' => $frame?->getRemainingBytes(),
        'levels' => $logger->levels,
        'htmlWarning' => $htmlWarning,
    ], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    echo $e::class, ': ', $e->getMessage(), "\n";
    exit(1);
}
exit(0);

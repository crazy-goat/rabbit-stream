<?php

declare(strict_types=1);

// Loopback peer for the polling scenarios of GitHub #1061. It prints its port, accepts one
// connection (TLS when the first argument names a PEM file) and answers length-prefixed
// frames until "quit" or the end of the stream.

$pem = $argv[1] ?? null;
$context = stream_context_create($pem === null ? [] : ['ssl' => ['local_cert' => $pem]]);
$server = stream_socket_server(
    'tcp://127.0.0.1:0',
    $errorCode,
    $errorMessage,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context
);
if ($server === false) {
    exit(1);
}
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

$client = stream_socket_accept($server, 30);
if ($client === false) {
    exit(1);
}
if ($pem !== null && stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
    exit(1);
}
stream_set_timeout($client, 30);

$read = static function (int $length) use ($client): ?string {
    $data = '';
    while (strlen($data) < $length) {
        $chunk = fread($client, max(1, $length - strlen($data)));
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $data .= $chunk;
    }

    return $data;
};
$readFrame = static function () use ($read): ?string {
    $size = $read(4);

    return $size === null ? null : $read(intval(hexdec(bin2hex($size))));
};
$send = static function (string $body) use ($client): void {
    $frame = pack('N', strlen($body)) . $body;
    for ($sent = 0; $sent < strlen($frame); $sent += $written) {
        $written = fwrite($client, substr($frame, $sent));
        if ($written === false || $written === 0) {
            exit(1);
        }
    }
};

while (($body = $readFrame()) !== null) {
    $command = substr($body, 0, 4);
    if ($command === 'quit') {
        break;
    }
    if ($command === 'echo') {
        $send($body);
    } elseif ($command === 'late') {
        usleep(200000);
        $send($body);
    } elseif ($command === 'bulk') {
        $send(str_repeat('x', 4 * 1024 * 1024));
    } elseif ($command === 'slow') {
        // Do not read for a while, so the client fills the socket buffers.
        usleep(500000);
        $send((string) strlen((string) $readFrame()));
    }
}

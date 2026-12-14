<?php

declare(strict_types=1);

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;

require_once __DIR__ . '/../vendor/autoload.php';

$host = getenv('RABBITMQ_HOST') ?: '127.0.0.1';
$port = (int)(getenv('RABBITMQ_PORT') ?: 5552);

$connection = Connection::create(
    host: $host,
    port: $port,
    user: 'guest',
    password: 'guest',
);

$consumer = $connection->createConsumer(
    'my-stream',
    offset: OffsetSpec::first(),
    name: 'my-consumer',
);

$running = true;
$smokeRun = getenv('RABBITMQ_SMOKE') === '1';
$readTimeout = $smokeRun ? 1.0 : 5.0;
pcntl_signal(SIGINT, function () use (&$running): void {
    echo "\nShutting down...\n";
    $running = false;
});

$count = 0;
while ($running) {
    pcntl_signal_dispatch();

    $messages = $consumer->read(timeout: $readTimeout);

    foreach ($messages as $msg) {
        // getBody() returns the plain payload: Producer wrapped it in an
        // AMQP 1.0 Data section and the consumer decoded it back.
        echo "offset={$msg->getOffset()} body=" . print_r($msg->getBody(), true) . "\n";
        $count++;
    }

    if ($smokeRun) {
        break;
    }
}

echo "Consumed {$count} messages.\n";

if (isset($msg)) {
    // Store the offset of the last processed message (resume at stored + 1).
    $consumer->storeOffset($msg->getOffset());
}
$consumer->close();
$connection->close();

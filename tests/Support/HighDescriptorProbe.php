<?php

declare(strict_types=1);

// Child process for tests/Repro/Issue938Test.php and Issue1061Test.php. It must run with a raised
// open file limit. It holds 1100 descriptors open, so the client socket gets a descriptor number
// of at least 1024 (FD_SETSIZE on the tested builds), and runs PollingScenario on it. The first
// argument "tls" selects TLS.
//
// Exit codes: 0 = scenario finished (JSON results on stdout), 1 = it failed (message on stdout),
// 78 = descriptors could not be opened.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use CrazyGoat\RabbitStream\Tests\Support\PollingScenario;

$held = [];
for ($i = 0; $i < 1100; $i++) {
    $handle = @fopen('/dev/null', 'r');
    if ($handle === false) {
        exit(78);
    }
    $held[] = $handle;
}

try {
    echo json_encode(PollingScenario::run(($argv[1] ?? '') === 'tls'), JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    echo $e::class, ': ', $e->getMessage(), "\n";
    exit(1);
}
exit(0);

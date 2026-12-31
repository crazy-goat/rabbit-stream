<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\Connection;

class ConnectionNameE2ETest extends E2ETestCase
{
    private static int $managementPort = 15672;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$managementPort = (int) (getenv('RABBITMQ_MANAGEMENT_PORT') ?: self::$managementPort);
    }

    public function testConnectionNameAppearsInTheManagementApiClientProperties(): void
    {
        $name = 'rabbit-stream-e2e-' . uniqid();
        $connection = Connection::create(
            host: self::$host,
            port: self::$port,
            connectionName: $name,
        );

        try {
            $this->assertTrue($this->managementApiSeesConnectionName($name));
        } finally {
            $connection->close();
        }
    }

    private function managementApiSeesConnectionName(string $name): bool
    {
        $url = sprintf('http://%s:%d/api/connections', self::$host, self::$managementPort);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $data = $this->curlGet($url);
            if ($data !== null) {
                $connections = json_decode($data, true);
                if (is_array($connections)) {
                    foreach ($connections as $conn) {
                        // Stream connections get a generated name (addresses); the caller-set
                        // name rides in client_properties, verified live against RabbitMQ 4.4 (#1162).
                        if (!is_array($conn)) {
                            continue;
                        }
                        $clientProperties = $conn['client_properties'] ?? null;
                        if (
                            is_array($clientProperties)
                            && ($clientProperties['connection_name'] ?? null) === $name
                        ) {
                            return true;
                        }
                    }
                }
            }
            sleep(1);
        }

        return false;
    }

    private function curlGet(string $url): ?string
    {
        $cmd = sprintf(
            'curl -sf -u guest:guest %s 2>/dev/null',
            escapeshellarg($url)
        );

        $output = [];
        $returnCode = 0;
        exec($cmd, $output, $returnCode);

        if ($returnCode !== 0 || $output === []) {
            return null;
        }

        return implode("\n", $output);
    }
}

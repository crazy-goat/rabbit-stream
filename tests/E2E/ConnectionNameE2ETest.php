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
            $this->assertNotNull(
                $this->findClientProperties($name),
                'Could not find the connection in the management API'
            );
        } finally {
            $connection->close();
        }
    }

    public function testBrokerStoresTheClientPropertiesOfTheConnection(): void
    {
        // The unique connection name picks out this test's own connection (#1012).
        $name = 'rabbit-stream-e2e-' . uniqid('', true);
        $connection = Connection::create(
            host: self::$host,
            port: self::$port,
            connectionName: $name,
        );

        try {
            $properties = $this->findClientProperties($name);
            $this->assertNotNull($properties, 'Could not find the connection in the management API');
            $this->assertSame('rabbit-stream', $properties['product'] ?? null, 'client property "product"');
            $version = $properties['version'] ?? null;
            $this->assertIsString($version, 'client property "version"');
            $this->assertNotSame('', $version, 'client property "version" must not be empty');
            $this->assertSame('PHP ' . PHP_VERSION, $properties['platform'] ?? null, 'client property "platform"');
        } finally {
            $connection->close();
        }
    }

    /**
     * Polls the management API for the connection with this `connection_name`.
     *
     * @return array<mixed>|null its client properties, or null when it did not appear in time
     */
    private function findClientProperties(string $name): ?array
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
                            return $clientProperties;
                        }
                    }
                }
            }
            sleep(1);
        }

        return null;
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

<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use Exception;

/**
 * @group destructive
 */
class ServerInitiatedCloseTest extends E2ETestCase
{
    private static int $managementPort = 15672;

    private ?Connection $connection = null;
    private string $streamName;

    /** @var list<string> */
    private array $probeStreamNames = [];

    /** Unique `connection_name` client property that marks this test's connection. */
    private string $connectionMarker;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$managementPort = (int)(getenv('RABBITMQ_MANAGEMENT_PORT') ?: self::$managementPort);
    }

    protected function setUp(): void
    {
        $this->connectionMarker = 'rabbit-stream-srv-close-' . uniqid('', true);
        $this->connection = Connection::create(
            host: self::$host,
            port: self::$port,
            connectionName: $this->connectionMarker,
        );
        $this->streamName = 'test-srv-close-' . uniqid();
        $this->connection->createStream($this->streamName);
    }

    protected function tearDown(): void
    {
        // Try to clean up the stream via a new connection if our connection was closed
        try {
            $cleanupConn = $this->createConnection();
            $cleanupConn->deleteStream($this->streamName);
            $cleanupConn->close();
        } catch (Exception) {
            // Ignore cleanup errors
        }

        if ($this->connection instanceof Connection) {
            foreach ($this->probeStreamNames as $probeStreamName) {
                try {
                    $cleanupConn = $this->createConnection();
                    $cleanupConn->deleteStream($probeStreamName);
                    $cleanupConn->close();
                } catch (Exception) {
                    // Ignore cleanup errors
                }
            }

            try {
                $this->connection->close();
            } catch (Exception) {
                // Ignore cleanup errors - connection may already be closed
            }
        }
    }

    public function testServerInitiatedCloseIsHandledGracefully(): void
    {
        $connection = $this->connection;
        $this->assertNotNull($connection);

        // Find our connection name in RabbitMQ management API
        // The management API may need a few seconds to register the connection
        $connectionName = $this->getStreamConnectionName();
        $this->assertNotNull($connectionName, 'Could not find stream connection in management API');

        // Force-close the connection via management API
        $this->forceCloseConnection($connectionName);

        // Wait until both the client observes the close and the management API
        // confirms that the broker has removed this connection. Use a deadline
        // rather than a fixed number of attempts because broker load varies.
        $deadline = hrtime(true) + 30_000_000_000;
        $retryDelay = 100_000;
        $lastException = null;
        $connectionClosed = false;

        while (hrtime(true) < $deadline) {
            if (!$lastException instanceof ConnectionException) {
                $probeStreamName = 'another-stream-' . uniqid();
                $this->probeStreamNames[] = $probeStreamName;

                try {
                    $connection->createStream($probeStreamName);
                } catch (ConnectionException $e) {
                    $lastException = $e;
                }
            }

            $connectionClosed = $this->isConnectionClosed($connectionName);
            if ($lastException instanceof ConnectionException && $connectionClosed) {
                break;
            }

            usleep($retryDelay);
            $retryDelay = min($retryDelay * 2, 1_000_000);
        }

        $this->assertTrue(
            $connectionClosed,
            'The management API still reported the connection after the close deadline'
        );
        $this->assertNotNull(
            $lastException,
            'Expected ConnectionException was not thrown after server-initiated close'
        );

        // After the operation fails, connection should be marked as disconnected
        $this->assertFalse($connection->isConnected());
    }

    /**
     * The broker-side name of this test's own connection.
     *
     * The management API lists a connection only some seconds after it opens, so
     * a connection of an earlier test can appear after this test's connection
     * opened. "New in the list" therefore does not mean "ours" (#1123). The match
     * uses the unique client property that this test sent in its handshake: a
     * connection that registers late never carries it. `peer_port` is no
     * alternative, because the Docker port proxy can change the client port.
     */
    private function getStreamConnectionName(): ?string
    {
        $url = sprintf('http://%s:%d/api/connections', self::$host, self::$managementPort);
        $maxWait = 10;
        $deadline = microtime(true) + $maxWait;

        while (microtime(true) < $deadline) {
            $connections = json_decode($this->curlGet($url) ?? '', true);
            foreach (is_array($connections) ? $connections : [] as $conn) {
                if (!is_array($conn)) {
                    continue;
                }
                $clientProperties = $conn['client_properties'] ?? null;
                if (!is_array($clientProperties)) {
                    continue;
                }
                if (($clientProperties['connection_name'] ?? null) !== $this->connectionMarker) {
                    continue;
                }
                $name = $conn['name'] ?? null;
                if (is_string($name) && $name !== '') {
                    return $name;
                }
            }

            sleep(1);
        }

        return null;
    }

    private function isConnectionClosed(string $name): bool
    {
        $url = sprintf(
            'http://%s:%d/api/connections/%s',
            self::$host,
            self::$managementPort,
            rawurlencode($name)
        );
        $cmd = sprintf(
            'curl -s --max-time 2 -u guest:guest -o /dev/null -w %%{http_code} %s 2>/dev/null',
            escapeshellarg($url)
        );

        $output = [];
        $returnCode = 0;
        exec($cmd, $output, $returnCode);

        return $returnCode === 0 && implode('', $output) === '404';
    }

    private function forceCloseConnection(string $name): void
    {
        $url = sprintf(
            'http://%s:%d/api/connections/%s',
            self::$host,
            self::$managementPort,
            rawurlencode($name)
        );

        $this->curlDelete($url);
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

    private function curlDelete(string $url): void
    {
        $cmd = sprintf(
            'curl -sf -u guest:guest -X DELETE %s >/dev/null 2>/dev/null',
            escapeshellarg($url)
        );

        exec($cmd);
    }
}

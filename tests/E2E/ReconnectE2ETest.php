<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Contract\ConsumerInterface;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Tests\Support\RecordingMetricsCollector;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;
use Throwable;

/**
 * Opt-in automatic reconnect across a real broker restart (GitHub #916).
 *
 * Two connections are opened before the restart: one with ReconnectSettings and
 * one without. The restart kills both sockets. The plain connection must keep
 * failing with a ConnectionException; the recovering one must redial, replay
 * the handshake, re-declare the producer and re-subscribe the consumer from the
 * last processed offset, without the application creating new objects. The
 * messages assert what this test can prove: the publish made after the restart
 * is confirmed, and the resumed consumer sees exactly the new message and not
 * the processed one again. (In-flight reporting and "never resent" are covered
 * by tests/Client/ReconnectTest.php; nothing is resent here in the first
 * place.)
 *
 * The test restarts the Compose broker of the current checkout, so it needs the
 * environment that run-e2e.sh exports (COMPOSE_PROJECT_NAME and COMPOSE_FILE)
 * and skips without it. The `destructive` and `slow` groups are labels only:
 * phpunit.xml has no group filter and run-e2e.sh runs the whole e2e suite, so
 * this class restarts the shared broker in the middle of it. That is safe
 * because the restart is awaited until the broker is healthy again, the test
 * touches only its own uniquely named stream (deleted in tearDown), and every
 * other E2E test opens fresh connections instead of reusing one across classes.
 * It is destructive and slow by nature.
 *
 * @group destructive
 * @group slow
 */
final class ReconnectE2ETest extends E2ETestCase
{
    private const HEALTH_ATTEMPTS = 120;
    private const HEALTH_INTERVAL_MICROSECONDS = 500_000;

    private ?Connection $recovering = null;
    private ?Connection $plain = null;
    private ?string $stream = null;

    protected function tearDown(): void
    {
        foreach ([$this->recovering, $this->plain] as $connection) {
            if (!$connection instanceof Connection) {
                continue;
            }
            try {
                $connection->close();
            } catch (Throwable) {
                // The plain connection is expected to be dead; close() may throw.
            }
        }
        $this->recovering = null;
        $this->plain = null;

        // Do not leak the stream: a later run on a reused broker would start
        // with stale offsets, and the "stream deleted during the outage" case
        // would be harder to observe (same convention as the other E2E tests).
        if ($this->stream !== null) {
            try {
                $cleanup = $this->createConnection();
                if ($cleanup->streamExists($this->stream)) {
                    $cleanup->deleteStream($this->stream);
                }
                $cleanup->close();
            } catch (Throwable) {
                // Best effort: the broker may be gone, and the next run uses a new name.
            }
        }
        $this->stream = null;
    }

    public function testProducerAndConsumerRecoverAfterBrokerRestartWhenEnabled(): void
    {
        $this->requireRestartableBroker();

        $stream = 'test-reconnect-916-' . uniqid();
        $this->stream = $stream;
        $this->recovering = Connection::create(
            host: self::$host,
            port: self::$port,
            reconnect: new ReconnectSettings(
                maxAttempts: 20,
                maxElapsedSeconds: 60.0,
                initialBackoffSeconds: 0.2,
                maxBackoffSeconds: 2.0,
            ),
        );
        $this->plain = $this->createConnection();
        $metrics = new RecordingMetricsCollector();
        $this->recovering->setMetricsCollector($metrics);
        $plainMetrics = new RecordingMetricsCollector();
        $this->plain->setMetricsCollector($plainMetrics);

        $this->recovering->createStream($stream);

        /** @var list<ConfirmationStatus> $confirmed */
        $confirmed = [];
        /** @var list<ConfirmationStatus> $lost */
        $lost = [];
        $producer = $this->recovering->createProducer(
            $stream,
            name: 'reconnect-writer-' . uniqid(),
            onConfirm: function (ConfirmationStatus $status) use (&$confirmed, &$lost): void {
                if ($status->isConfirmed()) {
                    $confirmed[] = $status;
                } else {
                    $lost[] = $status;
                }
            },
        );
        $consumer = $this->recovering->createConsumer($stream, OffsetSpec::first());
        $plainConsumer = $this->plain->createConsumer($stream, OffsetSpec::first());

        // Establish a processed position before the restart.
        $producer->send('before-restart');
        $producer->waitForConfirms(timeout: 5.0);
        self::assertCount(1, $confirmed);

        $received = [];
        $this->collect($consumer, $received, 'before-restart', timeout: 5.0);
        self::assertSame(['before-restart'], $received);

        // Empty the plain consumer's buffer too: read() drains buffered
        // messages without touching the socket, and the next read must meet
        // the dead one.
        $plainReceived = [];
        $this->collect($plainConsumer, $plainReceived, 'before-restart', timeout: 5.0);
        self::assertSame(['before-restart'], $plainReceived);

        $this->restartBroker();

        // The default behaviour is unchanged: the connection that was created
        // without settings does not come back by itself.
        try {
            $plainConsumer->read(2.0);
            self::fail('Without ReconnectSettings a lost socket must raise a ConnectionException');
        } catch (ConnectionException) {
            // Expected.
        }
        self::assertFalse($this->plain->isConnected());

        // The recovering consumer redials inside read(): the operation that
        // discovers the loss is retried on the new socket, and the subscription
        // resumes from the last processed offset.
        self::assertSame([], $consumer->read(2.0));
        self::assertTrue($this->recovering->isConnected(), 'read() must have re-established the socket');

        // The producer created before the restart still works: the reconnect
        // marked it stale, so send() re-declares the same name first.
        $confirmed = [];
        $lost = [];
        $producer->send('after-restart');
        $producer->waitForConfirms(timeout: 10.0);
        self::assertCount(1, $confirmed, 'The publish after the restart must be confirmed');
        self::assertSame([], $lost, 'Nothing published after the restart may be reported lost');

        // The consumer resumes exactly after the last processed message: the
        // new message arrives once, and the old one is not redelivered.
        $afterRestart = [];
        $this->collect($consumer, $afterRestart, 'after-restart', timeout: 10.0);
        self::assertSame(['after-restart'], $afterRestart, 'Resume after the last processed offset, no duplicate');

        // Metrics (#1156): one loss and one reconnect for the recovering
        // connection, one loss and no reconnect for the plain one.
        $events = static fn(RecordingMetricsCollector $collector, string $prefix): int => count(array_filter(
            $collector->events,
            static fn(string $event): bool => str_starts_with($event, $prefix)
        ));
        self::assertSame(1, $events($metrics, 'lost '));
        self::assertSame(1, $events($metrics, 'reconnected'));
        self::assertSame(2, $events($metrics, 'published '));
        self::assertSame(2, $events($metrics, 'confirmed '));
        self::assertSame(2, $events($metrics, 'delivered '));
        self::assertSame(1, $events($plainMetrics, 'lost '));
        self::assertSame(0, $events($plainMetrics, 'reconnected'));
    }

    /**
     * Read messages until $expected is seen or the timeout passes.
     *
     * @param list<string> $received
     */
    private function collect(
        ConsumerInterface $consumer,
        array &$received,
        string $expected,
        float $timeout,
    ): void {
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            foreach ($consumer->read(max(0.1, min(1.0, $deadline - microtime(true)))) as $message) {
                $body = $message->getBody();
                $received[] = is_string($body) ? $body : '';
                if ($body === $expected) {
                    return;
                }
            }
        }
    }

    private function requireRestartableBroker(): void
    {
        if (!function_exists('exec')) {
            self::markTestSkipped('exec() is required to restart the Compose broker');
        }
        if (trim((string) getenv('COMPOSE_PROJECT_NAME')) === '') {
            self::markTestSkipped(
                'Restarting the broker needs the Compose environment that ./run-e2e.sh exports'
            );
        }
        exec('docker compose version 2>&1', $output, $exitCode);
        if ($exitCode !== 0) {
            self::markTestSkipped('docker compose is not available');
        }
    }

    private function restartBroker(): void
    {
        exec('docker compose restart rabbitmq 2>&1', $output, $exitCode);
        self::assertSame(
            0,
            $exitCode,
            "docker compose restart rabbitmq failed:\n" . implode("\n", $output)
        );

        $status = '';
        for ($attempt = 1; $attempt <= self::HEALTH_ATTEMPTS; $attempt++) {
            $status = $this->brokerHealth();
            if ($status === 'healthy') {
                return;
            }
            usleep(self::HEALTH_INTERVAL_MICROSECONDS);
        }

        self::fail("The broker did not become healthy after the restart (last status: {$status})");
    }

    private function brokerHealth(): string
    {
        exec('docker compose ps -q rabbitmq 2>/dev/null', $ids, $idsExitCode);
        $id = trim(implode('', $ids));
        if ($idsExitCode !== 0 || $id === '') {
            return 'unknown';
        }

        exec(
            sprintf(
                "docker inspect -f "
                . "'{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "
                . '%s 2>/dev/null',
                escapeshellarg($id)
            ),
            $status,
            $statusExitCode
        );

        return $statusExitCode === 0 ? trim(implode('', $status)) : 'unknown';
    }
}

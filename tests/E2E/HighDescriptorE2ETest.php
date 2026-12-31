<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Tests\Support\RunsHighDescriptorProbe;
use PHPUnit\Framework\TestCase;

/**
 * Publish and consume on a socket with a descriptor number of 1024 or higher (GitHub #1061).
 */
class HighDescriptorE2ETest extends TestCase
{
    use RunsHighDescriptorProbe;

    private const PROBE = __DIR__ . '/../Support/HighDescriptorE2EProbe.php';

    public function testPublishAndConsumeWithAHighDescriptor(): void
    {
        $this->assertPublishesAndConsumes([(string) (getenv('RABBITMQ_PORT') ?: 5552)]);
    }

    public function testPublishAndConsumeOverTlsWithAHighDescriptor(): void
    {
        $port = getenv('RABBITMQ_TLS_PORT');
        $certDir = getenv('RABBITMQ_TLS_CERT_DIR');
        $passphrase = getenv('RABBITMQ_TLS_PASSPHRASE');
        if ($port === false || $certDir === false || $passphrase === false) {
            self::markTestSkipped('The TLS E2E environment is not set: run ./run-e2e.sh.');
        }

        $this->assertPublishesAndConsumes([$port, $certDir, $passphrase]);
    }

    /**
     * @param list<string> $arguments The port and, for TLS, the certificate directory and passphrase
     */
    private function assertPublishesAndConsumes(array $arguments): void
    {
        $host = getenv('RABBITMQ_HOST') ?: '127.0.0.1';
        [$stdout] = $this->runHighDescriptorProbe(self::PROBE, [$host, ...$arguments]);

        self::assertSame(['polled' => true, 'intact' => true], json_decode($stdout, true), $stdout);
    }
}

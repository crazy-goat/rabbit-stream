<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\AuthenticationException;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\ReconnectSettings;

/** Renewal of the credentials of an open connection against a real broker (#1157). */
final class CredentialRenewalE2ETest extends E2ETestCase
{
    private string $stream = '';

    protected function setUp(): void
    {
        $this->stream = 'test-renew-1157-' . uniqid();
        $connection = $this->createConnection();
        $connection->createStream($this->stream);
        $connection->close();
    }

    protected function tearDown(): void
    {
        $connection = $this->createConnection();
        $connection->deleteStream($this->stream);
        $connection->close();
    }

    public function testRenewalKeepsPublisherAndConsumerWorking(): void
    {
        $connection = $this->createConnection();
        $confirmed = 0;
        $producer = $connection->createProducer(
            $this->stream,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmed, $connection): void {
                // Renewal from inside a handler.
                if (++$confirmed === 1 && $status->isConfirmed()) {
                    $connection->renewCredentials('guest');
                }
            }
        );
        $consumer = $connection->createConsumer($this->stream, OffsetSpec::first());

        $producer->send('before');
        $producer->waitForConfirms(5.0);
        // Renewal with a publish not yet confirmed and a delivery on its way.
        $producer->send('in-flight');
        $connection->renewCredentials('guest');
        $producer->waitForConfirms(5.0);
        $producer->send('after');
        $producer->waitForConfirms(5.0);

        $received = [];
        $deadline = microtime(true) + 10.0;
        while (count($received) < 3 && microtime(true) < $deadline) {
            foreach ($consumer->read(1.0) as $message) {
                $received[] = $message->getBody();
            }
        }

        self::assertSame(['before', 'in-flight', 'after'], $received);
        self::assertSame(3, $confirmed);
        $connection->close();
    }

    public function testWrongPasswordClosesTheConnection(): void
    {
        $connection = $this->createConnection();

        try {
            $connection->renewCredentials('wrong-password');
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException $exception) {
            self::assertSame(ResponseCodeEnum::AUTHENTICATION_FAILURE, $exception->getResponseCode());
        }
        self::assertFalse($connection->isConnected());
    }

    public function testReconnectAfterARenewalAndAfterARejection(): void
    {
        $connection = Connection::create(
            host: self::$host,
            port: self::$port,
            reconnect: new ReconnectSettings(maxAttempts: 3, maxElapsedSeconds: 30.0),
        );
        $connection->renewCredentials('guest');
        try {
            $connection->renewCredentials('wrong-password');
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException) {
        }

        // The rejected password is not stored, so this reconnects with the accepted one.
        self::assertTrue($connection->streamExists($this->stream));
        $connection->close();
    }

    public function testCredentialsProviderAuthenticates(): void
    {
        $calls = 0;
        $connection = Connection::create(
            host: self::$host,
            port: self::$port,
            credentialsProvider: function () use (&$calls): string {
                $calls++;

                return 'guest';
            },
        );

        self::assertSame(1, $calls);
        self::assertTrue($connection->streamExists($this->stream));
        $connection->close();
    }
}

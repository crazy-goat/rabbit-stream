<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\E2E;

use CrazyGoat\RabbitStream\Client\ConfirmationStatus;
use CrazyGoat\RabbitStream\Client\Connection;
use CrazyGoat\RabbitStream\Request\CreateRequestV1;
use CrazyGoat\RabbitStream\Request\DeleteStreamRequestV1;
use CrazyGoat\RabbitStream\Response\CreateResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;

class PublishTest extends E2ETestCase
{
    private ?StreamConnection $streamConnection = null;
    private string $streamName = '';

    protected function setUp(): void
    {
        $this->streamConnection = $this->connectAndOpen();
        $this->streamName = 'test-publish-' . uniqid();
        $this->streamConnection->sendMessage(new CreateRequestV1($this->streamName));
        $response = $this->streamConnection->readMessage();
        $this->assertInstanceOf(CreateResponseV1::class, $response);
    }

    protected function tearDown(): void
    {
        if (!$this->streamConnection instanceof StreamConnection) {
            return;
        }
        try {
            if ($this->streamConnection->isConnected() && $this->streamName !== '') {
                $this->streamConnection->sendMessage(new DeleteStreamRequestV1($this->streamName));
                $this->streamConnection->readMessage();
            }
        } catch (\Exception) {
            // Ignore cleanup errors — stream may already be deleted
        } finally {
            $this->streamConnection->close();
        }
    }

    private function connect(): Connection
    {
        return $this->createConnection();
    }

    public function testPublishSingleMessage(): void
    {
        $connection = $this->connect();

        $confirmedIds = [];
        $producer = $connection->createProducer(
            stream: $this->streamName,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmedIds): void {
                if ($status->isConfirmed()) {
                    $confirmedIds[] = $status->getPublishingId();
                }
            }
        );

        $producer->send('hello world');
        $producer->waitForConfirms(timeout: 5.0);

        $this->assertSame([0], $confirmedIds);

        $producer->close();
        $connection->close();
    }

    public function testBufferedSendFlushesAtBatchSize(): void
    {
        // GitHub #1165: batchSize buffers send() calls; the batch reaching
        // the size publishes all of them, confirmed like sendBatch().
        $connection = $this->connect();

        $confirmedIds = [];
        $producer = $connection->createProducer(
            stream: $this->streamName,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmedIds): void {
                if ($status->isConfirmed()) {
                    $confirmedIds[] = $status->getPublishingId();
                }
            },
            batchSize: 3,
        );

        $producer->send('buffered-1');
        $producer->send('buffered-2');
        $this->assertSame(0, $producer->getPendingConfirms());
        $producer->send('buffered-3');
        $producer->waitForConfirms(timeout: 5.0);

        $this->assertSame([0, 1, 2], $confirmedIds);

        $producer->close();
        $connection->close();
    }

    public function testLingerFlushesAgedBufferOnNextSend(): void
    {
        // GitHub #1154: with batchSize + linger, a send() after the
        // linger elapsed flushes the aged buffer as its own batch.
        $connection = $this->connect();

        $confirmedIds = [];
        $producer = $connection->createProducer(
            stream: $this->streamName,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmedIds): void {
                if ($status->isConfirmed()) {
                    $confirmedIds[] = $status->getPublishingId();
                }
            },
            batchSize: 10,
            lingerSeconds: 0.2,
        );

        $producer->send('aged');
        $this->assertSame(0, $producer->getPendingConfirms());

        usleep(250000);
        $producer->send('fresh');
        $this->assertSame(
            1,
            $producer->getPendingConfirms(),
            'the aged message flushed on this send; the fresh one is buffered'
        );

        $producer->waitForConfirms(timeout: 5.0);
        $this->assertSame([0, 1], $confirmedIds);

        $producer->close();
        $connection->close();
    }

    public function testPublishMultipleMessages(): void
    {
        $connection = $this->connect();

        $confirmedIds = [];
        $producer = $connection->createProducer(
            stream: $this->streamName,
            onConfirm: function (ConfirmationStatus $status) use (&$confirmedIds): void {
                if ($status->isConfirmed()) {
                    $confirmedIds[] = $status->getPublishingId();
                }
            }
        );

        $producer->send('message-one');
        $producer->send('message-two');
        $producer->send('message-three');

        $producer->waitForConfirms(timeout: 5.0);

        $this->assertSame([0, 1, 2], $confirmedIds);

        $producer->close();
        $connection->close();
    }
}

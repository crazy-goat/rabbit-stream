<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * The order of the broker's frames around a SubscribeResponse (#1270), over a real
 * StreamConnection. A Subscribe can be waited for while a nested request() reads
 * and parks its reply, so the chunks that follow the reply are dispatched before
 * request() returns.
 */
class ConsumerResubscribeFrameOrderTest extends TestCase
{
    private const OK = 0x0001;

    /** @var resource */
    private $server;

    private StreamConnection $connection;

    protected function setUp(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$this->server, $client] = $pair;
        stream_set_blocking($client, false);
        stream_set_blocking($this->server, false);

        $this->connection = new StreamConnection('127.0.0.1', 5552);
        (new ReflectionProperty($this->connection, 'stream'))->setValue($this->connection, $client);
        (new ReflectionProperty($this->connection, 'connected'))->setValue($this->connection, true);
    }

    protected function tearDown(): void
    {
        fclose($this->server);
    }

    public function testChunkAfterAParkedSubscribeResponseIsDelivered(): void
    {
        $consumer = $this->lostConsumer();
        $this->singleActiveConsumer(2, 2);

        // The broker sent ConsumerUpdate of the other consumer before it read our Subscribe.
        $this->sendConsumerUpdate(2);
        $this->sendSubscribeResponse(3);
        $this->sendChunk(1, 0);
        $this->sendNoOffset(4);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertFalse($consumer->isSubscriptionLost());
        self::assertSame(1, $consumer->getResubscribeCount());
        self::assertSame([0], $this->offsets($consumer));
        self::assertSame(10, $this->creditsInFlight($consumer));
        self::assertSame(1, $this->sentFrames(KeyEnum::CREDIT));
    }

    public function testChunkIsDeliveredWithTwoLevelsOfNesting(): void
    {
        $consumer = $this->lostConsumer();
        $this->singleActiveConsumer(2, 2);
        $this->singleActiveConsumer(3, 3);

        $this->sendConsumerUpdate(2);
        $this->sendConsumerUpdate(3);
        $this->sendSubscribeResponse(4);
        $this->sendChunk(1, 0);
        $this->sendNoOffset(5);
        $this->sendNoOffset(6);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame([0], $this->offsets($consumer));
        self::assertSame(10, $this->creditsInFlight($consumer));
    }

    public function testReadReturnsAChunkThatArrivedDuringTheResubscribeWithoutWaiting(): void
    {
        $consumer = $this->lostConsumer();
        $this->singleActiveConsumer(2, 2);

        $this->sendConsumerUpdate(2);
        $this->sendSubscribeResponse(3);
        $this->sendChunk(1, 0);
        $this->sendNoOffset(4);

        $start = microtime(true);
        self::assertCount(1, $consumer->read(5.0));
        self::assertLessThan(4.0, microtime(true) - $start);
    }

    public function testSeveralConsumersResubscribeInOneNestedExchange(): void
    {
        $first = $this->lostConsumer();
        $this->sendSubscribeResponse(2);
        $second = new Consumer($this->connection, 's', 2, OffsetSpec::first());
        $this->sendMetadataUpdate('s');
        $this->connection->readLoop(maxFrames: 1, timeout: 1);
        $other = $this->singleActiveConsumer(3, 3);
        $other->onConsumerUpdate(static function () use ($second): ?OffsetSpec {
            $second->resubscribeIfLost();

            return null;
        });

        $this->sendConsumerUpdate(3);
        $this->sendSubscribeResponse(4);
        $this->sendChunk(1, 0);
        $this->sendSubscribeResponse(5);
        $this->sendChunk(2, 7);

        self::assertTrue($first->resubscribeIfLost());
        self::assertSame([0], $this->offsets($first));
        self::assertSame([7], $this->offsets($second));
    }

    public function testRejectedAndParkedSubscribeKeepsTheSubscriptionLost(): void
    {
        $consumer = $this->lostConsumer();
        $this->singleActiveConsumer(2, 2);

        $this->sendConsumerUpdate(2);
        $this->sendSubscribeResponse(3, 0x0006); // STREAM_NOT_AVAILABLE
        $this->sendChunk(1, 500);
        $this->sendNoOffset(4);

        self::assertFalse($consumer->resubscribeIfLost());
        self::assertTrue($consumer->isSubscriptionLost());
        self::assertSame(0, $consumer->getResubscribeCount());
        self::assertSame([], $consumer->drain());
        self::assertSame(0, $this->creditsInFlight($consumer));
        self::assertSame(0, $this->sentFrames(KeyEnum::CREDIT));
    }

    public function testChunkBeforeAParkedSubscribeResponseIsDropped(): void
    {
        $consumer = $this->lostConsumer();
        $this->singleActiveConsumer(2, 2);

        $this->sendConsumerUpdate(2);
        $this->sendChunk(1, 500); // of the old subscription (#993)
        $this->sendSubscribeResponse(3);
        $this->sendChunk(1, 0);
        $this->sendNoOffset(4);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame([0], $this->offsets($consumer));
        self::assertSame(10, $this->creditsInFlight($consumer));
    }

    public function testMetadataUpdateAfterAParkedSubscribeResponseLosesTheSubscriptionAgain(): void
    {
        $consumer = $this->lostConsumer();
        $this->singleActiveConsumer(2, 2);

        $this->sendConsumerUpdate(2);
        $this->sendSubscribeResponse(3);
        $this->sendMetadataUpdate('s');
        $this->sendNoOffset(4);

        self::assertFalse($consumer->resubscribeIfLost());
        self::assertTrue($consumer->isSubscriptionLost());
    }

    public function testSubscriptionIsLiveWhenAHandlerThrowsAfterTheSubscribeResponse(): void
    {
        $consumer = $this->lostConsumer();
        $other = $this->singleActiveConsumer(2, 2);
        $other->onConsumerUpdate(static fn(): ?OffsetSpec => null);
        $this->connection->registerSubscriber(9, static function (): void {
            throw new RuntimeException('other consumer callback fails');
        });
        $this->connection->registerConsumerUpdateHandler(9, function (): ?OffsetSpec {
            $this->connection->request(new QueryOffsetRequestV1('g', 's'));

            return null;
        });

        $this->sendConsumerUpdate(9);
        $this->sendSubscribeResponse(3);
        $this->sendChunk(9, 0);

        try {
            $consumer->resubscribeIfLost();
            self::fail('The handler exception must reach the caller');
        } catch (RuntimeException $exception) {
            self::assertSame('other consumer callback fails', $exception->getMessage());
        }
        // The broker has the subscription, so a second Subscribe would be rejected.
        self::assertFalse($consumer->isSubscriptionLost());
    }

    public function testProtocolErrorAfterTheSubscribeResponseKeepsTheSubscription(): void
    {
        $consumer = $this->lostConsumer();
        $this->connection->registerConsumerUpdateHandler(9, function (): ?OffsetSpec {
            $this->connection->request(new QueryOffsetRequestV1('g', 's'));

            return null;
        });
        $this->connection->registerSubscriber(9, static function (): void {
            throw new ProtocolException('unrelated');
        });

        $this->sendConsumerUpdate(9);
        $this->sendSubscribeResponse(2);
        $this->sendChunk(9, 0);

        try {
            $consumer->resubscribeIfLost();
            self::fail('The error must reach the caller');
        } catch (ProtocolException) {
        }
        self::assertFalse($consumer->isSubscriptionLost());
        self::assertSame(10, $this->creditsInFlight($consumer));
    }

    /** A new consumer can reuse the id of one whose Unsubscribe failed. */
    public function testChunkBeforeTheFirstSubscribeResponseIsDropped(): void
    {
        $this->sendChunk(1, 500);
        $this->sendSubscribeResponse(1);

        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::next());

        self::assertSame([], $this->offsets($consumer));
        self::assertSame(10, $this->creditsInFlight($consumer));
        self::assertSame(0, $this->sentFrames(KeyEnum::CREDIT));
    }

    public function testResubscribeGrowsTheCreditBackToTheAdaptiveTarget(): void
    {
        $this->sendSubscribeResponse(1);
        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first(), initialCredit: 2);
        $this->sendChunk(1, 0);
        self::assertCount(1, $consumer->read(1.0));
        $target = $consumer->getCreditTarget();
        self::assertGreaterThan(2, $target);
        $this->sendMetadataUpdate('s');
        $this->sendStreamStats(2, 0); // the recreate probe
        $this->connection->readLoop(maxFrames: 1, timeout: 1);
        $this->sentFrames(KeyEnum::CREDIT);

        $this->sendStreamStats(3, 0); // the resume offset
        $this->sendSubscribeResponse(4);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame($target, $this->creditsInFlight($consumer));
        self::assertSame(1, $this->sentFrames(KeyEnum::CREDIT));
    }

    /** @return iterable<string, array{ResponseCodeEnum}> */
    public static function retryableCodes(): iterable
    {
        yield 'no such stream' => [ResponseCodeEnum::STREAM_NOT_EXIST];
        yield 'stream not available' => [ResponseCodeEnum::STREAM_NOT_AVAILABLE];
    }

    /** @dataProvider retryableCodes */
    public function testRetryableErrorOfALaterFrameIsNotARejectedSubscribe(ResponseCodeEnum $code): void
    {
        $consumer = $this->lostConsumer();
        $this->connection->registerSubscriber(9, static function () use ($code): void {
            throw new ProtocolException('unrelated', responseCode: $code);
        });
        $this->connection->registerConsumerUpdateHandler(9, function (): ?OffsetSpec {
            $this->connection->request(new QueryOffsetRequestV1('g', 's'));

            return null;
        });

        $this->sendConsumerUpdate(9);
        $this->sendSubscribeResponse(2);
        $this->sendChunk(9, 0);

        $this->expectException(ProtocolException::class);
        $consumer->resubscribeIfLost();
    }

    public function testMetadataUpdateBeforeTheFirstSubscribeResponseDoesNotLoseTheSubscription(): void
    {
        $this->sendMetadataUpdate('s');
        $this->sendSubscribeResponse(1);

        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first(), creditWindowBytes: 0);

        self::assertFalse($consumer->isSubscriptionLost());
        self::assertSame(0, $consumer->getResubscribeCount());
        self::assertSame(10, $this->creditsInFlight($consumer));
        $this->sendChunk(1, 0);
        self::assertSame([0], $this->offsets($consumer));
    }

    public function testMetadataUpdateAfterTheFirstSubscribeResponseStillCounts(): void
    {
        $this->singleActiveConsumer(2, 1);
        $this->sendConsumerUpdate(2);
        $this->sendSubscribeResponse(2);
        $this->sendMetadataUpdate('s');
        $this->sendNoOffset(3);

        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first());

        self::assertTrue($consumer->isSubscriptionLost());
    }

    private function lostConsumer(): Consumer
    {
        $this->sendSubscribeResponse(1);
        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first(), creditWindowBytes: 0);
        $this->sendMetadataUpdate('s');
        $this->connection->readLoop(maxFrames: 1, timeout: 1);
        self::assertTrue($consumer->isSubscriptionLost());

        return $consumer;
    }

    private function singleActiveConsumer(int $subscriptionId, int $correlationId): Consumer
    {
        $this->sendSubscribeResponse($correlationId);

        return new Consumer(
            $this->connection,
            't' . $subscriptionId,
            $subscriptionId,
            OffsetSpec::first(),
            'group',
            singleActiveConsumer: true,
        );
    }

    /** @return int[] */
    private function offsets(Consumer $consumer): array
    {
        return array_map(static fn(Message $message): int => $message->getOffset(), $consumer->read(0.2));
    }

    private function creditsInFlight(Consumer $consumer): mixed
    {
        return (new ReflectionProperty($consumer, 'creditsInFlight'))->getValue($consumer);
    }

    /** Number of frames with this key that the client wrote since the start. */
    private function sentFrames(KeyEnum $key): int
    {
        $bytes = (string) stream_get_contents($this->server);
        $count = 0;
        for ($at = 0; $at + 6 <= strlen($bytes);) {
            /** @var array{size: int, key: int} $header */
            $header = unpack('Nsize/nkey', $bytes, $at);
            $count += $header['key'] === $key->value ? 1 : 0;
            $at += 4 + $header['size'];
        }

        return $count;
    }

    private function send(string $payload): void
    {
        fwrite($this->server, pack('N', strlen($payload)) . $payload);
    }

    private function sendSubscribeResponse(int $correlationId, int $code = self::OK): void
    {
        $this->send(pack('nnNn', KeyEnum::SUBSCRIBE_RESPONSE->value, 1, $correlationId, $code));
    }

    private function sendStreamStats(int $correlationId, int $committedOffset): void
    {
        $key = 'committed_offset';
        $this->send(
            pack('nnNnNn', KeyEnum::STREAM_STATS_RESPONSE->value, 1, $correlationId, self::OK, 1, strlen($key))
            . $key . pack('J', $committedOffset)
        );
    }

    private function sendMetadataUpdate(string $stream): void
    {
        $this->send(pack('nnnn', KeyEnum::METADATA_UPDATE->value, 1, 0x0006, strlen($stream)) . $stream);
    }

    private function sendConsumerUpdate(int $subscriptionId): void
    {
        $this->send(pack('nnNCC', KeyEnum::CONSUMER_UPDATE->value, 1, 100, $subscriptionId, 1));
    }

    private function sendNoOffset(int $correlationId): void
    {
        $this->send(pack('nnNnJ', KeyEnum::QUERY_OFFSET_RESPONSE->value, 1, $correlationId, 0x0013, 0));
    }

    private function sendChunk(int $subscriptionId, int $firstOffset): void
    {
        $data = pack('N', 4) . 'live';
        $chunk = pack('CCnNJJJNNNCx3', 0x50, 0, 1, 1, 1000, 1, $firstOffset, crc32($data), strlen($data), 0, 0);
        $this->send(pack('nnC', KeyEnum::DELIVER->value, 1, $subscriptionId) . $chunk . $data);
    }
}

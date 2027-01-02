<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\SuperStreamConsumer;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Exception\TimeoutException;
use CrazyGoat\RabbitStream\Internal\ConsumerSubscription;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * A re-subscribe whose requests get no reply (#1256) and a re-subscribe that is
 * entered again from a handler (#1282), over a real StreamConnection.
 */
class ConsumerResubscribeTimeoutTest extends TestCase
{
    private const OK = 0x0001;
    private const WAIT = 0.05;

    /** @var resource */
    private $server;

    /** @var resource */
    private $client;

    private StreamConnection $connection;

    private string $written = '';

    protected function setUp(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$this->server, $this->client] = $pair;
        stream_set_blocking($this->client, false);
        stream_set_blocking($this->server, false);

        $this->connection = new StreamConnection('127.0.0.1', 5552);
        (new ReflectionProperty($this->connection, 'stream'))->setValue($this->connection, $this->client);
        (new ReflectionProperty($this->connection, 'connected'))->setValue($this->connection, true);
    }

    protected function tearDown(): void
    {
        fclose($this->server);
    }

    public function testStreamStatsWithoutAReplyIsRetriedWithinTheReadTimeout(): void
    {
        $this->sendSubscribeResponse(1);
        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first(), creditWindowBytes: 0);
        $this->sendChunk(1, 0);
        self::assertCount(1, $consumer->read(1.0));
        $this->sendMetadataUpdate('s');
        $this->sendStreamStats(2); // the recreate probe
        $this->connection->readLoop(maxFrames: 1, timeout: 1);
        $this->setWait($consumer, 'minRequestTimeout', self::WAIT);

        $start = microtime(true);
        self::assertSame([], $consumer->read(0.2));

        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertTrue($consumer->isSubscriptionLost());
        self::assertSame(1, $this->sent(KeyEnum::SUBSCRIBE));
        self::assertGreaterThanOrEqual(2, $this->sent(KeyEnum::STREAM_STATS)); // probe and resume
    }

    public function testRequestWaitIsBoundedAndItsFloorGrows(): void
    {
        $this->sendSubscribeResponse(1);
        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first());
        $subscription = $this->subscriptionOf($consumer);
        $timeout = new ReflectionMethod($subscription, 'requestTimeout');
        $unanswered = new ReflectionProperty($subscription, 'requestTimeouts');

        self::assertSame(5.0, $timeout->invoke($subscription));
        $subscription->setReadDeadline(microtime(true));
        self::assertSame(1.0, $timeout->invoke($subscription));
        $unanswered->setValue($subscription, 1);
        self::assertSame(2.0, $timeout->invoke($subscription));
        $unanswered->setValue($subscription, 3);
        self::assertSame(8.0, $timeout->invoke($subscription)); // above the 5 s of a read
        $unanswered->setValue($subscription, 10);
        self::assertSame(30.0, $timeout->invoke($subscription));
    }

    /** @return iterable<string, array{int}> */
    public static function unsubscribeAnswers(): iterable
    {
        yield 'the broker had created the subscription' => [self::OK];
        yield 'the broker had not created it' => [ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST->value];
    }

    /** @dataProvider unsubscribeAnswers */
    public function testSubscribeWithoutAReplyIsRemovedAndSentAgain(int $unsubscribeCode): void
    {
        $consumer = $this->lostConsumer();

        self::assertFalse($consumer->resubscribeIfLost());
        self::assertTrue($consumer->isSubscriptionLost());
        self::assertSame(2 * self::WAIT, $this->subscriptionOf($consumer)->getSubscribeTimeout());

        $this->sendSubscribeResponse(2); // late, discarded
        $this->sendChunk(1, 500); // of the orphaned subscription
        $this->sendUnsubscribeResponse(3, $unsubscribeCode);
        $this->sendSubscribeResponse(4);
        $this->sendChunk(1, 0);
        $this->retryNow($consumer);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame([0], $this->offsets($consumer));
        self::assertSame(10, (new ReflectionProperty($consumer, 'creditsInFlight'))->getValue($consumer));
        self::assertSame(
            [KeyEnum::SUBSCRIBE, KeyEnum::SUBSCRIBE, KeyEnum::UNSUBSCRIBE, KeyEnum::SUBSCRIBE],
            $this->sentSubscriptionFrames()
        );
    }

    public function testUnsubscribeWithoutAReplyIsRetriedBeforeTheSubscribe(): void
    {
        $consumer = $this->lostConsumer();
        self::assertFalse($consumer->resubscribeIfLost());

        $this->retryNow($consumer);
        self::assertFalse($consumer->resubscribeIfLost());
        self::assertSame(2, $this->sent(KeyEnum::SUBSCRIBE));

        $this->sendUnsubscribeResponse(4);
        $this->sendSubscribeResponse(5);
        $this->retryNow($consumer);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame(3, $this->sent(KeyEnum::SUBSCRIBE));
    }

    /** @return iterable<string, array{Throwable}> */
    public static function handlerFailures(): iterable
    {
        yield 'any exception' => [new RuntimeException('handler')];
        yield 'timeout of a nested request' => [new TimeoutException('handler')];
        yield 'retryable code of another request' => [
            new ProtocolException('handler', responseCode: ResponseCodeEnum::STREAM_NOT_EXIST),
        ];
    }

    /** @dataProvider handlerFailures */
    public function testHandlerFailureDuringTheWaitReachesTheCallerAndTheConsumerRecovers(Throwable $failure): void
    {
        $consumer = $this->lostConsumer();
        $this->connection->registerConsumerUpdateHandler(9, static function () use ($failure): ?OffsetSpec {
            throw $failure;
        });
        $this->sendConsumerUpdate(9);

        try {
            $consumer->resubscribeIfLost();
            self::fail('The handler exception must reach the caller');
        } catch (Throwable $exception) {
            self::assertSame($failure, $exception);
        }

        $this->sendUnsubscribeResponse(3);
        $this->sendSubscribeResponse(4);

        // At once: the guard is reset and no back-off is scheduled.
        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame(1, $this->sent(KeyEnum::UNSUBSCRIBE));
    }

    public function testCloseAfterAnUnansweredSubscribeUnsubscribes(): void
    {
        $consumer = $this->lostConsumer();
        self::assertFalse($consumer->resubscribeIfLost());
        $this->sendUnsubscribeResponse(3, ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST->value);

        $consumer->close();

        self::assertSame(1, $this->sent(KeyEnum::UNSUBSCRIBE));
    }

    public function testANewSocketForgetsTheUnansweredSubscribe(): void
    {
        $consumer = $this->lostConsumer();
        self::assertFalse($consumer->resubscribeIfLost());

        $consumer->onConnectionReestablished();
        $consumer->close();

        self::assertSame(0, $this->sent(KeyEnum::UNSUBSCRIBE));
    }

    public function testNestedReadDuringTheSubscribeSendsNoSecondSubscribe(): void
    {
        $consumer = $this->lostConsumer();
        $nested = null;
        $this->connection->registerConsumerUpdateHandler(9, static function () use ($consumer, &$nested): ?OffsetSpec {
            $nested = $consumer->read(1.0);

            return null;
        });
        $this->sendConsumerUpdate(9);
        $this->sendSubscribeResponse(2);

        $start = microtime(true);
        self::assertTrue($consumer->resubscribeIfLost());

        self::assertLessThan(0.9, microtime(true) - $start);
        self::assertSame([], $nested);
        self::assertSame(2, $this->sent(KeyEnum::SUBSCRIBE)); // the first one and one re-subscribe
    }

    public function testReadOfTheConsumerDuringTheReconnectOfItsResubscribeSendsOneSubscribe(): void
    {
        $consumer = $this->lostConsumer();
        $connected = new ReflectionProperty($this->connection, 'connected');
        $this->connection->setReconnectHandler(function () use ($consumer, $connected): void {
            $connected->setValue($this->connection, true);
            $consumer->onConnectionReestablished();
            $consumer->read(0.1); // an onConfirm callback of the reconnect
        });
        $connected->setValue($this->connection, false);
        $this->sendSubscribeResponse(2);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame(2, $this->sent(KeyEnum::SUBSCRIBE));
        self::assertFalse($consumer->isSubscriptionLost());
    }

    public function testUnsubscribeWaitGrowsPastTheMaximumOfARead(): void
    {
        $consumer = $this->lostConsumer();
        $this->setWait($consumer, 'maxRequestTimeout', self::WAIT);
        self::assertFalse($consumer->resubscribeIfLost()); // no Subscribe reply
        $subscription = $this->subscriptionOf($consumer);
        $timeout = new ReflectionMethod($subscription, 'requestTimeout');
        for ($i = 0; $i < 3; $i++) {
            $this->retryNow($consumer);
            self::assertFalse($consumer->resubscribeIfLost()); // no Unsubscribe reply
        }

        self::assertSame(8 * self::WAIT, $timeout->invoke($subscription));
    }

    public function testRequestThatCannotBeWrittenIsThrownNotRetried(): void
    {
        $consumer = $this->lostConsumer();
        stream_set_blocking($this->client, false);
        while ((int) @fwrite($this->client, str_repeat("\0", 65536)) > 0) {
            // Fill the send buffer, so that the Subscribe cannot start.
        }

        $this->expectException(TimeoutException::class);
        $this->expectExceptionMessage('Write timeout');
        $consumer->resubscribeIfLost();
    }

    public function testAClosedConsumerNeverResubscribes(): void
    {
        $consumer = $this->lostConsumer();
        self::assertFalse($consumer->resubscribeIfLost()); // no Subscribe reply
        $this->sendUnsubscribeResponse(3);
        $consumer->close();
        $this->retryNow($consumer);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame([], $consumer->read(self::WAIT));
        self::assertSame(
            [KeyEnum::SUBSCRIBE, KeyEnum::SUBSCRIBE, KeyEnum::UNSUBSCRIBE],
            $this->sentSubscriptionFrames()
        );
    }

    public function testCloseForgetsTheUnansweredSubscribeAlsoWhenItsUnsubscribeFails(): void
    {
        $consumer = $this->lostConsumer();
        self::assertFalse($consumer->resubscribeIfLost());
        $this->sendUnsubscribeResponse(3, ResponseCodeEnum::INTERNAL_ERROR->value);

        try {
            $consumer->close();
            self::fail('close() reports the rejection');
        } catch (ProtocolException) {
        }

        self::assertFalse($this->subscriptionOf($consumer)->isSubscribeOutcomeUnknown());
    }

    public function testCloseByAHandlerDuringTheStreamStatsWaitSendsNoSubscribe(): void
    {
        $this->sendSubscribeResponse(1);
        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first(), creditWindowBytes: 0);
        $this->sendChunk(1, 0);
        self::assertCount(1, $consumer->read(1.0));
        $this->sendMetadataUpdate('s');
        $this->sendStreamStats(2); // the recreate probe
        $this->connection->readLoop(maxFrames: 1, timeout: 1);
        $this->closeFromAHandler($consumer);
        $this->sendStreamStats(3); // the resume offset

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame([KeyEnum::SUBSCRIBE], $this->sentSubscriptionFrames());
    }

    public function testCloseByAHandlerDuringTheUnsubscribeWaitSendsNoSubscribe(): void
    {
        $consumer = $this->lostConsumer();
        self::assertFalse($consumer->resubscribeIfLost()); // no Subscribe reply
        $this->closeFromAHandler($consumer);
        $this->sendUnsubscribeResponse(3); // of the re-subscribe
        $this->sendUnsubscribeResponse(4, ResponseCodeEnum::SUBSCRIPTION_ID_NOT_EXIST->value); // of close()
        $this->retryNow($consumer);

        self::assertTrue($consumer->resubscribeIfLost());
        self::assertSame(
            [KeyEnum::SUBSCRIBE, KeyEnum::SUBSCRIBE, KeyEnum::UNSUBSCRIBE, KeyEnum::UNSUBSCRIBE],
            $this->sentSubscriptionFrames()
        );
    }

    public function testNestedSuperStreamReadDuringAResubscribeDoesNotReadTheReply(): void
    {
        $consumer = $this->lostConsumer();
        $superStream = new SuperStreamConsumer(
            ['s'],
            ['s' => $consumer],
            fn(float $timeout): int => $this->connection->readLoop(maxFrames: 1, timeout: $timeout),
        );
        $nested = null;
        $this->connection->registerConsumerUpdateHandler(
            9,
            static function () use ($superStream, &$nested): ?OffsetSpec {
                $nested = [$superStream->read(1.0), $superStream->readOne(1.0)];

                return null;
            }
        );
        $this->sendConsumerUpdate(9);
        $this->sendSubscribeResponse(2);

        $start = microtime(true);
        self::assertTrue($consumer->resubscribeIfLost());

        self::assertLessThan(0.9, microtime(true) - $start);
        self::assertSame([[], null], $nested);
        self::assertFalse($consumer->isSubscriptionLost());
    }

    private function closeFromAHandler(Consumer $consumer): void
    {
        $this->connection->registerConsumerUpdateHandler(9, static function () use ($consumer): ?OffsetSpec {
            $consumer->close();

            return null;
        });
        $this->sendConsumerUpdate(9);
    }

    private function lostConsumer(): Consumer
    {
        $this->sendSubscribeResponse(1);
        $consumer = new Consumer($this->connection, 's', 1, OffsetSpec::first(), creditWindowBytes: 0);
        $this->sendMetadataUpdate('s');
        $this->connection->readLoop(maxFrames: 1, timeout: 1);
        $this->setWait($consumer, 'initialSubscribeTimeout', self::WAIT);
        $this->setWait($consumer, 'minRequestTimeout', self::WAIT);
        $this->setWait($consumer, 'maxRequestTimeout', 5.0);
        $subscription = $this->subscriptionOf($consumer);
        // A direct resubscribeIfLost() has no read deadline and would wait the maximum.
        $subscription->setReadDeadline(0.0);

        return $consumer;
    }

    private function subscriptionOf(Consumer $consumer): ConsumerSubscription
    {
        /** @var ConsumerSubscription */
        return (new ReflectionProperty($consumer, 'subscription'))->getValue($consumer);
    }

    private function setWait(Consumer $consumer, string $property, float $seconds): void
    {
        $subscription = $this->subscriptionOf($consumer);
        (new ReflectionProperty($subscription, $property))->setValue($subscription, $seconds);
    }

    private function retryNow(Consumer $consumer): void
    {
        $subscription = $this->subscriptionOf($consumer);
        (new ReflectionProperty($subscription, 'nextResubscribeAt'))->setValue($subscription, 0.0);
    }

    /** @return int[] */
    private function offsets(Consumer $consumer): array
    {
        return array_map(static fn(Message $message): int => $message->getOffset(), $consumer->read(0.2));
    }

    /** @return int[] Keys of every frame the client wrote since the start. */
    private function sentKeys(): array
    {
        $this->written .= (string) stream_get_contents($this->server);
        $keys = [];
        for ($at = 0; $at + 6 <= strlen($this->written);) {
            /** @var array{size: int, key: int} $header */
            $header = unpack('Nsize/nkey', $this->written, $at);
            $keys[] = $header['key'];
            $at += 4 + $header['size'];
        }

        return $keys;
    }

    private function sent(KeyEnum $key): int
    {
        return count(array_keys($this->sentKeys(), $key->value, true));
    }

    /** @return KeyEnum[] */
    private function sentSubscriptionFrames(): array
    {
        $frames = [];
        foreach ($this->sentKeys() as $key) {
            if ($key === KeyEnum::SUBSCRIBE->value || $key === KeyEnum::UNSUBSCRIBE->value) {
                $frames[] = KeyEnum::from($key);
            }
        }

        return $frames;
    }

    private function send(string $payload): void
    {
        fwrite($this->server, pack('N', strlen($payload)) . $payload);
    }

    private function sendSubscribeResponse(int $correlationId): void
    {
        $this->send(pack('nnNn', KeyEnum::SUBSCRIBE_RESPONSE->value, 1, $correlationId, self::OK));
    }

    private function sendUnsubscribeResponse(int $correlationId, int $code = self::OK): void
    {
        $this->send(pack('nnNn', KeyEnum::UNSUBSCRIBE_RESPONSE->value, 1, $correlationId, $code));
    }

    private function sendStreamStats(int $correlationId): void
    {
        $key = 'committed_offset';
        $this->send(
            pack('nnNnNn', KeyEnum::STREAM_STATS_RESPONSE->value, 1, $correlationId, self::OK, 1, strlen($key))
            . $key . pack('J', 0)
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

    private function sendChunk(int $subscriptionId, int $firstOffset): void
    {
        $data = pack('N', 4) . 'live';
        $chunk = pack('CCnNJJJNNNCx3', 0x50, 0, 1, 1, 1000, 1, $firstOffset, crc32($data), strlen($data), 0, 0);
        $this->send(pack('nnC', KeyEnum::DELIVER->value, 1, $subscriptionId) . $chunk . $data);
    }
}

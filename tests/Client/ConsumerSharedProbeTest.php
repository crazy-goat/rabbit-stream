<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Buffer\WriteBuffer;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Internal\ConsumerSubscription;
use CrazyGoat\RabbitStream\Internal\StreamPushDispatcher;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Response\MetadataUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\Serializer\PhpBinarySerializer;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\Statistic;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use stdClass;
use Throwable;

/**
 * How many StreamStats requests several consumers on one connection send when
 * the broker drops their subscriptions (#1105).
 */
class ConsumerSharedProbeTest extends TestCase
{
    private const HEALTHY = ['committed_offset' => 109, 'last_chunk_id' => 100];
    private const EMPTY = ['committed_offset' => -1, 'last_chunk_id' => -1];

    /** @var array<string, array<array-key, callable>> MetadataUpdate handlers by stream and id. */
    private array $handlers = [];
    /** @var list<string> Stream of every StreamStats request, in order. */
    private array $statsRequests = [];
    /** @var list<array<string, int>|ResponseCodeEnum> Replies; the last one repeats. */
    private array $replies = [self::HEALTHY];
    private int $lastSubscriptionId = 0;
    /** Runs once, while the first StreamStats request waits for its reply. */
    private ?Closure $duringProbe = null;

    public function testOneMetadataUpdateProbesTheStreamOnceForAllItsConsumers(): void
    {
        $consumers = $this->consumers('a', 8);

        $this->metadataUpdate('a');

        $this->assertSame(['a'], $this->statsRequests);
        foreach ($consumers as $consumer) {
            $this->assertTrue($consumer->isSubscriptionLost());
        }
    }

    public function testEveryStreamAndEveryFrameGetsItsOwnProbe(): void
    {
        $consumers = [...$this->consumers('a', 3), ...$this->consumers('b', 3)];

        $this->metadataUpdate('a');
        $this->metadataUpdate('b');
        $this->assertSame(['a', 'b'], $this->statsRequests);

        foreach ($consumers as $consumer) {
            $this->assertTrue($consumer->resubscribeIfLost());
        }
        $this->statsRequests = [];
        $this->metadataUpdate('a');

        $this->assertSame(['a'], $this->statsRequests, 'A later frame must not reuse an old verdict');
    }

    public function testEveryConsumerWithProgressGetsAProvenRecreate(): void
    {
        $this->replies = [self::EMPTY, self::HEALTHY];
        $withoutProgress = $this->consumers('a', 1, null)[0];
        $consumers = $this->consumers('a', 3);

        $this->metadataUpdate('a');
        $this->assertTrue($withoutProgress->isSubscriptionLost());
        // The stream grew past every offset before the consumers re-subscribe.
        foreach ([$withoutProgress, ...$consumers] as $consumer) {
            $this->assertTrue($consumer->resubscribeIfLost());
        }

        $this->assertSame(['a'], $this->statsRequests);
        $this->assertFalse($withoutProgress->wasStreamRecreated());
        foreach ($consumers as $consumer) {
            $this->assertTrue($consumer->wasStreamRecreated());
        }
    }

    public function testAnInconclusiveProbeIsRetriedByTheResubscribeWithBackOff(): void
    {
        $consumers = $this->consumers('a', 3);
        $this->replies = [
            ResponseCodeEnum::STREAM_NOT_AVAILABLE,
            ResponseCodeEnum::STREAM_NOT_AVAILABLE,
            ResponseCodeEnum::STREAM_NOT_AVAILABLE,
            ResponseCodeEnum::STREAM_NOT_AVAILABLE,
            self::EMPTY,
        ];

        $this->metadataUpdate('a');
        $this->assertSame(['a'], $this->statsRequests, 'An inconclusive probe is not repeated in the dispatch');

        foreach ($consumers as $consumer) {
            $this->assertFalse($consumer->resubscribeIfLost());
            $this->assertFalse($consumer->resubscribeIfLost(), 'No request before the back-off expires');
        }
        $this->assertCount(4, $this->statsRequests);

        foreach ($consumers as $consumer) {
            $this->retryNow($consumer);
            $this->assertTrue($consumer->resubscribeIfLost());
            $this->assertTrue($consumer->wasStreamRecreated());
        }
        $this->assertCount(7, $this->statsRequests);
    }

    public function testAllHandlersOfOneFrameGetTheSameObject(): void
    {
        $updates = [];
        $handler = static function (MetadataUpdateResponseV1 $update) use (&$updates): void {
            $updates[] = $update;
        };
        $this->handlers['a'] = ['one' => $handler, 'two' => $handler];

        $this->metadataUpdate('a');

        $this->assertCount(2, $updates);
        $this->assertSame($updates[0], $updates[1]);
    }

    public function testAMetadataUpdateDuringTheProbeGivesOneMoreProbeForTheOtherConsumers(): void
    {
        $this->replies = [self::EMPTY];
        $consumers = $this->consumers('a', 3);
        $this->duringProbe = fn() => $this->metadataUpdate('a');

        $this->metadataUpdate('a');

        // The first consumer's probe, then one for the two others in the nested frame.
        $this->assertSame(['a', 'a'], $this->statsRequests);
        foreach ($consumers as $consumer) {
            $this->assertTrue($consumer->resubscribeIfLost());
            $this->assertTrue($consumer->wasStreamRecreated());
        }
    }

    /** @return list<Consumer> */
    private function consumers(string $stream, int $count, ?int $lastOffset = 104): array
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('registerMetadataUpdateHandler')->willReturnCallback(
            function (string $stream, string $handlerId, callable $handler): void {
                $this->handlers[$stream][$handlerId] = $handler;
            }
        );
        $connection->method('request')->willReturnCallback(function (object $request): object {
            if (!$request instanceof StreamStatsRequestV1) {
                return new stdClass();
            }
            $this->statsRequests[] = $request->toArray()['stream'];
            if ($this->duringProbe instanceof Closure) {
                $duringProbe = $this->duringProbe;
                $this->duringProbe = null;
                $duringProbe();
            }
            $reply = count($this->replies) > 1 ? array_shift($this->replies) : $this->replies[0];
            if ($reply instanceof ResponseCodeEnum) {
                throw new ProtocolException('not now', responseCode: $reply);
            }
            return new StreamStatsResponseV1(array_map(
                static fn(string $key, int $value): Statistic => new Statistic($key, $value),
                array_keys($reply),
                array_values($reply)
            ));
        });

        $consumers = [];
        for ($i = 0; $i < $count; $i++) {
            $consumer = new Consumer($connection, $stream, ++$this->lastSubscriptionId, OffsetSpec::first());
            if ($lastOffset !== null) {
                (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, $lastOffset);
                (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
            }
            $consumers[] = $consumer;
        }

        return $consumers;
    }

    /** Sends one MetadataUpdate frame through the dispatcher of StreamConnection. */
    private function metadataUpdate(string $stream): void
    {
        $frame = (new WriteBuffer())
            ->addUInt16(KeyEnum::METADATA_UPDATE->value)
            ->addUInt16(1)
            ->addUInt16(ResponseCodeEnum::STREAM_NOT_AVAILABLE->value)
            ->addString($stream);
        $dispatcher = new StreamPushDispatcher(
            new NullLogger(),
            new PhpBinarySerializer(),
            static function (): void {
            },
            static fn(): ?Throwable => null,
        );
        $dispatcher->handleMetadataUpdate(new ReadBuffer($frame->getContents()), $this->handlers, null);
    }

    private function retryNow(Consumer $consumer): void
    {
        $subscription = (new ReflectionProperty($consumer, 'subscription'))->getValue($consumer);
        $this->assertInstanceOf(ConsumerSubscription::class, $subscription);
        (new ReflectionProperty($subscription, 'nextResubscribeAt'))->setValue($subscription, 0.0);
    }
}

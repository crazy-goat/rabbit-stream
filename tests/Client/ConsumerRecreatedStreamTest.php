<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\ConsumerUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\Statistic;
use PHPUnit\Framework\TestCase;

/**
 * How a consumer picks its resume offset after a MetadataUpdate dropped the
 * subscription (#1104): a leader election is not a recreated stream, and after a
 * restart on a recreated stream the old position is forgotten.
 */
class ConsumerRecreatedStreamTest extends TestCase
{
    /** @var list<OffsetSpec> Offsets of the Subscribe requests of consumerWithReplies(). */
    private array $subscribedOffsets = [];
    /** @var list<int> Offsets stored by the consumer of consumerWithReplies(). */
    private array $storedOffsets = [];
    /** Runs while the first re-subscribe waits for its reply. */
    private ?\Closure $duringResubscribe = null;
    private ?\Closure $consumerUpdateHandler = null;

    public function testALeaderMoveResumesAfterTheLastMessageWhenTheResubscribeIsRetried(): void
    {
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            [109, 109],
            [ResponseCodeEnum::STREAM_NOT_AVAILABLE]
        );

        $metadataHandler();
        $this->assertFalse($consumer->resubscribeIfLost());
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(1, $consumer->getResubscribeCount());
        $this->assertResumedAfterOffset104();
    }

    /** @return iterable<string, array{int}> */
    public static function lossBeforeTheFirstRead(): iterable
    {
        yield 'new stream shorter' => [3];
        yield 'new stream past the old offset' => [200];
    }

    /** @dataProvider lossBeforeTheFirstRead */
    public function testASecondLossBeforeTheFirstReadRestartsAgain(
        int $committedOffset
    ): void {
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            [-1, $committedOffset],
            []
        );
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(2, $consumer->getResubscribeCount());
        $this->assertCount(3, $this->subscribedOffsets);
        $this->assertSame(
            OffsetSpec::TYPE_FIRST,
            $this->subscribedOffsets[2]->getType(),
            'The offset of the old stream must not be used on the new one'
        );
    }

    public function testCloseDoesNotStoreTheOldOffsetOnTheNewStream(): void
    {
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            [-1],
            [],
            options: ['name' => 'app', 'autoCommit' => 1000]
        );
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $consumer->close();

        $this->assertSame([], $this->storedOffsets);
    }

    public function testCloseStillStoresTheOffsetAfterALeaderMove(): void
    {
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            [109],
            [],
            options: ['name' => 'app', 'autoCommit' => 1000]
        );
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $consumer->close();

        // 1.x stores the next offset to consume.
        $this->assertSame([105], $this->storedOffsets);
    }

    public function testADemotionDuringTheRestartDoesNotStoreTheOldOffset(): void
    {
        // The broker may push ConsumerUpdate before the SubscribeResponse.
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            [-1],
            [],
            options: ['name' => 'app', 'autoCommit' => 1000, 'singleActiveConsumer' => true]
        );
        $this->duringResubscribe = function (): void {
            $this->assertInstanceOf(\Closure::class, $this->consumerUpdateHandler);
            ($this->consumerUpdateHandler)(new ConsumerUpdateResponseV1(1, false));
        };
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertNull($this->duringResubscribe, 'The ConsumerUpdate must have been dispatched');
        $this->assertSame([], $this->storedOffsets);
    }

    public function testAShorterStreamStaysRecreatedWhenTheResubscribeIsRetried(): void
    {
        // The stream grows past offset 104 between the two attempts.
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            [4],
            [ResponseCodeEnum::STREAM_NOT_AVAILABLE]
        );
        $metadataHandler();
        $this->assertFalse($consumer->resubscribeIfLost());
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(OffsetSpec::TYPE_FIRST, $this->subscribedOffsets[2]->getType());
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function statsOfAHealthyStreamAfterAnElection(): iterable
    {
        // Measured on a 3-node RabbitMQ 4 cluster: nothing is committed in the new
        // epoch yet, but the log has the data.
        yield 'nothing committed yet' => [
            ['committed_chunk_id' => -1, 'committed_offset' => -1, 'first_chunk_id' => 0, 'last_chunk_id' => 100],
        ];
        yield 'nothing committed yet, one chunk in the log' => [
            ['committed_chunk_id' => -1, 'committed_offset' => -1, 'first_chunk_id' => 0, 'last_chunk_id' => 0],
        ];
        // A quorum that is still catching up commits the old chunks step by step.
        yield 'commit behind the log' => [
            ['committed_chunk_id' => 40, 'committed_offset' => 49, 'first_chunk_id' => 0, 'last_chunk_id' => 105],
        ];
    }

    /**
     * @dataProvider statsOfAHealthyStreamAfterAnElection
     * @param array<string, int> $unsettled
     */
    public function testResumeWaitsUntilTheElectionHasSettled(array $unsettled): void
    {
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            [$unsettled, $unsettled, 200, 200],
            [ResponseCodeEnum::STREAM_NOT_AVAILABLE]
        );
        $metadataHandler();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $before = microtime(true);
            $this->assertFalse($consumer->resubscribeIfLost());
            $this->assertCount(1, $this->subscribedOffsets, 'No Subscribe while the statistics are not settled');
            $this->assertGreaterThan($before, $this->nextResubscribeAt($consumer), 'The retry must back off');
            $this->retryNow($consumer);
        }
        $this->assertFalse($consumer->resubscribeIfLost(), 'The Subscribe is answered STREAM_NOT_AVAILABLE');
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertResumedAfterOffset104();
    }

    public function testALeaderMoveOfAFullyConsumedStreamResumesAfterTheLastMessage(): void
    {
        // The usual state at a leader move: everything was read, so
        // committed_offset is equal to the last processed offset.
        $stats = ['committed_chunk_id' => 100, 'committed_offset' => 104, 'last_chunk_id' => 100];
        [$consumer, $metadataHandler] = $this->consumerWithReplies([$stats], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertResumedAfterOffset104();
    }

    public function testReadKeepsItsTimeoutWhileTheElectionHasNotSettled(): void
    {
        $unsettled = ['committed_chunk_id' => -1, 'committed_offset' => -1, 'last_chunk_id' => 100];
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            array_fill(0, 50, $unsettled),
            []
        );
        $metadataHandler();

        $start = microtime(true);
        $this->assertSame([], $consumer->read(timeout: 0.2));

        $this->assertLessThan(1.0, microtime(true) - $start);
        $this->assertTrue($consumer->isSubscriptionLost());
        $this->assertCount(1, $this->subscribedOffsets);
    }

    public function testACommittedOffsetThatTheReplicaDoesNotReportDoesNotBlockTheResume(): void
    {
        // Rolling upgrade: a replica that follows an older leader gets only the
        // committed chunk id, and its committed_offset stays -1.
        $stats = ['committed_chunk_id' => 100, 'committed_offset' => -1, 'last_chunk_id' => 100];
        [$consumer, $metadataHandler] = $this->consumerWithReplies([$stats], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertResumedAfterOffset104();
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function statsOfARecreatedStream(): iterable
    {
        yield 'shorter, whole log committed' => [['committed_offset' => 4, 'last_chunk_id' => 3]];
        yield 'shorter, last chunk not committed yet' => [['committed_offset' => 4, 'last_chunk_id' => 5]];
        // No known broker leaves last_chunk_id out. A restart is the safe answer:
        // it can deliver messages again, but it skips none.
        yield 'shorter, no last_chunk_id' => [['committed_offset' => 4]];
        yield 'empty, no last_chunk_id' => [['committed_offset' => -1]];
    }

    /**
     * @dataProvider statsOfARecreatedStream
     * @param array<string, int> $stats
     */
    public function testTheResumeCheckStillFindsARecreatedStream(array $stats): void
    {
        [$consumer, $metadataHandler] = $this->consumerWithReplies([$stats], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(OffsetSpec::TYPE_FIRST, $this->subscribedOffsets[1]->getType());
    }

    private function assertResumedAfterOffset104(): void
    {
        $resumed = end($this->subscribedOffsets);
        $this->assertInstanceOf(OffsetSpec::class, $resumed);
        $this->assertSame(OffsetSpec::TYPE_OFFSET, $resumed->getType());
        $this->assertSame(105, $resumed->getValue());
    }

    /**
     * A consumer that last processed offset 104 (unless $processed is false).
     *
     * @param list<int|array<string, int>|null> $stats StreamStats replies, in order. An int is
     *                                         a stream whose whole log is committed up to that
     *                                         offset (-1: empty), an array gives the exact
     *                                         statistics, null gives none.
     * @param list<ResponseCodeEnum|null> $resubscribeErrors Errors of the first re-subscribes
     *                                         (null: success); the later ones succeed.
     * @param array{name?: string, autoCommit?: int, singleActiveConsumer?: bool} $options
     * @return array{Consumer, callable(): void} The consumer and its MetadataUpdate handler.
     */
    private function consumerWithReplies(
        array $stats,
        array $resubscribeErrors,
        bool $processed = true,
        array $options = []
    ): array {
        $metadataHandler = null;
        $subscribed = false;
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->method('registerConsumerUpdateHandler')
            ->willReturnCallback(function (int $id, callable $handler): void {
                $this->consumerUpdateHandler = \Closure::fromCallable($handler);
            });
        $connection->method('sendMessage')->willReturnCallback(function (object $request): void {
            if ($request instanceof StoreOffsetRequestV1) {
                $offset = $request->toArray()['offset'];
                $this->assertIsInt($offset);
                $this->storedOffsets[] = $offset;
            }
        });
        $connection->method('request')->willReturnCallback(
            function (object $request) use (&$subscribed, &$stats, &$resubscribeErrors): object {
                if ($request instanceof StreamStatsRequestV1) {
                    $this->assertNotSame([], $stats, 'Unexpected StreamStats request');
                    $reply = array_shift($stats) ?? [];
                    if (is_int($reply)) {
                        $reply = ['committed_offset' => $reply, 'last_chunk_id' => $reply];
                    }
                    $statistics = [];
                    foreach ($reply as $key => $value) {
                        $statistics[] = new Statistic($key, $value);
                    }
                    return new StreamStatsResponseV1($statistics);
                }
                if ($request instanceof QueryOffsetRequestV1) {
                    return new QueryOffsetResponseV1();
                }
                if ($request instanceof SubscribeRequestV1) {
                    $offsetSpec = (new \ReflectionProperty($request, 'offsetSpec'))->getValue($request);
                    $this->assertInstanceOf(OffsetSpec::class, $offsetSpec);
                    $this->subscribedOffsets[] = $offsetSpec;
                    if ($subscribed && $this->duringResubscribe instanceof \Closure) {
                        $callback = $this->duringResubscribe;
                        $this->duringResubscribe = null;
                        $callback();
                    }
                    $error = $subscribed ? array_shift($resubscribeErrors) : null;
                    $subscribed = true;
                    if ($error instanceof ResponseCodeEnum) {
                        throw new ProtocolException('rejected', responseCode: $error);
                    }
                }
                return new \stdClass();
            }
        );

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), ...$options);
        if ($processed) {
            $this->setProgress($consumer, 104);
        }
        $this->assertIsCallable($metadataHandler);

        return [$consumer, $metadataHandler];
    }

    private function setProgress(Consumer $consumer, int $lastOffset): void
    {
        (new \ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, $lastOffset);
        (new \ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
        (new \ReflectionProperty($consumer, 'messagesProcessed'))->setValue($consumer, 1);
    }

    /** Make the next re-subscribe attempt due now instead of after the back-off. */
    private function retryNow(Consumer $consumer): void
    {
        (new \ReflectionProperty($consumer, 'nextResubscribeAt'))->setValue($consumer, 0.0);
    }

    private function nextResubscribeAt(Consumer $consumer): float
    {
        $next = (new \ReflectionProperty($consumer, 'nextResubscribeAt'))->getValue($consumer);
        $this->assertIsFloat($next);
        return $next;
    }
}

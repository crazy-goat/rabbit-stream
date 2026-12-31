<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Internal\ConsumerSubscription;
use CrazyGoat\RabbitStream\Request\QueryOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\Request\StreamStatsRequestV1;
use CrazyGoat\RabbitStream\Request\SubscribeRequestV1;
use CrazyGoat\RabbitStream\Response\ConsumerUpdateResponseV1;
use CrazyGoat\RabbitStream\Response\QueryOffsetResponseV1;
use CrazyGoat\RabbitStream\Response\StreamStatsResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\Tests\Util\RecordingLogger;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use CrazyGoat\RabbitStream\VO\Statistic;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/**
 * How a consumer picks its resume offset after a MetadataUpdate dropped the
 * subscription (#933).
 *
 * A leader move keeps the stream's data, so the consumer resumes right after
 * the last processed message. A deleted and recreated stream starts its offsets
 * over, and a new stream that is longer than what was consumed used to pass the
 * committed-offset check: the consumer resumed at lastOffset + 1 and silently
 * skipped the first messages of the new stream. The MetadataUpdate probe (see
 * Consumer::detectStreamRecreated()) is what tells the two apart.
 */
class ConsumerRecreatedStreamTest extends TestCase
{
    /** @var list<OffsetSpec> Offsets of the Subscribe requests of consumerWithReplies(). */
    private array $subscribedOffsets = [];
    /** @var list<int> Offsets stored by the consumer of consumerWithReplies(). */
    private array $storedOffsets = [];
    /** Runs while the first re-subscribe waits for its reply. */
    private ?Closure $duringResubscribe = null;
    private ?Closure $consumerUpdateHandler = null;

    public function testResumeOffsetRestartsFromOriginalSpecWhenMetadataUpdateFindsTheStreamDeleted(): void
    {
        // The recreated stream is longer than what was consumed (committed_offset
        // 109 > lastOffset 104), so the committed_offset check alone would resume
        // at 105 and skip the first messages of the new stream.
        $this->assertResumeOffsetWithProbe(
            104,
            static function (): object {
                throw new ProtocolException('gone', responseCode: ResponseCodeEnum::STREAM_NOT_EXIST);
            },
            109,
            OffsetSpec::first()
        );
    }

    public function testResumeOffsetRestartsFromOriginalSpecWhenMetadataUpdateFindsTheRecreatedStreamEmpty(): void
    {
        // A stream this consumer has read from cannot be empty after a leader
        // move, so committed_offset -1 means it was deleted and created again.
        $this->assertResumeOffsetWithProbe(
            104,
            static fn(): object => new StreamStatsResponseV1([new Statistic('committed_offset', -1)]),
            109,
            OffsetSpec::first()
        );
    }

    public function testResumeOffsetKeepsThePositionWhenMetadataUpdateFindsTheStreamAfterALeaderMove(): void
    {
        $this->assertResumeOffsetWithProbe(
            104,
            static fn(): object => new StreamStatsResponseV1([new Statistic('committed_offset', 109)]),
            109,
            OffsetSpec::offset(105)
        );
    }

    public function testResumeOffsetFallsBackToTheCommittedOffsetWhenTheProbeIsInconclusive(): void
    {
        $this->assertResumeOffsetWithProbe(
            104,
            static fn(): object => new stdClass(),
            109,
            OffsetSpec::offset(105)
        );
    }

    public function testResumeOffsetFallsBackToTheCommittedOffsetWhenTheProbeIsRejected(): void
    {
        $this->assertResumeOffsetWithProbe(
            104,
            static function (): object {
                throw new ProtocolException('nope', responseCode: ResponseCodeEnum::ACCESS_REFUSED);
            },
            109,
            OffsetSpec::offset(105)
        );
    }

    public function testResubscribeThatFailsWithStreamNotExistRestartsFromOriginalSpecOnTheNextAttempt(): void
    {
        $metadataHandler = null;
        $subscribes = [];
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(function (object $request) use (&$subscribes): object {
                if ($request instanceof SubscribeRequestV1) {
                    $subscribes[] = $request;
                    // The first re-subscribe races the delete: the stream is gone.
                    if (count($subscribes) === 2) {
                        throw new ProtocolException('gone', responseCode: ResponseCodeEnum::STREAM_NOT_EXIST);
                    }
                    return new stdClass();
                }
                if ($request instanceof StreamStatsRequestV1) {
                    // The probe sees the stream before the delete reaches it, so the
                    // only evidence of the recreate is the STREAM_NOT_EXIST answer.
                    return new StreamStatsResponseV1([new Statistic('committed_offset', 109)]);
                }
                return new stdClass();
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, 104);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
        $this->assertIsCallable($metadataHandler);
        $metadataHandler();

        $this->assertFalse($consumer->resubscribeIfLost(), 'The re-subscribe must be retried after STREAM_NOT_EXIST');
        $subscription = (new ReflectionProperty($consumer, 'subscription'))->getValue($consumer);
        $this->assertInstanceOf(ConsumerSubscription::class, $subscription);
        (new ReflectionProperty($subscription, 'nextResubscribeAt'))->setValue($subscription, 0.0);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertCount(3, $subscribes);
        $firstAttempt = (new ReflectionProperty($subscribes[1], 'offsetSpec'))->getValue($subscribes[1]);
        $this->assertInstanceOf(OffsetSpec::class, $firstAttempt);
        $this->assertSame(OffsetSpec::TYPE_OFFSET, $firstAttempt->getType());
        $this->assertSame(105, $firstAttempt->getValue());

        $secondAttempt = (new ReflectionProperty($subscribes[2], 'offsetSpec'))->getValue($subscribes[2]);
        $this->assertInstanceOf(OffsetSpec::class, $secondAttempt);
        $this->assertSame(OffsetSpec::TYPE_FIRST, $secondAttempt->getType());
    }

    public function testASecondMetadataUpdateForAnAlreadyLostSubscriptionDoesNotProbeAgain(): void
    {
        $metadataHandler = null;
        $statsRequests = 0;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(function (object $request) use (&$statsRequests): object {
                if ($request instanceof StreamStatsRequestV1) {
                    $statsRequests++;
                    // Inconclusive: the stream is unavailable but not (yet) known gone.
                    throw new ProtocolException(
                        'unavailable',
                        responseCode: ResponseCodeEnum::STREAM_NOT_AVAILABLE
                    );
                }
                return new stdClass();
            });

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, 104);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
        $this->assertIsCallable($metadataHandler);

        // The second frame is dispatched while the subscription is already lost
        // (in production it arrives during the first probe's frame reads).
        $metadataHandler();
        $metadataHandler();

        $this->assertSame(
            1,
            $statsRequests,
            'A repeated MetadataUpdate is the same loss event and must not probe again'
        );
    }

    public function testAProvenRecreateGivesTheSignalAndOneWarning(): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies($logger, [-1], []);
        $this->assertFalse($consumer->wasStreamRecreated());

        $metadataHandler();
        $this->assertFalse($consumer->wasStreamRecreated(), 'The consumer has not restarted yet');
        $this->assertSame([], $logger->records);

        $this->assertTrue($consumer->resubscribeIfLost());
        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertSame(
            ['Consumer 1 on stream "test-stream" restarted from its initial OffsetSpec: '
                . 'the stream was deleted and recreated'],
            $logger->warningMessages()
        );
        $this->assertSame(
            [['subscriptionId' => 1, 'stream' => 'test-stream', 'lastOffset' => 104]],
            $logger->warningContexts()
        );
    }

    public function testARecreateFoundOnlyByTheCommittedOffsetGivesTheSignalAndOneWarning(): void
    {
        // The probe is inconclusive (no committed_offset); the resume check then
        // sees a stream that is shorter than what was consumed.
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies($logger, [null, 4], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertCount(1, $logger->warningMessages());
    }

    public function testALeaderMoveGivesNoSignalAndNoWarning(): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [109, 109, 109],
            [ResponseCodeEnum::STREAM_NOT_AVAILABLE]
        );

        $metadataHandler();
        $this->assertFalse($consumer->resubscribeIfLost());
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(1, $consumer->getResubscribeCount());
        $this->assertFalse($consumer->wasStreamRecreated());
        $this->assertSame([], $logger->records);
    }

    public function testARetriedResubscribeWarnsOnceAndOnlyAfterItSucceeds(): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [109, 109],
            [ResponseCodeEnum::STREAM_NOT_EXIST, ResponseCodeEnum::STREAM_NOT_EXIST]
        );

        $metadataHandler();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->assertFalse($consumer->resubscribeIfLost());
            $this->assertFalse($consumer->wasStreamRecreated(), 'The stream is deleted, not recreated yet');
            $this->assertSame([], $logger->records);
            $this->retryNow($consumer);
        }
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertCount(1, $logger->warningMessages());
    }

    public function testARecreateIsReportedWhenNoMessageWasProcessed(): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [],
            [ResponseCodeEnum::STREAM_NOT_EXIST],
            false
        );

        $metadataHandler();
        $this->assertFalse($consumer->resubscribeIfLost());
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertSame(
            [['subscriptionId' => 1, 'stream' => 'test-stream', 'lastOffset' => null]],
            $logger->warningContexts()
        );
    }

    public function testTheSignalSurvivesAReconnectAndALaterLeaderMove(): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies($logger, [-1, 109, 109, 109], []);

        // The socket drops after the recreate was proven but before the re-subscribe.
        $metadataHandler();
        $consumer->onConnectionReestablished();
        $this->assertTrue($consumer->resubscribeIfLost());
        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertCount(1, $logger->warningMessages());

        // A plain reconnect, then a leader move, after reading from the new stream.
        $this->setProgress($consumer, 5);
        $consumer->onConnectionReestablished();
        $this->assertTrue($consumer->resubscribeIfLost());
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(3, $consumer->getResubscribeCount());
        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertCount(1, $logger->warningMessages());
    }

    /** @return iterable<string, array{bool, int}> */
    public static function lossBeforeTheFirstRead(): iterable
    {
        yield 'reconnect, new stream shorter' => [true, 3];
        yield 'reconnect, new stream past the old offset' => [true, 200];
        yield 'leader move, new stream shorter' => [false, 3];
        yield 'leader move, new stream past the old offset' => [false, 200];
    }

    /** @dataProvider lossBeforeTheFirstRead */
    public function testASecondLossBeforeTheFirstReadRestartsAgainWithoutASecondWarning(
        bool $reconnect,
        int $committedOffset
    ): void {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [-1, $committedOffset, $committedOffset],
            []
        );
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $reconnect ? $consumer->onConnectionReestablished() : $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(2, $consumer->getResubscribeCount());
        $this->assertCount(3, $this->subscribedOffsets);
        $this->assertSame(
            OffsetSpec::TYPE_FIRST,
            $this->subscribedOffsets[2]->getType(),
            'The offset of the old stream must not be used on the new one'
        );
        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertCount(1, $logger->warningMessages());
    }

    /** @return iterable<string, array{bool}> */
    public static function closeAfterARecreate(): iterable
    {
        yield 'after the re-subscribe' => [true];
        yield 'before the re-subscribe' => [false];
    }

    /** @dataProvider closeAfterARecreate */
    public function testCloseDoesNotStoreTheOldOffsetOnTheNewStream(bool $resubscribe): void
    {
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            new RecordingLogger(),
            [-1],
            [],
            options: ['name' => 'app', 'autoCommit' => 1000]
        );
        $metadataHandler();
        if ($resubscribe) {
            $this->assertTrue($consumer->resubscribeIfLost());
        }

        $consumer->close();

        $this->assertSame([], $this->storedOffsets);
    }

    public function testCloseStillStoresTheOffsetAfterALeaderMove(): void
    {
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            new RecordingLogger(),
            [109, 109],
            [],
            options: ['name' => 'app', 'autoCommit' => 1000]
        );
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $consumer->close();

        $this->assertSame([104], $this->storedOffsets);
    }

    public function testADemotionDuringTheRestartDoesNotStoreTheOldOffset(): void
    {
        // The broker sends the ConsumerUpdate of the new subscription after the
        // SubscribeResponse (handle_subscription/5). The test dispatches it inside the
        // request, the earliest possible point: the old position is already forgotten there.
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            new RecordingLogger(),
            [-1],
            [],
            options: ['name' => 'app', 'autoCommit' => 1000, 'singleActiveConsumer' => true]
        );
        $this->duringResubscribe = function (): void {
            $this->assertInstanceOf(Closure::class, $this->consumerUpdateHandler);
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
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [null, 4, 200],
            [ResponseCodeEnum::STREAM_NOT_AVAILABLE]
        );
        $metadataHandler();
        $this->assertFalse($consumer->resubscribeIfLost());
        $this->assertSame([], $logger->records);
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(OffsetSpec::TYPE_FIRST, $this->subscribedOffsets[2]->getType());
        $this->assertSame(
            [['subscriptionId' => 1, 'stream' => 'test-stream', 'lastOffset' => 104]],
            $logger->warningContexts()
        );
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
    public function testALeaderElectionIsNotARecreateForTheProbe(array $unsettled): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies($logger, [$unsettled, 109], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertResumedAfterOffset104($consumer, $logger);
    }

    /**
     * @dataProvider statsOfAHealthyStreamAfterAnElection
     * @param array<string, int> $unsettled
     */
    public function testResumeWaitsUntilTheElectionHasSettled(array $unsettled): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [109, $unsettled, $unsettled, 200, 200],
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

        $this->assertResumedAfterOffset104($consumer, $logger);
    }

    public function testALeaderMoveOfAFullyConsumedStreamResumesAfterTheLastMessage(): void
    {
        // The usual state at a leader move: everything was read, so
        // committed_offset is equal to the last processed offset.
        $stats = ['committed_chunk_id' => 100, 'committed_offset' => 104, 'last_chunk_id' => 100];
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies($logger, [$stats, $stats], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertResumedAfterOffset104($consumer, $logger);
    }

    public function testReadKeepsItsTimeoutWhileTheElectionHasNotSettled(): void
    {
        $unsettled = ['committed_chunk_id' => -1, 'committed_offset' => -1, 'last_chunk_id' => 100];
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            new RecordingLogger(),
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
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies($logger, [$stats, $stats], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertResumedAfterOffset104($consumer, $logger);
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
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies($logger, [null, $stats], []);

        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(OffsetSpec::TYPE_FIRST, $this->subscribedOffsets[1]->getType());
        $this->assertTrue($consumer->wasStreamRecreated());
        $this->assertCount(1, $logger->warningMessages());
    }

    public function testASecondRecreateBeforeTheFirstReadDoesNotReportTheOffsetOfTheFirst(): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [-1],
            [null, ResponseCodeEnum::STREAM_NOT_EXIST]
        );
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $metadataHandler();
        $this->assertFalse($consumer->resubscribeIfLost());
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame([104, null], array_column($logger->warningContexts(), 'lastOffset'));
    }

    private function assertResumedAfterOffset104(Consumer $consumer, RecordingLogger $logger): void
    {
        $resumed = end($this->subscribedOffsets);
        $this->assertInstanceOf(OffsetSpec::class, $resumed);
        $this->assertSame(OffsetSpec::TYPE_OFFSET, $resumed->getType());
        $this->assertSame(105, $resumed->getValue());
        $this->assertFalse($consumer->wasStreamRecreated());
        $this->assertSame([], $logger->records);
    }

    public function testAConsumerThatReadNothingStaysSilentOnALeaderMoveAndAReconnect(): void
    {
        $logger = new RecordingLogger();
        [$consumer, $metadataHandler] = $this->consumerWithReplies(
            $logger,
            [],
            [ResponseCodeEnum::STREAM_NOT_AVAILABLE],
            false
        );

        $metadataHandler();
        $this->assertFalse($consumer->resubscribeIfLost());
        $this->retryNow($consumer);
        $this->assertTrue($consumer->resubscribeIfLost());
        $consumer->onConnectionReestablished();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertSame(2, $consumer->getResubscribeCount());
        $this->assertFalse($consumer->wasStreamRecreated());
        $this->assertSame([], $logger->records);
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
        RecordingLogger $logger,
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
                $this->consumerUpdateHandler = Closure::fromCallable($handler);
            });
        $connection->method('isConnected')->willReturn(true);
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
                    $offsetSpec = (new ReflectionProperty($request, 'offsetSpec'))->getValue($request);
                    $this->assertInstanceOf(OffsetSpec::class, $offsetSpec);
                    $this->subscribedOffsets[] = $offsetSpec;
                    if ($subscribed && $this->duringResubscribe instanceof Closure) {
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
                return new stdClass();
            }
        );

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first(), ...$options, logger: $logger);
        if ($processed) {
            $this->setProgress($consumer, 104);
        }
        $this->assertIsCallable($metadataHandler);

        return [$consumer, $metadataHandler];
    }

    private function setProgress(Consumer $consumer, int $lastOffset): void
    {
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, $lastOffset);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);
        (new ReflectionProperty($consumer, 'messagesProcessed'))->setValue($consumer, 1);
    }

    /** Make the next re-subscribe attempt due now instead of after the back-off. */
    private function retryNow(Consumer $consumer): void
    {
        $subscription = $this->subscriptionOf($consumer);
        (new ReflectionProperty($subscription, 'nextResubscribeAt'))->setValue($subscription, 0.0);
    }

    private function nextResubscribeAt(Consumer $consumer): float
    {
        return $this->subscriptionOf($consumer)->getNextResubscribeAt();
    }

    private function subscriptionOf(Consumer $consumer): ConsumerSubscription
    {
        $subscription = (new ReflectionProperty($consumer, 'subscription'))->getValue($consumer);
        $this->assertInstanceOf(ConsumerSubscription::class, $subscription);
        return $subscription;
    }

    /**
     * Drive a lost subscription whose MetadataUpdate probe returns $probeReply
     * and assert the OffsetSpec of the re-subscribe.
     *
     * @param callable(): object $probeReply Reply (or exception) of the StreamStats
     *                                      probe that runs while the subscription is lost.
     */
    private function assertResumeOffsetWithProbe(
        int $lastOffset,
        callable $probeReply,
        int $committedOffset,
        OffsetSpec $expected
    ): void {
        $metadataHandler = null;
        $subscribes = [];
        $probeAnswered = false;
        $connection = $this->createMock(StreamConnection::class);
        $connection->expects($this->any())->method('registerSubscriber');
        $connection->expects($this->any())
            ->method('registerMetadataUpdateHandler')
            ->willReturnCallback(
                function (string $stream, string $handlerId, callable $handler) use (&$metadataHandler): void {
                    $metadataHandler = $handler;
                }
            );
        $connection->expects($this->any())->method('sendMessage');
        $connection->expects($this->any())->method('request')
            ->willReturnCallback(
                function (object $request) use (
                    &$subscribes,
                    &$probeAnswered,
                    $probeReply,
                    $committedOffset
                ): object {
                    if ($request instanceof SubscribeRequestV1) {
                        $subscribes[] = $request;
                        return new stdClass();
                    }
                    if ($request instanceof StreamStatsRequestV1) {
                        if (!$probeAnswered) {
                            $probeAnswered = true;
                            return $probeReply();
                        }
                        return new StreamStatsResponseV1([new Statistic('committed_offset', $committedOffset)]);
                    }
                    return new stdClass();
                }
            );

        $consumer = new Consumer($connection, 'test-stream', 1, OffsetSpec::first());
        (new ReflectionProperty($consumer, 'lastOffset'))->setValue($consumer, $lastOffset);
        (new ReflectionProperty($consumer, 'hasProcessedMessage'))->setValue($consumer, true);

        $this->assertIsCallable($metadataHandler);
        $metadataHandler();
        $this->assertTrue($consumer->resubscribeIfLost());

        $this->assertCount(2, $subscribes);
        $resumedSpec = (new ReflectionProperty($subscribes[1], 'offsetSpec'))->getValue($subscribes[1]);
        $this->assertInstanceOf(OffsetSpec::class, $resumedSpec);
        $this->assertSame($expected->getType(), $resumedSpec->getType());
        $this->assertSame($expected->getValue(), $resumedSpec->getValue());
    }
}

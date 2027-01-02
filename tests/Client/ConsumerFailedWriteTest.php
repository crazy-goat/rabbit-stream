<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\SuperStreamConsumer;
use CrazyGoat\RabbitStream\Exception\ConnectionException;
use CrazyGoat\RabbitStream\Request\CreditRequestV1;
use CrazyGoat\RabbitStream\Request\StoreOffsetRequestV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/** A credit or auto-commit write that fails after messages were taken from the buffer (#1298). */
class ConsumerFailedWriteTest extends TestCase
{
    /** @var class-string|null Requests of this class cannot be written. */
    private ?string $failing = null;

    /** @var list<object> */
    private array $sent = [];

    /** @var array<string, Consumer> */
    private array $consumers = [];

    private SuperStreamConsumer $superStream;

    protected function setUp(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('readMessage')->willReturn(new stdClass());
        $connection->method('sendMessage')->willReturnCallback(function (object $request): void {
            if ($this->failing !== null && $request instanceof $this->failing) {
                throw new ConnectionException('Write failed');
            }
            $this->sent[] = $request;
        });

        foreach (['p0', 'p1', 'p2'] as $id => $stream) {
            $this->consumers[$stream] = new Consumer(
                $connection,
                $stream,
                $id,
                OffsetSpec::first(),
                name: 'app',
                autoCommit: 1,
            );
        }
        $this->sent = [];
        $this->superStream = new SuperStreamConsumer(
            ['p0', 'p1', 'p2'],
            $this->consumers,
            Closure::fromCallable(static fn(float $timeout): int => 0),
        );
    }

    /** @return array<string, array{class-string}> */
    public static function writes(): array
    {
        return ['credit' => [CreditRequestV1::class], 'auto-commit' => [StoreOffsetRequestV1::class]];
    }

    /** @param class-string $write */
    #[DataProvider('writes')]
    public function testReadReturnsTheMessagesAndTheNextCallThrows(string $write): void
    {
        $consumer = $this->consumers['p0'];
        $this->buffer('p0', 5, 6);
        $this->failing = $write;

        $this->assertSame([5, 6], $this->offsets($consumer->read(0)));
        $this->assertWriteFails(static fn(): array => $consumer->read(0));

        $this->buffer('p0', 7);
        $this->assertSame([7], $this->offsets($consumer->read(0)));
    }

    /** @param class-string $write */
    #[DataProvider('writes')]
    public function testDrainReturnsTheMessagesAndTheNextCallThrows(string $write): void
    {
        $consumer = $this->consumers['p0'];
        $this->buffer('p0', 5, 6);
        $this->failing = $write;

        $this->assertSame([5, 6], $this->offsets($consumer->drain()));
        $this->buffer('p0', 7);
        $this->assertWriteFails(static fn(): array => $consumer->drain());
        $this->assertSame([7], $this->offsets($consumer->drain()));
    }

    /** @param class-string $write */
    #[DataProvider('writes')]
    public function testReadOneReturnsEveryMessage(string $write): void
    {
        $consumer = $this->consumers['p0'];
        $this->buffer('p0', 5, 6);
        $this->failing = $write;

        $this->assertSame([5], $this->offsets(array_filter([$consumer->readOne(0)])));
        $this->assertWriteFails(static fn(): mixed => $consumer->readOne(0));
        $this->assertSame([6], $this->offsets(array_filter([$consumer->readOne(0)])));
        $this->assertWriteFails(static fn(): mixed => $consumer->readOne(0));
    }

    public function testFailedWritesAreSentAgain(): void
    {
        $consumer = $this->consumers['p0'];
        $this->buffer('p0', 5);
        $this->failing = StoreOffsetRequestV1::class;
        $consumer->read(0);
        $this->assertWriteFails(static fn(): array => $consumer->read(0));

        $this->failing = null;
        $this->sent = [];
        $this->buffer('p0', 6);
        $this->assertSame([6], $this->offsets($consumer->read(0)));
        $this->assertSame([], $consumer->read(0));

        $stores = array_filter($this->sent, static fn(object $r): bool => $r instanceof StoreOffsetRequestV1);
        $this->assertCount(1, $stores);
    }

    /** @param class-string $write */
    #[DataProvider('writes')]
    public function testSuperStreamReadReturnsTheMessagesOfEveryPartition(string $write): void
    {
        $this->buffer('p0', 10);
        $this->buffer('p1', 20, 21);
        $this->buffer('p2', 30);
        $this->failing = $write;

        $this->assertSame([10, 20, 21, 30], $this->offsets($this->superStream->read(0)));
        // The writes of all partitions failed, and one report is enough.
        $this->assertWriteFails(fn(): array => $this->superStream->read(0));
        $this->buffer('p1', 22);
        $this->assertSame([22], $this->offsets($this->superStream->read(0)));
    }

    public function testSuperStreamReadKeepsMessagesWhenAnEmptyPartitionFails(): void
    {
        $this->buffer('p0', 10);
        $this->withholdCredit('p1');
        $this->buffer('p2', 30);
        $this->set('p0', 'pendingCredits', 0);
        $this->set('p2', 'pendingCredits', 0);
        $this->failing = CreditRequestV1::class;

        $this->assertSame([10, 30], $this->offsets($this->superStream->read(0)));
        $this->assertWriteFails(fn(): array => $this->superStream->read(0));
        // Without any message, the failure is thrown at once.
        $this->assertWriteFails(fn(): array => $this->superStream->read(0));
    }

    /** @param class-string $write */
    #[DataProvider('writes')]
    public function testSuperStreamReadOneReturnsEveryMessage(string $write): void
    {
        $this->buffer('p0', 10);
        $this->buffer('p1', 20);
        $this->failing = $write;

        $this->assertSame(10, $this->superStream->readOne(0)?->getOffset());
        $this->assertWriteFails(fn(): ?Message => $this->superStream->readOne(0));
        $this->assertSame(20, $this->superStream->readOne(0)?->getOffset());
        $this->assertWriteFails(fn(): ?Message => $this->superStream->readOne(0));
        $this->assertNull($this->superStream->readOne(0));
    }

    /** Buffer messages, with a credit withheld as after a full buffer. */
    private function buffer(string $partition, int ...$offsets): void
    {
        $this->set($partition, 'buffer', array_map(
            static fn(int $offset): Message => Message::fromRawEntry($offset, 1000, "\x00\x53\x75\xa0\x00", $partition),
            array_values($offsets),
        ));
        $this->set($partition, 'bufferHead', 0);
        $this->set($partition, 'unreadCount', count($offsets));
        $this->withholdCredit($partition);
    }

    private function withholdCredit(string $partition): void
    {
        $this->set($partition, 'pendingCredits', 1);
        $this->set($partition, 'creditsInFlight', 0);
    }

    private function set(string $partition, string $property, mixed $value): void
    {
        (new ReflectionProperty(Consumer::class, $property))->setValue($this->consumers[$partition], $value);
    }

    /**
     * @param Message[] $messages
     * @return list<int>
     */
    private function offsets(array $messages): array
    {
        return array_map(static fn(Message $message): int => $message->getOffset(), array_values($messages));
    }

    /** @param Closure(): mixed $read */
    private function assertWriteFails(Closure $read): void
    {
        try {
            $read();
        } catch (ConnectionException $e) {
            $this->assertSame('Write failed', $e->getMessage());
            return;
        }
        $this->fail('Expected the failed write to be reported');
    }
}

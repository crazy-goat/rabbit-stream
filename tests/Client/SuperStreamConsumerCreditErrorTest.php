<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Client;

use Closure;
use CrazyGoat\RabbitStream\Client\Consumer;
use CrazyGoat\RabbitStream\Client\Message;
use CrazyGoat\RabbitStream\Client\SuperStreamConsumer;
use CrazyGoat\RabbitStream\Enum\ResponseCodeEnum;
use CrazyGoat\RabbitStream\Exception\ProtocolException;
use CrazyGoat\RabbitStream\Response\CreditResponseV1;
use CrazyGoat\RabbitStream\StreamConnection;
use CrazyGoat\RabbitStream\VO\OffsetSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/** A rejected credit grant of one partition (#1273). */
class SuperStreamConsumerCreditErrorTest extends TestCase
{
    /** @var array<int, callable> */
    private array $creditErrorHandlers = [];

    /** @var array<string, callable> */
    private array $metadataHandlers = [];

    /** @var list<float> */
    private array $waits = [];

    /** @var array<string, Consumer> */
    private array $consumers = [];

    private SuperStreamConsumer $superStream;

    protected function setUp(): void
    {
        $connection = $this->createMock(StreamConnection::class);
        $connection->method('readMessage')->willReturn(new stdClass());
        $connection->method('registerCreditErrorHandler')->willReturnCallback(
            function (int $id, callable $handler): void {
                $this->creditErrorHandlers[$id] = $handler;
            }
        );
        $connection->method('registerMetadataUpdateHandler')->willReturnCallback(
            function (string $stream, string $key, callable $handler): void {
                $this->metadataHandlers[$stream] = $handler;
            }
        );

        $this->consumers = [
            'p0' => new Consumer($connection, 'p0', 0, OffsetSpec::first()),
            'p1' => new Consumer($connection, 'p1', 1, OffsetSpec::first()),
        ];
        // Nothing arrives from the socket.
        $readLoop = function (float $timeout): int {
            $this->waits[] = $timeout;
            return 0;
        };
        $this->superStream = new SuperStreamConsumer(['p0', 'p1'], $this->consumers, Closure::fromCallable($readLoop));
    }

    /** @return array<string, array{string}> */
    public static function readMethods(): array
    {
        return ['read()' => ['read'], 'readOne()' => ['readOne']];
    }

    #[DataProvider('readMethods')]
    public function testMessagesOfTheOtherPartitionComeBeforeTheError(string $method): void
    {
        $this->buffer('p1', 10, 11);
        $this->rejectCredit('p0');

        if ($method === 'read') {
            $this->assertSame(['p1:10', 'p1:11'], $this->read());
        } else {
            // p0 has the first turn and nothing buffered.
            $this->assertCreditError($method);
            $this->assertSame(['p1:10'], $this->readOne());
        }
        $this->assertCreditError($method);
        $this->assertSame([], $this->waits);
    }

    #[DataProvider('readMethods')]
    public function testBufferedMessageOfTheFailingPartitionComesBeforeTheError(string $method): void
    {
        $this->buffer('p0', 5);
        $this->rejectCredit('p0');

        $this->assertSame(['p0:5'], $method === 'read' ? $this->read() : $this->readOne());
        $this->assertCreditError($method);
    }

    public function testErrorStaysAndTheOtherPartitionGetsTheTimeoutAfterAThrow(): void
    {
        $this->rejectCredit('p0');

        $this->assertCreditError('read');
        $this->assertSame([], $this->waits, 'A due error must not wait for the timeout');
        $this->assertCreditError('read');
        $this->assertCount(1, $this->waits, 'The call after a throw waits for the other partitions');
    }

    public function testBusyPartitionAlternatesWithTheErrorInRead(): void
    {
        $this->rejectCredit('p0');

        for ($offset = 0; $offset < 3; $offset++) {
            $this->buffer('p1', $offset);
            $this->assertSame(['p1:' . $offset], $this->read());
            $this->buffer('p1', 100 + $offset);
            $this->assertCreditError('read');
            $this->assertSame(['p1:' . (100 + $offset)], $this->read());
            $this->assertCreditError('read');
            $this->waits = [];
        }
    }

    public function testBusyPartitionNeitherStarvesNorHidesTheErrorInReadOne(): void
    {
        $this->buffer('p0', 1);
        $this->buffer('p1', 10, 11, 12, 13);
        $this->rejectCredit('p0');

        $this->assertSame(['p0:1'], $this->readOne());
        $this->assertSame(['p1:10'], $this->readOne());
        $this->assertCreditError('readOne');
        $this->assertSame(['p1:11'], $this->readOne());
        $this->assertCreditError('readOne');
        $this->assertSame(['p1:12'], $this->readOne());
        $this->assertCreditError('readOne');
        $this->assertSame(['p1:13'], $this->readOne());
    }

    /** @return array<string, array{string, string}> */
    public static function resets(): array
    {
        $cases = [];
        foreach (['read', 'readOne'] as $method) {
            foreach (['MetadataUpdate', 'reconnect'] as $reset) {
                $cases["{$method}() after {$reset}"] = [$method, $reset];
            }
        }
        return $cases;
    }

    #[DataProvider('resets')]
    public function testResetOfTheSubscriptionClearsTheError(string $method, string $reset): void
    {
        $this->rejectCredit('p0');
        $this->assertCreditError($method);

        if ($reset === 'reconnect') {
            $this->consumers['p0']->onConnectionReestablished();
        } else {
            ($this->metadataHandlers['p0'])();
        }

        $this->assertSame([], $method === 'read' ? $this->read() : $this->readOne());
    }

    private function rejectCredit(string $partition): void
    {
        ($this->creditErrorHandlers[(int) substr($partition, 1)])(
            CreditResponseV1::fromArray(['responseCode' => 0x11, 'subscriptionId' => (int) substr($partition, 1)])
        );
    }

    private function buffer(string $partition, int ...$offsets): void
    {
        $consumer = $this->consumers[$partition];
        $messages = array_map(
            static fn(int $offset): Message => Message::fromRawEntry($offset, 1000, "\x00\x53\x75\xa0\x00", $partition),
            array_values($offsets)
        );
        (new ReflectionProperty($consumer, 'buffer'))->setValue($consumer, $messages);
        (new ReflectionProperty($consumer, 'bufferHead'))->setValue($consumer, 0);
        (new ReflectionProperty($consumer, 'unreadCount'))->setValue($consumer, count($messages));
    }

    /** @return list<string> */
    private function read(): array
    {
        return array_values(array_map($this->label(...), $this->superStream->read(5.0)));
    }

    /** @return list<string> */
    private function readOne(): array
    {
        $message = $this->superStream->readOne(5.0);
        return $message instanceof Message ? [$this->label($message)] : [];
    }

    private function label(Message $message): string
    {
        return $message->getStream() . ':' . $message->getOffset();
    }

    private function assertCreditError(string $method): void
    {
        try {
            $this->superStream->{$method}(5.0);
            self::fail("{$method}() must throw the credit error");
        } catch (ProtocolException $exception) {
            $this->assertStringContainsString('Partition "p0"', $exception->getMessage());
            $this->assertSame(ResponseCodeEnum::PRECONDITION_FAILED, $exception->getResponseCode());
            $this->assertInstanceOf(ProtocolException::class, $exception->getPrevious());
        }
    }
}

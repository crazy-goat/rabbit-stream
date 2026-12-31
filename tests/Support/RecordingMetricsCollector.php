<?php

declare(strict_types=1);

namespace CrazyGoat\RabbitStream\Tests\Support;

use Closure;
use CrazyGoat\RabbitStream\Contract\MetricsCollectorInterface;
use RuntimeException;

/**
 * Records every metrics hook call; can be told to throw after recording (#1156).
 */
final class RecordingMetricsCollector implements MetricsCollectorInterface
{
    /** @var list<string> */
    public array $events = [];

    /** @var (Closure(string): void)|null Runs inside the hook, to call back into the client. */
    public ?Closure $onEvent = null;

    public function __construct(private readonly bool $throwing = false)
    {
    }

    public function messagePublished(int $publishingId): void
    {
        $this->record("published {$publishingId}");
    }

    public function messageConfirmed(int $publishingId): void
    {
        $this->record("confirmed {$publishingId}");
    }

    public function publishFailed(int $publishingId, int $errorCode, string $errorMessage): void
    {
        $this->record(sprintf('failed %d 0x%x %s', $publishingId, $errorCode, $errorMessage));
    }

    public function messageDelivered(int $offset): void
    {
        $this->record("delivered {$offset}");
    }

    public function connectionLost(string $reason): void
    {
        $this->record("lost {$reason}");
    }

    public function connectionReconnected(): void
    {
        $this->record('reconnected');
    }

    private function record(string $event): void
    {
        $this->events[] = $event;
        if ($this->onEvent instanceof Closure) {
            ($this->onEvent)($event);
        }
        if ($this->throwing) {
            throw new RuntimeException('collector boom');
        }
    }
}

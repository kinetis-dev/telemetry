<?php

declare(strict_types=1);

namespace Kinetis\Telemetry\Tests\Fixtures;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Revolt\EventLoop;

/**
 * Holds each export suspended on the event loop for $seconds before
 * accepting the batch — the shape of an OTLP export awaiting its HTTP
 * response through the Fiber-suspending client.
 */
final class SuspendingSpanExporter implements SpanExporterInterface
{
    /** @var list<SpanDataInterface> */
    public array $spans = [];

    public function __construct(private readonly float $seconds) {}

    #[\Override]
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($this->seconds, static fn () => $suspension->resume());
        $suspension->suspend();

        foreach ($batch as $span) {
            $this->spans[] = $span;
        }

        return new CompletedFuture(true);
    }

    #[\Override]
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    #[\Override]
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }
}

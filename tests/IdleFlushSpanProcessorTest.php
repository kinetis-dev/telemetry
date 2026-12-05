<?php

declare(strict_types=1);

namespace Kinetis\Telemetry\Tests;

use Kinetis\Telemetry\IdleFlushSpanProcessor;
use Kinetis\Telemetry\Tests\Fixtures\SuspendingSpanExporter;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\FiberBoundContextStorageExecutionAwareBC;
use OpenTelemetry\SDK\Common\Time\ClockFactory;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

/**
 * Starts each test with no event-loop callbacks, on the production
 * Fiber-bound context storage, and fails on any warning OpenTelemetry
 * raises — a flush from a callback Fiber that reads an uninitialized
 * context warns rather than throws.
 */
final class IdleFlushSpanProcessorTest extends TestCase
{
    /** @var list<string> */
    private array $warnings = [];

    #[\Override]
    protected function setUp(): void
    {
        self::cancelAllCallbacks();
        Context::setStorage(new FiberBoundContextStorageExecutionAwareBC());
        $this->warnings = [];

        set_error_handler(function (int $severity, string $message): bool {
            $this->warnings[] = $message;

            return true;
        }, E_WARNING | E_USER_WARNING);
    }

    #[\Override]
    protected function tearDown(): void
    {
        restore_error_handler();
        self::cancelAllCallbacks();

        self::assertSame([], $this->warnings);
    }

    public function test_a_lone_span_is_exported_once_the_delay_passes_while_the_loop_runs(): void
    {
        $exporter = new InMemoryExporter();
        $provider = self::provider($exporter, 0.05);

        $provider->getTracer('test')->spanBuilder('idle')->startSpan()->end();
        self::assertCount(0, $exporter->getSpans());

        self::runLoopFor(0.2);

        self::assertCount(1, $exporter->getSpans());
    }

    public function test_the_pending_timer_does_not_keep_the_loop_alive(): void
    {
        $exporter = new InMemoryExporter();
        $provider = self::provider($exporter, 1.0);

        $provider->getTracer('test')->spanBuilder('idle')->startSpan()->end();

        $started = hrtime(true);
        EventLoop::run();
        $elapsed = (hrtime(true) - $started) / 1e9;

        self::assertLessThan(0.5, $elapsed);
        self::assertCount(0, $exporter->getSpans());
    }

    public function test_one_timer_is_pending_however_many_spans_end(): void
    {
        $exporter = new InMemoryExporter();
        $tracer = self::provider($exporter, 0.05)->getTracer('test');
        $baseline = count(EventLoop::getIdentifiers());

        $tracer->spanBuilder('a')->startSpan()->end();
        $tracer->spanBuilder('b')->startSpan()->end();
        $tracer->spanBuilder('c')->startSpan()->end();
        self::assertCount($baseline + 1, EventLoop::getIdentifiers());

        self::runLoopFor(0.2);
        self::assertCount($baseline, EventLoop::getIdentifiers());
        self::assertCount(3, $exporter->getSpans());

        $tracer->spanBuilder('d')->startSpan()->end();
        self::assertCount($baseline + 1, EventLoop::getIdentifiers());
    }

    public function test_shutdown_cancels_the_pending_timer_and_flushes(): void
    {
        $exporter = new InMemoryExporter();
        $provider = self::provider($exporter, 1.0);
        $baseline = count(EventLoop::getIdentifiers());

        $provider->getTracer('test')->spanBuilder('pending')->startSpan()->end();

        self::assertTrue($provider->shutdown());
        self::assertCount($baseline, EventLoop::getIdentifiers());
        self::assertCount(1, $exporter->getSpans());
    }

    /**
     * The timer's export is still suspended when the flush is asked for,
     * and a second span is queued behind it. The SDK processor alone
     * answers false while its export runs, and nothing would export the
     * second span afterwards.
     */
    #[TestWith(['shutdown'])]
    #[TestWith(['forceFlush'])]
    public function test_a_flush_waits_for_the_export_the_timer_started(string $method): void
    {
        $exporter = new SuspendingSpanExporter(0.1);
        $provider = self::provider($exporter, 0.02);
        $tracer = $provider->getTracer('test');

        $tracer->spanBuilder('first')->startSpan()->end();
        self::runLoopFor(0.05);
        $tracer->spanBuilder('second')->startSpan()->end();
        self::assertCount(0, $exporter->spans);

        self::assertTrue($provider->{$method}());
        self::assertSame(['first', 'second'], array_map(static fn ($span) => $span->getName(), $exporter->spans));
    }

    private static function provider(SpanExporterInterface $exporter, float $delaySeconds): TracerProvider
    {
        $delayMillis = (int) ($delaySeconds * 1000);

        return new TracerProvider(new IdleFlushSpanProcessor(
            new BatchSpanProcessor($exporter, ClockFactory::getDefault(), scheduledDelayMillis: $delayMillis),
            $delaySeconds,
        ));
    }

    private static function cancelAllCallbacks(): void
    {
        foreach (EventLoop::getIdentifiers() as $id) {
            EventLoop::cancel($id);
        }
    }

    /**
     * Runs the loop from {main} for $seconds, as a worker waiting for its
     * next job does, without waiting for the loop to empty.
     */
    private static function runLoopFor(float $seconds): void
    {
        $suspension = EventLoop::getSuspension();
        EventLoop::delay($seconds, static fn () => $suspension->resume());
        $suspension->suspend();
    }
}

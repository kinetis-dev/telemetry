<?php

declare(strict_types=1);

namespace Kinetis\Telemetry;

use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Throwable;

/**
 * Flushes the SDK's batch span processor one schedule delay after a
 * span is queued, even when no later span ends to trigger it.
 *
 * The SDK processor has no timer of its own: it exports only when a span
 * ends past the delay, when the batch fills, or on flush. This arms one
 * unreferenced Revolt timer per pending batch, so a worker whose loop
 * keeps running while it waits for work — `queue:work`, `schedule:work`
 * — exports finished spans within the delay instead of at the next
 * span or at exit. Unreferenced, the timer never keeps the loop alive
 * and never delays the process from ending. The callback holds only this
 * processor.
 *
 * The flush the timer starts runs on a Revolt callback Fiber and
 * suspends there for the export. `forceFlush()` and `shutdown()` wait
 * for that export before delegating: the SDK processor reports an
 * export already running as a failed flush, and nothing drives the loop
 * after the shutdown function returns, so without the wait the
 * in-flight batch and everything queued behind it would be lost.
 *
 * @internal built by {@see TracerFactory} only where the loop runs while
 *     the process is idle
 */
final class IdleFlushSpanProcessor implements SpanProcessorInterface
{
    use LogsMessagesTrait;

    private ?string $timerId = null;

    /**
     * Timer flushes still on the stack. A timer armed while an export
     * runs fires into that export: the SDK processor queues its flush
     * request behind the running one and returns at once, so only the
     * outermost flush finishing means the processor is idle.
     */
    private int $timerFlushes = 0;

    private bool $closed = false;

    /** @var list<Suspension<null>> */
    private array $waiters = [];

    public function __construct(
        private readonly SpanProcessorInterface $inner,
        private readonly float $delaySeconds,
    ) {}

    #[\Override]
    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
    {
        $this->inner->onStart($span, $parentContext);
    }

    #[\Override]
    public function onEnd(ReadableSpanInterface $span): void
    {
        $this->inner->onEnd($span);

        if ($this->timerId === null && !$this->closed && $span->getContext()->isSampled()) {
            $this->timerId = EventLoop::unreference(EventLoop::delay($this->delaySeconds, $this->flushFromTimer(...)));
        }
    }

    #[\Override]
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        $this->awaitTimerFlush();

        return $this->inner->forceFlush($cancellation);
    }

    #[\Override]
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        $this->closed = true;

        if ($this->timerId !== null) {
            EventLoop::cancel($this->timerId);
            $this->timerId = null;
        }

        $this->awaitTimerFlush();

        return $this->inner->shutdown($cancellation);
    }

    private function flushFromTimer(): void
    {
        $this->timerId = null;
        $this->timerFlushes++;
        // A callback Fiber carries no OpenTelemetry context, and the SDK
        // reads the current one when it records a flush request.
        $scope = Context::getRoot()->activate();

        try {
            $this->inner->forceFlush();
        } catch (Throwable $e) {
            self::logError('Unhandled idle flush error', ['exception' => $e]);
        } finally {
            $scope->detach();
            $this->timerFlushes--;
        }

        if ($this->timerFlushes > 0) {
            return;
        }

        $waiters = $this->waiters;
        $this->waiters = [];

        foreach ($waiters as $waiter) {
            $waiter->resume();
        }
    }

    private function awaitTimerFlush(): void
    {
        if ($this->timerFlushes === 0) {
            return;
        }

        $suspension = EventLoop::getSuspension();
        $this->waiters[] = $suspension;
        $suspension->suspend();
    }
}

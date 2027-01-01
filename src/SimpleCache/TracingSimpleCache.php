<?php

declare(strict_types=1);

namespace Kinetis\Telemetry\SimpleCache;

use DateInterval;
use Kinetis\Telemetry\FingerprintDomain;
use Kinetis\Telemetry\Redaction;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * A span per cache operation, wrapping any PSR-16 `CacheInterface`,
 * `kinetis/cache-redis`'s `RedisSimpleCache` included. The application
 * that binds the decorator built the inner cache, so it registers that
 * cache's disposal too; the decorator disposes nothing:
 *
 *     $redis = RedisSimpleCache::fromConfig($config)
 *         ?? throw new RuntimeException('No Redis cache connection is configured.');
 *     $app->onDispose($redis->dispose(...));
 *
 *     $app->instance(CacheInterface::class, new TracingSimpleCache(
 *         $redis,
 *         $app->get(TracerProviderInterface::class),
 *     ));
 *
 * Neither keys nor values travel. A cache key is built from whatever
 * identifies the thing being cached, which is routinely a user id, a
 * tenant, a session id, or a password-reset token; the key is the
 * sensitive part as often as the value is. A span carries a fingerprint
 * of the operation's key list instead, so every span touching the same
 * keys still groups together, plus the batch size for the multi-key
 * methods; see {@see Redaction} for the policy behind that.
 *
 * Spans are not activated: they read their own Fiber's current context
 * (the request span, or the task span inside a `concurrently()` task)
 * as parent and end immediately, so concurrent cache calls never
 * interleave that Fiber's scope stack.
 */
final class TracingSimpleCache implements CacheInterface
{
    private readonly TracerInterface $tracer;

    public function __construct(
        private readonly CacheInterface $inner,
        TracerProviderInterface $tracerProvider,
    ) {
        $this->tracer = $tracerProvider->getTracer('kinetis');
    }

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->traced('get', [$key], fn (): mixed => $this->inner->get($key, $default));
    }

    #[\Override]
    public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool
    {
        return $this->traced('set', [$key], fn (): bool => $this->inner->set($key, $value, $ttl));
    }

    #[\Override]
    public function delete(string $key): bool
    {
        return $this->traced('delete', [$key], fn (): bool => $this->inner->delete($key));
    }

    #[\Override]
    public function clear(): bool
    {
        return $this->traced('clear', [], fn (): bool => $this->inner->clear());
    }

    /**
     * $keys is materialized once, into $keyList, and it's $keyList,
     * never the original $keys, that's both recorded on the span and
     * delegated to $inner: a Generator or any other non-rewindable
     * Iterator is exhausted the moment `iterator_to_array()` reads it,
     * so passing the original $keys through to $inner afterward would
     * hand it nothing left to yield.
     *
     * @param iterable<string> $keys
     */
    #[\Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keyList = array_values(is_array($keys) ? $keys : iterator_to_array($keys, false));

        return $this->traced('getMultiple', $keyList, fn (): iterable => $this->inner->getMultiple($keyList, $default), batch: true);
    }

    /**
     * $values is materialized once, into $valueMap, preserving its own
     * keys (the cache keys PSR-16's `setMultiple()` reads from
     * `$values`' own iteration keys, not its values); $valueMap is
     * what's delegated to $inner, for the identical exhausted-iterable
     * reason `getMultiple()`'s own docblock explains.
     *
     * @param iterable<mixed, mixed> $values
     */
    #[\Override]
    public function setMultiple(iterable $values, DateInterval|int|null $ttl = null): bool
    {
        $valueMap = is_array($values) ? $values : iterator_to_array($values);
        // PHP keeps a numeric-string key such as "42" as an int.
        $keyList = array_map(static fn (int|string $key): string => (string) $key, array_keys($valueMap));

        return $this->traced('setMultiple', $keyList, fn (): bool => $this->inner->setMultiple($valueMap, $ttl), batch: true);
    }

    /**
     * @param iterable<string> $keys
     */
    #[\Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $keyList = array_values(is_array($keys) ? $keys : iterator_to_array($keys, false));

        return $this->traced('deleteMultiple', $keyList, fn (): bool => $this->inner->deleteMultiple($keyList), batch: true);
    }

    #[\Override]
    public function has(string $key): bool
    {
        return $this->traced('has', [$key], fn (): bool => $this->inner->has($key));
    }

    /**
     * $batch marks the three multi-key methods, which carry their key
     * count as OTel's own `db.operation.batch.size`; a single-key
     * method's count is its name, and `clear()` has no key list to
     * fingerprint at all.
     *
     * @template T
     * @param non-empty-string $operation
     * @param list<string> $keys
     * @param callable(): T $run
     * @return T
     */
    private function traced(string $operation, array $keys, callable $run, bool $batch = false): mixed
    {
        $builder = $this->tracer->spanBuilder($operation)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('db.system.name', 'redis')
            ->setAttribute('db.operation.name', $operation);

        if ($keys !== []) {
            $builder->setAttribute(
                'kinetis.cache.key_fingerprint',
                Redaction::fingerprint(FingerprintDomain::CacheKeys, ...$keys),
            );
        }

        if ($batch) {
            $builder->setAttribute('db.operation.batch.size', count($keys));
        }

        $span = $builder->startSpan();

        try {
            return $run();
        } catch (Throwable $e) {
            Redaction::recordFailure($span, $e);

            throw $e;
        } finally {
            $span->end();
        }
    }
}

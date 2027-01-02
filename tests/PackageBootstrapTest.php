<?php

declare(strict_types=1);

namespace Kinetis\Telemetry\Tests;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Instrumentation\NullTelemetry;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Telemetry\Instrumentation\OtelTelemetry;
use Kinetis\Telemetry\PackageBootstrap;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

final class PackageBootstrapTest extends TestCase
{
    private string $errorLog;

    private string|false $previousErrorLog;

    #[\Override]
    protected function setUp(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'telemetry-boot-');
        $this->previousErrorLog = ini_set('error_log', $this->errorLog);
    }

    #[\Override]
    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->previousErrorLog);
        unlink($this->errorLog);
    }

    public function test_boot_without_an_endpoint_logs_that_tracing_is_disabled(): void
    {
        new PackageBootstrap()->register(new AppScope(), new Config([]));

        self::assertSame(
            ['[info] Kinetis telemetry: tracing disabled because OTEL_EXPORTER_OTLP_ENDPOINT is unset or empty.'],
            $this->loggedLines(),
        );
    }

    public function test_the_status_line_is_off_when_the_key_is_false(): void
    {
        new PackageBootstrap()->register(new AppScope(), new Config(['TELEMETRY_BOOT_STATUS_LINE' => 'false']));

        self::assertSame([], $this->loggedLines());
    }

    public function test_boot_with_an_endpoint_logs_the_destination_service_and_sampler(): void
    {
        new PackageBootstrap()->register(new AppScope(), new Config([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector.test:4318',
            'OTEL_SERVICE_NAME' => 'orders-api',
            'OTEL_TRACES_SAMPLER' => 'parentbased_traceidratio',
            'OTEL_TRACES_SAMPLER_ARG' => '0.25',
        ]));
        Telemetry::global()->swap(new NullTelemetry());

        self::assertSame(
            ['[info] Kinetis telemetry: tracing enabled, exporting to http://collector.test:4318 as service '
                . '"orders-api" with sampler ParentBased+TraceIdRatioBased{0.250000}.'],
            $this->loggedLines(),
        );
    }

    public function test_the_boot_line_carries_no_credential_path_or_query(): void
    {
        new PackageBootstrap()->register(new AppScope(), new Config([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://otel-user:endpoint-pass@ingest.example.com/otlp-tenant?token=query-secret',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'authorization=Bearer header-secret,x-api-key=key-secret',
        ]));
        Telemetry::global()->swap(new NullTelemetry());

        $logged = implode("\n", $this->loggedLines());

        self::assertStringContainsString('exporting to https://ingest.example.com as service', $logged);

        foreach (['otel-user', 'endpoint-pass', 'otlp-tenant', 'token', 'query-secret', 'Bearer', 'header-secret', 'key-secret'] as $secret) {
            self::assertStringNotContainsString($secret, $logged);
        }
    }

    public function test_without_an_endpoint_a_noop_provider_is_bound(): void
    {
        $app = new AppScope();

        new PackageBootstrap()->register($app, new Config([]));
        $app->boot();

        self::assertInstanceOf(NoopTracerProvider::class, $app->get(TracerProviderInterface::class));
    }

    public function test_with_an_endpoint_a_real_exporting_provider_is_bound(): void
    {
        $app = new AppScope();

        new PackageBootstrap()->register($app, new Config([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector.test:4318',
        ]));
        $app->boot();

        self::assertInstanceOf(TracerProvider::class, $app->get(TracerProviderInterface::class));
    }

    public function test_with_an_endpoint_the_global_holder_gets_the_otel_backend(): void
    {
        Telemetry::global()->swap(new NullTelemetry());
        $app = new AppScope();

        new PackageBootstrap()->register($app, new Config([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://collector.test:4318',
        ]));

        $backend = new \ReflectionProperty(Telemetry::class, 'backend')->getValue(Telemetry::global());
        self::assertInstanceOf(OtelTelemetry::class, $backend);
        Telemetry::global()->swap(new NullTelemetry());
    }

    public function test_without_an_endpoint_the_global_holder_keeps_its_backend(): void
    {
        Telemetry::global()->swap(new NullTelemetry());

        new PackageBootstrap()->register(new AppScope(), new Config([]));

        $backend = new \ReflectionProperty(Telemetry::class, 'backend')->getValue(Telemetry::global());
        self::assertInstanceOf(NullTelemetry::class, $backend);
    }

    public function test_the_binding_reaches_a_request_scope(): void
    {
        $app = new AppScope();
        new PackageBootstrap()->register($app, new Config([]));
        $app->boot();

        $provider = $app->createRequestScope()->get(TracerProviderInterface::class);

        self::assertSame($app->get(TracerProviderInterface::class), $provider);
    }

    /**
     * @return list<string> each logged message, without error_log()'s own
     *     timestamp prefix
     */
    private function loggedLines(): array
    {
        $lines = file($this->errorLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return array_map(
            static fn (string $line): string => (string) preg_replace('/^\[[^\]]+\] (?=\[info\])/', '', $line),
            $lines === false ? [] : $lines,
        );
    }
}

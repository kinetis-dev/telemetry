<?php

declare(strict_types=1);

namespace Kinetis\Telemetry;

use Kinetis\Config\Config;
use Kinetis\Container\AppScope;
use Kinetis\Container\PackageBootstrapInterface;
use Kinetis\Instrumentation\Telemetry;
use Kinetis\Telemetry\Instrumentation\OtelTelemetry;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\TracerProviderInterface;

/**
 * Registers `TracerProviderInterface` on the application container:
 * the one binding every tracing decorator here resolves. With no
 * `OTEL_EXPORTER_OTLP_ENDPOINT` configured, a no-op provider is bound
 * instead, so those decorators cost near nothing rather than failing to
 * resolve. A process that boots once (a console command or a
 * persistent HTTP worker) logs one line saying which of the two it got,
 * unless `TELEMETRY_BOOT_STATUS_LINE` is false.
 */
final readonly class PackageBootstrap implements PackageBootstrapInterface
{
    #[\Override]
    public function register(AppScope $app, Config $config): void
    {
        $provider = TracerFactory::fromConfig($config);

        // Once per process: the CLI and FrankenPHP worker mode boot once,
        // while PHP-FPM re-runs this for every request. No PSR-3 logger is
        // settled before the application's own bootstrap, so the line
        // goes where the framework's other boot reports go, in the shape
        // of its default ErrorLogLogger. TELEMETRY_BOOT_STATUS_LINE=false
        // turns it off; it is not otherwise suppressed, because the
        // "disabled" line is how a missing endpoint shows up.
        if ((PHP_SAPI === 'cli' || PHP_SAPI === 'frankenphp') && $config->bool('TELEMETRY_BOOT_STATUS_LINE', true)) {
            error_log('[info] ' . TracerFactory::statusLine($config));
        }

        if ($provider === null) {
            $app->instance(TracerProviderInterface::class, new NoopTracerProvider());

            return;
        }

        $app->instance(TracerProviderInterface::class, $provider);
        // The framework's instrumentation hooks all fire through this
        // process-wide holder; swapping the backend here is what turns
        // them into spans everywhere at once: entry points, drivers,
        // and the queue worker included, regardless of what was
        // constructed before this bootstrap ran.
        Telemetry::global()->swap(new OtelTelemetry($provider));
        register_shutdown_function($provider->shutdown(...));
    }
}

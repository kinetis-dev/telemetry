<?php

declare(strict_types=1);

namespace Kinetis\Telemetry;

use InvalidArgumentException;
use Kinetis\Config\Config;
use Kinetis\RevoltHttpClient\AmpHttpClientFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Configuration\Parser\MapParser;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Common\Time\ClockFactory;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\Sampler\TraceIdRatioBasedSampler;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Builds the OTLP-exporting tracer provider from configuration.
 *
 * Each export request goes over kinetis/revolt-http-client's
 * Fiber-suspending transport under a finite budget, so a collector that
 * accepts a request and never answers it cannot hold the exporting
 * request open indefinitely. Spans batch in memory and export when the
 * batch fills, when a span ends past the schedule delay, or on shutdown:
 * `register_shutdown_function` runs at request end under boot-and-die
 * runtimes and at worker exit under a persistent one, so both shapes
 * flush without configuration. Where the event loop keeps running while
 * the process waits for work, {@see IdleFlushSpanProcessor} also flushes
 * a batch once the delay has passed with no further span ending.
 */
final class TracerFactory
{
    /**
     * The export budget. On the Amp client this bounds the TCP connect
     * and TLS handshake (`timeout`) and, separately, the transfer
     * (`max_duration`), so a stalled collector can cost up to twice it
     * rather than one strict total. It is not configurable: a full or
     * overdue batch exports inline inside the `end()` call that
     * triggers it, and this is the bounded cost that request pays.
     */
    private const float EXPORT_TIMEOUT_SECONDS = 10.0;

    private const string DEFAULT_SERVICE_NAME = 'kinetis';

    /**
     * Null when `OTEL_EXPORTER_OTLP_ENDPOINT` isn't set; telemetry is
     * opt-in per environment, not merely per install.
     */
    public static function fromConfig(Config $config): ?TracerProvider
    {
        $endpoint = $config->string('OTEL_EXPORTER_OTLP_ENDPOINT', '');

        if ($endpoint === '') {
            return null;
        }

        $psr17 = new Psr17Factory();
        // A batch and its headers go only to the configured endpoint: a
        // collector redirect is never followed. One export is one wire
        // attempt: a timed-out POST may already have been stored by the
        // collector, so replaying it is never safe, and the SDK logs the
        // failure and drops the batch instead.
        $transport = new PsrTransportFactory(
            new Psr18Client(AmpHttpClientFactory::create([
                'max_redirects' => 0,
                'timeout' => self::EXPORT_TIMEOUT_SECONDS,
                'max_duration' => self::EXPORT_TIMEOUT_SECONDS,
            ])),
            $psr17,
            $psr17,
        )->create(
            rtrim($endpoint, '/') . '/v1/traces',
            ContentTypes::PROTOBUF,
            self::headersFromConfig($config),
            timeout: self::EXPORT_TIMEOUT_SECONDS,
            maxRetries: 0,
        );

        $resource = ResourceInfoFactory::defaultResource()->merge(ResourceInfo::create(Attributes::create([
            'service.name' => $config->string('OTEL_SERVICE_NAME', self::DEFAULT_SERVICE_NAME),
        ])));

        $processor = new BatchSpanProcessor(new SpanExporter($transport), ClockFactory::getDefault());

        return new TracerProvider(
            self::loopRunsWhileIdle()
                ? new IdleFlushSpanProcessor($processor, BatchSpanProcessor::DEFAULT_SCHEDULE_DELAY / 1000)
                : $processor,
            self::samplerFromConfig($config),
            resource: $resource,
        );
    }

    /**
     * Whether this process's event loop runs while it waits for work: a
     * process on the CLI SAPI that is not a RoadRunner or Lambda worker.
     * That is a console process (`queue:work` and `schedule:work` wait
     * through Revolt timers and Fiber-suspending clients) or an amphp
     * server process, which waits for connections on the loop. An HTTP
     * worker that blocks outside the loop between requests (FrankenPHP in
     * `frankenphp_handle_request()`, RoadRunner on its pipe, Lambda on
     * the Runtime API) and PHP-FPM, which runs the loop only inside a
     * request, answer false: there an idle timer could fire only during a
     * request, and could leave its export suspended when the request
     * returns. The RoadRunner and Lambda signals are the ones
     * `RuntimeDetector` reads.
     */
    private static function loopRunsWhileIdle(): bool
    {
        return PHP_SAPI === 'cli'
            && in_array(getenv('RR_MODE'), [false, ''], true)
            && in_array(getenv('AWS_LAMBDA_RUNTIME_API'), [false, ''], true);
    }

    /**
     * One line stating whether tracing is on, so an unset or misspelled
     * endpoint reads as "disabled" rather than as silence. The endpoint
     * is reduced to its scheme, host and port by
     * {@see Redaction::urlAttributes()}: userinfo, path and query stay
     * out, and so does every `OTEL_EXPORTER_OTLP_HEADERS` value. The
     * sampler is the SDK's own description of the one configured.
     */
    public static function statusLine(Config $config): string
    {
        $endpoint = $config->string('OTEL_EXPORTER_OTLP_ENDPOINT', '');

        if ($endpoint === '') {
            return 'Kinetis telemetry: tracing disabled because OTEL_EXPORTER_OTLP_ENDPOINT is unset or empty.';
        }

        $destination = Redaction::urlAttributes($endpoint);
        $host = $destination['server.address'] ?? null;
        $port = isset($destination['server.port']) ? ':' . $destination['server.port'] : '';
        $origin = $host === null
            ? 'an endpoint with no host'
            : ($destination['url.scheme'] ?? '?') . '://' . $host . $port;

        return sprintf(
            'Kinetis telemetry: tracing enabled, exporting to %s as service "%s" with sampler %s.',
            $origin,
            $config->string('OTEL_SERVICE_NAME', self::DEFAULT_SERVICE_NAME),
            self::samplerFromConfig($config)->getDescription(),
        );
    }

    /**
     * `OTEL_EXPORTER_OTLP_HEADERS`, the standard `key=value,key2=value2`
     * format, what a hosted backend's auth rides on (an API-key header
     * for Honeycomb, Grafana Cloud, or any authenticated collector).
     *
     * @return array<string, string>
     */
    public static function headersFromConfig(Config $config): array
    {
        /** @var array<string, string> */
        return MapParser::parse($config->string('OTEL_EXPORTER_OTLP_HEADERS', ''));
    }

    /**
     * `OTEL_TRACES_SAMPLER` (+ `OTEL_TRACES_SAMPLER_ARG` for the ratio
     * samplers), the standard names. Unset keeps the spec's own default,
     * `parentbased_always_on`: every span sampled, which is also what
     * this provider did before sampling was configurable. An
     * unrecognized name throws naming the valid set, never a silent
     * fallback to a sampler that wasn't asked for.
     */
    public static function samplerFromConfig(Config $config): SamplerInterface
    {
        $name = $config->string('OTEL_TRACES_SAMPLER', 'parentbased_always_on');

        return match ($name) {
            'always_on' => new AlwaysOnSampler(),
            'always_off' => new AlwaysOffSampler(),
            'traceidratio' => new TraceIdRatioBasedSampler(self::ratioArg($config)),
            'parentbased_always_on' => new ParentBased(new AlwaysOnSampler()),
            'parentbased_always_off' => new ParentBased(new AlwaysOffSampler()),
            'parentbased_traceidratio' => new ParentBased(new TraceIdRatioBasedSampler(self::ratioArg($config))),
            default => throw new InvalidArgumentException(
                "Unknown OTEL_TRACES_SAMPLER \"{$name}\"; valid values: always_on, always_off, traceidratio, "
                . 'parentbased_always_on, parentbased_always_off, parentbased_traceidratio.',
            ),
        };
    }

    private static function ratioArg(Config $config): float
    {
        $ratio = $config->float('OTEL_TRACES_SAMPLER_ARG', 1.0);

        if ($ratio < 0.0 || $ratio > 1.0) {
            throw new InvalidArgumentException(
                "OTEL_TRACES_SAMPLER_ARG must be between 0 and 1, got {$ratio}.",
            );
        }

        return $ratio;
    }
}

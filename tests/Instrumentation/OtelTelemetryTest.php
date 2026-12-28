<?php

declare(strict_types=1);

namespace Kinetis\Telemetry\Tests\Instrumentation;

use Kinetis\Telemetry\FingerprintDomain;
use Kinetis\Telemetry\Instrumentation\OtelTelemetry;
use Kinetis\Telemetry\Redaction;
use Kinetis\Telemetry\Tests\TracingTestCase;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use RuntimeException;

final class OtelTelemetryTest extends TracingTestCase
{
    private OtelTelemetry $telemetry;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->telemetry = new OtelTelemetry($this->tracerProvider);
    }

    public function test_a_phase_becomes_a_span_with_the_reported_timestamps(): void
    {
        $this->telemetry->phase('bootstrap.discovery', 100.0, 100.25);

        $span = $this->span();
        self::assertSame('bootstrap.discovery', $span->getName());
        self::assertSame(100_000_000_000, $span->getStartEpochNanos());
        self::assertSame(100_250_000_000, $span->getEndEpochNanos());
    }

    public function test_a_request_becomes_a_server_span_with_the_method_and_status(): void
    {
        $token = $this->telemetry->requestStarted(new ServerRequest('GET', 'https://app.test/orders/42'));
        $this->telemetry->requestEnded($token, new Response(200));

        $span = $this->span();
        self::assertSame('GET', $span->getName());
        self::assertSame(SpanKind::KIND_SERVER, $span->getKind());
        self::assertSame('GET', $span->getAttributes()->get('http.request.method'));
        self::assertSame(200, $span->getAttributes()->get('http.response.status_code'));
        self::assertIsInt($span->getAttributes()->get('php.memory.usage'));
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function test_a_failure_escaping_the_request_is_recorded_on_its_span(): void
    {
        $token = $this->telemetry->requestStarted(new ServerRequest('GET', 'https://app.test/'));
        $this->telemetry->requestEnded($token, new RuntimeException('pipeline exploded'));

        $span = $this->span();
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(RuntimeException::class, $span->getStatus()->getDescription());
        self::assertNull($span->getAttributes()->get('http.response.status_code'));
        self::assertIsInt($span->getAttributes()->get('php.memory.usage'));
    }

    public function test_a_query_span_is_named_by_keyword_and_marks_the_server_start(): void
    {
        $token = $this->telemetry->queryDispatched('mysql', 'SELECT * FROM orders');
        $this->telemetry->queryServerStarted($token);
        $this->telemetry->queryReaped($token, null);

        $span = $this->span();
        self::assertSame('SELECT', $span->getName());
        self::assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        self::assertSame('mysql', $span->getAttributes()->get('db.system.name'));
        self::assertSame('SELECT', $span->getAttributes()->get('db.operation.name'));
        self::assertSame(
            Redaction::fingerprint(FingerprintDomain::SqlStatement, 'SELECT * FROM orders'),
            $span->getAttributes()->get('kinetis.db.query_fingerprint'),
        );
        self::assertCount(1, $span->getEvents());
        self::assertSame('server.started', $span->getEvents()[0]->getName());
    }

    public function test_a_failed_query_marks_the_span_as_an_error(): void
    {
        $token = $this->telemetry->queryDispatched('postgresql', 'SELECT 1');
        $this->telemetry->queryReaped($token, new RuntimeException('no such table'));

        self::assertSame(StatusCode::STATUS_ERROR, $this->span()->getStatus()->getCode());
    }

    public function test_an_activated_hook_parents_spans_started_inside_it(): void
    {
        $controller = $this->telemetry->controllerInvoked('App\\OrderController', 'show');
        $query = $this->telemetry->queryDispatched('mysql', 'SELECT 1');
        $this->telemetry->queryReaped($query, null);
        $this->telemetry->controllerReturned($controller, null);

        [$querySpan, $controllerSpan] = $this->spans();
        self::assertSame('OrderController::show', $controllerSpan->getName());
        self::assertSame($controllerSpan->getSpanId(), $querySpan->getParentSpanId());
    }

    public function test_a_query_span_never_becomes_the_parent_of_a_concurrent_sibling(): void
    {
        $first = $this->telemetry->queryDispatched('mysql', 'SELECT 1');
        $second = $this->telemetry->queryDispatched('mysql', 'SELECT 2');
        $this->telemetry->queryReaped($first, null);
        $this->telemetry->queryReaped($second, null);

        [$a, $b] = $this->spans();
        self::assertNotSame($a->getSpanId(), $b->getParentSpanId());
    }

    public function test_a_transaction_span_records_its_outcome(): void
    {
        $token = $this->telemetry->transactionStarted('mysql');
        $this->telemetry->transactionEnded($token, 'rollback');

        $span = $this->span();
        self::assertSame('transaction', $span->getName());
        self::assertSame('rollback', $span->getAttributes()->get('db.transaction.outcome'));
    }

    public function test_a_job_span_carries_queue_class_attempt_and_outcome(): void
    {
        $token = $this->telemetry->jobStarted('App\\SendEmail', 'emails', 2);
        $this->telemetry->jobFinished($token, 'release', new RuntimeException('smtp down'));

        $span = $this->span();
        self::assertSame('emails process', $span->getName());
        self::assertSame(SpanKind::KIND_CONSUMER, $span->getKind());
        self::assertSame('emails', $span->getAttributes()->get('messaging.destination.name'));
        self::assertSame('App\\SendEmail', $span->getAttributes()->get('kinetis.job.class'));
        self::assertSame(2, $span->getAttributes()->get('kinetis.job.attempt'));
        self::assertSame('release', $span->getAttributes()->get('kinetis.job.outcome'));
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
    }

    public function test_middleware_and_route_match_hooks_produce_named_spans(): void
    {
        $middleware = $this->telemetry->middlewareEntered('Kinetis\\Http\\Middleware\\ExceptionHandlerMiddleware');
        $match = $this->telemetry->routeMatchStarted('GET', '/orders/7');
        $this->telemetry->routeMatchEnded($match, '/orders/{id}');
        $this->telemetry->middlewareExited($middleware, null);

        [$matchSpan, $middlewareSpan] = $this->spans();
        self::assertSame('route.match', $matchSpan->getName());
        self::assertSame('/orders/{id}', $matchSpan->getAttributes()->get('http.route'));
        self::assertSame('middleware ExceptionHandlerMiddleware', $middlewareSpan->getName());
        self::assertSame($middlewareSpan->getSpanId(), $matchSpan->getParentSpanId());
    }

    public function test_an_ended_call_with_a_foreign_token_is_ignored(): void
    {
        $this->telemetry->queryReaped(null, null);
        $this->telemetry->middlewareExited('not-a-token', null);

        self::assertSame([], $this->spans());
    }

    public function test_push_metadata_carries_a_traceparent_for_the_producer_span(): void
    {
        $token = $this->telemetry->jobPushStarted('App\\SendEmail', 'emails');
        $metadata = $this->telemetry->jobPushMetadata($token);
        $this->telemetry->jobPushEnded($token, null);

        self::assertArrayHasKey('traceparent', $metadata);
        $producer = $this->span();
        self::assertSame('emails publish', $producer->getName());
        self::assertSame(SpanKind::KIND_PRODUCER, $producer->getKind());
        self::assertSame('emails', $producer->getAttributes()->get('messaging.destination.name'));
        self::assertSame('App\\SendEmail', $producer->getAttributes()->get('kinetis.job.class'));
        self::assertStringContainsString($producer->getTraceId(), $metadata['traceparent']);
        self::assertStringContainsString($producer->getSpanId(), $metadata['traceparent']);
    }

    public function test_push_metadata_for_a_foreign_token_is_empty(): void
    {
        self::assertSame([], $this->telemetry->jobPushMetadata(null));
    }

    public function test_a_failing_push_marks_the_producer_span_as_an_error(): void
    {
        $token = $this->telemetry->jobPushStarted('App\\SendEmail', 'emails');
        $this->telemetry->jobPushEnded($token, new RuntimeException('redis unreachable'));

        self::assertSame(StatusCode::STATUS_ERROR, $this->span()->getStatus()->getCode());
    }

    public function test_a_consumer_span_with_metadata_joins_the_producers_trace(): void
    {
        $pushToken = $this->telemetry->jobPushStarted('App\\SendEmail', 'emails');
        $metadata = $this->telemetry->jobPushMetadata($pushToken);
        $this->telemetry->jobPushEnded($pushToken, null);

        // The worker side, normally another process entirely: only the
        // string metadata crosses the boundary.
        $jobToken = $this->telemetry->jobStarted('App\\SendEmail', 'emails', 1, $metadata);
        $this->telemetry->jobFinished($jobToken, 'ack', null);

        [$producer, $consumer] = $this->spans();
        self::assertSame($producer->getTraceId(), $consumer->getTraceId());
        self::assertSame($producer->getSpanId(), $consumer->getParentSpanId());
    }

    public function test_a_consumer_span_without_metadata_roots_its_own_trace(): void
    {
        $jobToken = $this->telemetry->jobStarted('App\\SendEmail', 'emails', 1);
        $this->telemetry->jobFinished($jobToken, 'ack', null);

        self::assertSame('0000000000000000', $this->span()->getParentSpanId());
    }

    public function test_an_inference_is_one_client_span_with_the_gen_ai_attributes_and_nothing_else(): void
    {
        $request = $this->telemetry->requestStarted(new ServerRequest('POST', 'https://app.test/ask'));
        $token = $this->telemetry->inferenceStarted('openai', 'gpt-4o-mini');
        $this->telemetry->inferenceEnded($token, 12, 7, null);
        $this->telemetry->requestEnded($request, new Response(200));

        [$inference, $server] = $this->spans();
        self::assertSame('chat gpt-4o-mini', $inference->getName());
        self::assertSame(SpanKind::KIND_CLIENT, $inference->getKind());
        self::assertSame($server->getSpanId(), $inference->getParentSpanId());
        self::assertSame([
            'gen_ai.operation.name' => 'chat',
            'gen_ai.provider.name' => 'openai',
            'gen_ai.request.model' => 'gpt-4o-mini',
            'gen_ai.usage.input_tokens' => 12,
            'gen_ai.usage.output_tokens' => 7,
        ], $inference->getAttributes()->toArray());
        self::assertSame([], $inference->getEvents());
        self::assertSame(StatusCode::STATUS_UNSET, $inference->getStatus()->getCode());
    }

    public function test_an_inference_without_reported_usage_carries_no_token_counts(): void
    {
        $this->telemetry->inferenceEnded($this->telemetry->inferenceStarted('anthropic', 'claude'), null, null, null);

        $attributes = $this->span()->getAttributes();
        self::assertFalse($attributes->has('gen_ai.usage.input_tokens'));
        self::assertFalse($attributes->has('gen_ai.usage.output_tokens'));
    }

    public function test_an_inference_is_never_the_parent_of_what_starts_while_it_runs(): void
    {
        $token = $this->telemetry->inferenceStarted('openai', 'gpt-4o-mini');
        $this->telemetry->toolCallEnded($this->telemetry->toolCallStarted('find_orders'), null);
        $this->telemetry->inferenceEnded($token, null, null, null);

        [$tool, $inference] = $this->spans();
        self::assertNotSame($inference->getSpanId(), $tool->getParentSpanId());
    }

    public function test_a_failed_inference_marks_its_span_as_an_error_without_the_message(): void
    {
        $token = $this->telemetry->inferenceStarted('openai', 'gpt-4o-mini');
        $this->telemetry->inferenceEnded($token, null, null, new RuntimeException('the prompt leaked here'));

        $span = $this->span();
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(RuntimeException::class, $span->getStatus()->getDescription());
        self::assertStringNotContainsString('the prompt leaked here', json_encode([
            $span->getAttributes()->toArray(),
            array_map(static fn ($event): array => [$event->getName(), $event->getAttributes()->toArray()], $span->getEvents()),
            $span->getStatus()->getDescription(),
        ], JSON_THROW_ON_ERROR));
    }

    public function test_task_hooks_nest_under_the_batch_token_they_are_handed(): void
    {
        $batch = $this->telemetry->taskBatchStarted(2);
        $task = $this->telemetry->taskStarted(0, $batch);
        $this->telemetry->taskEnded($task, null);
        $this->telemetry->taskBatchEnded($batch);

        [$taskSpan, $batchSpan] = $this->spans();
        self::assertSame('concurrently', $batchSpan->getName());
        self::assertSame($batchSpan->getSpanId(), $taskSpan->getParentSpanId());
    }

    public function test_a_task_handed_no_usable_batch_token_roots_its_own_trace(): void
    {
        $this->telemetry->taskEnded($this->telemetry->taskStarted(0, null), null);

        self::assertSame('0000000000000000', $this->span()->getParentSpanId());
    }
}

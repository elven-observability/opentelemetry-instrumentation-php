<?php

declare(strict_types=1);

namespace Elven\Observability\Php\Tests\Integration;

use Elven\Observability\Php\Observability;
use Elven\Observability\Php\Integrations\Symfony\HttpKernelSubscriber;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class FakeCollectorTest extends TestCase
{
    private string $store;
    private int $port;
    /** @var resource|null */
    private $process = null;

    protected function setUp(): void
    {
        $this->store = sys_get_temp_dir() . '/elven-fake-collector-' . bin2hex(random_bytes(4)) . '.jsonl';
        $this->port = $this->freePort();
        $cmd = sprintf(
            'ELVEN_FAKE_COLLECTOR_STORE=%s exec php -S 127.0.0.1:%d %s >/dev/null 2>&1',
            escapeshellarg($this->store),
            $this->port,
            escapeshellarg(dirname(__DIR__, 2) . '/examples/fake-collector/server.php'),
        );
        $this->process = proc_open($cmd, [], $pipes);
        $this->waitUntilReady();
    }

    protected function tearDown(): void
    {
        Observability::resetForTests();
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if (is_file($this->store)) {
            unlink($this->store);
        }
    }

    public function testExportsTraceMetricAndLogPayloadsToFakeCollector(): void
    {
        Observability::init([
            'enabled' => true,
            'service_name' => 'php-modern-test',
            'environment' => 'test',
            'otlp_endpoint' => 'http://127.0.0.1:' . $this->port,
            'otlp_protocol' => 'http/protobuf',
            'timeout_millis' => 1000,
            'traces_exporter' => 'otlp',
            'metrics_exporter' => 'otlp',
            'logs_exporter' => 'otlp',
        ]);

        Observability::tracer()->withSpan('test.operation', static function (): void {
            Observability::metrics()->counter('test.operation.count')->add(1, ['operation' => 'test']);
            Observability::logs()->emit('hello from integration', 'info', ['operation' => 'test']);
        });
        Observability::boot()->forceFlush();
        Observability::boot()->shutdown();

        $lines = $this->readLines();
        $paths = array_map(static fn (array $line): string => $line['path'], $lines);

        self::assertContains('/v1/traces', $paths);
        self::assertContains('/v1/metrics', $paths);
        self::assertContains('/v1/logs', $paths);
        foreach ($lines as $line) {
            self::assertGreaterThan(0, $line['length']);
        }
    }

    public function testHttpJsonPayloadContainsCorrelatableTraceMetricAndLogData(): void
    {
        Observability::init([
            'enabled' => true,
            'service_name' => 'php-json-test',
            'environment' => 'test',
            'otlp_endpoint' => 'http://127.0.0.1:' . $this->port,
            'otlp_protocol' => 'http/json',
            'timeout_millis' => 1000,
            'traces_exporter' => 'otlp',
            'metrics_exporter' => 'otlp',
            'logs_exporter' => 'otlp',
        ]);

        Observability::tracer()->withSpan('GET /orders/{id}', static function (): void {
            Observability::metrics()->histogram('http.server.request.duration', 's')->record(0.012, [
                'http.route' => '/orders/{id}',
                'http.request.method' => 'GET',
                'http.response.status_code' => 201,
                'user_id' => 'must-not-be-exported',
            ]);
            Observability::logs()->emit('hello person@example.com', 'info', ['operation' => 'orders']);
        });
        Observability::boot()->forceFlush();
        Observability::boot()->shutdown();

        $payloads = $this->jsonPayloadsByPath();

        self::assertArrayHasKey('/v1/traces', $payloads);
        self::assertArrayHasKey('/v1/metrics', $payloads);
        self::assertArrayHasKey('/v1/logs', $payloads);
        self::assertSame('php-json-test', $this->firstResourceAttribute($payloads['/v1/traces'], 'service.name'));
        self::assertSame('GET /orders/{id}', $this->firstSpan($payloads['/v1/traces'])['name'] ?? null);
        self::assertSame('/orders/{id}', $this->firstMetricAttribute($payloads['/v1/metrics'], 'http.route'));
        self::assertNull($this->firstMetricAttribute($payloads['/v1/metrics'], 'user_id'));
        self::assertSame('orders', $this->firstLogAttribute($payloads['/v1/logs'], 'operation'));
    }

    public function testDeadCollectorDoesNotBlockNormalInstrumentationPath(): void
    {
        $deadPort = $this->freePort();
        Observability::init([
            'enabled' => true,
            'service_name' => 'dead-collector-test',
            'environment' => 'test',
            'otlp_endpoint' => 'http://127.0.0.1:' . $deadPort,
            'otlp_protocol' => 'http/protobuf',
            'timeout_millis' => 20,
            'export_max_retries' => 0,
            'traces_exporter' => 'otlp',
            'metrics_exporter' => 'otlp',
            'logs_exporter' => 'otlp',
        ]);

        $start = hrtime(true);
        Observability::tracer()->withSpan('fast.path', static function (): void {
            Observability::metrics()->counter('fast.path.count')->add(1, ['operation' => 'fast']);
            Observability::logs()->emit('fast path', 'info', ['operation' => 'fast']);
        });
        $elapsedMillis = (hrtime(true) - $start) / 1_000_000;

        self::assertLessThan(150.0, $elapsedMillis);
        Observability::boot()->forceFlush();
    }

    public function testSymfonyLateRouteUsesTheMainSpanAndDurationMetric(): void
    {
        $this->bootSymfonyFixture();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new HttpKernelSubscriber());
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            $request = $event->getRequest();
            $request->attributes->set('_route', 'orders_show');
            $request->attributes->set('_controller', static fn (): Response => new Response('ok', 201));
        }, 32);
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver());
        $traceId = '0123456789abcdef0123456789abcdef';
        $parent = '0123456789abcdef';
        $request = Request::create('/orders/42', server: ['HTTP_TRACEPARENT' => '00-' . $traceId . '-' . $parent . '-01']);
        self::assertSame(201, $kernel->handle($request)->getStatusCode());

        Observability::boot()->forceFlush();
        Observability::boot()->shutdown();
        $payloads = $this->jsonPayloadsByPath();
        $span = $this->firstSpan($payloads['/v1/traces']);
        self::assertSame('GET orders_show', $span['name']);
        self::assertEquals($traceId, strtolower((string) $span['traceId']));
        self::assertEquals($parent, strtolower((string) $span['parentSpanId']));
        self::assertSame('orders_show', $this->attributeValue($span['attributes'], 'http.route'));
        self::assertSame('orders_show', $this->firstMetricAttribute($payloads['/v1/metrics'], 'http.route'));
    }

    public function testSymfonySubrequestExceptionDoesNotMarkASuccessfulMainSpan(): void
    {
        $this->bootSymfonyFixture();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new HttpKernelSubscriber());
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver());
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($kernel): void {
            $request = $event->getRequest();
            if (!$event->isMainRequest()) {
                $request->attributes->set('_controller', static function (): never {
                    throw new RuntimeException('fixture subrequest handled separately');
                });
                return;
            }
            $request->attributes->set('_controller', static function () use ($kernel): Response {
                $sub = $kernel->handle(Request::create('/fragment'), HttpKernelInterface::SUB_REQUEST);
                self::assertSame(409, $sub->getStatusCode());
                return new Response('ok', 201);
            });
        }, 32);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event): void {
            self::assertFalse($event->isMainRequest());
            $event->allowCustomResponseCode();
            $event->setResponse(new Response('fragment not available', 409));
        }, -1);
        self::assertSame(201, $kernel->handle(Request::create('/page'))->getStatusCode());

        Observability::boot()->forceFlush();
        Observability::boot()->shutdown();
        $span = $this->firstSpan($this->jsonPayloadsByPath()['/v1/traces']);
        self::assertSame([], $span['events'] ?? []);
        self::assertNotContains($span['status']['code'] ?? null, [2, 'STATUS_CODE_ERROR']);
        self::assertSame(201, (int) $this->attributeValue($span['attributes'], 'http.response.status_code'));
    }

    /** @return array<string, array{bool}> */
    public static function finishWithoutResponseCases(): array
    {
        return ['catch disabled' => [false], 'no exception response' => [true]];
    }

    #[DataProvider('finishWithoutResponseCases')]
    public function testSymfonyFinishesScopeAndExportsSpanWithoutResponse(bool $catch): void
    {
        $this->bootSymfonyFixture();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new HttpKernelSubscriber());
        $failure = new RuntimeException('fixture propagated failure');
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($failure): void {
            $request = $event->getRequest();
            $request->attributes->set('_route', 'orders_rejected');
            $request->attributes->set('_controller', static function () use ($failure): never {
                throw $failure;
            });
        }, 32);
        $kernel = new HttpKernel($dispatcher, new ControllerResolver(), null, new ArgumentResolver());
        $traceId = '1123456789abcdef0123456789abcdef';
        $parent = '1123456789abcdef';
        $request = Request::create('/orders/42', server: ['HTTP_TRACEPARENT' => '00-' . $traceId . '-' . $parent . '-01']);
        $outside = Context::getCurrent();
        try {
            $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, $catch);
            self::fail('Expected the original exception to propagate');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame($outside, Context::getCurrent());

        Observability::boot()->forceFlush();
        Observability::boot()->shutdown();
        $payloads = $this->jsonPayloadsByPath();
        $span = $this->firstSpan($payloads['/v1/traces']);
        self::assertSame('GET orders_rejected', $span['name']);
        self::assertEquals($traceId, strtolower((string) $span['traceId']));
        self::assertEquals($parent, strtolower((string) $span['parentSpanId']));
        self::assertSame(500, (int) $this->attributeValue($span['attributes'], 'http.response.status_code'));
        self::assertSame('orders_rejected', $this->firstMetricAttribute($payloads['/v1/metrics'], 'http.route'));
    }

    private function bootSymfonyFixture(): void
    {
        Observability::init([
            'enabled' => true,
            'service_name' => 'php-symfony-kernel-test',
            'environment' => 'test',
            'otlp_endpoint' => 'http://127.0.0.1:' . $this->port,
            'otlp_protocol' => 'http/json',
            'timeout_millis' => 1000,
            'traces_exporter' => 'otlp',
            'metrics_exporter' => 'otlp',
            'logs_exporter' => 'none',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function readLines(): array
    {
        $deadline = microtime(true) + 3;
        do {
            if (is_file($this->store) && filesize($this->store) > 0) {
                break;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        if (!is_file($this->store)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $line): ?array => json_decode($line, true) ?: null,
            file($this->store, FILE_IGNORE_NEW_LINES) ?: [],
        )));
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($name);
        $port = (int) substr(strrchr($name, ':') ?: ':0', 1);
        self::assertGreaterThan(0, $port);

        return $port;
    }

    private function waitUntilReady(): void
    {
        $deadline = microtime(true) + 3;
        do {
            $socket = @fsockopen('127.0.0.1', $this->port);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        self::fail('Fake collector did not start on 127.0.0.1:' . $this->port);
    }

    /** @return array<string, array<string, mixed>> */
    private function jsonPayloadsByPath(): array
    {
        $payloads = [];
        foreach ($this->readLines() as $line) {
            if (!isset($line['path'], $line['body_base64'])) {
                continue;
            }
            $body = base64_decode((string) $line['body_base64'], true);
            if ($body === false || $body === '') {
                continue;
            }
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $path = (string) $line['path'];
                if (!isset($payloads[$path])) {
                    $payloads[$path] = $decoded;
                }
            }
        }

        return $payloads;
    }

    /** @param array<string, mixed> $payload */
    private function firstResourceAttribute(array $payload, string $key): mixed
    {
        foreach (($payload['resourceSpans'] ?? $payload['resourceMetrics'] ?? $payload['resourceLogs'] ?? []) as $resource) {
            $value = $this->attributeValue($resource['resource']['attributes'] ?? [], $key);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function firstSpan(array $payload): array
    {
        foreach (($payload['resourceSpans'] ?? []) as $resource) {
            foreach (($resource['scopeSpans'] ?? []) as $scope) {
                foreach (($scope['spans'] ?? []) as $span) {
                    return is_array($span) ? $span : [];
                }
            }
        }

        return [];
    }

    /** @param array<string, mixed> $payload */
    private function firstMetricAttribute(array $payload, string $key): mixed
    {
        foreach (($payload['resourceMetrics'] ?? []) as $resource) {
            foreach (($resource['scopeMetrics'] ?? []) as $scope) {
                foreach (($scope['metrics'] ?? []) as $metric) {
                    foreach (['sum', 'gauge', 'histogram'] as $kind) {
                        foreach (($metric[$kind]['dataPoints'] ?? []) as $point) {
                            $value = $this->attributeValue($point['attributes'] ?? [], $key);
                            if ($value !== null) {
                                return $value;
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function firstLogAttribute(array $payload, string $key): mixed
    {
        foreach (($payload['resourceLogs'] ?? []) as $resource) {
            foreach (($resource['scopeLogs'] ?? []) as $scope) {
                foreach (($scope['logRecords'] ?? []) as $record) {
                    $value = $this->attributeValue($record['attributes'] ?? [], $key);
                    if ($value !== null) {
                        return $value;
                    }
                }
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $attributes */
    private function attributeValue(array $attributes, string $key): mixed
    {
        foreach ($attributes as $attribute) {
            if (($attribute['key'] ?? null) !== $key || !isset($attribute['value']) || !is_array($attribute['value'])) {
                continue;
            }
            foreach (['stringValue', 'intValue', 'doubleValue', 'boolValue'] as $field) {
                if (array_key_exists($field, $attribute['value'])) {
                    return $attribute['value'][$field];
                }
            }
        }

        return null;
    }
}

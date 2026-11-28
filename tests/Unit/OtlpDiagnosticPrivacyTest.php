<?php

declare(strict_types=1);

namespace Elven\Observability\Php\Tests\Unit;

use Elven\Observability\Php\Core\Diagnostics;
use Elven\Observability\Php\Export\SafeOtlpExporter;
use Elven\Observability\Php\Export\SafeOtlpMetricExporter;
use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\API\Behavior\Internal\LogWriter\LogWriterInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsPartialSuccess;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceResponse;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsPartialSuccess;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceResponse;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTracePartialSuccess;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class OtlpDiagnosticPrivacyTest extends TestCase
{
    /** @return iterable<string, array{'traces'|'logs'|'metrics', bool}> */
    public static function profiles(): iterable
    {
        foreach (['traces', 'logs', 'metrics'] as $signal) {
            yield $signal . '-json' => [$signal, true];
            yield $signal . '-protobuf' => [$signal, false];
        }
    }

    /** @param 'traces'|'logs'|'metrics' $signal */
    #[DataProvider('profiles')]
    public function testDeliveryResultsDoNotExposeExceptionsOrCollectorText(string $signal, bool $json): void
    {
        $prior = Logging::logWriter();
        $writer = new class implements LogWriterInterface {
            /** @var list<array{mixed, string, array<string, mixed>}> */
            public array $records = [];
            public bool $throw = false;

            /** @param array<string, mixed> $context */
            public function write(mixed $level, string $message, array $context): void
            {
                $this->records[] = [$level, $message, $context];
                if ($this->throw) {
                    throw new RuntimeException('synthetic writer marker');
                }
            }
        };
        $transport = new class ($json) implements TransportInterface {
            public ?string $body = null;
            public bool $error = false;
            public bool $throw = false;

            public function __construct(private readonly bool $json)
            {
            }

            public function contentType(): string
            {
                return $this->json ? 'application/json' : 'application/x-protobuf';
            }

            /** @return FutureInterface<?string> */
            public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
            {
                if ($this->throw) {
                    throw new RuntimeException('synthetic exception marker');
                }
                if ($this->error) {
                    return new ErrorFuture(new RuntimeException('synthetic exception marker'));
                }

                return new CompletedFuture($this->body);
            }

            public function forceFlush(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }

            public function shutdown(?CancellationInterface $cancellation = null): bool
            {
                return true;
            }
        };
        if ($signal === 'metrics') {
            $exporter = new SafeOtlpMetricExporter($transport);
            $export = static fn (): bool => $exporter->export([]);
        } else {
            $exporter = new SafeOtlpExporter($transport, $signal);
            $export = static fn (): bool => $exporter->export([])->await();
        }
        Logging::setLogWriter($writer);
        try {
            self::assertTrue($export());
            self::assertSame([], $writer->records);

            $transport->body = $this->response($signal, $json, 0);
            self::assertTrue($export());
            $transport->body = $this->response($signal, $json, 1);
            $rejection = 'Elven OTLP export partially rejected';
            if ($json && !extension_loaded('protobuf') && !function_exists('bccomp')) {
                // The real pure-PHP upstream codec requires bcmath for JSON int64.
                $reference = new ExportTraceServiceResponse();
                $failure = null;
                try {
                    $reference->mergeFromJsonString('{"partialSuccess":{"rejectedSpans":"1"}}', true);
                } catch (Throwable $error) {
                    $failure = $error;
                }
                self::assertInstanceOf(\Error::class, $failure);
                self::assertStringContainsString('bccomp()', $failure->getMessage());
                $rejection = 'Elven OTLP export failed';
            }
            self::assertFalse($export());
            $transport->body = $json ? '{' : "\x0f";
            self::assertFalse($export());
            $transport->error = true;
            self::assertFalse($export());
            $transport->throw = true;
            $writer->throw = true;
            self::assertFalse($export());

            self::assertSame($writer, Logging::logWriter());
            self::assertSame([
                ['warning', 'Elven OTLP collector returned a warning'],
                ['error', $rejection],
                ['error', 'Elven OTLP export failed'],
                ['error', 'Elven OTLP export failed'],
                ['error', 'Elven OTLP export failed'],
            ], array_map(static fn (array $record): array => [$record[0], $record[1]], $writer->records));
            foreach ($writer->records as $record) {
                self::assertSame([
                    'signal' => $signal,
                    'source' => \Elven\Observability\Php\Export\SafeOtlpDelivery::class,
                ], $record[2]);
            }
        } finally {
            Logging::setLogWriter($prior);
        }
    }

    public function testDebugExceptionRecordDoesNotRetainMessagesOrAnonymousClassPaths(): void
    {
        $diagnostics = new Diagnostics(true);
        $diagnostics->exception('Telemetry failed', new RuntimeException('synthetic exception marker'));
        $diagnostics->exception('Telemetry failed', new class ('synthetic exception marker') extends RuntimeException {
        });

        self::assertSame([
            ['level' => 'warning', 'message' => 'Telemetry failed', 'context' => ['exception_class' => RuntimeException::class]],
            ['level' => 'warning', 'message' => 'Telemetry failed', 'context' => ['exception_class' => Throwable::class]],
        ], $diagnostics->records());
    }

    /** @param 'traces'|'logs'|'metrics' $signal */
    private function response(string $signal, bool $json, int $rejected): string
    {
        $fields = ['error_message' => 'synthetic collector marker'];
        $response = match ($signal) {
            'traces' => new ExportTraceServiceResponse(['partial_success' => new ExportTracePartialSuccess(
                $fields + ['rejected_spans' => $rejected]
            )]),
            'logs' => new ExportLogsServiceResponse(['partial_success' => new ExportLogsPartialSuccess(
                $fields + ['rejected_log_records' => $rejected]
            )]),
            'metrics' => new ExportMetricsServiceResponse(['partial_success' => new ExportMetricsPartialSuccess(
                $fields + ['rejected_data_points' => $rejected]
            )]),
        };

        return $json ? $response->serializeToJsonString() : $response->serializeToString();
    }
}

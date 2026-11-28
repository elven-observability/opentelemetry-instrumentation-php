<?php

declare(strict_types=1);

namespace Elven\Observability\Php\Export;

use Closure;
use Google\Protobuf\Internal\Message;
use OpenTelemetry\API\Behavior\Internal\Logging;
use OpenTelemetry\API\Behavior\Internal\LogWriter\ErrorLogWriter;
use OpenTelemetry\API\Behavior\Internal\LogWriter\StreamLogWriter;
use OpenTelemetry\Contrib\Otlp\ProtobufSerializer;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsPartialSuccess;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceResponse;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsPartialSuccess;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceResponse;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceResponse;
use Psr\Log\LogLevel;
use RuntimeException;
use Throwable;

/** @internal */
final class SafeOtlpDelivery
{
    private readonly ProtobufSerializer $serializer;
    private bool $reporting = false;

    /**
     * @param TransportInterface<string> $transport
     * @param 'traces'|'logs'|'metrics' $signal
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly string $signal,
    ) {
        if (!class_exists('\Google\Protobuf\Api')) {
            throw new RuntimeException('No protobuf implementation found (ext-protobuf or google/protobuf)');
        }
        $this->serializer = ProtobufSerializer::forTransport($transport);
    }

    /**
     * @param Closure(ProtobufSerializer): Message $convert
     * @return FutureInterface<bool>
     */
    public function export(Closure $convert, ?CancellationInterface $cancellation = null): FutureInterface
    {
        try {
            return $this->transport
                ->send($this->serializer->serialize($convert($this->serializer)), $cancellation)
                ->map(fn (?string $payload): bool => $this->accepted($payload))
                ->catch(fn (Throwable $ignored): bool => $this->failed());
        } catch (Throwable) {
            return new CompletedFuture($this->failed());
        }
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->forceFlush($cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->shutdown($cancellation);
    }

    private function accepted(?string $payload): bool
    {
        if ($payload === null) {
            return true;
        }
        $response = match ($this->signal) {
            'traces' => new ExportTraceServiceResponse(),
            'logs' => new ExportLogsServiceResponse(),
            'metrics' => new ExportMetricsServiceResponse(),
        };
        $this->serializer->hydrate($response, $payload);
        $partial = $response->getPartialSuccess();
        if ($partial === null) {
            return true;
        }
        $rejected = match (true) {
            $partial instanceof ExportLogsPartialSuccess => $partial->getRejectedLogRecords(),
            $partial instanceof ExportMetricsPartialSuccess => $partial->getRejectedDataPoints(),
            default => $partial->getRejectedSpans(),
        };
        if ($rejected) {
            $this->report('Elven OTLP export partially rejected', false);

            return false;
        }
        if ($partial->getErrorMessage()) {
            $this->report('Elven OTLP collector returned a warning', true);
        }

        return true;
    }

    private function failed(): bool
    {
        $this->report('Elven OTLP export failed', false);

        return false;
    }

    /** @param 'Elven OTLP export partially rejected'|'Elven OTLP collector returned a warning'|'Elven OTLP export failed' $message */
    private function report(string $message, bool $warning): void
    {
        if ($this->reporting) {
            return;
        }
        $this->reporting = true;
        try {
            $level = $warning ? LogLevel::WARNING : LogLevel::ERROR;
            if (Logging::level($level) < Logging::logLevel()) {
                return;
            }
            $writer = Logging::logWriter();
            // The trigger-error writer is absent from older supported API versions.
            if (
                $writer instanceof ErrorLogWriter
                || $writer instanceof StreamLogWriter
                || is_a($writer, 'OpenTelemetry\\API\\Behavior\\Internal\\LogWriter\\TriggerErrorLogWriter')
            ) {
                // The upstream formatters append caller paths even without an exception.
                error_log('OpenTelemetry: [' . $level . '] ' . $message . ' [signal] ' . $this->signal);
            } else {
                $writer->write($level, $message, ['signal' => $this->signal, 'source' => self::class]);
            }
        } catch (Throwable) {
            // An application log writer must not turn telemetry failure into an application error.
        } finally {
            $this->reporting = false;
        }
    }
}

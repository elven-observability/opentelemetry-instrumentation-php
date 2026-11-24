<?php

declare(strict_types=1);

namespace Elven\Observability\Php\Export;

use OpenTelemetry\Contrib\Otlp\MetricConverter;
use OpenTelemetry\Contrib\Otlp\ProtobufSerializer;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Metrics\AggregationTemporalitySelectorInterface;
use OpenTelemetry\SDK\Metrics\Data\Metric;
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use OpenTelemetry\SDK\Metrics\MetricMetadataInterface;
use OpenTelemetry\SDK\Metrics\PushMetricExporterInterface;

/** @internal */
final class SafeOtlpMetricExporter implements PushMetricExporterInterface, AggregationTemporalitySelectorInterface
{
    private readonly SafeOtlpDelivery $delivery;

    /** @param TransportInterface<string> $transport */
    public function __construct(
        TransportInterface $transport,
        private readonly Temporality|string $temporality = Temporality::DELTA,
    ) {
        $this->delivery = new SafeOtlpDelivery($transport, 'metrics');
    }

    /** @param iterable<int, Metric> $batch */
    public function export(iterable $batch): bool
    {
        return $this->delivery->export(
            static fn (ProtobufSerializer $codec) => (new MetricConverter($codec))->convert($batch)
        )->await();
    }

    public function temporality(MetricMetadataInterface $metric): Temporality|string
    {
        return $this->temporality;
    }

    public function forceFlush(): bool
    {
        return $this->delivery->forceFlush();
    }

    public function shutdown(): bool
    {
        return $this->delivery->shutdown();
    }
}

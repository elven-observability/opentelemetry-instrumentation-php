<?php

declare(strict_types=1);

namespace Elven\Observability\Php\Export;

use OpenTelemetry\Contrib\Otlp\LogsConverter;
use OpenTelemetry\Contrib\Otlp\ProtobufSerializer;
use OpenTelemetry\Contrib\Otlp\SpanConverter;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Logs\LogRecordExporterInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;

/** @internal */
final class SafeOtlpExporter implements SpanExporterInterface, LogRecordExporterInterface
{
    private readonly SafeOtlpDelivery $delivery;

    /**
     * @param TransportInterface<string> $transport
     * @param 'traces'|'logs' $signal
     */
    public function __construct(TransportInterface $transport, private readonly string $signal)
    {
        $this->delivery = new SafeOtlpDelivery($transport, $signal);
    }

    /** @param iterable<mixed> $batch @return FutureInterface<bool> */
    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        return $this->delivery->export(
            fn (ProtobufSerializer $codec) => $this->signal === 'traces'
                ? (new SpanConverter($codec))->convert($batch)
                : (new LogsConverter($codec))->convert($batch),
            $cancellation,
        );
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->delivery->forceFlush($cancellation);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->delivery->shutdown($cancellation);
    }
}

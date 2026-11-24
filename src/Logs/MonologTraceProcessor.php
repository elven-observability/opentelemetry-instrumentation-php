<?php

declare(strict_types=1);

namespace Elven\Observability\Php\Logs;

use LogicException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final class MonologTraceProcessor implements ProcessorInterface
{
    public function __construct(private readonly LogFacade $logs)
    {
    }

    /**
     * @param array<string, mixed>|LogRecord $record
     * @return array<string, mixed>|LogRecord
     */
    public function __invoke(array|LogRecord $record): array|LogRecord
    {
        if (is_array($record)) {
            $record['context'] = $this->logs->correlate($record['context'] ?? []);
            return $record;
        }

        return $this->replaceObjectContext($record);
    }

    // Monolog 2's compatibility interface does not expose immutable updates.
    private function replaceObjectContext(object $record): LogRecord
    {
        $with = [$record, 'with'];
        $context = property_exists($record, 'context') ? $record->context : null;
        if (!is_array($context) || !is_callable($with)) {
            throw new LogicException('Expected a Monolog log record with immutable context updates');
        }

        /** @var callable(mixed ...$fields): LogRecord $with Monolog 3's named field replacements. */
        return $with(context: $this->logs->correlate($context));
    }
}

<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Parsing\Extraction;

use App\Enums\Procurement\Parsing\DriftSeverity;
use App\Enums\Procurement\Process\Core\StageCode;

/**
 * Сигнал структурного дрейфа источника, зафиксированный при выполнении правил парсинга.
 */
final readonly class DriftSignal
{
    public function __construct(
        public string $signalCode,
        public StageCode $stage,
        public string $fieldOrSelector,
        public ?string $expected = null,
        public ?string $actual = null,
        public DriftSeverity $severity = DriftSeverity::Warning,
    ) {}

    /** @return array{signal_code: string, stage: string, field_or_selector: string, expected: ?string, actual: ?string, severity: string} */
    public function toArray(): array
    {
        return [
            'signal_code' => $this->signalCode,
            'stage' => $this->stage->value,
            'field_or_selector' => $this->fieldOrSelector,
            'expected' => $this->expected,
            'actual' => $this->actual,
            'severity' => $this->severity->value,
        ];
    }
}

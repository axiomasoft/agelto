<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

/**
 * Структурированная диагностика 4-уровневого верификатора сметы.
 */
final readonly class VerificationDiagnostic
{
    /**
     * @param  1|2|3|4  $level
     * @param  'error'|'warning'|'info'  $severity
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public string $code,
        public int $level,
        public string $severity,
        public string $message,
        public ?int $rowIndex = null,
        public ?string $expected = null,
        public ?string $actual = null,
        public ?string $delta = null,
        public bool $nonReaskable = false,
        public array $context = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'code' => $this->code,
            'level' => $this->level,
            'severity' => $this->severity,
            'message' => $this->message,
            'row_index' => $this->rowIndex,
            'expected' => $this->expected,
            'actual' => $this->actual,
            'delta' => $this->delta,
            'non_reaskable' => $this->nonReaskable,
            'context' => $this->context === [] ? null : $this->context,
        ], static fn (mixed $v): bool => $v !== null);
    }
}

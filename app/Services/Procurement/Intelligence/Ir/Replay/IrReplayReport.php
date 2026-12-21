<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

/**
 * Иммутабельный отчёт о прогоне `intel:replay:from-ir`.
 */
final readonly class IrReplayReport
{
    /**
     * @param  array<string, array{processed: int, unmatched: int, errors: int}>  $byScope
     * @param  list<array{content_sha256: string, version_id: int, status: string, reason: string}>  $reasons
     */
    public function __construct(
        public string $scope,
        public bool $dryRun,
        public int $candidates,
        public int $processed,
        public int $skippedOcrLow,
        public int $skippedRedacted,
        public int $skippedMissingIr,
        public int $skippedFiltered,
        public int $skippedUnmatched,
        public int $errors,
        public array $byScope = [],
        public array $reasons = [],
    ) {}

    /**
     * @return array{
     *     scope: string,
     *     dry_run: bool,
     *     candidates: int,
     *     processed: int,
     *     skipped_ocr_low: int,
     *     skipped_redacted: int,
     *     skipped_missing_ir: int,
     *     skipped_filtered: int,
     *     skipped_unmatched: int,
     *     errors: int,
     *     by_scope: array<string, array{processed: int, unmatched: int, errors: int}>,
     *     reasons: list<array{content_sha256: string, version_id: int, status: string, reason: string}>
     * }
     */
    public function toArray(): array
    {
        return [
            'scope' => $this->scope,
            'dry_run' => $this->dryRun,
            'candidates' => $this->candidates,
            'processed' => $this->processed,
            'skipped_ocr_low' => $this->skippedOcrLow,
            'skipped_redacted' => $this->skippedRedacted,
            'skipped_missing_ir' => $this->skippedMissingIr,
            'skipped_filtered' => $this->skippedFiltered,
            'skipped_unmatched' => $this->skippedUnmatched,
            'errors' => $this->errors,
            'by_scope' => $this->byScope,
            'reasons' => $this->reasons,
        ];
    }
}

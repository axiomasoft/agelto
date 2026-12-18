<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

use App\Enums\Procurement\Document\RetentionMode;
use Carbon\CarbonImmutable;

/** Решение о сроке хранения принимается только для безопасно восстанавливаемых оригиналов. */
final readonly class BlobRetentionPolicy
{
    public function __construct(public RetentionMode $mode, public ?int $ttlHours = null) {}

    /**
     * Recalculating the same version is allowed only if every prior screening agrees.
     * The V1 canonical payload predates is_estimate_candidate. Historical stored projections
     * have a separate schema and must match the accepted projection exactly.
     */
    public function confirmedNonEstimate(string $names, string $screenings): bool
    {
        $rows = json_decode($screenings, true, 32);
        if (! is_array($rows) || ! array_is_list($rows) || RepresentationEstimateSignals::estimateMarker($names)) {
            return false;
        }
        $type = null;
        $current = 0;
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || isset($seen[$row['id']])
                || ! is_bool($row['current'] ?? null) || $row['current'] !== ($row['active'] ?? null)) {
                return false;
            }
            $seen[$row['id']] = true;
            $current += (int) $row['current'];
            $type ??= $row['type'] ?? null;
            $source = $row['source'] ?? null;
            $projection = $row['projection'] ?? null;
            $disposition = $row['disposition'] ?? null;
            $schema = $row['schema'] ?? null;
            $unknown = $type === 'unknown';
            if (! in_array($type, ['tech_spec', 'contract_draft', 'protocol', 'unknown'], true)
                || ($row['type'] ?? null) !== $type || ! in_array($disposition, ['ignore', 'retain'], true)
                || ! is_array($source) || ! is_array($projection) || ! in_array($schema, [1, 2], true)
                || ($projection['schema_version'] ?? null) !== 2
                || ! is_array($projection['screening'] ?? null) || ! is_array($projection['decision'] ?? null)
                || ($projection['screening']['estimate_cardinality'] ?? null) !== 'none'
                || ($projection['decision']['disposition'] ?? null) !== $disposition
                || ($projection['decision']['reason'] ?? null) !== ($unknown ? 'unknown_type' : ($disposition === 'ignore' ? 'ignore_rule' : 'known_type_no_analyzer'))
                || ($unknown && ($disposition !== 'ignore' || $schema !== 2
                    || ($source['is_estimate_candidate'] ?? null) !== false
                    || ($source['recommended_track'] ?? null) !== 'non_estimate'))
                || ($projection['decision']['extraction_dispatched'] ?? null) !== false) {
                return false;
            }
            $stored = $schema === 2 && $source === $projection && ! array_key_exists('document_type', $source)
                && ! array_key_exists('estimate_cardinality', $source);
            if (! $stored && (($source['document_type'] ?? null) !== $type
                || ($source['estimate_cardinality'] ?? null) !== 'none'
                || ($schema === 2 && ($source['is_estimate_candidate'] ?? null) !== false))) {
                return false;
            }
            foreach ([$source, $projection] as $payload) {
                if (! $this->consistent($payload, $type, $disposition)
                    || (array_key_exists('screening', $payload)
                        && (! is_array($payload['screening']) || ! $this->consistent($payload['screening'], $type, $disposition)))) {
                    return false;
                }
            }
        }

        return $current === 1;
    }

    /** @param  array<array-key, mixed>  $data */
    private function consistent(array $data, string $type, string $disposition): bool
    {
        if (($data['needs_review'] ?? false) === true) {
            return false;
        }
        foreach (['document_type' => $type, 'estimate_cardinality' => 'none', 'is_estimate_candidate' => false,
            'estimate_subtype' => null, 'estimate_form_variant' => null, 'tax_regime' => null] as $key => $expected) {
            if (array_key_exists($key, $data) && $data[$key] !== $expected) {
                return false;
            }
        }
        if (($data['recommended_track'] ?? 'non_estimate') !== 'non_estimate'
            || (array_key_exists('decision', $data) && (! is_array($data['decision']) || ($data['decision']['disposition'] ?? null) !== $disposition
                || ($data['decision']['extraction_dispatched'] ?? null) !== false))) {
            return false;
        }
        if (array_key_exists('complexity_signals', $data)) {
            $complexity = $data['complexity_signals'];
            if (! is_array($complexity)) {
                return false;
            }
            foreach (['has_multiple_estimates', 'has_two_level_pricing', 'ocr_degraded', 'requires_raw_pdf_vision'] as $key) {
                if (array_key_exists($key, $complexity) && $complexity[$key] !== false) {
                    return false;
                }
            }
        }
        foreach (['summary', 'classification_note'] as $key) {
            if (isset($data[$key]) && (! is_string($data[$key]) || RepresentationEstimateSignals::containsEstimate($data[$key]))) {
                return false;
            }
        }
        foreach (['tags', 'detected_signals'] as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            if (! is_array($data[$key]) || ! array_is_list($data[$key])) {
                return false;
            }
            foreach ($data[$key] as $signal) {
                if (! is_string($signal) || RepresentationEstimateSignals::estimateMarker($signal)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A missing, conflicting or unfinished decision is never an instruction to delete.
     * Only candidates without an estimate may use the closure clock.
     */
    public function classification(string $names, string $screenings, bool $hasEstimate): ?RetentionMode
    {
        if ($hasEstimate) {
            return null;
        }
        if ($this->confirmedNonEstimate($names, $screenings)) {
            return RetentionMode::AfterProcessing;
        }
        $rows = json_decode($screenings, true, 32);
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }
        $seen = [];
        $current = 0;
        $candidate = RepresentationEstimateSignals::estimateMarker($names);
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || isset($seen[$row['id']])
                || ! is_bool($row['current'] ?? null) || $row['current'] !== ($row['active'] ?? null)
                || ! in_array($row['schema'] ?? null, [1, 2], true) || ! is_array($row['source'] ?? null)
                || ! is_array($row['projection'] ?? null) || ! is_string($row['type'] ?? null)) {
                return null;
            }
            $seen[$row['id']] = true;
            $current += (int) $row['current'];
            $source = $row['source'];
            $projection = $row['projection'];
            $decision = $projection['decision'] ?? null;
            $disposition = $row['disposition'] ?? null;
            if (! is_array($decision) || ($projection['schema_version'] ?? null) !== 2
                || ! is_array($projection['screening'] ?? null)
                || ! in_array($disposition, ['ignore', 'retain', 'review', 'extract'], true)
                || ($decision['disposition'] ?? null) !== $disposition) {
                return null;
            }
            foreach ([$source, $projection, $projection['screening']] as $payload) {
                foreach (['summary', 'classification_note'] as $key) {
                    if (isset($payload[$key]) && is_string($payload[$key]) && RepresentationEstimateSignals::containsEstimate($payload[$key])) {
                        $candidate = true;
                    }
                }
            }
            $candidate = $candidate || $row['type'] === 'estimate' || $disposition === 'extract'
                || ($source['document_type'] ?? null) === 'estimate' || ($source['is_estimate_candidate'] ?? null) === true
                || in_array($source['estimate_cardinality'] ?? null, ['single', 'multiple'], true)
                || in_array($projection['screening']['estimate_cardinality'] ?? null, ['single', 'multiple'], true);
        }

        return $current === 1 && $candidate ? RetentionMode::AfterClosure : null;
    }

    /** Удаление по сроку закрытия само по себе не подтверждает несметный характер вложения. */
    public function releasesArchiveMember(string $status, bool $evicted, string $names, ?string $screenings): bool
    {
        return $evicted && ($status === 'unprocessable'
            || ($status === 'prepared' && $screenings !== null && $this->confirmedNonEstimate($names, $screenings)));
    }

    public function due(
        string $status,
        ?RetentionMode $classification,
        string $procurementStatus,
        ?CarbonImmutable $closedAt,
        ?CarbonImmutable $processedAt,
        int $hours,
        CarbonImmutable $now,
    ): bool {
        if ($status === 'prepared' && $classification === RetentionMode::AfterClosure) {
            return $this->afterClosure($procurementStatus, $closedAt, $now);
        }

        $processed = match ($status) {
            'prepared' => $classification === RetentionMode::AfterProcessing,
            'expanded', 'unprocessable' => true,
            default => false,
        };
        if (! $this->allows($processed, false, $procurementStatus, $closedAt, $now)) {
            return false;
        }

        if ($status === 'unprocessable') {
            // Отсутствие результата анализа сохраняет защитную задержку из documents.php.
            $delay = max($hours, $this->ttlHours ?? 0);
        } elseif ($status === 'prepared' && $this->mode === RetentionMode::AfterAnalysis) {
            $delay = $this->ttlHours ?? $hours;
        } else {
            $delay = $this->ttlHours ?? 0;
            if ($delay === 0) {
                return true;
            }
        }

        return $delay >= 0 && $processedAt !== null && $processedAt->diffInHours($now, false) >= $delay;
    }

    public function allows(
        bool $processed,
        bool $hasEstimate,
        string $procurementStatus,
        ?CarbonImmutable $closedAt,
        CarbonImmutable $now,
    ): bool {
        if (! $processed || $hasEstimate) {
            return false;
        }

        return $this->mode !== RetentionMode::AfterClosure || $this->afterClosure($procurementStatus, $closedAt, $now);
    }

    public function afterClosure(string $procurementStatus, ?CarbonImmutable $closedAt, CarbonImmutable $now): bool
    {
        return $this->mode !== RetentionMode::AfterProcessing
            && in_array($procurementStatus, ['completed', 'cancelled'], true)
            && $closedAt !== null && $now->greaterThan($closedAt->utc()->addMonthNoOverflow());
    }
}

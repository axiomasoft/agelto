<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Ai;

use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Ai\AnalysisReviewRepository;
use App\Repositories\Procurement\Ai\DatasetExampleStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\GoldExampleRecorder;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Str;

/** Operator review and its gold/correction commit together; accepted execution data stays immutable. */
final readonly class ReviewAnalysisAction
{
    public function __construct(
        private AnalysisReviewRepository $reviews,
        private GoldExampleRecorder $gold,
        private ProcessTransaction $transactions,
        private DatasetExampleStoreRepository $examples,
    ) {}

    /**
     * False means already approved or rejected because the analysis was superseded;
     * its original reviewer audit is preserved.
     *
     * Historical estimate extraction analyses remain approvable only when `$rejectSuperseded` is false
     * (preserving gold snapshot concurrency semantics for estimates); non-estimate analyses and
     * operator UI calls with `$rejectSuperseded = true` explicitly refuse superseded versions.
     */
    public function approve(int $analysisId, int $reviewerId, bool $rejectSuperseded = false): bool
    {
        return $this->transactions->run(function () use ($analysisId, $reviewerId, $rejectSuperseded): bool {
            $analysis = $this->reviews->lockForReview($analysisId);
            if ($analysis->superseded_at !== null && ($rejectSuperseded || ! $this->isLegacyHistoricalEstimateApproval($analysis))) {
                return false;
            }
            $changed = $analysis->review_status !== ReviewStatus::Approved;
            if ($changed) {
                $this->reviews->update($analysis, [
                    'review_status' => ReviewStatus::Approved,
                    'reviewed_by' => $reviewerId,
                    'reviewed_at' => now(),
                ]);
            }
            // Replays reuse the linked gold, or complete a historical approval missing its snapshot.
            // Screening and extraction without estimates intentionally produce no gold.
            $this->gold->record($analysis);

            return $changed;
        });
    }

    /**
     * Fresh submissions may add corrections as before; UUID is stable only within this SQL retry.
     * Refuses superseded analyses (`superseded_at IS NOT NULL`) without mutating accepted results
     * or overwriting a newer active version.
     *
     * @param  array<string,mixed>  $correction
     */
    public function rejectWithCorrection(int $analysisId, int $reviewerId, array $correction): bool
    {
        $correctionUuid = (string) Str::uuid7();

        return $this->transactions->run(function () use ($analysisId, $reviewerId, $correction, $correctionUuid): bool {
            $analysis = $this->reviews->lockForReview($analysisId);
            if ($analysis->superseded_at !== null) {
                return false;
            }
            if ($analysis->document_type === null) {
                return false;
            }
            $expectedVersion = $correction['expected_result_version'] ?? null;
            if (is_string($expectedVersion) && $expectedVersion !== '' && $expectedVersion !== self::resultVersionStamp($analysis)) {
                return false;
            }

            $content = array_key_exists('content', $correction)
                ? $correction['content']
                : throw new \InvalidArgumentException('Correction content is required.');

            $normalized = $this->normalizeCorrectionForAnalysis($analysis, $correction);

            $this->reviews->storeCorrectionLocked($analysis, $reviewerId, $correctionUuid, $normalized);
            $this->reviews->update($analysis, [
                'review_status' => ReviewStatus::Rejected,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'operator_comment' => $content,
            ]);
            $this->examples->revokeAnalysisVerification($analysis);

            return true;
        });
    }

    /**
     * Стабильная метка версии результата анализа для привязки замечаний и защиты от устаревшей версии.
     */
    public static function resultVersionStamp(Analysis $analysis): string
    {
        $parts = [
            'analysis#'.$analysis->id,
            'doc_ver='.$analysis->document_version_id,
            'step='.$analysis->step->value,
        ];

        $result = $analysis->result?->all();
        if (is_array($result)) {
            $schema = is_string($result['schema'] ?? null)
                ? $result['schema']
                : (is_string($result['schema_version'] ?? null) ? $result['schema_version'] : null);
            if ($schema !== null) {
                $parts[] = 'schema='.$schema;
            }
            if (is_string($result['schema_version'] ?? null) && $result['schema_version'] !== $schema) {
                $parts[] = 'schema_version='.$result['schema_version'];
            }
            if (is_string($result['synthesis_id'] ?? null) && $result['synthesis_id'] !== '') {
                $parts[] = 'synthesis='.$result['synthesis_id'];
            }
            if (is_string($result['payload_sha256'] ?? null) && $result['payload_sha256'] !== '') {
                $parts[] = 'sha256='.substr($result['payload_sha256'], 0, 12);
            }
        }

        if ($analysis->analysis_run_id !== null && $analysis->analysis_run_id !== '') {
            $parts[] = 'run='.$analysis->analysis_run_id;
        }

        return implode(' | ', $parts);
    }

    private function isLegacyHistoricalEstimateApproval(Analysis $analysis): bool
    {
        return $analysis->step === AnalysisStep::Extraction
            && $analysis->document_type === AiDocumentType::Estimate->value;
    }

    /**
     * @param  array<string, mixed>  $correction
     * @return array<string, mixed>
     */
    private function normalizeCorrectionForAnalysis(Analysis $analysis, array $correction): array
    {
        $reasonRaw = $correction['reason'] ?? null;
        $reasonEnum = match (true) {
            $reasonRaw instanceof CorrectionReason => $reasonRaw,
            is_string($reasonRaw) => CorrectionReason::tryFrom($reasonRaw),
            default => null,
        };

        $normalized = $correction;

        if ($reasonEnum !== null && $reasonEnum->forbidsReusableSynonym()) {
            // Запрещаем создание общего синонима/правила одним кликом для source_error/unit_error/wrong_product.
            $normalized['is_reusable'] = false;
        }

        $explicitHint = is_string($correction['hint'] ?? null) && trim($correction['hint']) !== ''
            ? trim($correction['hint'])
            : null;

        if ($explicitHint === null && ($this->shouldAttachResultVersion($analysis, $reasonEnum) || is_string($correction['result_version'] ?? null))) {
            $versionStamp = is_string($correction['result_version'] ?? null) && trim($correction['result_version']) !== ''
                ? trim($correction['result_version'])
                : self::resultVersionStamp($analysis);
            $normalized['hint'] = 'Версия результата: '.$versionStamp;
        }

        return $normalized;
    }

    private function shouldAttachResultVersion(Analysis $analysis, ?CorrectionReason $reason): bool
    {
        if ($reason !== null && $reason->forbidsReusableSynonym()) {
            return true;
        }

        $result = $analysis->result?->all();
        if (! is_array($result)) {
            return false;
        }

        $schema = $result['schema'] ?? null;
        $schemaVersion = $result['schema_version'] ?? null;

        return $schema === IntelPointerProjection::SCHEMA
            || $schema === TechSpecReview::SCHEMA_VERSION
            || $schemaVersion === 'tech_spec_summary/1';
    }
}

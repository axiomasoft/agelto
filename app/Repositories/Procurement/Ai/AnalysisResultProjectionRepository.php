<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Ai\Extraction\StoredExtractionResult;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/** Accepted result/review projections only. WorkFinalizer owns the surrounding guarded commit. */
final readonly class AnalysisResultProjectionRepository
{
    public function screening(AnalysisRunSnapshot $run, StoredScreeningResult $result, AiDocumentType $documentType): int
    {
        return $this->store(
            $run, AnalysisStep::Screening, CanonicalJson::encode($result->toArray()), $documentType->value,
            checkRetention: $documentType !== AiDocumentType::Estimate
                && in_array($result->decision->disposition, [ScreeningDisposition::Ignore, ScreeningDisposition::Retain], true),
        );
    }

    public function extraction(AnalysisRunSnapshot $run, ContentHash $digest): int
    {
        return $this->activateExtractionLocked($run, $digest, ProcessUuid::derived('auto-publish:'.$run->id->value));
    }

    public function activateExtractionLocked(AnalysisRunSnapshot $run, ContentHash $digest, ProcessUuid $activationCommandId): int
    {
        $reviewMeta = $this->resolveExtractionReviewMeta($run);
        $result = new StoredExtractionResult(
            runId: $run->id,
            publicationDigest: $digest,
            needsReview: $reviewMeta['needs_review'],
            branchReason: $reviewMeta['branch_reason'],
            secondOpinion: $reviewMeta['second_opinion'],
        );

        return $this->store($run, AnalysisStep::Extraction, CanonicalJson::encode($result->toArray()),
            AiDocumentType::Estimate->value, ProcessUuid::derived('activated-analysis:'.$activationCommandId->value));
    }

    public function activateIntelPointerLocked(
        AnalysisRunSnapshot $run,
        AiDocumentType $documentType,
        IntelPointerProjection $pointer,
        ProcessUuid $activationCommandId,
    ): int {
        if ($documentType === AiDocumentType::Estimate || $documentType === AiDocumentType::Unknown) {
            throw new InvalidArgumentException('Intel pointer projection is only allowed for non-estimate document types.');
        }
        if ($pointer->documentType !== $documentType) {
            throw new InvalidArgumentException('Intel pointer projection document_type mismatch.');
        }

        return $this->store(
            $run,
            AnalysisStep::Extraction,
            $pointer->toJson(),
            $documentType->value,
            ProcessUuid::derived('activated-analysis:'.$activationCommandId->value),
        );
    }

    /**
     * Читает проекцию `prc_ai_analyses` по ID с явным ветвлением по `result['schema']` (D04 риск #1):
     * - `intel-pointer/1` -> `IntelPointerProjection`
     * - `document-extraction/1` -> `DocumentExtractionEnvelope`
     * - `schema_version === 3` (без `schema`) -> `StoredExtractionResult`
     * - legacy flat (без `schema` и не v3) -> `legacy_flat`
     *
     * @return array{
     *     analysis_id: int,
     *     uuid: string,
     *     document_version_id: int,
     *     analysis_run_id: ?string,
     *     step: AnalysisStep,
     *     document_type: AiDocumentType,
     *     superseded: bool,
     *     format: 'intel_pointer_v1'|'document_extraction_v1'|'stored_extraction_v3'|'legacy_flat',
     *     schema: ?string,
     *     pointer: ?IntelPointerProjection,
     *     extraction: ?StoredExtractionResult,
     *     envelope: ?DocumentExtractionEnvelope,
     *     legacy: ?array<string, mixed>
     * }|null
     */
    public function readProjection(int $analysisId): ?array
    {
        $row = LedgerRow::one(
            'SELECT id, uuid, document_version_id, analysis_run_id, step, document_type, result::text AS result_json, superseded_at
             FROM prc_ai_analyses
             WHERE id = ?',
            [$analysisId],
        );

        return $row === null ? null : $this->hydrateProjectionRow($row);
    }

    /**
     * Читает текущую активную проекцию (`superseded_at IS NULL`) для пары `(document_version_id, step)`.
     *
     * @return array{
     *     analysis_id: int,
     *     uuid: string,
     *     document_version_id: int,
     *     analysis_run_id: ?string,
     *     step: AnalysisStep,
     *     document_type: AiDocumentType,
     *     superseded: bool,
     *     format: 'intel_pointer_v1'|'document_extraction_v1'|'stored_extraction_v3'|'legacy_flat',
     *     schema: ?string,
     *     pointer: ?IntelPointerProjection,
     *     extraction: ?StoredExtractionResult,
     *     envelope: ?DocumentExtractionEnvelope,
     *     legacy: ?array<string, mixed>
     * }|null
     */
    public function readActiveProjection(int $documentVersionId, AnalysisStep $step = AnalysisStep::Extraction): ?array
    {
        $row = LedgerRow::one(
            'SELECT id, uuid, document_version_id, analysis_run_id, step, document_type, result::text AS result_json, superseded_at
             FROM prc_ai_analyses
             WHERE document_version_id = ? AND step = ? AND superseded_at IS NULL
             LIMIT 1',
            [$documentVersionId, $step->value],
        );

        return $row === null ? null : $this->hydrateProjectionRow($row);
    }

    /**
     * Явное ветвление по `result['schema']` для всех 4 форматов проекций.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     format: 'intel_pointer_v1'|'document_extraction_v1'|'stored_extraction_v3'|'legacy_flat',
     *     schema: ?string,
     *     pointer: ?IntelPointerProjection,
     *     extraction: ?StoredExtractionResult,
     *     envelope: ?DocumentExtractionEnvelope,
     *     legacy: ?array<string, mixed>
     * }
     */
    public static function decodeProjectionPayload(array $payload): array
    {
        if (array_key_exists('schema', $payload)) {
            $schema = $payload['schema'];
            if (! is_string($schema)) {
                throw new InvalidArgumentException('Extraction projection schema must be a string.');
            }

            return match ($schema) {
                IntelPointerProjection::SCHEMA => [
                    'format' => 'intel_pointer_v1',
                    'schema' => IntelPointerProjection::SCHEMA,
                    'pointer' => IntelPointerProjection::fromArray($payload),
                    'extraction' => null,
                    'envelope' => null,
                    'legacy' => null,
                ],
                DocumentExtractionEnvelope::SCHEMA_VERSION => [
                    'format' => 'document_extraction_v1',
                    'schema' => DocumentExtractionEnvelope::SCHEMA_VERSION,
                    'pointer' => null,
                    'extraction' => null,
                    'envelope' => DocumentExtractionEnvelope::fromArray($payload),
                    'legacy' => null,
                ],
                default => throw new InvalidArgumentException("Unsupported extraction projection schema: {$schema}."),
            };
        }

        if (($payload['schema_version'] ?? null) === StoredExtractionResult::SchemaVersion) {
            return [
                'format' => 'stored_extraction_v3',
                'schema' => 'stored-extraction/3',
                'pointer' => null,
                'extraction' => StoredExtractionResult::fromArray($payload),
                'envelope' => null,
                'legacy' => null,
            ];
        }

        return [
            'format' => 'legacy_flat',
            'schema' => null,
            'pointer' => null,
            'extraction' => null,
            'envelope' => null,
            'legacy' => $payload,
        ];
    }

    /**
     * @return array{
     *     analysis_id: int,
     *     uuid: string,
     *     document_version_id: int,
     *     analysis_run_id: ?string,
     *     step: AnalysisStep,
     *     document_type: AiDocumentType,
     *     superseded: bool,
     *     format: 'intel_pointer_v1'|'document_extraction_v1'|'stored_extraction_v3'|'legacy_flat',
     *     schema: ?string,
     *     pointer: ?IntelPointerProjection,
     *     extraction: ?StoredExtractionResult,
     *     envelope: ?DocumentExtractionEnvelope,
     *     legacy: ?array<string, mixed>
     * }|null
     */
    private function hydrateProjectionRow(LedgerRow $row): ?array
    {
        $rawResult = $row->nullableString('result_json');
        if ($rawResult === null) {
            return null;
        }

        try {
            $decoded = json_decode($rawResult, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new InvalidArgumentException('Corrupted JSON in prc_ai_analyses.result.', previous: $error);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Projection payload in prc_ai_analyses.result must be a JSON object.');
        }

        /** @var array<string, mixed> $payload */
        $payload = array_filter($decoded, is_string(...), ARRAY_FILTER_USE_KEY);
        $branch = self::decodeProjectionPayload($payload);
        $docTypeRaw = $row->nullableString('document_type');

        return [
            'analysis_id' => $row->int('id'),
            'uuid' => $row->string('uuid'),
            'document_version_id' => $row->int('document_version_id'),
            'analysis_run_id' => $row->nullableString('analysis_run_id'),
            'step' => AnalysisStep::from($row->string('step')),
            'document_type' => $docTypeRaw !== null ? (AiDocumentType::tryFrom($docTypeRaw) ?? AiDocumentType::Unknown) : AiDocumentType::Unknown,
            'superseded' => $row->nullableString('superseded_at') !== null,
            ...$branch,
        ];
    }

    /**
     * @return array{needs_review: ?bool, branch_reason: ?string, second_opinion: ?array<string, mixed>}
     */
    private function resolveExtractionReviewMeta(AnalysisRunSnapshot $run): array
    {
        $needsReview = null;
        $branchReason = null;
        $secondOpinion = null;

        $docSummaryRow = LedgerRow::one(
            'SELECT validation_summary::text AS summary FROM prc_analysis_document_results WHERE analysis_run_id=? LIMIT 1',
            [$run->id->value],
        );
        if ($docSummaryRow !== null && is_string($raw = $docSummaryRow->nullableString('summary'))) {
            $summary = json_decode($raw, true);
            if (is_array($summary)) {
                if (($summary['needs_review'] ?? false) === true) {
                    $needsReview = true;
                }
                if (is_string($summary['branch_reason'] ?? null) && trim($summary['branch_reason']) !== '') {
                    $branchReason = trim($summary['branch_reason']);
                }
                if (is_array($summary['second_opinion'] ?? null)) {
                    $secondOpinion = array_filter($summary['second_opinion'], is_string(...), ARRAY_FILTER_USE_KEY);
                }
            }
        }

        $estimates = DB::table('prc_estimates')
            ->where('analysis_run_id', $run->id->value)
            ->select(['validation_status', 'validation_notes'])
            ->get();

        foreach ($estimates as $estimate) {
            $status = is_string($estimate->validation_status ?? null) ? $estimate->validation_status : null;
            if (in_array($status, ['suspicious', 'invalid', 'arithmetic_discrepancy_flagged'], true)) {
                $needsReview = true;
                $branchReason ??= $status;
            }
            $rawNotes = $estimate->validation_notes ?? null;
            if (is_string($rawNotes) && $rawNotes !== '') {
                $notes = json_decode($rawNotes, true);
                if (is_array($notes) && ($notes['needs_review'] ?? false) === true) {
                    $needsReview = true;
                    if ($branchReason === null && is_string($notes['branch_reason'] ?? null) && trim($notes['branch_reason']) !== '') {
                        $branchReason = trim($notes['branch_reason']);
                    }
                }
            }
        }

        return [
            'needs_review' => $needsReview,
            'branch_reason' => $needsReview === true ? $branchReason : null,
            'second_opinion' => $secondOpinion,
        ];
    }

    private function store(
        AnalysisRunSnapshot $run,
        AnalysisStep $step,
        string $result,
        string $documentType,
        ?ProcessUuid $activation = null,
        bool $checkRetention = false,
    ): int {
        CallerTransaction::require('Accepted analysis result projection');
        $uuid = ($activation ?? ProcessUuid::derived('accepted-analysis:'.$run->id->value.':'.$step->value))->value;
        $old = LedgerRow::one('SELECT id,result::text AS result FROM prc_ai_analyses WHERE uuid=?', [$uuid]);
        if ($old !== null) {
            if (CanonicalJson::encode(json_decode($old->string('result'), flags: JSON_THROW_ON_ERROR)) !== $result) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }

            return $old->int('id');
        }
        // The version subject lock serializes accepted replacements; reviews and old results remain historical.
        $parent = LedgerRow::one('SELECT id FROM prc_ai_analyses WHERE document_version_id=? AND step=?
            AND superseded_at IS NULL', [$run->documentVersionId, $step->value]);
        DB::update('UPDATE prc_ai_analyses SET superseded_at=clock_timestamp(),updated_at=clock_timestamp()
            WHERE document_version_id=? AND step=? AND superseded_at IS NULL', [$run->documentVersionId, $step->value]);

        $id = DB::table('prc_ai_analyses')->insertGetId([
            'uuid' => $uuid, 'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
            'step' => $step->value, 'status' => 'succeeded', 'document_type' => $documentType, 'result' => $result,
            'provider' => $run->recipe->llm->provider, 'model' => $run->recipe->llm->model,
            'parent_analysis_id' => $parent?->int('id'),
            'review_status' => 'unreviewed',
            'finished_at' => DB::raw('clock_timestamp()'), 'created_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()'),
        ]);

        if ($checkRetention) {
            $this->scheduleRetentionCheck($run->documentVersionId);
        }

        return $id;
    }

    /** Одна вставка для обычного screening и reuse. Повторы и откаты не порождают новую попытку. */
    private function scheduleRetentionCheck(int $versionId): void
    {
        try {
            DB::afterCommit(static function () use ($versionId): void {
                try {
                    // Тестовый менеджер Laravel может вызвать callback до внешнего commit.
                    if (DB::transactionLevel() === 0) {
                        app(DocumentBlobEviction::class)->afterScreening($versionId);
                    }
                } catch (\Throwable $failure) {
                    self::reportDeferredCleanup($versionId, $failure);
                }
            });
        } catch (\Throwable $failure) {
            self::reportDeferredCleanup($versionId, $failure);
        }
    }

    private static function reportDeferredCleanup(int $versionId, \Throwable $failure): void
    {
        try {
            Log::warning('Document retention incomplete. Check marked blobs before reconciliation.', [
                'document_version_id' => $versionId,
                'failure_class' => $failure::class,
            ]);
        } catch (\Throwable) {
            // Отказ журналирования не должен инициировать повтор уже принятого анализа.
        }
    }
}

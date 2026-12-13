<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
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
        $result = new StoredExtractionResult($run->id, $digest);

        return $this->store($run, AnalysisStep::Extraction, CanonicalJson::encode($result->toArray()),
            'estimate', ProcessUuid::derived('activated-analysis:'.$activationCommandId->value));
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

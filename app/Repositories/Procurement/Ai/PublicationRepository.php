<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Execution\PublicationProgress;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Estimate\Publication\EstimateMaterializationRepository;
use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use App\Repositories\Procurement\Intelligence\Regions\RegionCheckpoint;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\Publication\EstimatePublisher;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use App\Services\Procurement\Process\Diagnostics\AnalysisDiagnosticsSandbox;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/** No transaction of its own. WorkFinalizer owns result, pointer, journal, outbox and slot release. */
final readonly class PublicationRepository implements StagePublicationPreparation, StageResultRepository
{
    public function __construct(private EstimatePublisher $publisher, private AnalysisRepository $analyses,
        private EstimateMaterializationRepository $writer, private AnalysisPromotionRepository $promotions,
        private ?ProcurementSiblingDeduplicator $deduplicator = null,
        private ?AnalysisDiagnosticsSandbox $diagnosticsSandbox = null) {}

    public function preparePublication(ValidatedStageResult $result): void
    {
        if ($result instanceof PublicationCompleted) {
            $this->publisher->preparePublication($result);
        }
    }

    public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
    {
        CallerTransaction::require('Publication progress');
        if (! $input instanceof PublicationInput || ! $progress instanceof PublicationProgress) {
            throw new \InvalidArgumentException('Publication progress binding mismatch.');
        }
    }

    public function storeResult(WorkInput $input, ValidatedStageResult $result): array
    {
        CallerTransaction::require('Validated estimate publication');
        if (! $input instanceof PublicationInput || ! $result instanceof PublicationCompleted || $this->publisher->result($input) != new PublicationCompleted($result->runId, $result->recipeHash, $result->generation, $result->digest)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $roleCandidate = AnalysisRunRole::Candidate->value;
        $run = LedgerRow::one("SELECT r.*,v.published_analysis_run_id,d.procurement_id,d.platform_id,encode(publication_digest,'hex') AS digest
            FROM prc_analysis_runs r JOIN prc_document_versions v ON v.id=r.document_version_id JOIN prc_documents d ON d.id=v.document_id
            WHERE r.id=? AND d.current_version_id=v.id AND d.head_generation=r.expected_document_head_generation
              AND (r.run_role='{$roleCandidate}' OR (v.current_analysis_run_id=r.id AND v.analysis_generation=r.expected_analysis_generation))", [$input->analysisRunId->value])
            ?? throw new PublicationBlocked(BlockedReason::ChunkConflict);
        $repairs = new AssembledRepairRepository;
        if ($result->repairPlan !== null && $run->string('publication_status') === PublicationStatus::Unpublished->value) {
            return [$repairs->scheduleLocked($input, $result)];
        }
        if (! $repairs->ready($input)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        if ($this->materializeLocked($input, $result, $run) && $run->string('run_role') === AnalysisRunRole::Default->value) {
            $this->activatePrimaryLocked($input, $result, $run);
            $procurementId = $run->nullableInt('procurement_id');
            if ($procurementId !== null) {
                ($this->deduplicator ?? new ProcurementSiblingDeduplicator)->deduplicateEstimatesForProcurementLocked($procurementId);
            }
        }

        return [];
    }

    private function materializeLocked(PublicationInput $input, PublicationCompleted $result, LedgerRow $run): bool
    {
        $regional = $run->nullableString('analysis_track') === RegionEstimates::VERSION;
        if ($run->string('publication_status') === PublicationStatus::Published->value) {
            if ($run->nullableString('digest') !== $result->digest->hex) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }

            if ($regional) {
                RegionCheckpoint::commitLocked($input->analysisRunId->value, replay: true);
            }

            return false;
        }
        // Гейт выполняется повторно под блокировкой версии до записи и смены указателя.
        $documents = $this->publisher->materialization($input, $run->nullableInt('procurement_id'), $run->nullableInt('platform_id'));
        $autoActivate = true;
        foreach ($documents as $estimate) {
            $autoActivate = $autoActivate && ! $estimate->requiresCoverageReview;
            $this->writer->writeEstimate($estimate);
        }
        (new PipelineRunStateRepository)->deleteRunState($input->analysisRunId->value, 'attached_slice_result');
        if (DB::update("UPDATE prc_analysis_runs SET publication_status='".PublicationStatus::Published->value."',publication_digest=decode(?,'hex') WHERE id=? AND publication_status='".PublicationStatus::Unpublished->value."' AND generation=?",
            [$result->digest->hex, $input->analysisRunId->value, $input->resultGeneration]) !== 1) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        if ($regional) {
            RegionCheckpoint::commitLocked($input->analysisRunId->value);
        }
        if (Config::boolean('intel.ir.enabled')) {
            EstimatePublicationReceipt::recordLocked($input->analysisRunId->value);
        }
        ($this->diagnosticsSandbox ?? new AnalysisDiagnosticsSandbox)->scheduleCleanupAfterCommit($input->analysisRunId->value);

        return $autoActivate;
    }

    private function activatePrimaryLocked(PublicationInput $input, PublicationCompleted $result, LedgerRow $run): void
    {
        $versionId = $run->int('document_version_id');
        // The default screening work is created with the run under the same version lock.
        if (LedgerRow::one("SELECT p.id FROM prc_analysis_promotions p WHERE p.document_version_id=?
            AND p.reason NOT IN ('auto_initial_publish','auto_publish')
            AND p.occurred_at >= coalesce((SELECT min(w.created_at) FROM prc_process_work w
                WHERE (w.stage='".StageCode::Screening->value."' AND w.document_version_id=p.document_version_id AND w.input_revision=?)
                   OR (w.stage='".StageCode::Extraction->value."' AND w.analysis_run_id=?)), '-infinity'::timestamptz) LIMIT 1",
            [$versionId, $run->int('expected_analysis_generation'), $run->string('id')]) !== null) {
            return;
        }
        $previous = $run->nullableString('published_analysis_run_id');
        $this->promotions->activateLocked($this->analyses->getRun($input->analysisRunId), $result->digest,
            ProcessUuid::derived('auto-publish:'.$input->analysisRunId->value), $previous,
            $this->promotions->currentSelectionRevisionLocked($versionId) + 1, null, $previous === null ? 'auto_initial_publish' : 'auto_publish');
    }
}

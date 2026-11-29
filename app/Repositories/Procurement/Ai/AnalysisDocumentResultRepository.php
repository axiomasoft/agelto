<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisDocumentResultRepository
{
    public function __construct(private AnalysisRepository $analyses, private AnalysisRequestRepository $requests) {}

    public function storeLocked(DocumentExtractionInput $input, DocumentExtractionCompleted $result): PublicationInput
    {
        CallerTransaction::require('Attached document extraction finalization');
        $run = $this->analyses->getRun($input->analysisRunId);
        $physical = $result->physicalCallId->value;
        $link = $this->requests->physicalForInput($physical, $run, $input);
        if ($link === null || $run->inputMode !== AnalysisInputMode::AttachedDocumentDialogue || $run->recipe->hash != $input->recipeHash) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $inserted = DB::affectingStatement("INSERT INTO prc_analysis_document_results(analysis_run_id,recipe_hash,physical_call_id,
            remote_job_id,source_blob_sha256,output_hash,canonical_payload,canonical_payload_schema_version,validation_summary)
            SELECT r.id,r.recipe_hash,c.physical_call_id,a.remote_job_id,b.content_hash,decode(?,'hex'),?::jsonb,1,?::jsonb
            FROM prc_analysis_runs r JOIN prc_document_versions v ON v.id=r.document_version_id
            JOIN prc_document_blobs b ON b.id=v.blob_id JOIN llm_provider_calls c ON c.physical_call_id=?
            JOIN llm_async_operations a ON a.physical_call_id=c.physical_call_id
            WHERE r.id=? AND r.recipe_hash=decode(?,'hex') AND b.content_hash=decode(?,'hex')
              AND c.receipt_state='verified' AND c.outcome='success' AND a.remote_job_id=? AND a.remote_status='completed'",
            [$result->outputHash->hex, $result->canonicalJson, CanonicalJson::encode(['notes' => [AttachedEstimateContract::COVERAGE_NOTE]]),
                $physical, $run->id->value, $input->recipeHash->hex, $result->sourceHash->hex, $result->remoteJobId->value]);
        if ($inserted !== 1) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $this->requests->consumeLocked($link->workId, $physical);

        return new PublicationInput($run->id, $input->recipeHash, $run->generation);
    }

    public function get(AnalysisRunSnapshot $run): LedgerRow
    {
        return LedgerRow::one("SELECT canonical_payload::text, remote_job_id, encode(source_blob_sha256,'hex') AS source_hash,
            encode(output_hash,'hex') AS output_hash FROM prc_analysis_document_results
            WHERE analysis_run_id=? AND recipe_hash=decode(?,'hex') AND canonical_payload_schema_version=1", [$run->id->value, $run->recipe->hash->hex])
            ?? throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Analyzers\Estimate;

use App\Enums\Llm\BudgetReservationState;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Platform\Platform;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

final readonly class EvaluationRepository
{
    public function settledAmount(string $reservationId): mixed
    {
        return DB::table('llm_budget_reservations')->where('id', $reservationId)->value('settled_amount');
    }

    public function storageDomain(string $key): ?LedgerRow
    {
        return LedgerRow::one('SELECT id FROM prc_storage_domains WHERE domain_key = ?', [$key]);
    }

    public function createDocumentLocked(string $filename): Document
    {
        $platform = Platform::withoutGlobalScopes()->firstOrCreate(
            ['code' => 'cli_eval'],
            [
                'uuid' => (string) Str::uuid(),
                'name' => 'CLI Evaluation',
                'base_url' => 'https://localhost',
                'is_active' => false,
                'is_public' => false,
            ],
        );
        $document = Document::query()->create([
            'uuid' => (string) Str::uuid(),
            'procurement_id' => null,
            'platform_id' => $platform->id,
            'title' => $filename,
            'status' => DocumentStatus::Discovered,
        ]);
        DB::select('SELECT id FROM prc_documents WHERE id = ? FOR UPDATE', [$document->id]);

        return $document;
    }

    public function lockVersion(int $id): void
    {
        DB::select('SELECT id FROM prc_document_versions WHERE id = ? FOR UPDATE', [$id]);
    }

    public function committedBudget(string $runId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT COALESCE(SUM(CASE WHEN b.state = '".BudgetReservationState::Settled->value."' THEN COALESCE(b.settled_amount, 0)
                                       WHEN b.state = '".BudgetReservationState::Reserved->value."' THEN b.upper_bound ELSE 0 END), 0) AS committed
             FROM prc_analysis_llm_requests r
             JOIN llm_provider_calls c ON c.physical_call_id = r.physical_call_id
             JOIN llm_budget_reservations b ON b.id = c.reservation_id
             WHERE r.analysis_run_id = ?",
            [$runId],
        );
    }

    public function dispatch(string $id): LedgerRow
    {
        return LedgerRow::one('SELECT dispatch_generation FROM prc_process_work WHERE id = ?', [$id])
            ?? throw new \RuntimeException('Persisted CLI work item is missing.');
    }

    public function work(string $id): ?LedgerRow
    {
        return LedgerRow::one('SELECT state FROM prc_process_work WHERE id = ?', [$id]);
    }

    public function logicalRequest(string $logicalKey): ?ProviderRow
    {
        return ProviderRow::one(
            "SELECT logical_request_id, state, consumer_correlation_id, context_json::text AS context_json
             FROM llm_provider_requests
             WHERE logical_key = decode(?, 'hex')",
            [$logicalKey],
        );
    }

    public function latestCall(string $requestId): ?ProviderRow
    {
        return ProviderRow::one(
            'SELECT physical_call_id FROM llm_provider_calls WHERE logical_request_id = ? ORDER BY ordinal DESC LIMIT 1',
            [$requestId],
        );
    }

    public function activeBlob(string $id): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT disk, object_key, size_bytes, encode(content_hash, 'hex') AS blob_hash
             FROM prc_document_blobs
             WHERE id = ? AND deletion_marked_at IS NULL",
            [$id],
        );
    }

    /** @return Collection<int,Estimate> */
    public function orderedEstimates(Analysis $analysis): Collection
    {
        return $analysis->estimates()
            ->with(['sections', 'items.resources', 'totals'])
            ->orderBy('ordinal')
            ->get();
    }

    public function hasAppliedCorrection(Analysis $analysis): bool
    {
        return Correction::query()
            ->where('analysis_id', $analysis->parent_analysis_id)
            ->whereNotNull('applied_at')
            ->exists();
    }

    /** @return LazyCollection<int,Estimate> */
    public function forFieldAudit(): LazyCollection
    {
        return Estimate::query()
            ->select(['id', 'passport'])
            ->with(['items:id,estimate_id,source_position_number,code,name,unit,quantity'])
            ->lazy();
    }

    /** @param list<string> $onlyCodes
     * @return Collection<int,DatasetExample> */
    public function extractionExamples(array $onlyCodes, ?int $limit): Collection
    {
        $query = DatasetExample::query()->where('task', AnalysisStep::Extraction->value)->with(['fixture', 'documentVersion']);
        if ($onlyCodes !== []) {
            $query->whereHas('fixture', fn ($q) => $q->whereIn('code', $onlyCodes));
        }
        if ($limit !== null) {
            $query->limit(max(0, $limit));
        }

        return $query->orderBy('id')->get();
    }

    public function latestRepresentation(int $id, string $variant): ?DocumentRepresentation
    {
        return DocumentRepresentation::query()->where('document_version_id', $id)->where('kind', $variant)->orderByDesc('id')->first();
    }
}

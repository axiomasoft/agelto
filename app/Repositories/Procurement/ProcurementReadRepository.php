<?php

declare(strict_types=1);

namespace App\Repositories\Procurement;

use App\Dto\Procurement\Acquisition\Control\ProcurementIdentity;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Award;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementParty;
use App\Models\Procurement\ProcurementRevision;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class ProcurementReadRepository
{
    public function findProcurement(ProcurementIdentity $identity, bool $lock = false): ?Procurement
    {
        $procurement = Procurement::query()
            ->where('platform_id', $identity->platformId)
            ->where('source_identity_type', $identity->source->type->value)
            ->where('source_identity_value', $identity->source->value->value)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
        if ($procurement !== null && $procurement->registry_id !== $identity->registryId) {
            throw new \LogicException('Primary identity belongs to a different registry.');
        }

        return $procurement;
    }

    public function findLatestRevision(int $procurementId): ?ProcurementRevision
    {
        return ProcurementRevision::query()
            ->where('procurement_id', $procurementId)
            ->orderByDesc('revision_number')
            ->first();
    }

    /**
     * Ревизия, действовавшая на дату X: последняя с `detected_at <= $asOf` (чек-лист §11 «Состояние на дату X»).
     */
    public function findRevisionAsOf(int $procurementId, Carbon $asOf): ?ProcurementRevision
    {
        return ProcurementRevision::query()
            ->where('procurement_id', $procurementId)
            ->where('detected_at', '<=', $asOf)
            ->orderByDesc('detected_at')
            ->orderByDesc('revision_number')
            ->first();
    }

    public function lockSubject(int $id): void
    {
        Procurement::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function transactionId(): string
    {
        return LedgerRow::one('SELECT txid_current()::text AS id')?->string('id')
            ?? throw new \LogicException('Missing transaction identity.');
    }

    /** @param Builder<Model> $query
     * @return Builder<Model>
     */
    public function withLatestDetail(Builder $query): Builder
    {
        /** @var Builder<Procurement> $baseQuery */
        $baseQuery = $query;

        $latestDetailWork = DB::table('prc_process_work')
            ->select(['state as detail_work_state', 'reason_code as detail_work_reason_code', 'due_at as detail_work_due_at'])
            ->whereColumn(first: 'procurement_id', operator: '=', second: 'prc_procurements.id')
            ->where(column: 'stage', operator: '=', value: StageCode::Detail->value)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1);

        $latestPublishedSnapshot = DB::table('prc_detail_snapshots')
            ->select('created_at as detail_fetched_at')
            ->whereColumn(first: 'procurement_id', operator: '=', second: 'prc_procurements.id')
            ->where(column: 'part_key', operator: 'like', value: '%:published')
            ->where(column: 'completeness', operator: '=', value: 'complete')
            ->orderByDesc('created_at')
            ->limit(1);

        // Eloquent builder calls mutate and return the same instance, so the scoped query is $query itself.
        $baseQuery->publicPlatform()->with(['registry.platform', 'customer'])
            ->withCount([
                'documents' => fn (Builder $query): Builder => $query->whereNull('removed_at'),
                'estimates',
            ])
            ->addSelect(['prc_procurements.*', 'detail_work.*', 'published_snapshot.detail_fetched_at'])
            ->leftJoinLateral(query: $latestDetailWork, as: 'detail_work')
            ->leftJoinLateral(query: $latestPublishedSnapshot, as: 'published_snapshot')
            ->withCasts(['detail_fetched_at' => 'datetime', 'detail_work_due_at' => 'datetime']);

        return $query;
    }

    /** @return Builder<Procurement> */
    public function publicProcurements(): Builder
    {
        return Procurement::query()->publicPlatform();
    }

    /** @param Builder<Procurement> $query
     * @return Builder<Procurement>
     */
    public function forOrganization(Builder $query, ?int $organizationId): Builder
    {
        if ($organizationId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('prc_procurements.id', ProcurementParty::query()
            ->select('procurement_id')->where('organization_id', $organizationId));
    }

    public function fresh(Procurement $procurement): ?Procurement
    {
        return $procurement->fresh();
    }

    public function firstWinningAward(Procurement $procurement): ?Award
    {
        return $procurement->awards()->whereNotNull('winner_org_id')->first();
    }

    public function refresh(Procurement $procurement): Procurement
    {
        return $procurement->refresh();
    }

    public function previousRevision(Procurement $owner, ProcurementRevision $record, Carbon $detectedAt): ?ProcurementRevision
    {
        return $owner->revisions()
            ->reorder()
            ->where('detected_at', '<=', $detectedAt)
            ->where('revision_number', '<', $record->revision_number)
            ->orderByDesc('revision_number')
            ->first();
    }
}

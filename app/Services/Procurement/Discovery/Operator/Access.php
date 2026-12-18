<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Operator;

use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Models\Procurement\Discovery\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Services\Procurement\Discovery\Execution\Admission;
use AzGuard\Filament\Authorization\FilamentGate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class Access
{
    public static function allows(string $action): bool
    {
        if (! Admission::enabled()) {
            return false;
        }
        $user = Auth::user();

        return $user instanceof User && $user->hasPermission('document_discovery.'.$action, panelId: 'admin');
    }

    public static function actor(string $action): int
    {
        $id = Auth::id();
        abort_unless(is_int($id) && self::allows('view_any') && self::allows('view') && self::allows($action), 403);

        return $id;
    }

    // One row per version. Follow the actual archive parents, never today's document head.
    public static function versions(): Query
    {
        self::actor('view');
        $documents = FilamentGate::visible(DocumentResource::class, Document::query()->publicPlatform()->whereNull('removed_at'));
        $purchases = ProcurementResource::ownerVisibilityQuery()->select('prc_procurements.id', 'prc_procurements.platform_id');

        return DB::table('prc_document_versions as v')
            ->joinSub($documents->select('id', 'platform_id', 'current_version_id', 'parent_document_id'), 'd', 'd.id', 'v.document_id')
            ->selectRaw("v.id,v.document_id,v.filename,v.extension,v.mime,v.size_bytes,d.platform_id,d.current_version_id,encode(v.content_hash,'hex') as hash")
            ->selectSub(DB::query()->fromSub($purchases, 'p')
                ->join('prc_procurement_documents as l', 'l.procurement_id', 'p.id')
                ->whereColumn('p.platform_id', 'd.platform_id')->whereNull('l.removed_at')
                ->whereRaw(<<<'SQL'
                    l.document_id IN (
                        WITH RECURSIVE parents AS (
                            SELECT v.document_id AS id,d.parent_document_id,v.parent_version_id,0 AS depth
                            UNION ALL
                            SELECT a.id,a.parent_document_id,b.parent_version_id,s.depth+1
                            FROM parents s JOIN prc_documents a ON a.id=s.parent_document_id
                            JOIN prc_document_versions b ON b.id=s.parent_version_id AND b.document_id=a.id
                            WHERE s.depth<10 AND a.removed_at IS NULL AND a.platform_id=d.platform_id
                        ) SELECT id FROM parents
                    )
                    SQL)
                ->selectRaw("coalesce(jsonb_agg(distinct p.id order by p.id),'[]'::jsonb)"), 'purchases');
    }

    /** @return Builder<Analysis> */
    public static function analyses(): Builder
    {
        return self::scope(Analysis::query());
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    public static function scope(Builder $query): Builder
    {
        return $query->joinSub(self::versions(), 'source', 'source.id', 'discovery.analyses.document_version_id')
            ->join('discovery.jobs as j', 'j.id', 'discovery.analyses.job_id')
            ->whereRaw("source.hash=j.content_hash AND source.size_bytes=j.size_bytes AND j.scope->>'document'=source.document_id::text
                AND source.hash=discovery.analyses.source_snapshot->>'hash'
                AND source.purchases @> (discovery.analyses.source_snapshot->'procurements')
                AND (source.purchases <> '[]'::jsonb OR j.selection_reason='manual')")
            ->select('discovery.analyses.*', 'source.filename', 'source.document_id', 'source.hash', 'source.purchases');
    }
}

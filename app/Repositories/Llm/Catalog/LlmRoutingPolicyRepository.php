<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Catalog;

use App\Models\Llm\LlmRoutingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final readonly class LlmRoutingPolicyRepository
{
    /**
     * Возвращает активные политики маршрутизации для (document_type, purpose, complexity_tier, pageCount),
     * упорядоченные по приоритету: точный document_type -> 'any', точный complexity_tier -> 'any', priority ASC.
     *
     * @return Collection<int, LlmRoutingPolicy>
     */
    public function candidatesFor(string $docType, string $purpose, string $tier, int $pageCount = 1): Collection
    {
        $purposeCandidates = [$purpose];
        if (in_array($purpose, ['passport', 'rows', 'totals', 'attached_full'], true)) {
            $purposeCandidates[] = 'extraction';
        }
        $purposeCandidates = array_values(array_unique($purposeCandidates));

        return LlmRoutingPolicy::query()
            ->with(['model', 'pinnedAccount'])
            ->where('is_active', true)
            ->whereIn('purpose', $purposeCandidates)
            ->whereIn('document_type', array_values(array_unique([$docType, 'any'])))
            ->whereIn('complexity_tier', array_values(array_unique([$tier, 'any'])))
            ->where(static function (Builder $query) use ($pageCount): void {
                $query->whereNull('min_pages')->orWhere('min_pages', '<=', $pageCount);
            })
            ->where(static function (Builder $query) use ($pageCount): void {
                $query->whereNull('max_pages')->orWhere('max_pages', '>=', $pageCount);
            })
            ->whereHas('model', static function (Builder $modelQuery): void {
                $modelQuery->where('is_active', true);
            })
            ->orderByRaw('CASE WHEN document_type = ? THEN 0 ELSE 1 END', [$docType])
            ->orderByRaw('CASE WHEN complexity_tier = ? THEN 0 ELSE 1 END', [$tier])
            ->orderByRaw('CASE WHEN min_pages IS NOT NULL AND max_pages IS NOT NULL THEN 0 WHEN min_pages IS NOT NULL OR max_pages IS NOT NULL THEN 1 ELSE 2 END')
            ->orderByRaw('(COALESCE(max_pages, 2147483647) - COALESCE(min_pages, 1)) ASC')
            ->orderBy('priority')
            ->orderByRaw('CASE WHEN purpose = ? THEN 0 ELSE 1 END', [$purpose])
            ->orderBy('id')
            ->get();
    }
}

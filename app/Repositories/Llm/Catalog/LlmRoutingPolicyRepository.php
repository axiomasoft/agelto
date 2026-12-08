<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Catalog;

use App\Models\Llm\LlmRoutingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final readonly class LlmRoutingPolicyRepository
{
    /**
     * @return list<string>
     */
    public static function purposeCandidatesFor(string $purpose): array
    {
        $purposeCandidates = [$purpose];
        if (in_array($purpose, ['passport', 'rows', 'totals', 'attached_full'], true)) {
            $purposeCandidates[] = 'extraction';
        }

        return array_values(array_unique($purposeCandidates));
    }

    /**
     * Shared production matching predicates (document_type, purpose, complexity_tier, page range).
     *
     * @param  Builder<LlmRoutingPolicy>  $query
     */
    public static function applyRequestPredicates(Builder $query, string $docType, string $purpose, string $tier, int $pageCount): void
    {
        $query
            ->whereIn('purpose', self::purposeCandidatesFor($purpose))
            ->whereIn('document_type', array_values(array_unique([$docType, 'any'])))
            ->whereIn('complexity_tier', array_values(array_unique([$tier, 'any'])))
            ->where(static function (Builder $sub) use ($pageCount): void {
                $sub->whereNull('min_pages')->orWhere('min_pages', '<=', $pageCount);
            })
            ->where(static function (Builder $sub) use ($pageCount): void {
                $sub->whereNull('max_pages')->orWhere('max_pages', '>=', $pageCount);
            });
    }

    /**
     * Evaluates the shared production matching predicates against an individual policy instance
     * (used by candidate-policy resolution where only `is_active` is relaxed).
     */
    public static function policyMismatchReason(LlmRoutingPolicy $policy, string $docType, string $purpose, string $tier, int $pageCount): ?string
    {
        if (! in_array($policy->document_type, array_values(array_unique([$docType, 'any'])), true)) {
            return 'policy_document_type_mismatch';
        }

        if (! in_array($policy->purpose, self::purposeCandidatesFor($purpose), true)) {
            return 'policy_purpose_mismatch';
        }

        if (! in_array($policy->complexity_tier, array_values(array_unique([$tier, 'any'])), true)) {
            return 'policy_complexity_tier_mismatch';
        }

        if (($policy->min_pages !== null && $policy->min_pages > $pageCount)
            || ($policy->max_pages !== null && $policy->max_pages < $pageCount)) {
            return 'policy_page_range_mismatch';
        }

        return null;
    }

    /**
     * Возвращает активные политики маршрутизации для (document_type, purpose, complexity_tier, pageCount),
     * упорядоченные по приоритету: точный document_type -> 'any', точный complexity_tier -> 'any', priority ASC.
     *
     * @return Collection<int, LlmRoutingPolicy>
     */
    public function candidatesFor(string $docType, string $purpose, string $tier, int $pageCount = 1): Collection
    {
        $query = LlmRoutingPolicy::query()
            ->with(['model', 'pinnedAccount'])
            ->where('is_active', true);

        self::applyRequestPredicates($query, $docType, $purpose, $tier, $pageCount);

        return $query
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

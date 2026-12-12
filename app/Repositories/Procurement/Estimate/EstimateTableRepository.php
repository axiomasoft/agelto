<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Models\Procurement\Estimate\Estimate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class EstimateTableRepository
{
    /** @return Builder<Estimate> */
    public function publicEstimates(): Builder
    {
        return Estimate::query()->publicPlatform();
    }

    private const string FORMAT = "COALESCE(NULLIF(lower(ltrim(trim(v.extension), '.')), ''), NULLIF(lower(ltrim(trim(d.extension), '.')), ''))";

    /** @param Builder<Estimate> $query
     * @return array<int|string,string>
     */
    public function formats(Builder $query): array
    {
        $extensionExpr = self::FORMAT;

        return $query
            ->toBase()
            ->join('prc_document_versions as v', 'v.id', '=', 'prc_estimates.document_version_id')
            ->join('prc_documents as d', 'd.id', '=', 'v.document_id')
            ->selectRaw("{$extensionExpr} as format_key, upper({$extensionExpr}) as format_label")
            ->whereRaw("{$extensionExpr} IS NOT NULL")
            ->distinct()
            ->orderBy('format_key')
            ->pluck('format_label', 'format_key')
            ->map(static fn (mixed $label): string => is_string($label)
                ? $label
                : throw new \UnexpectedValueException('Ожидалось строковое название варианта.'))
            ->all();
    }

    /** @param Builder<Estimate> $query
     * @param  array<array-key,mixed>  $formats
     */
    public function filterFormats(Builder $query, array $formats): void
    {
        $extensionExpr = self::FORMAT;
        $query->whereExists(static function (QueryBuilder $sub) use ($extensionExpr, $formats): void {
            $sub->selectRaw('1')
                ->from('prc_document_versions as v')
                ->join('prc_documents as d', 'd.id', '=', 'v.document_id')
                ->whereColumn('v.id', 'prc_estimates.document_version_id')
                ->whereIn(DB::raw($extensionExpr), $formats);
        });
    }

    public function promoted(Estimate $owner, string $targetRunId): ?Estimate
    {
        return Estimate::query()
            ->where('document_version_id', $owner->document_version_id)
            ->where('analysis_run_id', $targetRunId)
            ->orderByRaw('CASE WHEN ordinal = ? THEN 0 ELSE 1 END', [$owner->ordinal])
            ->orderBy('ordinal')
            ->orderBy('id')
            ->first();
    }

    /** @param Builder<Estimate> $query
     * @return Collection<string,int>
     */
    public function validationCounts(Builder $query): Collection
    {
        return $query->primary()->nonDuplicate()
            ->selectRaw('validation_status, count(*) AS total')
            ->groupBy('validation_status')
            ->pluck('total', 'validation_status')
            ->mapWithKeys(static function (mixed $total, int|string $status): array {
                if (! is_string($status) || ! is_numeric($total)) {
                    throw new \UnexpectedValueException('Некорректный агрегат статусов проверки смет.');
                }

                return [$status => (int) $total];
            });
    }

    /** @param Builder<Estimate> $visible */
    public function requireVisible(Builder $visible, int $id): Estimate
    {
        return $visible->findOrFail($id);
    }
}

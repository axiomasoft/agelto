<?php

declare(strict_types=1);

namespace App\Services\Procurement\Estimate;

use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use AzGuard\Filament\Authorization\FilamentGate;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Computes canonical procurement-level estimate aggregates using exact PHP BCMath.
 *
 * Strictly excludes:
 * - Superseded / non-primary / non-current-version estimates
 * - Duplicate sibling estimates (`duplicate_of_estimate_id IS NOT NULL`)
 * - Bill of quantities (`vor` / `vor_3_01`)
 * - Cumulative certificates (`ks3` / `ks3_okud_0322001` / `non_additive_with_estimates`)
 */
final readonly class ProcurementEstimateSummaryService
{
    public const string UNKNOWN_CURRENCY = 'UNKNOWN';

    /**
     * @return array{
     *     canonical_total: ?string,
     *     canonical_totals_by_currency: array<string, string>,
     *     incomplete_currencies: list<string>,
     *     comparable_currency_total: ?string,
     *     currency: string,
     *     initial_price: ?string,
     *     variance_amount: ?string,
     *     variance_percent: ?string,
     *     included_count: int,
     *     excluded_duplicate_count: int,
     *     excluded_vor_count: int,
     *     excluded_ks3_count: int,
     *     discrepancy_flagged_count: int,
     *     tax_regimes: list<TaxRegime>,
     *     track_counts: array<string, int>,
     *     dedup_documents_count: int,
     *     reused_documents_count: int,
     *     prepare_reused_documents_count: int,
     *     analysis_reused_documents_count: int,
     *     estimates: list<array{
     *         id: int,
     *         title: string,
     *         estimate_number: ?string,
     *         document_title: ?string,
     *         total_amount: ?string,
     *         currency: string,
     *         validation_status: string,
     *         tax_regime: ?string,
     *         included_in_total: bool,
     *         exclusion_reason: ?string,
     *     }>,
     * }
     */
    public function summarize(Procurement $procurement): array
    {
        $procurementCurrency = is_string($procurement->currency) && trim($procurement->currency) !== ''
            ? strtoupper(trim($procurement->currency))
            : self::UNKNOWN_CURRENCY;
        $initialPrice = $this->normalizeDecimal($procurement->initial_price);

        if (! $procurement->exists) {
            return [
                'canonical_total' => null,
                'canonical_totals_by_currency' => [],
                'incomplete_currencies' => [],
                'comparable_currency_total' => null,
                'currency' => $procurementCurrency,
                'initial_price' => $initialPrice,
                'variance_amount' => null,
                'variance_percent' => null,
                'included_count' => 0,
                'excluded_duplicate_count' => 0,
                'excluded_vor_count' => 0,
                'excluded_ks3_count' => 0,
                'discrepancy_flagged_count' => 0,
                'tax_regimes' => [],
                'track_counts' => [],
                'dedup_documents_count' => 0,
                'reused_documents_count' => 0,
                'prepare_reused_documents_count' => 0,
                'analysis_reused_documents_count' => 0,
                'estimates' => [],
            ];
        }

        if (EstimateResource::canViewAny()) {
            /** @var EloquentCollection<int, Estimate> $estimates */
            $estimates = FilamentGate::visible(
                EstimateResource::class,
                Estimate::query()->publicPlatform(),
            )
                ->primary()
                ->with(['documentVersion:id,document_id', 'analysisRun'])
                ->where('procurement_id', $procurement->id)
                ->whereHas('documentVersion.document', static function ($documents): void {
                    $documents->whereNull('removed_at')
                        ->whereColumn('prc_documents.current_version_id', 'prc_document_versions.id');
                })
                ->orderBy('id')
                ->get();
        } else {
            /** @var EloquentCollection<int, Estimate> $estimates */
            $estimates = new EloquentCollection;
        }

        $visibleDocumentTitles = $this->visibleDocumentTitles($estimates);
        $singleRootTotals = $this->singleRootTotalFallbacks($estimates);

        /** @var array<string, numeric-string> $totalsByCurrency */
        $totalsByCurrency = [];
        /** @var array<string, true> $incompleteCurrencyMap */
        $incompleteCurrencyMap = [];
        /** @var array<string, true> $includedCurrencyMap */
        $includedCurrencyMap = [];
        $includedCount = 0;
        $excludedDuplicateCount = 0;
        $excludedVorCount = 0;
        $excludedKs3Count = 0;
        $discrepancyFlaggedCount = 0;
        /** @var array<string, TaxRegime> $taxRegimes */
        $taxRegimes = [];
        $rows = [];

        foreach ($estimates as $estimate) {
            $exclusion = $this->exclusionReason($estimate);
            $amount = $this->normalizeDecimal($estimate->total_amount);
            if ($amount === null && isset($singleRootTotals[(int) $estimate->id])) {
                $amount = $singleRootTotals[(int) $estimate->id];
            }
            $estimateCurrency = is_string($estimate->currency) && trim($estimate->currency) !== ''
                ? strtoupper(trim($estimate->currency))
                : self::UNKNOWN_CURRENCY;

            if ($estimate->validation_status === EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value) {
                $discrepancyFlaggedCount++;
            }

            $regime = $this->resolveTaxRegime($estimate);
            if ($regime !== null) {
                $taxRegimes[$regime->value] = $regime;
            }

            if ($exclusion === null) {
                $includedCount++;
                $includedCurrencyMap[$estimateCurrency] = true;
                if ($amount !== null) {
                    $totalsByCurrency[$estimateCurrency] = bcadd($totalsByCurrency[$estimateCurrency] ?? '0.00', $amount, 2);
                } else {
                    $incompleteCurrencyMap[$estimateCurrency] = true;
                }
            } elseif ($exclusion === 'duplicate') {
                $excludedDuplicateCount++;
            } elseif ($exclusion === 'vor') {
                $excludedVorCount++;
            } elseif ($exclusion === 'ks3') {
                $excludedKs3Count++;
            }

            $docId = $estimate->documentVersion?->document_id;
            $rows[] = [
                'id' => (int) $estimate->id,
                'title' => $estimate->title,
                'estimate_number' => $estimate->estimate_number,
                'document_title' => $docId !== null ? ($visibleDocumentTitles[$docId] ?? null) : null,
                'total_amount' => $amount,
                'currency' => $estimateCurrency,
                'validation_status' => $estimate->validation_status,
                'tax_regime' => $regime?->value,
                'included_in_total' => $exclusion === null,
                'exclusion_reason' => $exclusion,
            ];
        }

        $totalsByCurrency = $this->sortTotalsByCurrency($totalsByCurrency, $procurementCurrency);
        $incompleteCurrencies = $this->sortCurrencyKeys(array_keys($incompleteCurrencyMap), $procurementCurrency);

        $resolvedTotal = null;
        if (count($includedCurrencyMap) === 1 && count($totalsByCurrency) === 1) {
            $onlyCurrency = array_key_first($totalsByCurrency);
            if ($onlyCurrency !== self::UNKNOWN_CURRENCY && ! isset($incompleteCurrencyMap[$onlyCurrency])) {
                $resolvedTotal = $totalsByCurrency[$onlyCurrency];
            }
        }

        $comparableCurrencyTotal = $procurementCurrency !== self::UNKNOWN_CURRENCY && ! isset($incompleteCurrencyMap[$procurementCurrency])
            ? ($totalsByCurrency[$procurementCurrency] ?? null)
            : null;

        $varianceAmount = null;
        $variancePercent = null;
        if ($comparableCurrencyTotal !== null && $initialPrice !== null && bccomp($initialPrice, '0.00', 2) > 0) {
            $varianceAmount = bcsub($comparableCurrencyTotal, $initialPrice, 2);
            $variancePercent = bcround(bcdiv(bcmul($varianceAmount, '100', 6), $initialPrice, 6), 2, \RoundingMode::HalfAwayFromZero);
        }

        [$trackCounts, $dedupDocsCount, $reusedDocsCount, $prepareReusedCount, $analysisReusedCount] = $this->documentMetrics($procurement->id);

        return [
            'canonical_total' => $resolvedTotal,
            'canonical_totals_by_currency' => $totalsByCurrency,
            'incomplete_currencies' => $incompleteCurrencies,
            'comparable_currency_total' => $comparableCurrencyTotal,
            'currency' => $procurementCurrency,
            'initial_price' => $initialPrice,
            'variance_amount' => $varianceAmount,
            'variance_percent' => $variancePercent,
            'included_count' => $includedCount,
            'excluded_duplicate_count' => $excludedDuplicateCount,
            'excluded_vor_count' => $excludedVorCount,
            'excluded_ks3_count' => $excludedKs3Count,
            'discrepancy_flagged_count' => $discrepancyFlaggedCount,
            'tax_regimes' => array_values($taxRegimes),
            'track_counts' => $trackCounts,
            'dedup_documents_count' => $dedupDocsCount,
            'reused_documents_count' => $reusedDocsCount,
            'prepare_reused_documents_count' => $prepareReusedCount,
            'analysis_reused_documents_count' => $analysisReusedCount,
            'estimates' => $rows,
        ];
    }

    public static function formatMoney(?string $amount, string $currency = 'RUB'): ?string
    {
        if ($amount === null) {
            return null;
        }
        $negative = str_starts_with($amount, '-');
        $abs = $negative ? substr($amount, 1) : $amount;
        $parts = explode('.', $abs, 2);
        $intPart = $parts[0] === '' ? '0' : $parts[0];
        $fracPart = str_pad(substr($parts[1] ?? '00', 0, 2), 2, '0');

        $grouped = '';
        $len = strlen($intPart);
        for ($i = 0; $i < $len; $i++) {
            if ($i > 0 && ($len - $i) % 3 === 0) {
                $grouped .= ' ';
            }
            $grouped .= $intPart[$i];
        }

        $symbol = match ($currency) {
            'RUB' => '₽',
            self::UNKNOWN_CURRENCY => '(валюта не указана)',
            default => $currency,
        };

        return ($negative ? '-' : '').$grouped.','.$fracPart.' '.$symbol;
    }

    private function exclusionReason(Estimate $estimate): ?string
    {
        if ($estimate->getAttribute('duplicate_of_estimate_id') !== null) {
            return 'duplicate';
        }

        $passport = $this->decodeJsonAttribute($estimate->getAttribute('passport'));
        $provenance = $this->decodeJsonAttribute($estimate->getAttribute('analysis_provenance'));
        $screeningResult = $this->decodeJsonAttribute($estimate->analysisRun?->getAttribute('screening_result'));

        $passportType = is_string($passport['type'] ?? null) ? $passport['type'] : null;
        $formVariant = is_string($passport['form_variant'] ?? null) ? $passport['form_variant'] : null;
        $screeningSubtype = is_string($screeningResult['estimate_subtype'] ?? null) ? $screeningResult['estimate_subtype'] : null;
        $provenanceSubtype = is_string($provenance['estimate_subtype'] ?? null) ? $provenance['estimate_subtype'] : null;

        if (
            $passportType === EstimateType::BillOfQuantities->value
            || $formVariant === EstimateFormVariant::Vor301->value
            || $screeningSubtype === EstimateSubtype::Vor->value
            || $provenanceSubtype === EstimateSubtype::Vor->value
        ) {
            return 'vor';
        }

        if (
            ($passport['non_additive_with_estimates'] ?? false) === true
            || ($provenance['non_additive_with_estimates'] ?? false) === true
            || ($screeningResult['non_additive_with_estimates'] ?? false) === true
            || $passportType === EstimateType::SummaryCertificate->value
            || $formVariant === EstimateFormVariant::Ks3Okud0322001->value
            || $screeningSubtype === EstimateSubtype::Ks3->value
            || $provenanceSubtype === EstimateSubtype::Ks3->value
        ) {
            return 'ks3';
        }

        return null;
    }

    private function resolveTaxRegime(Estimate $estimate): ?TaxRegime
    {
        $taxRegime = $estimate->getAttribute('tax_regime');
        if ($taxRegime instanceof TaxRegime) {
            return $taxRegime;
        }

        $raw = $estimate->getRawOriginal('tax_regime');
        if (is_string($raw)) {
            $parsed = TaxRegime::tryFrom($raw);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        $passport = $this->decodeJsonAttribute($estimate->getAttribute('passport'));
        $passportRegime = $passport['tax_regime'] ?? null;

        return is_string($passportRegime) ? TaxRegime::tryFrom($passportRegime) : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodeJsonAttribute(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof Collection) {
            return $value->all();
        }

        if (is_string($value) && $value !== '') {
            try {
                $decoded = json_decode($value, associative: true, flags: JSON_THROW_ON_ERROR);

                return is_array($decoded) ? $decoded : [];
            } catch (\JsonException) {
                return [];
            }
        }

        return [];
    }

    /**
     * @param  array<string, numeric-string>  $totals
     * @return array<string, numeric-string>
     */
    private function sortTotalsByCurrency(array $totals, string $preferredCurrency): array
    {
        uksort($totals, static fn (string $a, string $b): int => self::compareCurrencies($a, $b, $preferredCurrency));

        return $totals;
    }

    /**
     * @param  list<string>  $currencies
     * @return list<string>
     */
    private function sortCurrencyKeys(array $currencies, string $preferredCurrency): array
    {
        usort($currencies, static fn (string $a, string $b): int => self::compareCurrencies($a, $b, $preferredCurrency));

        return $currencies;
    }

    private static function compareCurrencies(string $a, string $b, string $preferredCurrency): int
    {
        if ($a === $b) {
            return 0;
        }
        if ($a === self::UNKNOWN_CURRENCY) {
            return 1;
        }
        if ($b === self::UNKNOWN_CURRENCY) {
            return -1;
        }
        if ($a === $preferredCurrency) {
            return -1;
        }
        if ($b === $preferredCurrency) {
            return 1;
        }

        return $a <=> $b;
    }

    /**
     * @param  EloquentCollection<int, Estimate>  $estimates
     * @return array<int, string>
     */
    private function visibleDocumentTitles(EloquentCollection $estimates): array
    {
        if ($estimates->isEmpty() || ! DocumentResource::canViewAny()) {
            return [];
        }

        $documentIds = $estimates
            ->map(static fn (Estimate $estimate): ?int => $estimate->documentVersion?->document_id)
            ->filter(static fn (?int $id): bool => $id !== null)
            ->unique()
            ->values()
            ->all();

        if ($documentIds === []) {
            return [];
        }

        /** @var EloquentCollection<int, Document> $visibleDocuments */
        $visibleDocuments = FilamentGate::visible(
            DocumentResource::class,
            Document::query()
                ->procurementCatalog()
                ->whereNull('removed_at')
                ->whereIn('id', $documentIds),
        )->get(['id', 'title']);

        $titles = [];
        foreach ($visibleDocuments as $document) {
            $titles[(int) $document->id] = (string) $document->title;
        }

        return $titles;
    }

    /**
     * @param  EloquentCollection<int, Estimate>  $estimates
     * @return array<int, numeric-string>
     */
    private function singleRootTotalFallbacks(EloquentCollection $estimates): array
    {
        /** @var list<int> $missingTotalIds */
        $missingTotalIds = $estimates
            ->filter(fn (Estimate $estimate): bool => $this->normalizeDecimal($estimate->total_amount) === null)
            ->pluck('id')
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        if ($missingTotalIds === []) {
            return [];
        }

        $rows = DB::table('prc_estimate_totals')
            ->whereIn('estimate_id', $missingTotalIds)
            ->whereNull('parent_id')
            ->groupBy('estimate_id')
            ->selectRaw('estimate_id, CASE WHEN count(*) = 1 THEN min(amount) END AS amount')
            ->get();

        $fallbacks = [];
        foreach ($rows as $row) {
            $normalized = $this->normalizeDecimal($row->amount);
            if ($normalized !== null && is_numeric($row->estimate_id)) {
                $fallbacks[(int) $row->estimate_id] = $normalized;
            }
        }

        return $fallbacks;
    }

    /**
     * @return array{0: array<string, int>, 1: int, 2: int, 3: int, 4: int}
     */
    private function documentMetrics(int $procurementId): array
    {
        if (! DocumentResource::canViewAny()) {
            return [[], 0, 0, 0, 0];
        }

        $docsQuery = Document::query()
            ->publicPlatform()
            ->with(['currentVersion.currentAnalysisRun'])
            ->where('procurement_id', $procurementId)
            ->whereNull('removed_at');

        /** @var EloquentCollection<int, Document> $docs */
        $docs = FilamentGate::visible(DocumentResource::class, $docsQuery)->get();

        $trackCounts = [];
        $dedupCount = 0;
        /** @var array<int, int> $analysisReusedVersionIds */
        $analysisReusedVersionIds = [];

        foreach ($docs as $doc) {
            if ($doc->deduplicated_by_document_id !== null || $doc->status === DocumentStatus::DeduplicatedSibling) {
                $dedupCount++;
            }

            $version = $doc->currentVersion;
            $run = $version?->currentAnalysisRun;
            if ($run !== null) {
                $track = $run->getAttribute('analysis_track');
                if (is_string($track) && $track !== '') {
                    $trackCounts[$track] = ($trackCounts[$track] ?? 0) + 1;
                }
                if ($run->getAttribute('reused_from_run_id') !== null) {
                    $analysisReusedVersionIds[$version->id] = $doc->id;
                }
            }
        }

        /** @var array<int, int> $prepareReusedVersionIds */
        $prepareReusedVersionIds = [];
        $versionIds = $docs->pluck('current_version_id')->filter(static fn (mixed $v): bool => is_numeric($v))->map(static fn (mixed $v): int => (int) $v)->values()->all();
        if ($versionIds !== []) {
            $reusedPrepRows = DB::table('prc_document_representations')
                ->whereIn('document_version_id', $versionIds)
                ->whereRaw("meta->>'reused_from_representation_id' IS NOT NULL")
                ->distinct()
                ->pluck('document_version_id');

            foreach ($reusedPrepRows as $verId) {
                if (is_numeric($verId)) {
                    $prepareReusedVersionIds[(int) $verId] = (int) $verId;
                }
            }
        }

        $prepareReusedCount = count($prepareReusedVersionIds);
        $analysisReusedCount = count($analysisReusedVersionIds);
        $reusedUnionCount = count($prepareReusedVersionIds + $analysisReusedVersionIds);

        return [$trackCounts, $dedupCount, $reusedUnionCount, $prepareReusedCount, $analysisReusedCount];
    }

    /** @return numeric-string|null */
    private function normalizeDecimal(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $str = trim((string) $value);

        return preg_match('/^-?\d+(?:\.\d+)?$/', $str) === 1 && is_numeric($str) ? $str : null;
    }
}

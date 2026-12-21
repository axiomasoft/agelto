<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Metrics;

use App\Enums\Procurement\Intelligence\Storage\ActorCode;
use App\Enums\Procurement\Intelligence\Storage\PolarityCode;
use App\Enums\Procurement\Intelligence\Storage\RoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Repositories\Procurement\Intelligence\Agent\AgentMetricsReadRepository;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Support\Numbers\DecimalNormalizer;

/**
 * Детерминированная метрика `requirement_share/1` (06.1b, S06, 05-search.md).
 *
 * Формула:
 * - числитель: уникальные закупки из знаменателя хотя бы с одним доказанным явным требованием
 *   (`role = required`, `polarity = affirmed`, исключая `kac` / `marketplace_offer` / `example` / `offer`),
 *   соответствующим предикату; каждая закупка считается РОВНО ОДИН раз, даже при 5+ позициях;
 * - знаменатель: уникальные доступные закупки с проверенным релевантным разделом;
 * - при знаменателе 0 возвращает `status = 'empty_denominator'` и `value = null` (0 DivisionByZeroError / NaN).
 */
final readonly class RequirementShareMetric implements MetricCalculatorInterface
{
    public const string KEY = 'requirement_share';

    public const int VERSION = 1;

    /** @var list<int> */
    private const array REQUIREMENT_SOURCE_FAMILIES = [
        SourceFamilyCode::TechSpec->value,
        SourceFamilyCode::Specification->value,
        SourceFamilyCode::Vor->value,
        SourceFamilyCode::ContractDraft->value,
        SourceFamilyCode::Schedule->value,
    ];

    public function __construct(
        private AgentMetricsReadRepository $metricsRead = new AgentMetricsReadRepository,
        private CanonicalUnitRegistry $unitRegistry = new CanonicalUnitRegistry,
    ) {}

    public function metricKey(): string
    {
        return self::KEY;
    }

    public function metricVersion(): int
    {
        return self::VERSION;
    }

    public function identifier(): string
    {
        return self::KEY.'/'.self::VERSION;
    }

    public function allowedDimensions(): array
    {
        return ['match_status', 'actor', 'parameter_code'];
    }

    public function calculate(MetricCalculationContext $context): MetricCalculationResult
    {
        $procurementIds = $context->visibleProcurementIds;
        sort($procurementIds, SORT_NUMERIC);

        $predicate = $this->extractPredicate($context);
        $allowedSourceFamilies = $this->resolveAllowedSourceFamilies($context);

        $sectionRoleIds = $this->resolveSectionRoleIds($predicate);
        $verifiedSectionsByProc = $context->capabilities->canViewAnalyses
            ? $this->metricsRead->loadVerifiedSectionsByProcurement($procurementIds, $sectionRoleIds)
            : [];

        $facts = $this->metricsRead->loadFactsForProcurements($procurementIds, $allowedSourceFamilies);

        /** @var array<int, list<array<string, mixed>>> $factsByProc */
        $factsByProc = [];
        foreach ($facts as $fact) {
            $procId = $fact['procurement_id'];
            if ($context->isVersionBlocked($procId, $fact['document_version_id'])) {
                continue;
            }
            // Упоминания в КП / маркетплейсах никогда не участвуют в доле явных требований (05-search.md).
            if (
                $fact['source_family_id'] === SourceFamilyCode::Kac->value
                || $fact['source_family_id'] === SourceFamilyCode::MarketplaceOffer->value
            ) {
                continue;
            }
            $factsByProc[$procId][] = $fact;
        }

        $denominatorProcIds = [];
        $matchedProcIds = [];
        $notMatchedProcIds = [];
        $unknownProcIds = [];
        $contributors = [];
        $fingerprintRows = [];

        foreach ($procurementIds as $procId) {
            $activeSections = [];
            foreach ($verifiedSectionsByProc[$procId] ?? [] as $sec) {
                if ($context->isVersionBlocked($procId, $sec['document_version_id'])) {
                    continue;
                }
                $activeSections[] = $sec;
            }

            $procFacts = $factsByProc[$procId] ?? [];

            // Закупка попадает в знаменатель, если есть проверенный релевантный раздел
            // (активная секция синтеза) либо проверенные факты карточки/сметы при явно разрешённом источнике.
            $hasVerifiedSection = $activeSections !== []
                || ($predicate['allow_non_analysis_denominator'] && $procFacts !== []);

            if (! $hasVerifiedSection) {
                $unknownProcIds[] = $procId;
                $reason = ! $context->capabilities->canViewAnalyses
                    ? 'insufficient_permissions'
                    : 'no_verified_section';

                $contributors[] = [
                    'procurement_id' => $procId,
                    'group' => 'unknown',
                    'status' => 'excluded',
                    'in_denominator' => false,
                    'matched' => false,
                    'contribution' => 0,
                    'matched_facts_count' => 0,
                    'matched_fact_ids' => [],
                    'reason' => $reason,
                    'source_ref' => 'procurement:'.$procId,
                ];

                $fingerprintRows[] = [
                    'procurement_id' => $procId,
                    'state' => 'unknown',
                    'reason' => $reason,
                ];

                continue;
            }

            $denominatorProcIds[] = $procId;
            $matchedFactIds = [];

            foreach ($procFacts as $fact) {
                if ($this->factMatchesExplicitRequirement($fact, $predicate) && is_int($fact['id'] ?? null)) {
                    $matchedFactIds[] = $fact['id'];
                }
            }

            sort($matchedFactIds, SORT_NUMERIC);
            $isMatched = $matchedFactIds !== [];

            if ($isMatched) {
                $matchedProcIds[] = $procId;
            } else {
                $notMatchedProcIds[] = $procId;
            }

            $contributors[] = [
                'procurement_id' => $procId,
                'group' => $isMatched ? 'matched' : 'not_matched',
                'status' => 'included',
                'in_denominator' => true,
                'matched' => $isMatched,
                'contribution' => $isMatched ? 1 : 0,
                'matched_facts_count' => count($matchedFactIds),
                'matched_fact_ids' => $matchedFactIds,
                'reason' => $isMatched ? null : 'no_matching_explicit_requirement',
                'source_ref' => 'procurement:'.$procId,
            ];

            $sectionFingerprints = array_map(
                static fn (array $s): string => $s['synthesis_id'].':'.$s['section_role_id'].':'.$s['status_id'],
                $activeSections,
            );
            sort($sectionFingerprints, SORT_STRING);

            $fingerprintRows[] = [
                'procurement_id' => $procId,
                'state' => $isMatched ? 'matched' : 'not_matched',
                'sections' => $sectionFingerprints,
                'matched_fact_ids' => $matchedFactIds,
            ];
        }

        $numerator = count($matchedProcIds);
        $denominator = count($denominatorProcIds);
        $unknownCount = count($unknownProcIds);

        $warnings = [];
        if ($context->permissionsChangedSinceSelection) {
            $warnings[] = 'permissions_changed_since_selection';
        }
        if ($unknownCount > 0) {
            $warnings[] = 'unknown_procurements_excluded_from_denominator';
        }

        if ($denominator === 0) {
            $status = 'empty_denominator';
            $value = null;
            $percentage = null;
            $warnings[] = 'empty_denominator';
        } else {
            $value = CanonicalUnit::trimTrailingZeros(bcdiv((string) $numerator, (string) $denominator, 6));
            $percentage = CanonicalUnit::trimTrailingZeros(bcdiv(bcmul((string) $numerator, '100', 6), (string) $denominator, 2));
            $status = $unknownCount > 0 ? 'partial' : 'ok';
        }

        $inputsHash = MetricCalculationResult::hashCanonicalInputs([
            'metric_key' => self::KEY,
            'metric_version' => self::VERSION,
            'selection_id' => $context->selectionId,
            'visibility_version' => $context->capabilities->visibilityVersion,
            'visible_procurement_ids' => $procurementIds,
            'dimensions' => $context->dimensions,
            'predicate' => $predicate,
            'rows' => $fingerprintRows,
        ]);

        $coverageSummary = [
            'base_procurements' => count($procurementIds),
            'verified_section_procurements' => $denominator,
            'matched_procurements' => $numerator,
            'not_matched_procurements' => count($notMatchedProcIds),
            'unknown_procurements' => $unknownCount,
        ];

        $resultPayload = [
            'metric' => $this->identifier(),
            'metric_key' => self::KEY,
            'metric_version' => self::VERSION,
            'status' => $status,
            'formula' => 'unique_procurements_with_explicit_requirement / unique_procurements_with_verified_section',
            'value' => $value,
            'percentage' => $percentage,
            'numerator' => $numerator,
            'denominator' => $denominator,
            'unknown_procurements' => $unknownCount,
            'groups' => [
                ['group' => 'matched', 'procurements' => $numerator],
                ['group' => 'not_matched', 'procurements' => count($notMatchedProcIds)],
                ['group' => 'unknown', 'procurements' => $unknownCount],
            ],
            'meta' => [
                'visibility_version' => $context->capabilities->visibilityVersion,
                'visible_procurement_ids_hash' => hash('sha256', implode(',', $procurementIds)),
            ],
        ];

        return new MetricCalculationResult(
            metricKey: self::KEY,
            metricVersion: self::VERSION,
            status: $status,
            resultPayload: $resultPayload,
            contributors: $contributors,
            coverage: $coverageSummary,
            warnings: array_values(array_unique($warnings)),
            reproducibleInputsHashHex: $inputsHash,
        );
    }

    /**
     * @return list<int>
     */
    private function resolveAllowedSourceFamilies(MetricCalculationContext $context): array
    {
        $allowed = [];
        if ($context->capabilities->canViewAnalyses) {
            foreach (self::REQUIREMENT_SOURCE_FAMILIES as $fid) {
                $allowed[] = $fid;
            }
        }
        if ($context->capabilities->canViewEstimates) {
            $allowed[] = SourceFamilyCode::Estimate->value;
        }
        $allowed[] = SourceFamilyCode::CardItem->value;

        sort($allowed, SORT_NUMERIC);

        return array_values(array_unique($allowed));
    }

    /**
     * @return array{
     *     actor_ids: list<int>,
     *     parameter_code: ?string,
     *     unit_id: ?int,
     *     min_value_si: ?numeric-string,
     *     max_value_si: ?numeric-string,
     *     query: ?string,
     *     term_ids: list<int>,
     *     section_roles: list<string>,
     *     allow_non_analysis_denominator: bool
     * }
     */
    private function extractPredicate(MetricCalculationContext $context): array
    {
        $specFilters = is_array($context->selectionQuerySpec['filters'] ?? null)
            ? $context->selectionQuerySpec['filters']
            : [];
        $dimFilters = is_array($context->dimensions['filters'] ?? null)
            ? $context->dimensions['filters']
            : [];
        $merged = array_merge($specFilters, $dimFilters);

        $actorIds = [];
        $rawActors = $merged['actors'] ?? ($merged['actor'] ?? ($context->dimensions['actor'] ?? null));
        if (is_string($rawActors)) {
            $rawActors = [$rawActors];
        }
        if (is_array($rawActors)) {
            foreach ($rawActors as $item) {
                if (is_string($item) && trim($item) !== '') {
                    try {
                        $actor = ActorCode::fromKey(strtolower(trim($item)));
                        $actorIds[] = $actor->value;
                    } catch (\InvalidArgumentException) {
                        // Игнорируем неизвестный ключ стороны при извлечении предиката.
                    }
                } elseif (is_int($item)) {
                    $actor = ActorCode::tryFrom($item);
                    if ($actor !== null) {
                        $actorIds[] = $actor->value;
                    }
                }
            }
        }
        sort($actorIds, SORT_NUMERIC);

        $parameterCode = $merged['parameter_code'] ?? ($context->dimensions['parameter_code'] ?? null);
        $cleanParam = is_string($parameterCode) && trim($parameterCode) !== '' ? trim($parameterCode) : null;

        $unitId = null;
        $rawUnitId = $merged['unit_id'] ?? null;
        if (is_int($rawUnitId) && $rawUnitId > 0) {
            $unitId = $rawUnitId;
        } else {
            $rawUnit = $merged['unit_raw'] ?? ($context->dimensions['unit'] ?? null);
            if (is_string($rawUnit) && trim($rawUnit) !== '') {
                $resolved = $this->unitRegistry->resolve($rawUnit);
                if ($resolved !== null) {
                    $unitId = $resolved->unitId;
                }
            }
        }

        $minValRaw = $merged['min_value_si'] ?? null;
        $maxValRaw = $merged['max_value_si'] ?? null;
        $minVal = is_string($minValRaw) || is_int($minValRaw) || is_float($minValRaw)
            ? DecimalNormalizer::normalize((string) $minValRaw)
            : null;
        $maxVal = is_string($maxValRaw) || is_int($maxValRaw) || is_float($maxValRaw)
            ? DecimalNormalizer::normalize((string) $maxValRaw)
            : null;

        $queryRaw = $dimFilters['query'] ?? ($context->dimensions['query'] ?? ($context->selectionQuerySpec['query'] ?? null));
        $query = is_string($queryRaw) && trim($queryRaw) !== '' ? mb_strtolower(trim($queryRaw), 'UTF-8') : null;

        $termIds = [];
        if (is_array($merged['term_ids'] ?? null)) {
            foreach ($merged['term_ids'] as $tid) {
                if (is_int($tid) && $tid > 0) {
                    $termIds[] = $tid;
                }
            }
        }
        sort($termIds, SORT_NUMERIC);

        $sectionRoles = [];
        $rawSectionRoles = $merged['section_roles'] ?? null;
        if (is_array($rawSectionRoles)) {
            foreach ($rawSectionRoles as $sr) {
                if (is_string($sr) && trim($sr) !== '') {
                    $sectionRoles[] = strtolower(trim($sr));
                }
            }
        }
        sort($sectionRoles, SORT_STRING);

        $allowNonAnalysis = ($merged['include_card_and_estimate_denominator'] ?? false) === true;

        return [
            'actor_ids' => array_values(array_unique($actorIds)),
            'parameter_code' => $cleanParam,
            'unit_id' => $unitId,
            'min_value_si' => $minVal,
            'max_value_si' => $maxVal,
            'query' => $query,
            'term_ids' => array_values(array_unique($termIds)),
            'section_roles' => array_values(array_unique($sectionRoles)),
            'allow_non_analysis_denominator' => $allowNonAnalysis,
        ];
    }

    /**
     * @param  array{section_roles: list<string>}  $predicate
     * @return list<int>|null
     */
    private function resolveSectionRoleIds(array $predicate): ?array
    {
        if ($predicate['section_roles'] === []) {
            return null;
        }

        $ids = [];
        foreach ($predicate['section_roles'] as $key) {
            try {
                $code = SectionRoleCode::fromKey($key);
                if ($code !== SectionRoleCode::Kac && $code !== SectionRoleCode::MarketplaceOffer) {
                    $ids[] = $code->value;
                }
            } catch (\InvalidArgumentException) {
                // Игнорируем неизвестную роль секции.
            }
        }

        return $ids === [] ? null : $ids;
    }

    /**
     * @param  array<string, mixed>  $fact
     * @param  array{
     *     actor_ids: list<int>,
     *     parameter_code: ?string,
     *     unit_id: ?int,
     *     min_value_si: ?numeric-string,
     *     max_value_si: ?numeric-string,
     *     query: ?string,
     *     term_ids: list<int>,
     *     section_roles: list<string>,
     *     allow_non_analysis_denominator: bool
     * }  $predicate
     */
    private function factMatchesExplicitRequirement(array $fact, array $predicate): bool
    {
        // Строго доказанное явное требование: role=required и polarity=affirmed.
        if (($fact['role_id'] ?? 0) !== RoleCode::Required->value) {
            return false;
        }
        if (($fact['polarity_id'] ?? 0) !== PolarityCode::Affirmed->value) {
            return false;
        }

        if ($predicate['actor_ids'] !== [] && ! in_array($fact['actor_id'] ?? 0, $predicate['actor_ids'], true)) {
            return false;
        }

        if ($predicate['parameter_code'] !== null && ($fact['parameter_code'] ?? null) !== $predicate['parameter_code']) {
            return false;
        }

        if ($predicate['unit_id'] !== null && ($fact['unit_id'] ?? 0) !== $predicate['unit_id']) {
            return false;
        }

        if ($predicate['min_value_si'] !== null) {
            $factNum = is_string($fact['num_min_si'] ?? null)
                ? DecimalNormalizer::normalize($fact['num_min_si'])
                : null;
            if ($factNum === null || bccomp($factNum, $predicate['min_value_si'], 6) < 0) {
                return false;
            }
        }

        if ($predicate['max_value_si'] !== null) {
            $factNum = is_string($fact['num_max_si'] ?? null)
                ? DecimalNormalizer::normalize($fact['num_max_si'])
                : (is_string($fact['num_min_si'] ?? null) ? DecimalNormalizer::normalize($fact['num_min_si']) : null);
            if ($factNum === null || bccomp($factNum, $predicate['max_value_si'], 6) > 0) {
                return false;
            }
        }

        if ($predicate['term_ids'] !== []) {
            /** @var list<int> $effectiveTerms */
            $effectiveTerms = is_array($fact['effective_term_ids'] ?? null) ? $fact['effective_term_ids'] : [];
            if (array_intersect($predicate['term_ids'], $effectiveTerms) === []) {
                return false;
            }
        }

        if ($predicate['query'] !== null) {
            $haystack = mb_strtolower(
                implode(' ', array_filter([
                    is_string($fact['search_text'] ?? null) ? $fact['search_text'] : '',
                    is_string($fact['item_ref'] ?? null) ? $fact['item_ref'] : '',
                    is_string($fact['object_ref'] ?? null) ? $fact['object_ref'] : '',
                ])),
                'UTF-8',
            );
            if (! str_contains($haystack, $predicate['query'])) {
                return false;
            }
        }

        return true;
    }
}

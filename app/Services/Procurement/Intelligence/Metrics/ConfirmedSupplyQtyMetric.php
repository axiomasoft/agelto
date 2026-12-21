<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Metrics;

use App\Dto\Procurement\Intelligence\Demand\DemandLine;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Demand\QuantityBasis;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Repositories\Procurement\Intelligence\Agent\AgentMetricsReadRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionStatus;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRepository;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Services\Procurement\Intelligence\Demand\DemandLedgerBuilder;
use App\Services\Procurement\Intelligence\Demand\QuantityNormalizer;
use App\Support\Numbers\DecimalNormalizer;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * Детерминированная метрика `confirmed_supply_qty/1` (06.1b, S05, S06).
 *
 * Гарантии:
 * - суммирует объёмы поставки СТРОГО по совместимым `CanonicalUnit` через BCMath (без float);
 * - жёстко исключает `is_deductible`, `offer_example`, `duplicate_of_estimate_id` / дубли кластеров,
 *   спорные («Нужно уточнить» / `LinkDecisionStatus::Conflict`) и `customer_supplied`/не-поставки;
 * - несовместимые единицы (`шт` vs `м`, `м²` vs `м³`) НИКОГДА не складываются: выводятся раздельными
 *   бакетами + явный список `incompatible_lines`;
 * - разбивает закупки без пересечения на `wholly_counted`, `partial`, `excluded`, `unknown`;
 * - побитово воспроизводима: суммирование `normalized_value_si` по всем страницам `contributors`
 *   со статусом `included` даёт точный `known_subtotal` каждого бакета.
 */
final readonly class ConfirmedSupplyQtyMetric implements MetricCalculatorInterface
{
    public const string KEY = 'confirmed_supply_qty';

    public const int VERSION = 1;

    public function __construct(
        private PackageReviewRepository $reviews = new PackageReviewRepository,
        private LinkDecisionRepository $linkDecisions = new LinkDecisionRepository,
        private DemandLedgerBuilder $demandLedgerBuilder = new DemandLedgerBuilder,
        private QuantityNormalizer $quantityNormalizer = new QuantityNormalizer,
        private CanonicalUnitRegistry $unitRegistry = new CanonicalUnitRegistry,
        private AgentMetricsReadRepository $metricsRead = new AgentMetricsReadRepository,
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
        return ['unit', 'dimension', 'procurement_status'];
    }

    public function calculate(MetricCalculationContext $context): MetricCalculationResult
    {
        $procurementIds = $context->visibleProcurementIds;
        sort($procurementIds, SORT_NUMERIC);

        $targetUnitRaw = $context->dimensions['unit'] ?? null;
        $targetCanonicalUnit = is_string($targetUnitRaw) && trim($targetUnitRaw) !== ''
            ? $this->unitRegistry->resolve($targetUnitRaw)
            : null;
        $targetDimensionKey = $targetCanonicalUnit !== null
            ? $targetCanonicalUnit->dimension.':'.$targetCanonicalUnit->baseSiUnit
            : null;

        $queryFilter = $this->resolveQueryFilter($context);
        $duplicateEstimateMap = $this->metricsRead->loadDuplicateEstimateMap($procurementIds);

        /**
         * @var array<string, array{
         *     bucket_key: string,
         *     dimension: string,
         *     base_si_unit: string,
         *     known_subtotal: numeric-string,
         *     line_count: int,
         *     procurement_ids: array<int, true>,
         *     canonical_unit_codes: array<string, true>,
         *     compatible_with_target: bool
         * }> $buckets
         */
        $buckets = [];
        $incompatibleLines = [];
        $contributors = [];
        $exclusionsByReason = [];
        $fingerprintRows = [];

        $procClasses = [
            'wholly_counted' => 0,
            'partial' => 0,
            'excluded' => 0,
            'unknown' => 0,
        ];
        $conflictProcurements = 0;

        foreach ($procurementIds as $procId) {
            if (! $context->capabilities->canViewEstimates && ! $context->capabilities->canViewAnalyses) {
                $procClasses['unknown']++;
                $exclusionsByReason['insufficient_permissions'] = ($exclusionsByReason['insufficient_permissions'] ?? 0) + 1;
                $contributors[] = [
                    'procurement_id' => $procId,
                    'line_key' => 'procurement:'.$procId,
                    'group' => 'unknown',
                    'status' => 'excluded',
                    'bucket_key' => null,
                    'raw_quantity' => null,
                    'raw_unit' => null,
                    'normalized_value_si' => null,
                    'base_si_unit' => null,
                    'dimension' => null,
                    'conversion_rule' => null,
                    'reason' => 'insufficient_permissions',
                    'source_ref' => 'procurement:'.$procId,
                ];
                $fingerprintRows[] = ['procurement_id' => $procId, 'class' => 'unknown', 'reason' => 'insufficient_permissions'];

                continue;
            }

            $activeReview = null;
            $conflicts = ['link_keys' => [], 'has_any_conflict' => false, 'conflict_items' => []];
            try {
                $activeReview = $this->reviews->findActiveBySubject(
                    subjectKind: SubjectKindCode::Procurement,
                    subjectId: $procId,
                    includeDemandLines: true,
                );
                if ($activeReview !== null) {
                    $conflicts = $this->extractActiveConflicts($this->linkDecisions->findForReview($activeReview->id), $context, $procId);
                }
            } catch (QueryException|PDOException) {
                $activeReview = null;
                $conflicts = ['link_keys' => [], 'has_any_conflict' => false, 'conflict_items' => []];
            }

            $candidateLines = $this->collectCandidateLines($context, $procId, $activeReview, $conflicts);

            $procIncluded = 0;
            $procDisputedOrIncompatible = 0;
            $procExcluded = 0;
            $procHasConflict = false;
            $procLineFingerprints = [];

            foreach ($candidateLines as $line) {
                $lineName = is_string($line['name'] ?? null) ? $line['name'] : '';
                if ($queryFilter !== null && ! $this->matchesQueryFilter($lineName, $queryFilter)) {
                    continue;
                }

                $eval = $this->evaluateCandidateLine(
                    line: $line,
                    duplicateEstimateMap: $duplicateEstimateMap,
                    targetCanonicalUnit: $targetCanonicalUnit,
                    targetDimensionKey: $targetDimensionKey,
                );

                $sourceRef = $this->buildSourceRef($line, $context->capabilities->canViewDocuments);
                $procLineFingerprints[] = [
                    'line_key' => $line['line_key'],
                    'status' => $eval['status'],
                    'reason' => $eval['reason'],
                    'bucket_key' => $eval['bucket_key'],
                    'value_si' => $eval['value_si'],
                ];

                if ($eval['is_conflict']) {
                    $procHasConflict = true;
                }

                if ($eval['status'] === 'included' && $eval['bucket_key'] !== null && $eval['value_si'] !== null && $eval['dimension'] !== null && $eval['base_si_unit'] !== null) {
                    $bucketKey = $eval['bucket_key'];
                    if (! isset($buckets[$bucketKey])) {
                        $buckets[$bucketKey] = [
                            'bucket_key' => $bucketKey,
                            'dimension' => $eval['dimension'],
                            'base_si_unit' => $eval['base_si_unit'],
                            'known_subtotal' => '0',
                            'line_count' => 0,
                            'procurement_ids' => [],
                            'canonical_unit_codes' => [],
                            'compatible_with_target' => $targetDimensionKey === null || $bucketKey === $targetDimensionKey,
                        ];
                    }

                    $buckets[$bucketKey]['known_subtotal'] = CanonicalUnit::trimTrailingZeros(
                        bcadd($buckets[$bucketKey]['known_subtotal'], $eval['value_si'], 6),
                    );
                    $buckets[$bucketKey]['line_count']++;
                    $buckets[$bucketKey]['procurement_ids'][$procId] = true;
                    if ($eval['canonical_unit_code'] !== null) {
                        $buckets[$bucketKey]['canonical_unit_codes'][$eval['canonical_unit_code']] = true;
                    }

                    $procIncluded++;
                    $contributors[] = [
                        'procurement_id' => $procId,
                        'line_key' => $line['line_key'],
                        'name' => $line['name'],
                        'group' => $bucketKey,
                        'status' => 'included',
                        'bucket_key' => $bucketKey,
                        'raw_quantity' => $eval['raw_quantity'],
                        'raw_unit' => $eval['raw_unit'],
                        'normalized_value_si' => $eval['value_si'],
                        'base_si_unit' => $eval['base_si_unit'],
                        'dimension' => $eval['dimension'],
                        'conversion_rule' => $eval['conversion_rule'],
                        'reason' => null,
                        'source_ref' => $sourceRef,
                    ];

                    continue;
                }

                // Исключённая строка (is_deductible / offer_example / duplicate / disputed / incompatible_unit / non_supply).
                $reason = $eval['reason'] ?? 'excluded';
                $exclusionsByReason[$reason] = ($exclusionsByReason[$reason] ?? 0) + 1;
                $procExcluded++;

                if ($eval['is_disputed_or_incompatible']) {
                    $procDisputedOrIncompatible++;
                }

                if ($eval['is_incompatible_unit']) {
                    $incompatibleLines[] = [
                        'procurement_id' => $procId,
                        'line_key' => $line['line_key'],
                        'name' => $line['name'],
                        'raw_quantity' => $eval['raw_quantity'],
                        'raw_unit' => $eval['raw_unit'],
                        'dimension' => $eval['dimension'],
                        'base_si_unit' => $eval['base_si_unit'],
                        'normalized_value_si' => $eval['value_si'],
                        'target_dimension' => $targetDimensionKey,
                        'reason' => $reason,
                        'source_ref' => $sourceRef,
                    ];
                }

                $contributors[] = [
                    'procurement_id' => $procId,
                    'line_key' => $line['line_key'],
                    'name' => $line['name'],
                    'group' => $reason,
                    'status' => 'excluded',
                    'bucket_key' => $eval['bucket_key'],
                    'raw_quantity' => $eval['raw_quantity'],
                    'raw_unit' => $eval['raw_unit'],
                    'normalized_value_si' => $eval['value_si'],
                    'base_si_unit' => $eval['base_si_unit'],
                    'dimension' => $eval['dimension'],
                    'conversion_rule' => $eval['conversion_rule'],
                    'reason' => $reason,
                    'source_ref' => $sourceRef,
                ];
            }

            if ($procHasConflict) {
                $conflictProcurements++;
            }

            // Взаимоисключающая классификация закупки (S06): wholly_counted | partial | excluded | unknown.
            if ($procIncluded > 0 && $procDisputedOrIncompatible === 0) {
                $procClass = 'wholly_counted';
            } elseif ($procIncluded > 0) {
                $procClass = 'partial';
            } elseif ($procExcluded > 0) {
                $procClass = 'excluded';
            } else {
                $procClass = 'unknown';
            }
            $procClasses[$procClass]++;

            $fingerprintRows[] = [
                'procurement_id' => $procId,
                'review_id' => $activeReview?->id,
                'class' => $procClass,
                'lines' => $procLineFingerprints,
            ];
        }

        // Разделяем несовместимые бакеты: если без targetUnit обнаружено >1 размерностей (например, шт и м),
        // каждый бакет остаётся отдельным, а строки несовместимых размерностей фиксируются в incompatible_lines.
        ksort($buckets, SORT_STRING);
        $hasIncompatibleBuckets = count($buckets) > 1 || $incompatibleLines !== [];

        if ($targetDimensionKey === null && count($buckets) > 1) {
            foreach ($contributors as $row) {
                if ($row['status'] !== 'included') {
                    continue;
                }
                $incompatibleLines[] = [
                    'procurement_id' => $row['procurement_id'],
                    'line_key' => $row['line_key'],
                    'name' => $row['name'] ?? '',
                    'raw_quantity' => $row['raw_quantity'],
                    'raw_unit' => $row['raw_unit'],
                    'dimension' => $row['dimension'],
                    'base_si_unit' => $row['base_si_unit'],
                    'normalized_value_si' => $row['normalized_value_si'],
                    'target_dimension' => null,
                    'reason' => 'multiple_incompatible_dimensions',
                    'source_ref' => $row['source_ref'],
                ];
            }
        }

        $hasIncompleteCoverage = $procClasses['partial'] > 0
            || $procClasses['unknown'] > 0
            || $conflictProcurements > 0
            || $hasIncompatibleBuckets;

        $serializedBuckets = [];
        $values = [];
        foreach ($buckets as $bucketKey => $bucket) {
            $codes = array_keys($bucket['canonical_unit_codes']);
            sort($codes, SORT_STRING);
            $procCount = count($bucket['procurement_ids']);
            $knownSubtotal = $bucket['known_subtotal'];
            $completeTotal = $hasIncompleteCoverage ? null : $knownSubtotal;

            $entry = [
                'bucket_key' => $bucketKey,
                'dimension' => $bucket['dimension'],
                'unit' => $bucket['base_si_unit'],
                'base_si_unit' => $bucket['base_si_unit'],
                'known_subtotal' => $knownSubtotal,
                'complete_total' => $completeTotal,
                'line_count' => $bucket['line_count'],
                'procurements_count' => $procCount,
                'canonical_unit_codes' => $codes,
                'compatible_with_target' => $bucket['compatible_with_target'],
            ];

            $serializedBuckets[$bucketKey] = $entry;
            $values[] = $entry;
        }

        ksort($exclusionsByReason, SORT_STRING);

        $warnings = [];
        if ($context->permissionsChangedSinceSelection) {
            $warnings[] = 'permissions_changed_since_selection';
        }
        if ($conflictProcurements > 0) {
            $warnings[] = 'quantity_conflict';
        }
        if ($hasIncompatibleBuckets) {
            $warnings[] = 'incompatible_units';
        }
        if ($procClasses['unknown'] > 0) {
            $warnings[] = 'unknown_procurements_present';
        }

        $denominator = count($procurementIds);
        if ($denominator === 0) {
            $status = 'empty_denominator';
            $warnings[] = 'empty_denominator';
        } elseif ($hasIncompleteCoverage || $procClasses['excluded'] > 0) {
            $status = 'partial';
        } else {
            $status = 'ok';
        }

        $inputsHash = MetricCalculationResult::hashCanonicalInputs([
            'metric_key' => self::KEY,
            'metric_version' => self::VERSION,
            'selection_id' => $context->selectionId,
            'visibility_version' => $context->capabilities->visibilityVersion,
            'visible_procurement_ids' => $procurementIds,
            'dimensions' => $context->dimensions,
            'query_filter' => $queryFilter,
            'rows' => $fingerprintRows,
        ]);

        $coverageSummary = [
            'base_procurements' => $denominator,
            'wholly_counted' => $procClasses['wholly_counted'],
            'partial' => $procClasses['partial'],
            'excluded' => $procClasses['excluded'],
            'unknown' => $procClasses['unknown'],
            'conflict' => $conflictProcurements,
        ];

        $resultPayload = [
            'metric' => $this->identifier(),
            'metric_key' => self::KEY,
            'metric_version' => self::VERSION,
            'status' => $status,
            'formula' => 'sum(normalized_supply_qty_si) grouped strictly by compatible CanonicalUnit (excluding is_deductible, offer_example, duplicate, disputed)',
            'values' => $values,
            'buckets' => $serializedBuckets,
            'incompatible_units_detected' => $hasIncompatibleBuckets,
            'incompatible_lines' => $incompatibleLines,
            'procurement_breakdown' => $procClasses,
            'conflict_procurements' => $conflictProcurements,
            'exclusions_by_reason' => $exclusionsByReason,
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
     * @param  list<LinkDecisionRecord>  $decisions
     * @return array{link_keys: array<string, string>, has_any_conflict: bool, conflict_items: list<array<string, mixed>>}
     */
    private function extractActiveConflicts(array $decisions, MetricCalculationContext $context, int $procId): array
    {
        $linkKeys = [];
        $conflictItems = [];

        foreach ($decisions as $decision) {
            $effectiveStatus = ($decision->hasOperatorOverride() && ! $decision->overrideIsStale && $decision->operatorOverrideStatus !== null)
                ? $decision->operatorOverrideStatus
                : $decision->status;

            if ($effectiveStatus !== LinkDecisionStatus::Conflict) {
                continue;
            }

            $leftVer = $decision->leftEvidenceRef['document_version_id'] ?? ($decision->leftEvidenceRef['version_id'] ?? null);
            $rightVer = $decision->rightEvidenceRef['document_version_id'] ?? ($decision->rightEvidenceRef['version_id'] ?? null);
            if ((is_int($leftVer) && $context->isVersionBlocked($procId, $leftVer)) || (is_int($rightVer) && $context->isVersionBlocked($procId, $rightVer))) {
                continue;
            }

            $kind = $decision->conflictKind ?? 'quantity_conflict';
            $linkKeys[$decision->linkKey] = $kind;
            $conflictItems[] = [
                'link_key' => $decision->linkKey,
                'conflict_kind' => $kind,
                'question_text' => $decision->questionText,
            ];
        }

        return [
            'link_keys' => $linkKeys,
            'has_any_conflict' => $linkKeys !== [],
            'conflict_items' => $conflictItems,
        ];
    }

    /**
     * @param  PackageReviewRecord|null  $activeReview
     * @param  array{link_keys: array<string, string>, has_any_conflict: bool, conflict_items: list<array<string, mixed>>}  $conflicts
     * @return list<array<string, mixed>>
     */
    private function collectCandidateLines(
        MetricCalculationContext $context,
        int $procId,
        ?object $activeReview,
        array $conflicts,
    ): array {
        $lines = [];

        if ($activeReview !== null && is_array($activeReview->demandLines) && $activeReview->demandLines !== []) {
            foreach ($activeReview->demandLines as $rawLine) {
                $docVerId = is_int($rawLine['document_version_id'] ?? null) ? $rawLine['document_version_id'] : null;
                $docId = is_int($rawLine['document_id'] ?? null) ? $rawLine['document_id'] : null;
                if ($context->isVersionBlocked($procId, $docVerId) || $context->isDocumentBlocked($procId, $docId)) {
                    continue;
                }

                $sourceOrigin = is_string($rawLine['source_origin'] ?? null) ? $rawLine['source_origin'] : 'estimate_item';
                $isAnalysisOrigin = in_array($sourceOrigin, [
                    DemandLedgerBuilder::SOURCE_ORIGIN_SPECIFICATION,
                    DemandLedgerBuilder::SOURCE_ORIGIN_KAC_OFFER,
                    DemandLedgerBuilder::SOURCE_ORIGIN_MARKETPLACE_OFFER,
                ], true);

                if ($isAnalysisOrigin && ! $context->capabilities->canViewAnalyses) {
                    continue;
                }
                if (! $isAnalysisOrigin && ! $context->capabilities->canViewEstimates) {
                    continue;
                }

                $lineKey = is_string($rawLine['line_key'] ?? null) ? $rawLine['line_key'] : 'line:'.count($lines);
                $lines[] = [
                    'line_key' => $lineKey,
                    'name' => is_string($rawLine['name'] ?? null) ? $rawLine['name'] : '',
                    'estimate_id' => is_int($rawLine['estimate_id'] ?? null) ? $rawLine['estimate_id'] : null,
                    'document_id' => $context->capabilities->canViewDocuments ? $docId : null,
                    'document_version_id' => $context->capabilities->canViewDocuments ? $docVerId : null,
                    'estimate_level' => is_string($rawLine['estimate_level'] ?? null) ? $rawLine['estimate_level'] : 'local',
                    'cluster_status' => is_string($rawLine['cluster_status'] ?? null) ? $rawLine['cluster_status'] : 'canonical',
                    'source_origin' => $sourceOrigin,
                    'demand_kind' => is_string($rawLine['demand_kind'] ?? null) ? $rawLine['demand_kind'] : 'supply',
                    'demand_subkind' => is_string($rawLine['demand_subkind'] ?? null) ? $rawLine['demand_subkind'] : 'supply_equipment',
                    'bucket' => is_string($rawLine['bucket'] ?? null) ? $rawLine['bucket'] : 'confirmed',
                    'clarification_reason' => is_string($rawLine['clarification_reason'] ?? null) ? $rawLine['clarification_reason'] : null,
                    'quantity' => is_array($rawLine['quantity'] ?? null) ? $rawLine['quantity'] : [],
                    'actor' => 'contractor',
                    'conflict_kind' => $conflicts['link_keys'][$lineKey] ?? null,
                ];
            }
        } elseif ($context->capabilities->canViewEstimates) {
            $ledger = $this->demandLedgerBuilder->buildForProcurement(
                procurementId: $procId,
                estimateScope: $context->scope->estimates,
                documentScope: $context->capabilities->canViewDocuments ? $context->scope->documents : null,
                actor: $context->actor,
            );

            foreach ($ledger->lines as $demandLine) {
                if ($context->isVersionBlocked($procId, $demandLine->documentVersionId) || $context->isDocumentBlocked($procId, $demandLine->documentId)) {
                    continue;
                }
                if (! $context->capabilities->canViewAnalyses && in_array($demandLine->sourceOrigin, [
                    DemandLedgerBuilder::SOURCE_ORIGIN_SPECIFICATION,
                    DemandLedgerBuilder::SOURCE_ORIGIN_KAC_OFFER,
                    DemandLedgerBuilder::SOURCE_ORIGIN_MARKETPLACE_OFFER,
                ], true)) {
                    continue;
                }

                $lines[] = $this->candidateFromDemandLine($demandLine, $context->capabilities->canViewDocuments, $conflicts['link_keys']);
            }
        }

        // Если `demand_lines` пусты, но активный `PackageReview` содержит `reconciled_items` и/или конфликты сверки
        // (например, эталон из ТЗ с конфликтом количества в S06), учитываем их под проверкой прав.
        if ($lines === [] && $activeReview !== null && $context->capabilities->canViewAnalyses) {
            $reconciledRaw = $activeReview->summaryJson['reconciled_items'] ?? [];
            if (is_array($reconciledRaw)) {
                foreach ($reconciledRaw as $raw) {
                    if (! is_array($raw)) {
                        continue;
                    }
                    if ($this->reconciledItemBlocked($raw, $context, $procId)) {
                        continue;
                    }

                    $linkKey = is_string($raw['link_key'] ?? null) ? trim($raw['link_key']) : 'rec:'.count($lines);
                    $actor = is_string($raw['effective_actor'] ?? null) ? strtolower(trim($raw['effective_actor'])) : 'contractor';
                    $itemStatus = is_string($raw['status'] ?? null) ? strtolower(trim($raw['status'])) : 'linked';
                    $conflictKind = $conflicts['link_keys'][$linkKey] ?? ($itemStatus === 'conflict' ? 'quantity_conflict' : null);

                    $rawQty = $raw['resolved_quantity'] ?? ($raw['quantity'] ?? null);
                    $rawUnit = is_string($raw['resolved_unit'] ?? null) ? $raw['resolved_unit'] : (is_string($raw['unit'] ?? null) ? $raw['unit'] : '');
                    $qtyStr = is_string($rawQty) || is_int($rawQty) || is_float($rawQty) ? (string) $rawQty : null;

                    $lines[] = [
                        'line_key' => $linkKey,
                        'name' => is_string($raw['name'] ?? null) ? $raw['name'] : '',
                        'estimate_id' => null,
                        'document_id' => null,
                        'document_version_id' => null,
                        'estimate_level' => 'local',
                        'cluster_status' => 'canonical',
                        'source_origin' => 'reconciled_item',
                        'demand_kind' => $actor === 'customer' ? DemandKind::WorkOnly->value : DemandKind::Supply->value,
                        'demand_subkind' => $actor === 'customer' ? DemandSubkind::CustomerSupplied->value : DemandSubkind::SupplyEquipment->value,
                        'bucket' => $conflictKind !== null ? DemandSheetBucket::NeedsClarification->value : DemandSheetBucket::Confirmed->value,
                        'clarification_reason' => $conflictKind,
                        'quantity' => $this->quantityNormalizer->normalize(quantity: $qtyStr, unitRaw: $rawUnit)->toArray(),
                        'actor' => $actor,
                        'conflict_kind' => $conflictKind,
                    ];
                }
            }
        }

        // Если в обзоре есть активные конфликты по link_key, которых не было среди demand_lines,
        // добавляем их как спорные исключённые строки, чтобы закупка никогда не считалась wholly_counted.
        $existingKeys = [];
        foreach ($lines as $l) {
            $lkVal = is_string($l['line_key'] ?? null) ? $l['line_key'] : '';
            if ($lkVal !== '') {
                $existingKeys[$lkVal] = true;
            }
        }
        if ($context->capabilities->canViewAnalyses) {
            foreach ($conflicts['conflict_items'] as $ci) {
                $lk = is_string($ci['link_key'] ?? null) ? $ci['link_key'] : '';
                if ($lk === '' || isset($existingKeys[$lk])) {
                    continue;
                }
                $conflictKindStr = is_string($ci['conflict_kind'] ?? null) ? $ci['conflict_kind'] : 'quantity_conflict';
                $lines[] = [
                    'line_key' => $lk,
                    'name' => is_string($ci['question_text'] ?? null) ? $ci['question_text'] : $lk,
                    'estimate_id' => null,
                    'document_id' => null,
                    'document_version_id' => null,
                    'estimate_level' => 'local',
                    'cluster_status' => DuplicateClusterStatus::Disputed->value,
                    'source_origin' => 'link_decision_conflict',
                    'demand_kind' => DemandKind::Supply->value,
                    'demand_subkind' => DemandSubkind::SupplyEquipment->value,
                    'bucket' => DemandSheetBucket::NeedsClarification->value,
                    'clarification_reason' => $conflictKindStr,
                    'quantity' => [],
                    'actor' => 'contractor',
                    'conflict_kind' => $conflictKindStr,
                ];
            }
        }

        return $lines;
    }

    /**
     * @param  array<string, string>  $conflictLinkKeys
     * @return array<string, mixed>
     */
    private function candidateFromDemandLine(DemandLine $line, bool $canViewDocuments, array $conflictLinkKeys): array
    {
        return [
            'line_key' => $line->lineKey,
            'name' => $line->name,
            'estimate_id' => $line->estimateId > 0 ? $line->estimateId : null,
            'document_id' => $canViewDocuments ? $line->documentId : null,
            'document_version_id' => $canViewDocuments ? $line->documentVersionId : null,
            'estimate_level' => $line->estimateLevel->value,
            'cluster_status' => $line->clusterStatus->value,
            'source_origin' => $line->sourceOrigin,
            'demand_kind' => $line->demandKind->value,
            'demand_subkind' => $line->demandSubkind->value,
            'bucket' => $line->bucket->value,
            'clarification_reason' => $line->clarificationReason,
            'quantity' => $line->quantity->toArray(),
            'actor' => $line->demandSubkind === DemandSubkind::CustomerSupplied ? 'customer' : 'contractor',
            'conflict_kind' => $conflictLinkKeys[$line->lineKey] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<int, int>  $duplicateEstimateMap
     * @return array{
     *     status: string,
     *     reason: ?string,
     *     bucket_key: ?string,
     *     dimension: ?string,
     *     base_si_unit: ?string,
     *     canonical_unit_code: ?string,
     *     value_si: ?numeric-string,
     *     raw_quantity: ?string,
     *     raw_unit: ?string,
     *     conversion_rule: ?array<string, mixed>,
     *     is_conflict: bool,
     *     is_disputed_or_incompatible: bool,
     *     is_incompatible_unit: bool
     * }
     */
    private function evaluateCandidateLine(
        array $line,
        array $duplicateEstimateMap,
        ?CanonicalUnit $targetCanonicalUnit,
        ?string $targetDimensionKey,
    ): array {
        $rawQtyArr = is_array($line['quantity'] ?? null) ? $line['quantity'] : [];
        /** @var array<string, mixed> $qtyArr */
        $qtyArr = [];
        foreach ($rawQtyArr as $qk => $qv) {
            $qtyArr[(string) $qk] = $qv;
        }
        $rawQty = is_string($qtyArr['raw_quantity'] ?? null) ? $qtyArr['raw_quantity'] : null;
        $rawUnit = is_string($qtyArr['unit_raw'] ?? null) ? $qtyArr['unit_raw'] : null;
        $isDeductible = ($qtyArr['is_deductible'] ?? false) === true;

        $estimateId = is_int($line['estimate_id'] ?? null) ? $line['estimate_id'] : null;
        $estimateLevel = is_string($line['estimate_level'] ?? null) ? $line['estimate_level'] : 'local';
        $clusterStatus = is_string($line['cluster_status'] ?? null) ? $line['cluster_status'] : 'canonical';
        $sourceOrigin = is_string($line['source_origin'] ?? null) ? $line['source_origin'] : '';
        $demandKind = is_string($line['demand_kind'] ?? null) ? $line['demand_kind'] : '';
        $demandSubkind = is_string($line['demand_subkind'] ?? null) ? $line['demand_subkind'] : '';
        $bucket = is_string($line['bucket'] ?? null) ? $line['bucket'] : '';
        $conflictKind = is_string($line['conflict_kind'] ?? null) ? $line['conflict_kind'] : null;
        $actor = is_string($line['actor'] ?? null) ? $line['actor'] : 'contractor';

        // 1. Жёсткое исключение offer_example (КАЦ / КП / маркетплейсы).
        if (
            $demandKind === DemandKind::OfferExample->value
            || $demandSubkind === DemandSubkind::OfferExample->value
            || $estimateLevel === EstimateLevel::OfferExample->value
            || in_array($sourceOrigin, [DemandLedgerBuilder::SOURCE_ORIGIN_KAC_OFFER, DemandLedgerBuilder::SOURCE_ORIGIN_MARKETPLACE_OFFER], true)
        ) {
            return $this->excludedEval('offer_example', $rawQty, $rawUnit);
        }

        // 2. Жёсткое исключение duplicate_of_estimate_id и дублей кластера.
        if (
            $clusterStatus === DuplicateClusterStatus::Duplicate->value
            || ($estimateId !== null && isset($duplicateEstimateMap[$estimateId]))
        ) {
            return $this->excludedEval('duplicate_estimate', $rawQty, $rawUnit);
        }

        // 3. Жёсткое исключение is_deductible.
        if ($isDeductible) {
            return $this->excludedEval('is_deductible', $rawQty, $rawUnit);
        }

        // 4. Жёсткое исключение спорных («Нужно уточнить», disputed cluster, conflict link_decision).
        if (
            $conflictKind !== null
            || $clusterStatus === DuplicateClusterStatus::Disputed->value
            || $bucket === DemandSheetBucket::NeedsClarification->value
        ) {
            $reason = $conflictKind ?? (is_string($line['clarification_reason'] ?? null) && $line['clarification_reason'] !== '' ? $line['clarification_reason'] : 'disputed');

            return $this->excludedEval(
                reason: $reason,
                rawQty: $rawQty,
                rawUnit: $rawUnit,
                isConflict: $conflictKind !== null || $clusterStatus === DuplicateClusterStatus::Disputed->value,
                isDisputedOrIncompatible: true,
            );
        }

        // 5. Исключение сводных итогов, давальческих материалов и не-поставок.
        if ($actor === 'customer' || $demandSubkind === DemandSubkind::CustomerSupplied->value) {
            return $this->excludedEval('customer_supplied', $rawQty, $rawUnit);
        }

        if ($demandKind !== DemandKind::Supply->value || in_array($estimateLevel, [EstimateLevel::Summary->value, EstimateLevel::Object->value, EstimateLevel::SummaryCertificate->value], true)) {
            return $this->excludedEval('non_supply', $rawQty, $rawUnit);
        }

        // 6. Строгая нормализация через CanonicalUnit / QuantityNormalizer (0 float, только BCMath).
        $normalized = $this->resolveNormalizedQuantity($qtyArr);
        if (! $normalized['is_summable'] || $normalized['canonical_unit'] === null || $normalized['value_si'] === null) {
            $reason = $normalized['exclusion_reason'] ?? 'unrecognized_unit';

            return $this->excludedEval(
                reason: $reason,
                rawQty: $rawQty,
                rawUnit: $rawUnit,
                isDisputedOrIncompatible: true,
            );
        }

        if (bccomp($normalized['value_si'], '0', 6) <= 0) {
            return $this->excludedEval('non_positive_quantity', $rawQty, $rawUnit);
        }

        $unit = $normalized['canonical_unit'];
        $bucketKey = $unit->dimension.':'.$unit->baseSiUnit;

        // 7. Проверка совместимости с целевой единицей (если задан `unit`).
        if ($targetCanonicalUnit !== null && ! $unit->isCompatibleWith($targetCanonicalUnit)) {
            return [
                'status' => 'excluded',
                'reason' => 'incompatible_unit',
                'bucket_key' => $bucketKey,
                'dimension' => $unit->dimension,
                'base_si_unit' => $unit->baseSiUnit,
                'canonical_unit_code' => $unit->canonicalUnitCode,
                'value_si' => $normalized['value_si'],
                'raw_quantity' => $rawQty,
                'raw_unit' => $rawUnit,
                'conversion_rule' => $normalized['conversion_rule'],
                'is_conflict' => false,
                'is_disputed_or_incompatible' => true,
                'is_incompatible_unit' => true,
            ];
        }

        return [
            'status' => 'included',
            'reason' => null,
            'bucket_key' => $bucketKey,
            'dimension' => $unit->dimension,
            'base_si_unit' => $unit->baseSiUnit,
            'canonical_unit_code' => $unit->canonicalUnitCode,
            'value_si' => $normalized['value_si'],
            'raw_quantity' => $rawQty,
            'raw_unit' => $rawUnit,
            'conversion_rule' => $normalized['conversion_rule'],
            'is_conflict' => false,
            'is_disputed_or_incompatible' => false,
            'is_incompatible_unit' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $qtyArr
     * @return array{
     *     is_summable: bool,
     *     canonical_unit: ?CanonicalUnit,
     *     value_si: ?numeric-string,
     *     exclusion_reason: ?string,
     *     conversion_rule: ?array<string, mixed>
     * }
     */
    private function resolveNormalizedQuantity(array $qtyArr): array
    {
        $isSummable = ($qtyArr['is_summable'] ?? false) === true;
        $isDeductible = ($qtyArr['is_deductible'] ?? false) === true;
        $exclusionReason = is_string($qtyArr['exclusion_reason'] ?? null) ? $qtyArr['exclusion_reason'] : null;

        $unitCode = is_string($qtyArr['canonical_unit_code'] ?? null) ? $qtyArr['canonical_unit_code'] : null;
        $unitRaw = is_string($qtyArr['unit_raw'] ?? null) ? $qtyArr['unit_raw'] : null;
        $unitBase = is_string($qtyArr['unit_base'] ?? null) ? $qtyArr['unit_base'] : null;
        $valueSiRaw = is_string($qtyArr['value_si'] ?? null) ? DecimalNormalizer::normalize($qtyArr['value_si']) : null;

        $canonicalUnit = null;
        if ($unitCode !== null) {
            $canonicalUnit = $this->unitRegistry->findByCode($unitCode);
        }
        if ($canonicalUnit === null && $unitRaw !== null) {
            $canonicalUnit = $this->unitRegistry->resolve($unitRaw);
        }
        if ($canonicalUnit === null && $unitBase !== null) {
            $canonicalUnit = $this->unitRegistry->resolve($unitBase);
        }

        if ($isSummable && ! $isDeductible && $canonicalUnit !== null && $valueSiRaw !== null) {
            return [
                'is_summable' => true,
                'canonical_unit' => $canonicalUnit,
                'value_si' => CanonicalUnit::trimTrailingZeros($valueSiRaw),
                'exclusion_reason' => null,
                'conversion_rule' => [
                    'canonical_unit_code' => $canonicalUnit->canonicalUnitCode,
                    'applied_multiplier' => is_string($qtyArr['applied_multiplier'] ?? null) ? $qtyArr['applied_multiplier'] : '1',
                    'to_si_factor' => $canonicalUnit->toSiFactor,
                    'base_si_unit' => $canonicalUnit->baseSiUnit,
                ],
            ];
        }

        if ($exclusionReason !== null || $isDeductible) {
            return [
                'is_summable' => false,
                'canonical_unit' => $canonicalUnit,
                'value_si' => null,
                'exclusion_reason' => $isDeductible ? 'is_deductible' : $exclusionReason,
                'conversion_rule' => null,
            ];
        }

        // Фолбэк: повторная нормализация через QuantityNormalizer если передана сырая величина.
        $rawQty = is_string($qtyArr['raw_quantity'] ?? null) ? $qtyArr['raw_quantity'] : null;
        $basisRaw = is_string($qtyArr['basis'] ?? null) ? QuantityBasis::tryFrom($qtyArr['basis']) : null;
        $normalized = $this->quantityNormalizer->normalize(
            quantity: $rawQty,
            unitRaw: $unitRaw,
            unitBase: $unitBase,
            unitMultiplier: is_string($qtyArr['declared_multiplier'] ?? null) ? $qtyArr['declared_multiplier'] : null,
            basis: $basisRaw,
            isDeductible: $isDeductible,
            alreadyNormalizedToBase: ($qtyArr['already_normalized_to_base'] ?? false) === true,
        );

        return [
            'is_summable' => $normalized->isSummable && ! $normalized->isDeductible,
            'canonical_unit' => $normalized->canonicalUnit,
            'value_si' => $normalized->valueSi,
            'exclusion_reason' => $normalized->exclusionReason,
            'conversion_rule' => $normalized->canonicalUnit !== null ? [
                'canonical_unit_code' => $normalized->canonicalUnit->canonicalUnitCode,
                'applied_multiplier' => $normalized->appliedMultiplier,
                'to_si_factor' => $normalized->canonicalUnit->toSiFactor,
                'base_si_unit' => $normalized->canonicalUnit->baseSiUnit,
            ] : null,
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     reason: ?string,
     *     bucket_key: ?string,
     *     dimension: ?string,
     *     base_si_unit: ?string,
     *     canonical_unit_code: ?string,
     *     value_si: ?numeric-string,
     *     raw_quantity: ?string,
     *     raw_unit: ?string,
     *     conversion_rule: ?array<string, mixed>,
     *     is_conflict: bool,
     *     is_disputed_or_incompatible: bool,
     *     is_incompatible_unit: bool
     * }
     */
    private function excludedEval(
        string $reason,
        ?string $rawQty,
        ?string $rawUnit,
        bool $isConflict = false,
        bool $isDisputedOrIncompatible = false,
    ): array {
        return [
            'status' => 'excluded',
            'reason' => $reason,
            'bucket_key' => null,
            'dimension' => null,
            'base_si_unit' => null,
            'canonical_unit_code' => null,
            'value_si' => null,
            'raw_quantity' => $rawQty,
            'raw_unit' => $rawUnit,
            'conversion_rule' => null,
            'is_conflict' => $isConflict,
            'is_disputed_or_incompatible' => $isDisputedOrIncompatible,
            'is_incompatible_unit' => false,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $raw
     */
    private function reconciledItemBlocked(array $raw, MetricCalculationContext $context, int $procId): bool
    {
        $vers = $raw['document_version_ids'] ?? [];
        if (is_array($vers)) {
            foreach ($vers as $vid) {
                if (is_int($vid) && $context->isVersionBlocked($procId, $vid)) {
                    return true;
                }
            }
        }

        $single = $raw['document_version_id'] ?? null;

        return is_int($single) && $context->isVersionBlocked($procId, $single);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function buildSourceRef(array $line, bool $canViewDocuments): string
    {
        $lineKey = is_string($line['line_key'] ?? null) ? $line['line_key'] : 'line';
        $estimateId = is_int($line['estimate_id'] ?? null) ? $line['estimate_id'] : null;
        if ($estimateId !== null) {
            return 'estimate:'.$estimateId.'#'.$lineKey;
        }

        if ($canViewDocuments && is_int($line['document_id'] ?? null)) {
            return 'document:'.$line['document_id'].'#'.$lineKey;
        }

        return $lineKey;
    }

    private function resolveQueryFilter(MetricCalculationContext $context): ?string
    {
        $filters = is_array($context->dimensions['filters'] ?? null) ? $context->dimensions['filters'] : [];
        $raw = $filters['query'] ?? ($context->dimensions['query'] ?? null);

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        return mb_strtolower(trim($raw), 'UTF-8');
    }

    private function matchesQueryFilter(string $name, string $queryFilter): bool
    {
        return str_contains(mb_strtolower($name, 'UTF-8'), $queryFilter);
    }
}

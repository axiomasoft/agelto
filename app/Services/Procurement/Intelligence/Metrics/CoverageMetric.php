<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Metrics;

use App\Dto\Procurement\Intelligence\Package\PackageDocumentStatus;
use App\Repositories\Procurement\Intelligence\Agent\AgentMetricsReadRepository;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;

/**
 * Детерминированная метрика `coverage/1` (06.1b, S02, S06).
 *
 * Гарантии:
 * - разделяет видимые закупки на 4 взаимоисключающих бакета: `covered`, `partial`, `missing`, `unverified`;
 * - сохраняет 100%-ную раскладку Zero Silent Loss по документам:
 *   `analyzed + classified_skip + pending + tool_failure + source_unavailable === total_docs`;
 * - возвращает число уникальных документов по `content_sha256`;
 * - при пустом знаменателе (`0` доступных закупок) возвращает `status = 'empty_denominator'` и `value = null`;
 * - строго работает по авторизованному подмножеству без утечки скрытых закупок или заголовков.
 */
final readonly class CoverageMetric implements MetricCalculatorInterface
{
    public const string KEY = 'coverage';

    public const int VERSION = 1;

    public function __construct(
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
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
        return ['coverage_bucket', 'role'];
    }

    public function calculate(MetricCalculationContext $context): MetricCalculationResult
    {
        $roleFilter = $this->resolveRoleFilter($context->dimensions);
        $procurementIds = $context->visibleProcurementIds;
        sort($procurementIds, SORT_NUMERIC);

        $buckets = [
            'covered' => 0,
            'partial' => 0,
            'missing' => 0,
            'unverified' => 0,
        ];

        $docTotals = [
            'total_docs' => 0,
            'analyzed' => 0,
            'classified_skip' => 0,
            'pending' => 0,
            'tool_failure' => 0,
            'source_unavailable' => 0,
        ];

        /** @var array<int, list<int>> $versionIdsByProcurement */
        $versionIdsByProcurement = [];
        $allVisibleVersionIds = [];
        /** @var array<int, array<string, mixed>> $perProcData */
        $perProcData = [];

        foreach ($procurementIds as $procId) {
            $snapshot = $this->gate->readPackageSnapshot($context->actor, $procId, $context->scope);

            $canVerify = $context->capabilities->canViewDocuments && $context->capabilities->canViewAnalyses;
            $procDocs = [
                'total_docs' => 0,
                'analyzed' => 0,
                'classified_skip' => 0,
                'pending' => 0,
                'tool_failure' => 0,
                'source_unavailable' => 0,
            ];
            $roleMatchedAnalyzed = 0;
            $procVersionIds = [];

            if ($context->capabilities->canViewDocuments) {
                foreach ($snapshot->documents as $doc) {
                    if ($context->isDocumentBlocked($procId, $doc->documentId)) {
                        continue;
                    }
                    if ($context->isVersionBlocked($procId, $doc->versionId)) {
                        continue;
                    }

                    $procDocs['total_docs']++;
                    match ($doc->status) {
                        PackageDocumentStatus::Analyzed => $procDocs['analyzed']++,
                        PackageDocumentStatus::ClassifiedSkip => $procDocs['classified_skip']++,
                        PackageDocumentStatus::Pending => $procDocs['pending']++,
                        PackageDocumentStatus::ToolFailure => $procDocs['tool_failure']++,
                        PackageDocumentStatus::SourceUnavailable => $procDocs['source_unavailable']++,
                    };

                    if ($doc->status === PackageDocumentStatus::Analyzed) {
                        if ($roleFilter === null || $this->documentMatchesRole($doc->screeningDocumentType?->value, $doc->primaryEstimateCount, $roleFilter)) {
                            $roleMatchedAnalyzed++;
                        }
                    }

                    if ($doc->versionId !== null) {
                        $procVersionIds[$doc->versionId] = $doc->versionId;
                        $allVisibleVersionIds[$doc->versionId] = $doc->versionId;
                    }
                }
            }

            $unresolvedDocs = $procDocs['pending'] + $procDocs['tool_failure'] + $procDocs['source_unavailable'];

            if (! $canVerify || $snapshot->isStale()) {
                $bucket = 'unverified';
                $reason = ! $canVerify ? 'insufficient_permissions' : ($snapshot->staleReason ?? 'composition_stale');
            } elseif ($procDocs['total_docs'] === 0 || $roleMatchedAnalyzed === 0) {
                $bucket = 'missing';
                $reason = match (true) {
                    $procDocs['total_docs'] === 0 => 'no_documents',
                    $roleFilter !== null && $procDocs['analyzed'] > 0 => 'missing_role_result',
                    $procDocs['classified_skip'] === $procDocs['total_docs'] => 'only_classified_skip',
                    $procDocs['tool_failure'] > 0 => 'tool_failure',
                    $procDocs['source_unavailable'] > 0 => 'source_unavailable',
                    default => 'pending_analysis',
                };
            } elseif ($unresolvedDocs === 0) {
                $bucket = 'covered';
                $reason = null;
            } else {
                $bucket = 'partial';
                $reason = 'unresolved_documents_remaining';
            }

            $buckets[$bucket]++;
            foreach ($docTotals as $k => $v) {
                $docTotals[$k] += $procDocs[$k];
            }

            $versionIdsByProcurement[$procId] = array_values($procVersionIds);
            $perProcData[$procId] = [
                'procurement_id' => $procId,
                'bucket' => $bucket,
                'reason' => $reason,
                'composition_key' => $snapshot->compositionKey,
                'generation' => $snapshot->generation,
                'docs' => $procDocs,
                'role_matched_analyzed' => $roleMatchedAnalyzed,
            ];
        }

        $hashesByVersion = $context->capabilities->canViewDocuments
            ? $this->metricsRead->loadContentHashesByVersionIds(array_values($allVisibleVersionIds))
            : [];

        $globalUniqueSha = [];
        $contributors = [];
        $fingerprintRows = [];

        foreach ($procurementIds as $procId) {
            $info = $perProcData[$procId];
            $procUniqueSha = [];
            foreach ($versionIdsByProcurement[$procId] ?? [] as $vid) {
                $sha = $hashesByVersion[$vid] ?? null;
                if ($sha !== null) {
                    $procUniqueSha[$sha] = true;
                    $globalUniqueSha[$sha] = true;
                }
            }

            $bucket = is_string($info['bucket'] ?? null) ? $info['bucket'] : 'unverified';
            $included = $bucket === 'covered' || $bucket === 'partial';
            /** @var array{total_docs: int, analyzed: int, classified_skip: int, pending: int, tool_failure: int, source_unavailable: int} $docs */
            $docs = $info['docs'];

            $contributors[] = [
                'procurement_id' => $procId,
                'group' => $bucket,
                'status' => $included ? 'included' : 'excluded',
                'coverage_bucket' => $bucket,
                'total_docs' => $docs['total_docs'],
                'analyzed' => $docs['analyzed'],
                'classified_skip' => $docs['classified_skip'],
                'pending' => $docs['pending'],
                'tool_failure' => $docs['tool_failure'],
                'source_unavailable' => $docs['source_unavailable'],
                'unique_documents_by_sha256' => count($procUniqueSha),
                'reason' => $info['reason'],
                'source_ref' => 'procurement:'.$procId,
            ];

            $shaList = array_keys($procUniqueSha);
            sort($shaList, SORT_STRING);
            $fingerprintRows[] = [
                'procurement_id' => $procId,
                'composition_key' => $info['composition_key'],
                'generation' => $info['generation'],
                'bucket' => $bucket,
                'docs' => $docs,
                'sha256s' => $shaList,
            ];
        }

        $denominator = count($procurementIds);
        $numeratorCovered = $buckets['covered'];
        $numeratorAnyAnalyzed = $buckets['covered'] + $buckets['partial'];
        $uniqueShaCount = count($globalUniqueSha);

        $warnings = [];
        if ($context->permissionsChangedSinceSelection) {
            $warnings[] = 'permissions_changed_since_selection';
        }
        if ($buckets['unverified'] > 0) {
            $warnings[] = 'unverified_procurements_present';
        }
        if ($docTotals['tool_failure'] > 0) {
            $warnings[] = 'tool_failures_present';
        }
        if ($docTotals['source_unavailable'] > 0) {
            $warnings[] = 'source_unavailable_present';
        }

        if ($denominator === 0) {
            $status = 'empty_denominator';
            $value = null;
            $anyAnalyzedRatio = null;
            $warnings[] = 'empty_denominator';
        } else {
            $value = CanonicalUnit::trimTrailingZeros(bcdiv((string) $numeratorCovered, (string) $denominator, 6));
            $anyAnalyzedRatio = CanonicalUnit::trimTrailingZeros(bcdiv((string) $numeratorAnyAnalyzed, (string) $denominator, 6));
            $status = ($buckets['unverified'] > 0 || $buckets['partial'] > 0 || $buckets['missing'] > 0)
                ? 'partial'
                : 'ok';
        }

        $docCoverageRatio = $docTotals['total_docs'] > 0
            ? CanonicalUnit::trimTrailingZeros(bcdiv((string) $docTotals['analyzed'], (string) $docTotals['total_docs'], 6))
            : null;

        $inputsHash = MetricCalculationResult::hashCanonicalInputs([
            'metric_key' => self::KEY,
            'metric_version' => self::VERSION,
            'selection_id' => $context->selectionId,
            'visibility_version' => $context->capabilities->visibilityVersion,
            'visible_procurement_ids' => $procurementIds,
            'dimensions' => $context->dimensions,
            'rows' => $fingerprintRows,
        ]);

        $coverageSummary = [
            'base_procurements' => $denominator,
            'covered' => $buckets['covered'],
            'partial' => $buckets['partial'],
            'missing' => $buckets['missing'],
            'unverified' => $buckets['unverified'],
            'zero_silent_loss' => $docTotals,
            'unique_documents_by_sha256' => $uniqueShaCount,
        ];

        $resultPayload = [
            'metric' => $this->identifier(),
            'metric_key' => self::KEY,
            'metric_version' => self::VERSION,
            'status' => $status,
            'formula' => 'covered_procurements / visible_procurements (with 100% Zero Silent Loss document breakdown)',
            'value' => $value,
            'any_analyzed_ratio' => $anyAnalyzedRatio,
            'document_coverage_ratio' => $docCoverageRatio,
            'numerator' => $numeratorCovered,
            'numerator_with_partial' => $numeratorAnyAnalyzed,
            'denominator' => $denominator,
            'buckets' => $buckets,
            'zero_silent_loss' => $docTotals,
            'unique_documents_by_sha256' => $uniqueShaCount,
            'role_filter' => $roleFilter,
            'groups' => [
                ['group' => 'covered', 'procurements' => $buckets['covered']],
                ['group' => 'partial', 'procurements' => $buckets['partial']],
                ['group' => 'missing', 'procurements' => $buckets['missing']],
                ['group' => 'unverified', 'procurements' => $buckets['unverified']],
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
     * @param  array<string, mixed>  $dimensions
     */
    private function resolveRoleFilter(array $dimensions): ?string
    {
        $filters = is_array($dimensions['filters'] ?? null) ? $dimensions['filters'] : [];
        $raw = $dimensions['role'] ?? ($filters['role'] ?? null);
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        return strtolower(trim($raw));
    }

    private function documentMatchesRole(?string $screeningType, int $primaryEstimateCount, string $roleFilter): bool
    {
        if ($roleFilter === 'estimate') {
            return $primaryEstimateCount > 0 || $screeningType === 'estimate';
        }

        return $screeningType !== null && strtolower($screeningType) === $roleFilter;
    }
}

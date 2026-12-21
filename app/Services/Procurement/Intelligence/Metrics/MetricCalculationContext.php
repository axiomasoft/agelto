<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Metrics;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Models\User;
use App\Services\Procurement\Intelligence\Agent\AgentCapabilities;

/**
 * Авторизованный контекст вычисления детерминированной метрики по выборке агента (06.1b, S06).
 *
 * Содержит СТРОГО прошедшие живую перепроверку AzGuard и 152-ФЗ `visibleProcurementIds` —
 * скрытые закупки и отозванные версии физически исключены до входа в калькулятор.
 */
final readonly class MetricCalculationContext
{
    /**
     * @param  list<int>  $visibleProcurementIds  Отсортированный уникальный список видимых procurement_id.
     * @param  array<string, mixed>  $selectionQuerySpec
     * @param  array<string, mixed>  $dimensions
     * @param  array<int, true>  $redactedVersionIds
     * @param  array<int, array{document_ids: array<int, true>, version_ids: array<int, true>}>  $removedByProcurement
     */
    public function __construct(
        public User $actor,
        public AgentCapabilities $capabilities,
        public PackageReadScope $scope,
        public string $selectionId,
        public array $visibleProcurementIds,
        public array $selectionQuerySpec,
        public array $dimensions,
        public array $redactedVersionIds,
        public array $removedByProcurement,
        public string $asOf,
        public bool $permissionsChangedSinceSelection = false,
    ) {}

    public function isVersionBlocked(int $procurementId, ?int $versionId): bool
    {
        if ($versionId === null) {
            return false;
        }

        if (isset($this->redactedVersionIds[$versionId])) {
            return true;
        }

        return isset($this->removedByProcurement[$procurementId]['version_ids'][$versionId]);
    }

    public function isDocumentBlocked(int $procurementId, ?int $documentId): bool
    {
        if ($documentId === null) {
            return false;
        }

        return isset($this->removedByProcurement[$procurementId]['document_ids'][$documentId]);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Intelligence\Package\PackageSnapshot;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Agent\AgentSelectionRecord;
use App\Repositories\Procurement\Intelligence\Agent\AgentSelectionRepository;
use App\Repositories\Procurement\Intelligence\Agent\AgentVisibilityRepository;
use App\Repositories\Procurement\Intelligence\Package\PackageReadRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Единый read-only слой авторизованного чтения (06.1a, D01, I9, S06, S11).
 *
 * Гарантии:
 * - использует ТОЛЬКО существующие права AzGuard (`Procurement`, `Document`, `Analysis`, `Estimate`)
 *   и ту же фильтрацию `FilamentGate::visible` / `AzGuard::panel('admin')->visibility()`, что и Filament;
 * - v1-инвариант `tenant_id IS NULL` проверяется на каждом входе и в каждом SQL-запросе `agelto_intel`;
 * - неотвратимый 152-ФЗ takedown (`intel_archive_takedowns` и отозванные версии синтезов) и снятые
 *   связи (`removed_at`) отфильтровываются на каждом чтении;
 * - повторно проверяет права при каждом открытии `selection_id` (отзыв прав после создания выборки
 *   немедленно скрывает недоступные закупки и документы);
 * - жёстко отклоняет попытки мутаций и raw SQL во входных аргументах.
 */
final readonly class AuthorizedIntelligenceReadGate
{
    /** @var list<string> */
    private const array FORBIDDEN_KEYS = [
        'sql',
        'raw_sql',
        'query_sql',
        'raw',
        'statement',
        'where_raw',
        'order_raw',
        'select_raw',
        'having_raw',
        'mutation',
        'mutate',
        'write',
        'command',
        'exec',
        'execute',
        'ddl',
        'dml',
        'actor_id',
        'user_id',
        'impersonate',
        'as_admin',
        'bypass_auth',
        'bypass_guard',
        'role_override',
        'override_permissions',
        'sudo',
    ];

    private const string RAW_SQL_PATTERN = '/(?:\b(?:SELECT\s+.+\s+FROM|INSERT\s+INTO|UPDATE\s+\S+\s+SET|DELETE\s+FROM|DROP\s+(?:TABLE|DATABASE|INDEX|SCHEMA)|TRUNCATE\s+TABLE|ALTER\s+TABLE|CREATE\s+(?:TABLE|INDEX|FUNCTION|TRIGGER)|UNION\s+(?:ALL\s+)?SELECT|PG_SLEEP\s*\(|COPY\s+\S+\s+(?:FROM|TO))\b|;\s*(?:--|\b(?:SELECT|INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|GRANT|REVOKE)\b))/is';

    public function __construct(
        private AgentVisibilityRepository $visibility = new AgentVisibilityRepository,
        private AgentSelectionRepository $selections = new AgentSelectionRepository,
        private IntelTakedownRepository $takedowns = new IntelTakedownRepository,
        private PackageReadRepository $packageRead = new PackageReadRepository,
    ) {}

    /**
     * Вычисляет живую матрицу прав AzGuard для пользователя.
     */
    public function capabilitiesFor(User $actor): AgentCapabilities
    {
        $canViewProcurements = $actor->hasPermission(ProcurementPermission::View);
        $canViewDocuments = $actor->hasPermission(DocumentPermission::View);
        $canViewAnalyses = $canViewDocuments && $actor->hasPermission(AnalysisPermission::View);
        $canViewEstimates = $actor->hasPermission(EstimatePermission::View);

        $signature = sprintf(
            'v1:u=%d:p=%d:d=%d:a=%d:e=%d',
            $this->requireActorId($actor),
            $canViewProcurements ? 1 : 0,
            $canViewDocuments ? 1 : 0,
            $canViewAnalyses ? 1 : 0,
            $canViewEstimates ? 1 : 0,
        );

        return new AgentCapabilities(
            canViewProcurements: $canViewProcurements,
            canViewDocuments: $canViewDocuments,
            canViewAnalyses: $canViewAnalyses,
            canViewEstimates: $canViewEstimates,
            visibilityVersion: hash('sha256', $signature),
        );
    }

    /**
     * Строит серверную область `PackageReadScope`, побитово идентичную Filament-панели.
     */
    public function scopeFor(User $actor, mixed $tenantId = null): PackageReadScope
    {
        if ($tenantId !== null) {
            throw new AgentInvalidRequestException(
                'v1 public platform invariant violated: tenant_id must be NULL.',
                'tenant_id_forbidden',
            );
        }

        return $this->visibility->buildVisibilityScope($actor);
    }

    /**
     * Возвращает отсортированный список видимых и не-отозванных по 152-ФЗ `procurement_id` в `agelto`.
     *
     * @param  list<int>|null  $candidateIds
     * @return list<int>
     */
    public function visibleProcurementIds(
        User $actor,
        ?array $candidateIds = null,
        ?int $lotId = null,
        ?PackageReadScope $scope = null,
    ): array {
        $capabilities = $this->capabilitiesFor($actor);
        if (! $capabilities->canViewProcurements) {
            return [];
        }

        $visible = $this->visibility->visibleProcurementIds(
            actor: $actor,
            candidateIds: $candidateIds,
            lotId: $lotId,
            scope: $scope,
        );

        if ($visible === []) {
            return [];
        }

        $takenDown = $this->takedowns->filterActiveTakedownProcurementIds($visible);
        if ($takenDown === []) {
            return $visible;
        }

        $takenDownMap = array_fill_keys($takenDown, true);

        return array_values(array_filter(
            $visible,
            static fn (int $id): bool => ! isset($takenDownMap[$id]),
        ));
    }

    public function isProcurementVisible(User $actor, int $procurementId, ?PackageReadScope $scope = null): bool
    {
        if ($procurementId <= 0) {
            return false;
        }

        if (! $this->capabilitiesFor($actor)->canViewProcurements) {
            return false;
        }

        if ($this->takedowns->isTakedownActive($procurementId)) {
            return false;
        }

        return $this->visibility->loadVisibleProcurement($actor, $procurementId, $scope) !== null;
    }

    /**
     * Требует видимость закупки в `agelto` и отсутствие 152-ФЗ takedown.
     *
     * @throws AuthorizationException
     */
    public function assertProcurementVisible(
        User $actor,
        int $procurementId,
        ?PackageReadScope $scope = null,
    ): Procurement {
        if ($procurementId <= 0 || ! $this->capabilitiesFor($actor)->canViewProcurements) {
            throw new AuthorizationException('Procurement is not accessible.');
        }

        if ($this->takedowns->isTakedownActive($procurementId)) {
            throw new AuthorizationException('Procurement is not accessible.');
        }

        $procurement = $this->visibility->loadVisibleProcurement($actor, $procurementId, $scope);
        if ($procurement === null) {
            throw new AuthorizationException('Procurement is not accessible.');
        }

        return $procurement;
    }

    /**
     * Повторно проверяет владельца `selection_id` (`created_by = $actor->id`), срок действия,
     * текущие права AzGuard и 152-ФЗ takedown для всех закупок сохранённой выборки.
     *
     * @return array{
     *     selection: AgentSelectionRecord,
     *     visible_procurement_ids: list<int>,
     *     excluded_count: int,
     *     capabilities: AgentCapabilities,
     *     permissions_changed: bool
     * }
     *
     * @throws AuthorizationException
     * @throws AgentSelectionExpiredException
     */
    public function resolveOwnedSelection(
        User $actor,
        string $selectionId,
        bool $allowExpired = false,
        ?CarbonImmutable $now = null,
    ): array {
        $actorId = $this->requireActorId($actor);
        $selection = $this->selections->requireOwnedForActor($selectionId, $actorId);

        if (! $allowExpired && $selection->isExpired($now)) {
            throw new AgentSelectionExpiredException($selection->id);
        }

        $capabilities = $this->capabilitiesFor($actor);
        if (! $capabilities->canViewProcurements) {
            throw new AuthorizationException('Procurement read access denied.');
        }

        $storedIds = $selection->procurementIds();
        $visibleIds = $storedIds === []
            ? []
            : $this->visibleProcurementIds($actor, candidateIds: $storedIds);

        $savedVisibilityVersion = $selection->visibilityVersion();
        $permissionsChanged = $savedVisibilityVersion !== null
            && ! hash_equals($savedVisibilityVersion, $capabilities->visibilityVersion);

        return [
            'selection' => $selection,
            'visible_procurement_ids' => $visibleIds,
            'excluded_count' => max(0, count($storedIds) - count($visibleIds)),
            'capabilities' => $capabilities,
            'permissions_changed' => $permissionsChanged,
        ];
    }

    /**
     * Читает живой снимок пакета через `PackageReadRepository` под единым `PackageReadScope`.
     *
     * @throws AuthorizationException
     */
    public function readPackageSnapshot(
        User $actor,
        int $procurementId,
        ?PackageReadScope $scope = null,
    ): PackageSnapshot {
        $resolvedScope = $scope ?? $this->scopeFor($actor);
        $this->assertProcurementVisible($actor, $procurementId, $resolvedScope);

        return $this->packageRead->forProcurement($resolvedScope, $procurementId);
    }

    /**
     * @param  list<int>  $procurementIds
     * @return array<int, true>
     */
    public function redactedVersionIdsForProcurements(array $procurementIds): array
    {
        return $this->visibility->loadRedactedVersionIdsForProcurements($procurementIds);
    }

    /**
     * @return array{document_ids: array<int, true>, version_ids: array<int, true>}
     */
    public function removedDocumentAndVersionIds(int $procurementId): array
    {
        return $this->visibility->loadRemovedDocumentAndVersionIds($procurementId);
    }

    /**
     * Жёстко отклоняет raw SQL, мутирующие параметры и не-NULL `tenant_id` во входном массиве.
     *
     * @param  array<array-key, mixed>  $input
     */
    public function assertNoMutationOrRawSql(array $input, string $path = ''): void
    {
        foreach ($input as $key => $value) {
            $keyStr = is_string($key) ? strtolower(trim($key)) : '';
            $currentPath = $path === '' ? (string) $key : $path.'.'.$key;

            if ($keyStr === 'tenant_id' && $value !== null) {
                throw new AgentInvalidRequestException(
                    'v1 public platform invariant violated: tenant_id must be NULL.',
                    'tenant_id_forbidden',
                );
            }

            if ($keyStr !== '' && in_array($keyStr, self::FORBIDDEN_KEYS, true)) {
                throw new AgentInvalidRequestException(
                    "Forbidden parameter '{$currentPath}' is rejected in read-only agent operations.",
                    'forbidden_parameter',
                );
            }

            if (is_string($value)) {
                if (preg_match(self::RAW_SQL_PATTERN, $value) === 1) {
                    throw new AgentInvalidRequestException(
                        "Raw SQL payload is forbidden in parameter '{$currentPath}'.",
                        'raw_sql_forbidden',
                    );
                }
            } elseif (is_array($value)) {
                $this->assertNoMutationOrRawSql($value, $currentPath);
            }
        }
    }

    /**
     * Проверяет, что все ключи верхнего уровня принадлежат строгому белому списку.
     *
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $allowedKeys
     */
    public function assertAllowedKeys(array $input, array $allowedKeys, string $context): void
    {
        $allowedMap = array_fill_keys($allowedKeys, true);
        foreach (array_keys($input) as $key) {
            if (! is_string($key) || ! isset($allowedMap[$key])) {
                throw new AgentInvalidRequestException(
                    "Unsupported parameter '{$key}' for {$context}.",
                    'invalid_parameter',
                );
            }
        }
    }

    public function requireActorId(User $actor): int
    {
        $key = $actor->getKey();
        if (is_int($key) && $key > 0) {
            return $key;
        }
        if (is_string($key) && ctype_digit($key) && (int) $key > 0) {
            return (int) $key;
        }

        throw new AuthorizationException('Actor must have a persisted user identifier.');
    }

    public function visibilityRepository(): AgentVisibilityRepository
    {
        return $this->visibility;
    }

    public function selectionRepository(): AgentSelectionRepository
    {
        return $this->selections;
    }
}

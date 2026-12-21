<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent\Operations;

use App\Models\User;
use App\Repositories\Procurement\Intelligence\Agent\AgentCalculationRepository;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\Agent\AgentOperationName;
use App\Services\Procurement\Intelligence\Agent\AgentOperationResponse;
use App\Services\Procurement\Intelligence\Agent\AgentOperationStatus;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use App\Services\Procurement\Intelligence\Metrics\MetricCalculationContext;
use App\Services\Procurement\Intelligence\Metrics\MetricsRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Read-only операция `aggregate`: вычисляет детерминированную метрику (`coverage/1`,
 * `requirement_share/1`, `confirmed_supply_qty/1`) по зафиксированной выборке `selection_id`
 * с обязательной повторной проверкой прав AzGuard и 152-ФЗ на каждом элементе выборки
 * и идемпотентным сохранением в `intel_agent_calculations` (06.1b, S06, S11).
 */
final readonly class AggregateOperation implements AgentOperationInterface
{
    public const int MAX_GROUP_BY_DIMENSIONS = 2;

    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'selection_id',
        'metric',
        'metric_version',
        'group_by',
        'unit',
        'period',
        'role',
        'filters',
        'tenant_id',
    ];

    /** @var list<string> */
    private const array ALLOWED_FILTER_KEYS = [
        'actor',
        'actors',
        'parameter_code',
        'unit_id',
        'unit_raw',
        'min_value_si',
        'max_value_si',
        'query',
        'term_ids',
        'role',
        'section_roles',
        'include_card_and_estimate_denominator',
    ];

    public function __construct(
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        private MetricsRegistry $metricsRegistry = new MetricsRegistry,
        private AgentCalculationRepository $calculations = new AgentCalculationRepository,
    ) {}

    public function operationName(): string
    {
        return AgentOperationName::Aggregate->value;
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException
     */
    public function execute(User $actor, array $input): AgentOperationResponse
    {
        $callId = (string) Str::uuid7();
        $this->gate->assertNoMutationOrRawSql($input);
        $this->gate->assertAllowedKeys($input, self::ALLOWED_KEYS, 'aggregate');

        $selectionId = $input['selection_id'] ?? null;
        if (! is_string($selectionId) || ! Str::isUuid($selectionId)) {
            throw new AgentInvalidRequestException('Parameter selection_id must be a valid UUID.', 'invalid_selection_id');
        }

        $metricRaw = $input['metric'] ?? null;
        if (! is_string($metricRaw) || trim($metricRaw) === '') {
            throw new AgentInvalidRequestException('Parameter metric must be a non-empty string.', 'invalid_metric');
        }

        $explicitVersion = $input['metric_version'] ?? null;
        if ($explicitVersion !== null && (! is_int($explicitVersion) || $explicitVersion <= 0)) {
            throw new AgentInvalidRequestException('Parameter metric_version must be a positive integer or null.', 'invalid_metric_version');
        }

        $calculator = $this->metricsRegistry->resolve($metricRaw, $explicitVersion);

        $groupBy = $this->parseGroupBy($input['group_by'] ?? [], $calculator->allowedDimensions());
        $unit = $this->parseOptionalString($input['unit'] ?? null, 'unit');
        $period = $this->parseOptionalString($input['period'] ?? null, 'period');
        $role = $this->parseOptionalString($input['role'] ?? null, 'role');

        $rawFilters = $input['filters'] ?? [];
        if (! is_array($rawFilters)) {
            throw new AgentInvalidRequestException('Parameter filters must be an associative array.', 'invalid_filters');
        }
        $this->gate->assertAllowedKeys($rawFilters, self::ALLOWED_FILTER_KEYS, 'aggregate.filters');
        /** @var array<string, mixed> $filters */
        $filters = $rawFilters;

        // 1. Обязательная проверка владения selection_id, срока действия, живых прав AzGuard и 152-ФЗ!
        $actorId = $this->gate->requireActorId($actor);
        $scope = $this->gate->scopeFor($actor, $input['tenant_id'] ?? null);
        $resolved = $this->gate->resolveOwnedSelection($actor, $selectionId);
        $selection = $resolved['selection'];
        $visibleProcIds = $resolved['visible_procurement_ids'];
        $capabilities = $resolved['capabilities'];

        // 2. Загружаем актуальные 152-ФЗ отзывы версий и снятые связи removed_at по каждому видимому элементу.
        $redactedVersionIds = $this->gate->redactedVersionIdsForProcurements($visibleProcIds);
        $removedByProcurement = [];
        foreach ($visibleProcIds as $procId) {
            $removedByProcurement[$procId] = $this->gate->removedDocumentAndVersionIds($procId);
        }

        $dimensions = [
            'group_by' => $groupBy,
            'unit' => $unit,
            'period' => $period,
            'role' => $role,
            'filters' => $filters,
        ];

        $asOf = CarbonImmutable::now('UTC')->toIso8601String();
        $context = new MetricCalculationContext(
            actor: $actor,
            capabilities: $capabilities,
            scope: $scope,
            selectionId: $selection->id,
            visibleProcurementIds: $visibleProcIds,
            selectionQuerySpec: $selection->querySpec,
            dimensions: $dimensions,
            redactedVersionIds: $redactedVersionIds,
            removedByProcurement: $removedByProcurement,
            asOf: $asOf,
            permissionsChangedSinceSelection: $resolved['permissions_changed'],
        );

        // 3. Детерминированный расчёт метрики строго по разрешённому подмножеству.
        $calcResult = $calculator->calculate($context);

        $contributorsPayload = [
            'metric' => $calcResult->metricIdentifier(),
            'selection_id' => $selection->id,
            'visibility_version' => $capabilities->visibilityVersion,
            'total_items' => count($calcResult->contributors),
            'items' => $calcResult->contributors,
        ];

        // 4. Идемпотентное сохранение/переиспользование в `intel_agent_calculations`.
        $stored = $this->calculations->upsertIdempotent(
            selectionId: $selection->id,
            createdBy: $actorId,
            metricKey: $calcResult->metricKey,
            metricVersion: $calcResult->metricVersion,
            reproducibleInputsHashHex: $calcResult->reproducibleInputsHashHex,
            resultPayload: $calcResult->resultPayload,
            contributorsPayload: $contributorsPayload,
        );

        $responseStatus = match ($calcResult->status) {
            'ok' => $resolved['permissions_changed'] ? AgentOperationStatus::Partial : AgentOperationStatus::Ok,
            default => AgentOperationStatus::Partial,
        };

        $data = [
            ...$stored->resultPayload,
            'calculation_id' => $stored->id,
            'reproducible_inputs_hash' => $stored->reproducibleInputsHashHex,
            'contributors_count' => count($calcResult->contributors),
            'capabilities' => $capabilities->toArray(),
            'permissions_changed' => $resolved['permissions_changed'],
        ];

        return new AgentOperationResponse(
            callId: $callId,
            operation: $this->operationName(),
            status: $responseStatus,
            snapshotId: $stored->reproducibleInputsHashHex,
            selectionId: $selection->id,
            asOf: $asOf,
            filters: $dimensions,
            coverage: $calcResult->coverage,
            data: $data,
            warnings: $calcResult->warnings,
            cursor: null,
        );
    }

    /**
     * @param  list<string>  $allowedDimensions
     * @return list<string>
     */
    private function parseGroupBy(mixed $value, array $allowedDimensions): array
    {
        if ($value === null || $value === []) {
            return [];
        }

        if (! is_array($value)) {
            throw new AgentInvalidRequestException('Parameter group_by must be a list of dimension names.', 'invalid_group_by');
        }

        if (count($value) > self::MAX_GROUP_BY_DIMENSIONS) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter group_by supports at most %d dimensions.', self::MAX_GROUP_BY_DIMENSIONS),
                'invalid_group_by',
            );
        }

        $out = [];
        foreach ($value as $dim) {
            if (! is_string($dim) || trim($dim) === '') {
                throw new AgentInvalidRequestException('Each group_by dimension must be a non-empty string.', 'invalid_group_by');
            }
            $normalized = strtolower(trim($dim));
            if (! in_array($normalized, $allowedDimensions, true)) {
                throw new AgentInvalidRequestException(
                    "Dimension '{$normalized}' is not allowed for this metric.",
                    'invalid_group_by',
                );
            }
            $out[] = $normalized;
        }

        return array_values(array_unique($out));
    }

    private function parseOptionalString(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new AgentInvalidRequestException("Parameter {$field} must be a string or null.", 'invalid_'.$field);
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}

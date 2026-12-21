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
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Read-only операция `contributors`: постраничная выдача всех учтённых и исключённых вкладов
 * расчёта `calculation_id` с повторной проверкой прав AzGuard и 152-ФЗ на каждом элементе (06.1b, S06).
 *
 * Гарантии (S06, 05-search.md):
 * - чужой `calculation_id` или чужой `selection_id` жёстко отклоняются (`AuthorizationException`);
 * - отзыв роли или 152-ФЗ takedown после `aggregate` и перед `contributors` обесценивает прежний
 *   расчёт целиком (старый итог и скрытые строки не возвращаются: `status = denied`, `recalculation_required = true`);
 * - курсор привязан к `calculation_id`, `visibility_version` и фильтрам (нельзя смешать страницы двух расчётов);
 * - до 30 строк на страницу; обход всех страниц позволяет независимо пересчитать итог `aggregate`.
 */
final readonly class ContributorsOperation implements AgentOperationInterface
{
    public const int MAX_ROWS_PER_PAGE = 30;

    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'calculation_id',
        'group',
        'status',
        'cursor',
        'limit',
        'tenant_id',
    ];

    /** @var list<string> */
    private const array ALLOWED_STATUSES = [
        'all',
        'included',
        'excluded',
    ];

    public function __construct(
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        private AgentCalculationRepository $calculations = new AgentCalculationRepository,
    ) {}

    public function operationName(): string
    {
        return AgentOperationName::Contributors->value;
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
        $this->gate->assertAllowedKeys($input, self::ALLOWED_KEYS, 'contributors');

        $calculationId = $input['calculation_id'] ?? null;
        if (! is_string($calculationId) || ! Str::isUuid($calculationId)) {
            throw new AgentInvalidRequestException('Parameter calculation_id must be a valid UUID.', 'invalid_calculation_id');
        }

        $groupFilter = $input['group'] ?? null;
        if ($groupFilter !== null && ! is_string($groupFilter)) {
            throw new AgentInvalidRequestException('Parameter group must be a string or null.', 'invalid_group');
        }
        $normalizedGroup = is_string($groupFilter) && trim($groupFilter) !== '' ? trim($groupFilter) : null;

        $statusFilter = $input['status'] ?? 'all';
        if (! is_string($statusFilter) || ! in_array(strtolower(trim($statusFilter)), self::ALLOWED_STATUSES, true)) {
            throw new AgentInvalidRequestException('Parameter status must be one of: all, included, excluded.', 'invalid_status');
        }
        $normalizedStatus = strtolower(trim($statusFilter));

        $limit = $input['limit'] ?? self::MAX_ROWS_PER_PAGE;
        if (! is_int($limit) || $limit < 1 || $limit > self::MAX_ROWS_PER_PAGE) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter limit must be between 1 and %d.', self::MAX_ROWS_PER_PAGE),
                'invalid_limit',
            );
        }

        // 1. Проверяем владение calculation_id + перепроверяем родительскую selection_id, AzGuard и 152-ФЗ!
        $actorId = $this->gate->requireActorId($actor);
        $this->gate->scopeFor($actor, $input['tenant_id'] ?? null);
        $calculation = $this->calculations->requireOwnedForActor($calculationId, $actorId);
        $resolved = $this->gate->resolveOwnedSelection($actor, $calculation->selectionId);
        $capabilities = $resolved['capabilities'];
        $visibleProcMap = array_fill_keys($resolved['visible_procurement_ids'], true);
        $asOf = CarbonImmutable::now('UTC')->toIso8601String();

        // 2. S06: отзыв роли / смена прав или 152-ФЗ takedown ПОСЛЕ aggregate обесценивает прежний расчёт целиком.
        $calcVisibilityVersion = $calculation->visibilityVersion();
        $permissionsRevokedOrChanged = $calcVisibilityVersion !== null
            && ! hash_equals($calcVisibilityVersion, $capabilities->visibilityVersion);

        $allItems = $calculation->contributorItems();
        $takedownOrVisibilityInvalidated = false;

        $calcProcIds = [];
        foreach ($allItems as $item) {
            $pid = $item['procurement_id'] ?? null;
            if (is_int($pid)) {
                $calcProcIds[$pid] = $pid;
                if (! isset($visibleProcMap[$pid])) {
                    $takedownOrVisibilityInvalidated = true;
                }
            }
        }

        // Проверяем также live hash списка видимых закупок расчёта.
        $resultMeta = $calculation->resultPayload['meta'] ?? null;
        $storedProcIdsHash = is_array($resultMeta) ? ($resultMeta['visible_procurement_ids_hash'] ?? null) : null;
        $liveVisibleIds = $resolved['visible_procurement_ids'];
        sort($liveVisibleIds, SORT_NUMERIC);
        if (is_string($storedProcIdsHash) && ! hash_equals($storedProcIdsHash, hash('sha256', implode(',', $liveVisibleIds)))) {
            $takedownOrVisibilityInvalidated = true;
        }

        // Проверяем также отзыв отдельных версий документов (152-ФЗ) для расчёта.
        if (! $takedownOrVisibilityInvalidated && $calcProcIds !== []) {
            $redactedVersions = $this->gate->redactedVersionIdsForProcurements(array_values($calcProcIds));
            if ($redactedVersions !== []) {
                foreach ($allItems as $item) {
                    $docVerId = $item['document_version_id'] ?? null;
                    if (is_int($docVerId) && isset($redactedVersions[$docVerId])) {
                        $takedownOrVisibilityInvalidated = true;

                        break;
                    }
                }
            }
        }

        if ($permissionsRevokedOrChanged || $takedownOrVisibilityInvalidated) {
            $reason = $permissionsRevokedOrChanged
                ? 'permissions_changed_since_calculation'
                : 'visibility_invalidated_since_calculation';

            return new AgentOperationResponse(
                callId: $callId,
                operation: $this->operationName(),
                status: AgentOperationStatus::Denied,
                snapshotId: $calculation->reproducibleInputsHashHex,
                selectionId: $calculation->selectionId,
                asOf: $asOf,
                filters: [
                    'calculation_id' => $calculation->id,
                    'group' => $normalizedGroup,
                    'status' => $normalizedStatus,
                    'limit' => $limit,
                ],
                coverage: [
                    'total_items' => 0,
                    'returned_items' => 0,
                ],
                data: [
                    'calculation_id' => $calculation->id,
                    'metric' => $calculation->metricIdentifier(),
                    'recalculation_required' => true,
                    'items' => [],
                    'total_items' => 0,
                    'capabilities' => $capabilities->toArray(),
                ],
                warnings: [$reason],
                cursor: null,
                errorCode: 'calculation_invalidated',
                errorMessage: 'Previous calculation was invalidated by permission or visibility change; run aggregate again.',
            );
        }

        // 3. Привязка курсора к calculation_id + visibility_version + фильтрам.
        $cursorScopeHash = hash('sha256', implode('|', [
            $calculation->id,
            $capabilities->visibilityVersion,
            $normalizedGroup ?? '*',
            $normalizedStatus,
        ]));
        $offset = $this->parseCursorOffset($input['cursor'] ?? null, $cursorScopeHash);

        // 4. Фильтрация по group/status и перепроверка каждого элемента по visibleProcMap.
        $filtered = [];
        foreach ($allItems as $item) {
            $pid = $item['procurement_id'] ?? null;
            if (is_int($pid) && ! isset($visibleProcMap[$pid])) {
                continue;
            }
            if ($normalizedStatus !== 'all' && ($item['status'] ?? null) !== $normalizedStatus) {
                continue;
            }
            if ($normalizedGroup !== null && ($item['group'] ?? null) !== $normalizedGroup && ($item['bucket_key'] ?? null) !== $normalizedGroup) {
                continue;
            }
            $filtered[] = $item;
        }

        $totalFiltered = count($filtered);
        $page = array_slice($filtered, $offset, $limit);
        $nextOffset = $offset + count($page);
        $nextCursor = $nextOffset < $totalFiltered
            ? self::encodeCursor($nextOffset, $cursorScopeHash)
            : null;

        return new AgentOperationResponse(
            callId: $callId,
            operation: $this->operationName(),
            status: AgentOperationStatus::Ok,
            snapshotId: $calculation->reproducibleInputsHashHex,
            selectionId: $calculation->selectionId,
            asOf: $asOf,
            filters: [
                'calculation_id' => $calculation->id,
                'group' => $normalizedGroup,
                'status' => $normalizedStatus,
                'limit' => $limit,
                'offset' => $offset,
            ],
            coverage: [
                'total_items' => $totalFiltered,
                'returned_items' => count($page),
            ],
            data: [
                'calculation_id' => $calculation->id,
                'selection_id' => $calculation->selectionId,
                'metric' => $calculation->metricIdentifier(),
                'reproducible_inputs_hash' => $calculation->reproducibleInputsHashHex,
                'total_items' => $totalFiltered,
                'page_size' => count($page),
                'has_more' => $nextCursor !== null,
                'items' => $page,
                'capabilities' => $capabilities->toArray(),
            ],
            warnings: [],
            cursor: $nextCursor,
        );
    }

    private function parseCursorOffset(mixed $cursor, string $expectedScopeHash): int
    {
        if ($cursor === null || $cursor === '') {
            return 0;
        }

        if (! is_string($cursor)) {
            throw new AgentInvalidRequestException('Parameter cursor must be a string or null.', 'invalid_cursor');
        }

        $decoded = base64_decode($cursor, true);
        if (! is_string($decoded) || $decoded === '') {
            throw new AgentInvalidRequestException('Malformed contributors cursor.', 'invalid_cursor');
        }

        $parts = explode(':', $decoded, 2);
        if (count($parts) !== 2 || ! ctype_digit($parts[0])) {
            throw new AgentInvalidRequestException('Malformed contributors cursor payload.', 'invalid_cursor');
        }

        if (! hash_equals($expectedScopeHash, $parts[1])) {
            throw new AgentInvalidRequestException('Cursor does not match the current calculation or permission scope.', 'cursor_scope_mismatch');
        }

        return (int) $parts[0];
    }

    private static function encodeCursor(int $offset, string $scopeHash): string
    {
        return base64_encode($offset.':'.$scopeHash);
    }
}

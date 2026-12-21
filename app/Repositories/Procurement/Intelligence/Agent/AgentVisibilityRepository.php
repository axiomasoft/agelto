<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Agent;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Guards\Admin\AdminGuardPanelProvider;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementRevision;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisReadRepository;
use App\Repositories\Procurement\Document\DocumentTableRepository;
use App\Repositories\Procurement\Estimate\EstimateTableRepository;
use App\Repositories\Procurement\ProcurementReadRepository;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\Authorization\FilamentGate;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Support\ModelKey;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Resources\Resource as FilamentResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use UnitEnum;

/**
 * Read-only репозиторий авторизованной видимости AzGuard / `FilamentGate::visible` (06.1a, D01, I9).
 *
 * Все Eloquent- и SQL-запросы к `agelto` и `agelto_intel` изолированы в репозитории
 * (соблюдение `scripts/check-domain-boundaries.php`), без кросс-БД JOIN и без правок `app/Guards/**`.
 */
final readonly class AgentVisibilityRepository
{
    public function __construct(
        private ProcurementReadRepository $procurements = new ProcurementReadRepository,
        private DocumentTableRepository $documents = new DocumentTableRepository,
        private AnalysisReadRepository $analyses = new AnalysisReadRepository,
        private EstimateTableRepository $estimates = new EstimateTableRepository,
        private string $coreConnection = 'pgsql',
        private string $intelConnection = 'intel',
    ) {}

    /**
     * Формирует серверную область `PackageReadScope` по тем же правам AzGuard и
     * `FilamentGate::visible`, которые применяет Filament-панель (D01).
     */
    public function buildVisibilityScope(User $actor): PackageReadScope
    {
        $canViewProcurements = $actor->hasPermission(ProcurementPermission::View);
        $canViewDocuments = $actor->hasPermission(DocumentPermission::View);
        $canViewAnalyses = $canViewDocuments && $actor->hasPermission(AnalysisPermission::View);
        $canViewEstimates = $actor->hasPermission(EstimatePermission::View);

        return new PackageReadScope(
            procurements: $canViewProcurements
                ? $this->scopeResourceVisible(
                    actor: $actor,
                    resourceClass: ProcurementResource::class,
                    permission: ProcurementPermission::View,
                    query: $this->procurements->publicProcurements(),
                )
                : null,
            documents: $canViewDocuments
                ? $this->scopeResourceVisible(
                    actor: $actor,
                    resourceClass: DocumentResource::class,
                    permission: DocumentPermission::View,
                    query: $this->documents->catalog(),
                )
                : null,
            analyses: $canViewAnalyses
                ? $this->scopeResourceVisible(
                    actor: $actor,
                    resourceClass: AnalysisResource::class,
                    permission: AnalysisPermission::View,
                    query: $this->analyses->publicAnalyses(),
                )
                : null,
            estimates: $canViewEstimates
                ? $this->scopeResourceVisible(
                    actor: $actor,
                    resourceClass: EstimateResource::class,
                    permission: EstimatePermission::View,
                    query: $this->estimates->publicEstimates(),
                )
                : null,
            tenantId: null,
        );
    }

    /**
     * Возвращает отсортированный список видимых пользователю `procurement_id` в `agelto`
     * (с учётом `FilamentGate::visible`/AzGuard, `publicPlatform()`, опционального списка кандидатов и `lot_id`).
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
        $resolvedScope = $scope ?? $this->buildVisibilityScope($actor);
        if ($resolvedScope->procurements === null) {
            return [];
        }

        $query = (clone $resolvedScope->procurements)->publicPlatform();

        if ($candidateIds !== null) {
            $cleanCandidates = self::normalizePositiveInts($candidateIds);
            if ($cleanCandidates === []) {
                return [];
            }
            $query->whereIn('prc_procurements.id', $cleanCandidates);
        }

        if ($lotId !== null) {
            if ($lotId <= 0) {
                return [];
            }

            $query->whereExists(static function (QueryBuilder $sub) use ($lotId): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_lots as l')
                    ->whereColumn('l.procurement_id', 'prc_procurements.id')
                    ->where('l.id', '=', $lotId);
            });
        }

        $ids = [];
        foreach ($query->orderBy('prc_procurements.id')->pluck('prc_procurements.id') as $rawId) {
            if (is_int($rawId) || (is_string($rawId) && ctype_digit($rawId))) {
                $ids[] = (int) $rawId;
            }
        }

        return $ids;
    }

    /**
     * Загружает видимую пользователю закупку из `agelto` либо `null`.
     */
    public function loadVisibleProcurement(
        User $actor,
        int $procurementId,
        ?PackageReadScope $scope = null,
    ): ?Procurement {
        if ($procurementId <= 0) {
            return null;
        }

        $resolvedScope = $scope ?? $this->buildVisibilityScope($actor);
        if ($resolvedScope->procurements === null) {
            return null;
        }

        return (clone $resolvedScope->procurements)
            ->publicPlatform()
            ->whereKey($procurementId)
            ->first();
    }

    /**
     * Загружает метаданные видимых закупок (`id`, `title`, `head_generation`, `current_revision_id`, `epoch_month`).
     *
     * @param  list<int>  $procurementIds
     * @return array<int, array{
     *     id: int,
     *     title: string,
     *     head_generation: int,
     *     current_revision_id: ?int,
     *     epoch_month: string,
     *     currency: ?string,
     *     initial_price: ?string
     * }>
     */
    public function loadVisibleProcurementsMeta(
        User $actor,
        array $procurementIds,
        ?PackageReadScope $scope = null,
    ): array {
        $cleanIds = self::normalizePositiveInts($procurementIds);
        if ($cleanIds === []) {
            return [];
        }

        $resolvedScope = $scope ?? $this->buildVisibilityScope($actor);
        if ($resolvedScope->procurements === null) {
            return [];
        }

        $rows = (clone $resolvedScope->procurements)
            ->publicPlatform()
            ->whereIn('prc_procurements.id', $cleanIds)
            ->orderBy('prc_procurements.id')
            ->get([
                'prc_procurements.id',
                'prc_procurements.title',
                'prc_procurements.head_generation',
                'prc_procurements.current_revision_id',
                'prc_procurements.published_at',
                'prc_procurements.first_seen_at',
                'prc_procurements.created_at',
                'prc_procurements.currency',
                'prc_procurements.initial_price',
            ]);

        $meta = [];
        foreach ($rows as $row) {
            $id = self::reqInt(['id' => $row->getKey()], 'id');
            $anchor = $row->published_at ?? $row->first_seen_at ?? $row->getAttribute('created_at');
            $epochMonth = $anchor instanceof \DateTimeInterface
                ? CarbonImmutable::instance($anchor)->utc()->startOfMonth()->format('Y-m-d')
                : CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');
            $title = $row->getAttribute('title');
            $currency = $row->getAttribute('currency');
            $initialPrice = $row->getAttribute('initial_price');

            $meta[$id] = [
                'id' => $id,
                'title' => is_string($title) ? $title : '',
                'head_generation' => max(1, (int) $row->head_generation),
                'current_revision_id' => self::nullableInt(['v' => $row->getAttribute('current_revision_id')], 'v'),
                'epoch_month' => $epochMonth,
                'currency' => is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : null,
                'initial_price' => is_string($initialPrice) || is_int($initialPrice) || is_float($initialPrice)
                    ? (string) $initialPrice
                    : null,
            ];
        }

        return $meta;
    }

    /**
     * Загружает актуальные основные не-дубль сметные версии, видимые пользователю по `EstimatePermission::View`
     * (НЕ требует `DocumentPermission::View`, но исключает удалённые документы и снятые связи `removed_at`).
     *
     * @param  list<int>  $versionIds
     * @return array<int, array{
     *     estimate_id: int,
     *     procurement_id: int,
     *     document_id: int,
     *     document_version_id: int,
     *     estimate_number: ?string,
     *     ordinal: int,
     *     document_title: ?string
     * }>
     */
    public function loadVisibleEstimateVersions(
        User $actor,
        array $versionIds,
        bool $includeDocumentTitle,
        ?PackageReadScope $scope = null,
    ): array {
        $cleanIds = self::normalizePositiveInts($versionIds);
        if ($cleanIds === []) {
            return [];
        }

        $resolvedScope = $scope ?? $this->buildVisibilityScope($actor);
        if ($resolvedScope->estimates === null) {
            return [];
        }

        $rows = (clone $resolvedScope->estimates)
            ->publicPlatform()
            ->primary()
            ->nonDuplicate()
            ->join('prc_document_versions as dv', 'dv.id', '=', 'prc_estimates.document_version_id')
            ->join('prc_documents as d', static function (JoinClause $join): void {
                $join->on('d.id', '=', 'dv.document_id')
                    ->on('d.current_version_id', '=', 'dv.id');
            })
            ->whereNull('d.removed_at')
            ->whereNull('d.deduplicated_by_document_id')
            ->where('d.status', '!=', DocumentStatus::DeduplicatedSibling->value)
            ->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_procurement_documents as pd')
                    ->whereColumn('pd.procurement_id', 'prc_estimates.procurement_id')
                    ->whereColumn('pd.document_id', 'd.id')
                    ->whereNotNull('pd.removed_at');
            })
            ->whereIn('prc_estimates.document_version_id', $cleanIds)
            ->orderBy('prc_estimates.id')
            ->get([
                'prc_estimates.id as estimate_id',
                'prc_estimates.procurement_id',
                'd.id as document_id',
                'prc_estimates.document_version_id',
                'prc_estimates.estimate_number',
                'prc_estimates.ordinal',
            ]);

        $docTitles = [];
        if ($includeDocumentTitle && $resolvedScope->documents !== null) {
            $docIds = [];
            foreach ($rows as $row) {
                $docIds[] = self::reqInt(['v' => $row->getAttribute('document_id')], 'v');
            }
            $docTitles = $this->loadVisibleDocumentTitles($resolvedScope->documents, $docIds);
        }

        $byVersion = [];
        foreach ($rows as $row) {
            $versionId = self::reqInt(['v' => $row->getAttribute('document_version_id')], 'v');
            $docId = self::reqInt(['v' => $row->getAttribute('document_id')], 'v');
            if (isset($byVersion[$versionId])) {
                continue;
            }
            $estNum = $row->getAttribute('estimate_number');
            $byVersion[$versionId] = [
                'estimate_id' => self::reqInt(['v' => $row->getAttribute('estimate_id')], 'v'),
                'procurement_id' => self::reqInt(['v' => $row->getAttribute('procurement_id')], 'v'),
                'document_id' => $docId,
                'document_version_id' => $versionId,
                'estimate_number' => is_string($estNum) && trim($estNum) !== '' ? trim($estNum) : null,
                'ordinal' => self::nullableInt(['v' => $row->getAttribute('ordinal')], 'v') ?? 1,
                'document_title' => $includeDocumentTitle ? ($docTitles[$docId] ?? null) : null,
            ];
        }

        return $byVersion;
    }

    /**
     * Загружает видимые основные не-дубль сметы закупки (совпадает с Filament `ProcurementEstimateSummaryService`),
     * исключая удалённые документы, снятые связи `removed_at` и отозванные по 152-ФЗ версии.
     *
     * При `$includeDocumentTitle === false` (`!DocumentPermission::View`) заголовки и `document_id` обнуляются.
     *
     * @param  array<int, true>  $redactedVersionIds
     * @return list<array{
     *     estimate_id: int,
     *     estimate_number: ?string,
     *     ordinal: int,
     *     currency: string,
     *     total_amount: ?string,
     *     validation_status: string,
     *     document_id: ?int,
     *     document_version_id: ?int,
     *     document_title: ?string,
     *     evidence_id: string
     * }>
     */
    public function loadVisibleEstimatesForProcurement(
        User $actor,
        int $procurementId,
        bool $includeDocumentTitle,
        array $redactedVersionIds = [],
        ?PackageReadScope $scope = null,
    ): array {
        if ($procurementId <= 0) {
            return [];
        }

        $resolvedScope = $scope ?? $this->buildVisibilityScope($actor);
        if ($resolvedScope->estimates === null) {
            return [];
        }

        $rows = (clone $resolvedScope->estimates)
            ->publicPlatform()
            ->primary()
            ->nonDuplicate()
            ->join('prc_document_versions as dv', 'dv.id', '=', 'prc_estimates.document_version_id')
            ->join('prc_documents as d', static function (JoinClause $join): void {
                $join->on('d.id', '=', 'dv.document_id')
                    ->on('d.current_version_id', '=', 'dv.id');
            })
            ->where('prc_estimates.procurement_id', $procurementId)
            ->whereNull('d.removed_at')
            ->whereNull('d.deduplicated_by_document_id')
            ->where('d.status', '!=', DocumentStatus::DeduplicatedSibling->value)
            ->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->select(DB::raw('1'))
                    ->from('prc_procurement_documents as pd')
                    ->whereColumn('pd.procurement_id', 'prc_estimates.procurement_id')
                    ->whereColumn('pd.document_id', 'd.id')
                    ->whereNotNull('pd.removed_at');
            })
            ->orderBy('prc_estimates.ordinal')
            ->orderBy('prc_estimates.id')
            ->get([
                'prc_estimates.id as estimate_id',
                'prc_estimates.estimate_number',
                'prc_estimates.ordinal',
                'prc_estimates.currency',
                'prc_estimates.total_amount',
                'prc_estimates.validation_status',
                'prc_estimates.document_version_id',
                'd.id as document_id',
            ]);

        $docTitles = [];
        if ($includeDocumentTitle && $resolvedScope->documents !== null) {
            $docIds = [];
            foreach ($rows as $row) {
                $docIds[] = self::reqInt(['v' => $row->getAttribute('document_id')], 'v');
            }
            $docTitles = $this->loadVisibleDocumentTitles($resolvedScope->documents, $docIds);
        }

        $out = [];
        foreach ($rows as $row) {
            $versionId = self::reqInt(['v' => $row->getAttribute('document_version_id')], 'v');
            if (isset($redactedVersionIds[$versionId])) {
                continue;
            }

            $estimateId = self::reqInt(['v' => $row->getAttribute('estimate_id')], 'v');
            $docId = self::reqInt(['v' => $row->getAttribute('document_id')], 'v');
            $estNum = $row->getAttribute('estimate_number');
            $currency = $row->getAttribute('currency');
            $totalAmount = $row->getAttribute('total_amount');
            $validationStatus = $row->getAttribute('validation_status');

            $out[] = [
                'estimate_id' => $estimateId,
                'estimate_number' => is_string($estNum) && trim($estNum) !== '' ? trim($estNum) : null,
                'ordinal' => self::nullableInt(['v' => $row->getAttribute('ordinal')], 'v') ?? 1,
                'currency' => is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : 'UNKNOWN',
                'total_amount' => is_string($totalAmount) || is_int($totalAmount) || is_float($totalAmount)
                    ? (string) $totalAmount
                    : null,
                'validation_status' => is_string($validationStatus) ? $validationStatus : 'unknown',
                'document_id' => $includeDocumentTitle ? $docId : null,
                'document_version_id' => $includeDocumentTitle ? $versionId : null,
                'document_title' => $includeDocumentTitle ? ($docTitles[$docId] ?? null) : null,
                'evidence_id' => 'estimate:'.$estimateId,
            ];
        }

        return $out;
    }

    /**
     * Возвращает `document_id` и `document_version_id`, исключённые по `prc_documents.removed_at`,
     * `prc_procurement_documents.removed_at` или `deduplicated_sibling`.
     *
     * @return array{document_ids: array<int, true>, version_ids: array<int, true>}
     */
    public function loadRemovedDocumentAndVersionIds(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return ['document_ids' => [], 'version_ids' => []];
        }

        $docRows = DB::connection($this->coreConnection)->select(<<<'SQL'
            SELECT DISTINCT d.id AS document_id
            FROM prc_documents d
            LEFT JOIN prc_procurement_documents pd
                ON pd.procurement_id = d.procurement_id
               AND pd.document_id = d.id
            WHERE d.procurement_id = ?
              AND (
                  d.removed_at IS NOT NULL
                  OR d.deduplicated_by_document_id IS NOT NULL
                  OR d.status = ?
                  OR pd.removed_at IS NOT NULL
              )
            SQL, [$procurementId, DocumentStatus::DeduplicatedSibling->value]);

        $documentIds = [];
        foreach ($docRows as $row) {
            $documentIds[self::reqInt(self::rowArray($row), 'document_id')] = true;
        }

        if ($documentIds === []) {
            return ['document_ids' => [], 'version_ids' => []];
        }

        $verRows = DB::connection($this->coreConnection)->select(<<<'SQL'
            SELECT id AS version_id
            FROM prc_document_versions
            WHERE document_id = ANY(?::bigint[])
            SQL, [self::encodePgIntArray(array_keys($documentIds))]);

        $versionIds = [];
        foreach ($verRows as $row) {
            $versionIds[self::reqInt(self::rowArray($row), 'version_id')] = true;
        }

        return [
            'document_ids' => $documentIds,
            'version_ids' => $versionIds,
        ];
    }

    /**
     * Возвращает `document_version_id` закупки (или нескольких закупок), отозванные по 152-ФЗ в `agelto_intel`.
     *
     * @param  list<int>  $procurementIds
     * @return array<int, true>
     */
    public function loadRedactedVersionIdsForProcurements(array $procurementIds): array
    {
        $cleanIds = self::normalizePositiveInts($procurementIds);
        if ($cleanIds === []) {
            return [];
        }

        try {
            $rows = DB::connection($this->intelConnection)->select(<<<'SQL'
                SELECT DISTINCT document_version_id
                FROM intel_document_syntheses
                WHERE procurement_id = ANY(?::bigint[])
                  AND tenant_id IS NULL
                  AND (redacted_at IS NOT NULL OR state = ?)
                SQL, [self::encodePgIntArray($cleanIds), SynthesisStateCode::Redacted->value]);
        } catch (QueryException|PDOException) {
            return [];
        }

        $redacted = [];
        foreach ($rows as $row) {
            $redacted[self::reqInt(self::rowArray($row), 'document_version_id')] = true;
        }

        return $redacted;
    }

    public function loadRevisionByNumber(int $procurementId, int $revisionNumber): ?ProcurementRevision
    {
        if ($procurementId <= 0 || $revisionNumber <= 0) {
            return null;
        }

        return ProcurementRevision::query()
            ->where('procurement_id', $procurementId)
            ->where('revision_number', $revisionNumber)
            ->orderByDesc('detected_at')
            ->first();
    }

    public function loadLatestRevision(int $procurementId): ?ProcurementRevision
    {
        if ($procurementId <= 0) {
            return null;
        }

        return $this->procurements->findLatestRevision($procurementId);
    }

    /**
     * Применяет ту же фильтрацию видимости, что и `FilamentGate::visible`, корректно работая
     * как при активном `Filament::auth()->user() === $actor`, так и при явном программном переданном `$actor`.
     *
     * @template TModel of Model
     *
     * @param  class-string<FilamentResource>  $resourceClass
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function scopeResourceVisible(
        User $actor,
        string $resourceClass,
        UnitEnum $permission,
        Builder $query,
    ): Builder {
        if ($this->isActiveFilamentUser($actor)) {
            return FilamentGate::visible($resourceClass, $query);
        }

        $access = AzGuard::panel(AdminGuardPanelProvider::getId());
        $subject = SubjectRef::of($actor->getMorphClass(), ModelKey::of($actor));

        if (! $access->definition()->accepts($subject)) {
            return $query->whereKey([]);
        }

        return $access->visibility()->visibleTo(
            panel: $access->definition(),
            query: $query,
            subject: $actor,
            permission: $permission,
        );
    }

    private function isActiveFilamentUser(User $actor): bool
    {
        if (! app()->bound('filament')) {
            return false;
        }

        $currentPanel = Filament::getCurrentOrDefaultPanel();
        if ($currentPanel === null) {
            return false;
        }

        $authUser = Filament::auth()->user();
        if (! $authUser instanceof User) {
            return false;
        }

        $authKey = $authUser->getKey();
        $actorKey = $actor->getKey();

        return (is_int($authKey) || is_string($authKey))
            && (is_int($actorKey) || is_string($actorKey))
            && (string) $authKey === (string) $actorKey;
    }

    /**
     * @param  Builder<Document>  $documentsScope
     * @param  list<int>  $documentIds
     * @return array<int, string>
     */
    private function loadVisibleDocumentTitles(Builder $documentsScope, array $documentIds): array
    {
        $cleanIds = self::normalizePositiveInts($documentIds);
        if ($cleanIds === []) {
            return [];
        }

        $rows = (clone $documentsScope)
            ->publicPlatform()
            ->whereNull('prc_documents.removed_at')
            ->whereIn('prc_documents.id', $cleanIds)
            ->get(['prc_documents.id', 'prc_documents.title']);

        $titles = [];
        foreach ($rows as $row) {
            $id = self::reqInt(['id' => $row->getKey()], 'id');
            $title = $row->getAttribute('title');
            if (is_string($title)) {
                $titles[$id] = $title;
            }
        }

        return $titles;
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function normalizePositiveInts(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $unique[$id] = true;
            }
        }

        $result = array_keys($unique);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * @param  list<int>  $values
     */
    private static function encodePgIntArray(array $values): string
    {
        return '{'.implode(',', $values).'}';
    }

    /** @return array<string, mixed> */
    private static function rowArray(mixed $row): array
    {
        if (! is_object($row)) {
            throw new RuntimeException('Expected database row object.');
        }

        $out = [];
        foreach (get_object_vars($row) as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /** @param array<string, mixed> $attrs */
    private static function reqInt(array $attrs, string $key): int
    {
        $val = $attrs[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }
        if (is_string($val) && preg_match('/^-?\d+$/D', $val) === 1) {
            return (int) $val;
        }

        throw new RuntimeException("Expected integer column '{$key}'.");
    }

    /** @param array<string, mixed> $attrs */
    private static function nullableInt(array $attrs, string $key): ?int
    {
        $val = $attrs[$key] ?? null;
        if ($val === null) {
            return null;
        }

        return self::reqInt($attrs, $key);
    }
}

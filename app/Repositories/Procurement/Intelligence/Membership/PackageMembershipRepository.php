<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionReport;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;
use RuntimeException;

/**
 * Read-only репозиторий истории членства пакета и связанных срезов для `PackageDiffService` (05.4, D05, S05, I9).
 *
 * Строго разделяет запросы к `intel` (`agelto_intel`, предикат `tenant_id IS NULL`)
 * и `pgsql` (`agelto`, без cross-DB JOIN и с проверкой AzGuard и `publicPlatform()`).
 *
 * @phpstan-import-type ActiveSynthesisRead from IntelSynthesisRepository
 */
final readonly class PackageMembershipRepository
{
    public function __construct(
        private PackageMembershipEventRepository $events = new PackageMembershipEventRepository,
        private PackageReviewRepository $packageReviews = new PackageReviewRepository,
        private IntelSynthesisRepository $syntheses = new IntelSynthesisRepository,
        private string $intelConnection = 'intel',
        private string $coreConnection = 'pgsql',
    ) {}

    /**
     * Восстанавливает состав корневых документов пакета на дату `$asOf` с явным признаком
     * полноты истории `historyAvailable`.
     *
     * Для дат строго раньше первого записанного события H3-min (или при отсутствии событий по закупке)
     * возвращает `historyAvailable = false` и пустой список `members`, чтобы diff не выдумывал
     * «добавлено N документов» на границе внедрения `H3-min`.
     */
    public function membershipAsOf(
        int $procurementId,
        DateTimeImmutable $asOf,
        ?string $epochMonth = null,
        SubjectKindCode $subjectKind = SubjectKindCode::Procurement,
    ): MembershipAsOfSnapshot {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }

        $asOfUtc = CarbonImmutable::instance($asOf)->utc()->toDateTimeImmutable();

        $bindings = [$subjectKind->value, $procurementId];
        $epochFilter = '';
        if ($epochMonth !== null) {
            if (preg_match('/^\d{4}-\d{2}-01$/D', $epochMonth) !== 1) {
                throw new InvalidArgumentException("epochMonth must be YYYY-MM-01, got '{$epochMonth}'.");
            }
            $epochFilter = 'AND epoch_month = ?';
            $bindings[] = $epochMonth;
        }

        try {
            $firstRow = DB::connection($this->intelConnection)->selectOne(<<<SQL
                SELECT MIN(observed_at)::text AS first_observed_at
                FROM intel_package_membership_events
                WHERE subject_kind_id = ?
                  AND subject_id = ?
                  AND tenant_id IS NULL
                  {$epochFilter}
                SQL, $bindings);

            $firstRaw = $firstRow !== null ? self::nullableString(self::rowArray($firstRow), 'first_observed_at') : null;
            if ($firstRaw === null) {
                return new MembershipAsOfSnapshot(
                    procurementId: $procurementId,
                    asOf: $asOfUtc,
                    historyAvailable: false,
                    firstEventAt: null,
                    members: [],
                );
            }

            $firstEventAt = CarbonImmutable::parse($firstRaw, 'UTC')->utc()->toDateTimeImmutable();
            if ($asOfUtc < $firstEventAt) {
                return new MembershipAsOfSnapshot(
                    procurementId: $procurementId,
                    asOf: $asOfUtc,
                    historyAvailable: false,
                    firstEventAt: $firstEventAt,
                    members: [],
                );
            }

            $members = $this->events->membershipAsOf(
                procurementId: $procurementId,
                asOf: $asOfUtc,
                epochMonth: $epochMonth,
                subjectKind: $subjectKind,
            );

            return new MembershipAsOfSnapshot(
                procurementId: $procurementId,
                asOf: $asOfUtc,
                historyAvailable: true,
                firstEventAt: $firstEventAt,
                members: $members,
            );
        } catch (QueryException|PDOException) {
            return new MembershipAsOfSnapshot(
                procurementId: $procurementId,
                asOf: $asOfUtc,
                historyAvailable: false,
                firstEventAt: null,
                members: [],
                intelUnavailable: true,
            );
        }
    }

    /**
     * Загружает все события членства пакета в интервале `($fromExclusive, $toInclusive]`
     * для выявления возвратов A → B → A и смены версий без новой редакции карточки.
     *
     * @return list<array{
     *     id: int,
     *     document_id: int,
     *     document_version_id: ?int,
     *     event_kind: MembershipEventKind,
     *     content_hash: ?string,
     *     source_revision_ref: ?string,
     *     observed_at: DateTimeImmutable
     * }>
     */
    public function eventsBetween(
        int $procurementId,
        DateTimeImmutable $fromExclusive,
        DateTimeImmutable $toInclusive,
        SubjectKindCode $subjectKind = SubjectKindCode::Procurement,
    ): array {
        if ($procurementId <= 0) {
            return [];
        }

        $fromLiteral = CarbonImmutable::instance($fromExclusive)->utc()->format('Y-m-d H:i:s.u+00:00');
        $toLiteral = CarbonImmutable::instance($toInclusive)->utc()->format('Y-m-d H:i:s.u+00:00');

        try {
            $rows = DB::connection($this->intelConnection)->select(<<<'SQL'
                SELECT
                    id,
                    document_id,
                    document_version_id,
                    event_kind_id,
                    content_hash,
                    source_revision_ref,
                    observed_at::text AS observed_at
                FROM intel_package_membership_events
                WHERE subject_kind_id = ?
                  AND subject_id = ?
                  AND tenant_id IS NULL
                  AND observed_at > ?
                  AND observed_at <= ?
                ORDER BY observed_at ASC, id ASC
                SQL, [$subjectKind->value, $procurementId, $fromLiteral, $toLiteral]);
        } catch (QueryException|PDOException) {
            return [];
        }

        $events = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $hash = self::nullableString($attrs, 'content_hash');
            $events[] = [
                'id' => self::reqInt($attrs, 'id'),
                'document_id' => self::reqInt($attrs, 'document_id'),
                'document_version_id' => self::nullableInt($attrs, 'document_version_id'),
                'event_kind' => MembershipEventKind::from(self::reqInt($attrs, 'event_kind_id')),
                'content_hash' => $hash !== null ? strtolower(trim($hash)) : null,
                'source_revision_ref' => self::nullableString($attrs, 'source_revision_ref'),
                'observed_at' => CarbonImmutable::parse(self::reqString($attrs, 'observed_at'), 'UTC')->utc()->toDateTimeImmutable(),
            ];
        }

        return $events;
    }

    /**
     * Проверяет активность неотвратимого 152-ФЗ takedown по закупке (`agelto_intel`).
     */
    public function isProcurementTakedownActive(int $procurementId): bool
    {
        if ($procurementId <= 0) {
            return false;
        }

        try {
            $row = DB::connection($this->intelConnection)->selectOne(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1
                    FROM intel_archive_takedowns
                    WHERE procurement_id = ?
                      AND redacted_at IS NOT NULL
                ) AS active
                SQL, [$procurementId]);

            return $row !== null && self::reqBool(self::rowArray($row), 'active');
        } catch (QueryException|PDOException) {
            return false;
        }
    }

    /**
     * Возвращает `document_version_id` закупки, отозванные по 152-ФЗ (`agelto_intel`).
     *
     * @return array<int, true>
     */
    public function loadRedactedVersionIds(int $procurementId): array
    {
        if ($procurementId <= 0) {
            return [];
        }

        try {
            $rows = DB::connection($this->intelConnection)->select(<<<'SQL'
                SELECT DISTINCT document_version_id
                FROM intel_document_syntheses
                WHERE procurement_id = ?
                  AND tenant_id IS NULL
                  AND (redacted_at IS NOT NULL OR state = ?)
                SQL, [$procurementId, SynthesisStateCode::Redacted->value]);
        } catch (QueryException|PDOException) {
            return [];
        }

        $redacted = [];
        foreach ($rows as $row) {
            $redacted[self::reqInt(self::rowArray($row), 'document_version_id')] = true;
        }

        return $redacted;
    }

    /**
     * Возвращает последний зафиксированный `PackageReview` на дату `$asOf` (включительно)
     * с прозрачной гидратацией `demandLines` (включая внешнее S3 zstd хранилище >500 строк).
     */
    public function findPackageReviewAsOf(
        int $procurementId,
        DateTimeImmutable $asOf,
        SubjectKindCode $subjectKind = SubjectKindCode::Procurement,
        ?int $subjectId = null,
    ): ?PackageReviewRecord {
        if ($procurementId <= 0) {
            return null;
        }

        $resolvedSubjectId = $subjectId ?? $procurementId;
        $asOfLiteral = CarbonImmutable::instance($asOf)->utc()->format('Y-m-d H:i:s.u+00:00');

        try {
            $row = DB::connection($this->intelConnection)->selectOne(<<<'SQL'
                SELECT id
                FROM intel_package_reviews
                WHERE subject_kind_id = ?
                  AND subject_id = ?
                  AND procurement_id = ?
                  AND tenant_id IS NULL
                  AND observed_at <= ?
                ORDER BY observed_at DESC, created_at DESC, id DESC
                LIMIT 1
                SQL, [$subjectKind->value, $resolvedSubjectId, $procurementId, $asOfLiteral]);

            if ($row === null) {
                return null;
            }

            $reviewId = self::reqString(self::rowArray($row), 'id');

            return $this->packageReviews->findById($reviewId, includeDemandLines: true);
        } catch (QueryException|PDOException) {
            return null;
        }
    }

    /**
     * Загружает активные неотзванные синтезы по списку `document_version_id` (`agelto_intel`).
     *
     * @param  list<int>  $versionIds
     * @param  array<int, true>  $redactedVersionIds
     * @return array<int, ActiveSynthesisRead>
     */
    public function loadSynthesesForVersions(array $versionIds, array $redactedVersionIds = []): array
    {
        $result = [];
        foreach ($versionIds as $versionId) {
            if ($versionId <= 0 || isset($result[$versionId]) || isset($redactedVersionIds[$versionId])) {
                continue;
            }

            try {
                $active = $this->syntheses->findActiveForVersion(
                    documentVersionId: $versionId,
                    includePayload: true,
                );
            } catch (QueryException|PDOException) {
                continue;
            }

            if ($active === null || ! $active['pii_state']->isPublishable()) {
                continue;
            }
            if ($active['state'] === SynthesisStateCode::Redacted) {
                continue;
            }

            $result[$versionId] = $active;
        }

        return $result;
    }

    /**
     * Загружает метаданные видимых пользователю документов закупки строго в `pgsql`
     * с проверкой `DocumentPermission::View` и `publicPlatform()`.
     *
     * @param  list<int>  $documentIds
     * @return array<int, array{id: int, title: string, extension: ?string}>
     */
    public function loadVisibleDocuments(
        int $procurementId,
        array $documentIds,
        ?User $actor,
        ?PackageReadScope $scope = null,
    ): array {
        $cleanIds = self::normalizePositiveIds($documentIds);
        if ($procurementId <= 0 || $cleanIds === []) {
            return [];
        }

        if (! $this->canViewDocuments($actor, $scope)) {
            return [];
        }

        /** @var Builder<Document> $query */
        $query = $scope !== null && $scope->documents !== null
            ? (clone $scope->documents)
            : Document::query();

        $rows = $query
            ->publicPlatform()
            ->where('prc_documents.procurement_id', $procurementId)
            ->whereIn('prc_documents.id', $cleanIds)
            ->orderBy('prc_documents.id')
            ->get([
                'prc_documents.id',
                'prc_documents.title',
                'prc_documents.extension',
            ]);

        $docs = [];
        foreach ($rows as $row) {
            $id = self::reqInt(['id' => $row->getAttribute('id')], 'id');
            $title = $row->getAttribute('title');
            $ext = $row->getAttribute('extension');
            $docs[$id] = [
                'id' => $id,
                'title' => is_string($title) ? $title : '',
                'extension' => is_string($ext) ? $ext : null,
            ];
        }

        return $docs;
    }

    /**
     * Загружает видимые пользователю основные и региональные сметы без дублей для указанных версий документов (`pgsql`)
     * с проверкой `EstimatePermission::View` и `publicPlatform()`.
     *
     * @param  list<int>  $versionIds
     * @return array<int, list<array{
     *     estimate_id: int,
     *     document_id: int,
     *     document_version_id: int,
     *     estimate_number: ?string,
     *     ordinal: int,
     *     currency: string,
     *     total_amount: ?string
     * }>>
     */
    public function loadVisibleEstimateSummariesByVersions(
        int $procurementId,
        array $versionIds,
        ?User $actor,
        ?PackageReadScope $scope = null,
    ): array {
        $cleanVersionIds = self::normalizePositiveIds($versionIds);
        if ($procurementId <= 0 || $cleanVersionIds === []) {
            return [];
        }

        if (! $this->canViewEstimates($actor, $scope)) {
            return [];
        }

        /** @var Builder<Estimate> $query */
        $query = $scope !== null && $scope->estimates !== null
            ? (clone $scope->estimates)
            : Estimate::query();

        $rows = $query
            ->publicPlatform()
            ->nonDuplicate()
            ->join('prc_document_versions as dv', 'dv.id', '=', 'prc_estimates.document_version_id')
            ->leftJoin('prc_analysis_runs as regional', static fn (JoinClause $join) => $join
                ->on('regional.id', '=', 'prc_estimates.analysis_run_id')
                ->where('regional.analysis_track', RegionEstimates::VERSION))
            ->where(static fn (Builder $q) => $q->primary()->orWhere(static fn (Builder $child) => $child
                ->where('regional.run_role', 'candidate')
                ->whereColumn('regional.basis_run_id', 'dv.current_analysis_run_id')
                ->whereNull('dv.published_analysis_run_id')))
            ->where('prc_estimates.procurement_id', $procurementId)
            ->whereIn('prc_estimates.document_version_id', $cleanVersionIds)
            ->orderBy('prc_estimates.document_version_id')
            ->orderBy('prc_estimates.ordinal')
            ->orderBy('prc_estimates.id')
            ->get([
                'prc_estimates.id as estimate_id',
                'regional.id as regional_run',
                'dv.document_id as document_id',
                'prc_estimates.document_version_id',
                'prc_estimates.estimate_number',
                'prc_estimates.ordinal',
                'prc_estimates.currency',
                'prc_estimates.total_amount',
                'prc_estimates.passport',
            ]);

        $regional = [];
        foreach ($rows as $row) {
            if (is_string($row->getAttribute('regional_run'))) {
                $regional[$row->document_version_id] = true;
            }
        }
        $ordinals = $regional !== [] && $this->canViewDocuments($actor, $scope)
            ? $this->regionOrdinals($procurementId, array_keys($regional), $scope) : [];
        $byVersion = [];
        foreach ($rows as $row) {
            if (self::isNonAdditiveEstimatePassport($row->passport?->all())) {
                continue;
            }

            $verId = self::reqInt(['v' => $row->getAttribute('document_version_id')], 'v');
            $ordinal = self::nullableInt(['v' => $row->getAttribute('ordinal')], 'v') ?? 1;
            $run = $row->getAttribute('regional_run');
            if (is_string($run)) {
                if (! isset($ordinals[$run][$ordinal])) {
                    continue;
                }
                $ordinal = $ordinals[$run][$ordinal];
            }
            $currencyRaw = $row->getAttribute('currency');
            $currency = is_string($currencyRaw) && trim($currencyRaw) !== '' ? strtoupper(trim($currencyRaw)) : 'UNKNOWN';
            $totalAmountRaw = $row->getAttribute('total_amount');
            $totalAmount = is_string($totalAmountRaw) || is_int($totalAmountRaw) || is_float($totalAmountRaw)
                ? (string) $totalAmountRaw
                : null;
            $estimateNumberRaw = $row->getAttribute('estimate_number');

            $byVersion[$verId][] = [
                'estimate_id' => self::reqInt(['v' => $row->getAttribute('estimate_id')], 'v'),
                'document_id' => self::reqInt(['v' => $row->getAttribute('document_id')], 'v'),
                'document_version_id' => $verId,
                'estimate_number' => is_string($estimateNumberRaw) && trim($estimateNumberRaw) !== '' ? trim($estimateNumberRaw) : null,
                'ordinal' => $ordinal,
                'currency' => $currency,
                'total_amount' => $totalAmount,
            ];
        }

        return $byVersion;
    }

    /**
     * Номер локален для прогона. Два дочерних прогона с ordinal=1 занимают
     * разные места в пакете. Пропущенная область не сдвигает следующие.
     *
     * @param  list<int>  $versions
     * @return array<string,array<int,int>>
     */
    private function regionOrdinals(int $procurementId, array $versions, ?PackageReadScope $scope): array
    {
        $query = $scope?->documents !== null ? clone $scope->documents : Document::query();
        $documents = $query->publicPlatform()->where('prc_documents.procurement_id', $procurementId)
            ->whereIn('prc_documents.current_version_id', $versions)
            ->whereNull('prc_documents.removed_at')->whereNull('prc_documents.deduplicated_by_document_id')
            ->whereNotExists(static fn (\Illuminate\Database\Query\Builder $q) => $q
                ->from('prc_procurement_documents as pd')->whereColumn('pd.document_id', 'prc_documents.id')
                ->where('pd.procurement_id', $procurementId)->whereNotNull('pd.removed_at'))->get();
        $reports = app(RegionReport::class);
        $visible = [];
        $checked = [];
        foreach ($documents as $document) {
            $report = $reports->read($document);
            if ($report === null) {
                continue;
            }
            $ordinal = 0;
            foreach ($report['regions'] as $region) {
                if ($region['analyzer'] !== 'estimate') {
                    continue;
                }
                $ordinal++;
                $run = $region['run'];
                if ($run !== null && $region['current'] && ($checked[$run] ??= EstimatePublicationReceipt::matches($run))) {
                    $visible[$report['version']][$run][] = $ordinal;
                }
            }
        }
        $copies = $reports->copies($procurementId, array_keys($visible));
        $result = [];
        foreach (array_diff_key($visible, $copies) as $runs) {
            foreach ($runs as $run => $ordinals) {
                foreach ($ordinals as $index => $ordinal) {
                    $result[$run][$index + 1] = $ordinal;
                }
            }
        }

        return $result;
    }

    /**
     * Загружает применённые операторские коррекции разметки (`prc_ai_corrections`) в интервале
     * `($fromExclusive, $toInclusive]` для указанных версий документов (`pgsql`).
     *
     * Позволяет отличить корректировку разметки без изменения байтов исходника от изменения заказчика (S05).
     *
     * @param  list<int>  $versionIds
     * @return list<array{
     *     correction_id: int,
     *     document_version_id: int,
     *     field_path: ?string,
     *     reason: ?string,
     *     content: string,
     *     applied_at: string
     * }>
     */
    public function loadAppliedCorrectionsForVersions(
        array $versionIds,
        DateTimeImmutable $fromExclusive,
        DateTimeImmutable $toInclusive,
    ): array {
        $cleanVersionIds = self::normalizePositiveIds($versionIds);
        if ($cleanVersionIds === []) {
            return [];
        }

        $fromLiteral = CarbonImmutable::instance($fromExclusive)->utc()->format('Y-m-d H:i:s.u+00:00');
        $toLiteral = CarbonImmutable::instance($toInclusive)->utc()->format('Y-m-d H:i:s.u+00:00');
        $arrayLiteral = self::encodePgIntArray($cleanVersionIds);

        $rows = DB::connection($this->coreConnection)->select(<<<'SQL'
            SELECT
                c.id AS correction_id,
                COALESCE(a.document_version_id, e.document_version_id) AS document_version_id,
                c.field_path,
                c.reason,
                c.content,
                c.applied_at::text AS applied_at
            FROM prc_ai_corrections c
            LEFT JOIN prc_ai_analyses a ON a.id = c.analysis_id
            LEFT JOIN prc_estimates e ON e.id = c.estimate_id
            WHERE c.applied_at IS NOT NULL
              AND c.applied_at > ?
              AND c.applied_at <= ?
              AND COALESCE(a.document_version_id, e.document_version_id) = ANY(?::bigint[])
            ORDER BY c.applied_at ASC, c.id ASC
            SQL, [$fromLiteral, $toLiteral, $arrayLiteral]);

        $corrections = [];
        foreach ($rows as $row) {
            $attrs = self::rowArray($row);
            $docVerId = self::nullableInt($attrs, 'document_version_id');
            if ($docVerId === null) {
                continue;
            }
            $corrections[] = [
                'correction_id' => self::reqInt($attrs, 'correction_id'),
                'document_version_id' => $docVerId,
                'field_path' => self::nullableString($attrs, 'field_path'),
                'reason' => self::nullableString($attrs, 'reason'),
                'content' => self::nullableString($attrs, 'content') ?? '',
                'applied_at' => self::reqString($attrs, 'applied_at'),
            ];
        }

        return $corrections;
    }

    private function canViewDocuments(?User $actor, ?PackageReadScope $scope): bool
    {
        if ($actor instanceof User) {
            if (! $actor->hasPermission(DocumentPermission::View)) {
                return false;
            }

            return $scope === null || $scope->documents !== null;
        }

        return $scope !== null && $scope->documents !== null;
    }

    private function canViewEstimates(?User $actor, ?PackageReadScope $scope): bool
    {
        if ($actor instanceof User) {
            if (! $actor->hasPermission(EstimatePermission::View)) {
                return false;
            }

            return $scope === null || $scope->estimates !== null;
        }

        return $scope !== null && $scope->estimates !== null;
    }

    /**
     * @param  array<array-key, mixed>|null  $passport
     */
    private static function isNonAdditiveEstimatePassport(?array $passport): bool
    {
        if ($passport === null) {
            return false;
        }

        if (($passport['non_additive_with_estimates'] ?? false) === true) {
            return true;
        }

        $type = is_string($passport['type'] ?? null) ? strtolower(trim($passport['type'])) : '';

        return in_array($type, ['vor', 'ks3', 'ks2'], true);
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function normalizePositiveIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $unique[$id] = $id;
            }
        }

        return array_values($unique);
    }

    /**
     * @param  list<int>  $ids
     */
    private static function encodePgIntArray(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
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
    private static function reqString(array $attrs, string $key): string
    {
        $val = $attrs[$key] ?? null;
        if (! is_string($val)) {
            throw new RuntimeException("Expected string column '{$key}'.");
        }

        return $val;
    }

    /** @param array<string, mixed> $attrs */
    private static function nullableString(array $attrs, string $key): ?string
    {
        $val = $attrs[$key] ?? null;

        return is_string($val) ? $val : null;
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

    /** @param array<string, mixed> $attrs */
    private static function reqBool(array $attrs, string $key): bool
    {
        $val = $attrs[$key] ?? null;
        if (is_bool($val)) {
            return $val;
        }
        if ($val === 't' || $val === 'true' || $val === 1 || $val === '1') {
            return true;
        }
        if ($val === 'f' || $val === 'false' || $val === 0 || $val === '0') {
            return false;
        }

        throw new RuntimeException("Expected boolean column '{$key}'.");
    }
}

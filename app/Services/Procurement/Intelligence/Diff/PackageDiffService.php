<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementRevision;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Membership\MembershipAsOfSnapshot;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEventKind;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRecord;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRecord;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\ProcurementReadRepository;
use App\Services\Procurement\History\RevisionDiffService;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Read-only сервис сравнения двух редакций / зафиксированных составов пакета закупки (05.4, D05, S05, I9).
 *
 * Гарантии:
 * - опирается на `PackageMembershipRepository::membershipAsOf()` (журнал `H3-min`),
 *   `PackageReviewRepository` (05.3) и `ProcurementReadRepository::previousRevision()` с явным `detected_at`
 *   для партиционированной таблицы `prc_revisions (PK (id, detected_at))`;
 * - для исторических дат до включения `H3-min` честно возвращает `UnavailableBeforeH3Min`
 *   («Состав пакета на эту дату не зафиксирован.») без ложного «добавлено N документов»;
 * - строго разделяет права AzGuard (`DocumentPermission::View`, `AnalysisPermission::View`,
 *   `EstimatePermission::View`): пользователь без этих прав видит только diff полей карточки
 *   `ProcurementRevision` и 0 скрытых документов, 0 извлечённых позиций и 0 сметных сумм;
 * - отделяет операторские корректировки разметки без изменения байтов исходника от изменений заказчика.
 *
 * @phpstan-import-type ActiveSynthesisRead from IntelSynthesisRepository
 * @phpstan-import-type NormalizedDiffItem from PackageItemDiffer
 */
final readonly class PackageDiffService
{
    public const string NOTICE_HISTORY_NOT_RECORDED = 'Состав пакета на эту дату не зафиксирован.';

    public const string NOTICE_NO_PREVIOUS_REVISION = 'Предыдущая редакция не найдена.';

    public const string NOTICE_INTEL_UNAVAILABLE = 'Журнал состава пакета временно недоступен.';

    public const string NOTICE_TAKEDOWN_BLOCKED = 'Сведения пакета скрыты по отзыву 152-ФЗ.';

    public function __construct(
        private PackageMembershipRepository $membership = new PackageMembershipRepository,
        private ProcurementReadRepository $procurementRead = new ProcurementReadRepository,
        private RevisionDiffService $revisionDiff = new RevisionDiffService,
        private LinkDecisionRepository $linkDecisions = new LinkDecisionRepository,
        private PackageItemDiffer $itemDiffer = new PackageItemDiffer,
    ) {}

    /**
     * Сравнивает указанную редакцию закупки с предыдущей (включая границу месяцев `prc_revisions`).
     */
    public function diffWithPreviousRevision(
        Procurement $procurement,
        ProcurementRevision $revision,
        ?User $actor = null,
        ?PackageReadScope $scope = null,
    ): PackageDiffResult {
        $resolvedActor = $this->resolveActor($actor, $scope);
        $capabilities = $this->resolveCapabilities($resolvedActor, $scope);
        $newDetectedAt = $this->extractRevisionDetectedAt($revision);

        $previous = $this->procurementRead->previousRevision(
            owner: $procurement,
            record: $revision,
            detectedAt: Carbon::instance($newDetectedAt),
        );

        if ($previous === null) {
            return new PackageDiffResult(
                procurementId: $this->requireProcurementId($procurement),
                oldRevisionNumber: null,
                newRevisionNumber: $revision->revision_number,
                oldAsOf: null,
                newAsOf: $newDetectedAt,
                historyStatus: PackageHistoryStatus::NoPreviousRevision,
                oldHistoryAvailable: false,
                newHistoryAvailable: false,
                historyNotice: self::NOTICE_NO_PREVIOUS_REVISION,
                capabilities: $capabilities,
                cardChanges: [],
                documentChanges: [],
                itemChanges: [],
                operatorCorrections: [],
                estimateChanges: [],
                hasByteChanges: false,
                hasRoundTripRevert: false,
                hasNewVersionWithoutRevision: false,
            );
        }

        return $this->diffRevisions(
            procurement: $procurement,
            oldRevision: $previous,
            newRevision: $revision,
            actor: $resolvedActor,
            scope: $scope,
        );
    }

    /**
     * Сравнивает две конкретные редакции одной закупки.
     */
    public function diffRevisions(
        Procurement $procurement,
        ProcurementRevision $oldRevision,
        ProcurementRevision $newRevision,
        ?User $actor = null,
        ?PackageReadScope $scope = null,
    ): PackageDiffResult {
        $cardChanges = $this->revisionDiff->diff(
            oldSnapshot: $oldRevision->snapshot,
            newSnapshot: $newRevision->snapshot,
        )->changes;

        return $this->diffTimestamps(
            procurementId: $this->requireProcurementId($procurement),
            oldAsOf: $this->extractRevisionDetectedAt($oldRevision),
            newAsOf: $this->extractRevisionDetectedAt($newRevision),
            actor: $actor,
            scope: $scope,
            cardChanges: $cardChanges,
            oldRevisionNumber: $oldRevision->revision_number,
            newRevisionNumber: $newRevision->revision_number,
        );
    }

    /**
     * Сравнивает два зафиксированных среза состава пакета на даты `$oldAsOf` и `$newAsOf`
     * (подходит также для проверки смены версии документа без новой редакции извещения).
     *
     * @param  list<array{key: string, label: string, old: mixed, new: mixed}>  $cardChanges
     */
    public function diffTimestamps(
        int $procurementId,
        DateTimeImmutable $oldAsOf,
        DateTimeImmutable $newAsOf,
        ?User $actor = null,
        ?PackageReadScope $scope = null,
        array $cardChanges = [],
        ?int $oldRevisionNumber = null,
        ?int $newRevisionNumber = null,
        SubjectKindCode $subjectKind = SubjectKindCode::Procurement,
    ): PackageDiffResult {
        $resolvedActor = $this->resolveActor($actor, $scope);
        $capabilities = $this->resolveCapabilities($resolvedActor, $scope);

        $oldAsOfUtc = CarbonImmutable::instance($oldAsOf)->utc()->toDateTimeImmutable();
        $newAsOfUtc = CarbonImmutable::instance($newAsOf)->utc()->toDateTimeImmutable();

        if (! $capabilities->hasAnyPackageAccess()) {
            return new PackageDiffResult(
                procurementId: $procurementId,
                oldRevisionNumber: $oldRevisionNumber,
                newRevisionNumber: $newRevisionNumber,
                oldAsOf: $oldAsOfUtc,
                newAsOf: $newAsOfUtc,
                historyStatus: PackageHistoryStatus::RestrictedByPermissions,
                oldHistoryAvailable: false,
                newHistoryAvailable: false,
                historyNotice: null,
                capabilities: $capabilities,
                cardChanges: $cardChanges,
                documentChanges: [],
                itemChanges: [],
                operatorCorrections: [],
                estimateChanges: [],
                hasByteChanges: false,
                hasRoundTripRevert: false,
                hasNewVersionWithoutRevision: false,
            );
        }

        if ($this->membership->isProcurementTakedownActive($procurementId)) {
            return new PackageDiffResult(
                procurementId: $procurementId,
                oldRevisionNumber: $oldRevisionNumber,
                newRevisionNumber: $newRevisionNumber,
                oldAsOf: $oldAsOfUtc,
                newAsOf: $newAsOfUtc,
                historyStatus: PackageHistoryStatus::TakedownBlocked,
                oldHistoryAvailable: false,
                newHistoryAvailable: false,
                historyNotice: self::NOTICE_TAKEDOWN_BLOCKED,
                capabilities: $capabilities,
                cardChanges: $cardChanges,
                documentChanges: [],
                itemChanges: [],
                operatorCorrections: [],
                estimateChanges: [],
                hasByteChanges: false,
                hasRoundTripRevert: false,
                hasNewVersionWithoutRevision: false,
                isTakedownBlocked: true,
            );
        }

        $oldSnapshot = $this->membership->membershipAsOf($procurementId, $oldAsOfUtc, subjectKind: $subjectKind);
        $newSnapshot = $this->membership->membershipAsOf($procurementId, $newAsOfUtc, subjectKind: $subjectKind);

        if ($oldSnapshot->intelUnavailable || $newSnapshot->intelUnavailable) {
            return new PackageDiffResult(
                procurementId: $procurementId,
                oldRevisionNumber: $oldRevisionNumber,
                newRevisionNumber: $newRevisionNumber,
                oldAsOf: $oldAsOfUtc,
                newAsOf: $newAsOfUtc,
                historyStatus: PackageHistoryStatus::IntelUnavailable,
                oldHistoryAvailable: $oldSnapshot->historyAvailable,
                newHistoryAvailable: $newSnapshot->historyAvailable,
                historyNotice: self::NOTICE_INTEL_UNAVAILABLE,
                capabilities: $capabilities,
                cardChanges: $cardChanges,
                documentChanges: [],
                itemChanges: [],
                operatorCorrections: [],
                estimateChanges: [],
                hasByteChanges: false,
                hasRoundTripRevert: false,
                hasNewVersionWithoutRevision: false,
            );
        }

        // Жёсткий инвариант D05: если хотя бы одна из двух дат находится до начала записи H3-min,
        // мы обязаны честно сообщить «Состав пакета на эту дату не зафиксирован.» и НЕ выдумывать diff документов.
        if (! $oldSnapshot->historyAvailable || ! $newSnapshot->historyAvailable) {
            return new PackageDiffResult(
                procurementId: $procurementId,
                oldRevisionNumber: $oldRevisionNumber,
                newRevisionNumber: $newRevisionNumber,
                oldAsOf: $oldAsOfUtc,
                newAsOf: $newAsOfUtc,
                historyStatus: PackageHistoryStatus::UnavailableBeforeH3Min,
                oldHistoryAvailable: $oldSnapshot->historyAvailable,
                newHistoryAvailable: $newSnapshot->historyAvailable,
                historyNotice: self::NOTICE_HISTORY_NOT_RECORDED,
                capabilities: $capabilities,
                cardChanges: $cardChanges,
                documentChanges: [],
                itemChanges: [],
                operatorCorrections: [],
                estimateChanges: [],
                hasByteChanges: false,
                hasRoundTripRevert: false,
                hasNewVersionWithoutRevision: false,
            );
        }

        $redactedVersionIds = $this->membership->loadRedactedVersionIds($procurementId);
        $eventsBetween = $this->membership->eventsBetween($procurementId, $oldAsOfUtc, $newAsOfUtc, $subjectKind);

        $allDocumentIds = array_values(array_unique([
            ...$oldSnapshot->documentIds(),
            ...$newSnapshot->documentIds(),
        ]));
        $visibleDocs = $capabilities->canViewDocuments
            ? $this->membership->loadVisibleDocuments($procurementId, $allDocumentIds, $resolvedActor, $scope)
            : [];

        // 1. Diff состава документов и версий (с учётом возврата A→B→A и новой версии без новой редакции).
        [$documentChanges, $hasByteChanges, $hasRoundTripRevert, $hasNewVersionWithoutRevision] = $this->buildDocumentDiff(
            oldSnapshot: $oldSnapshot,
            newSnapshot: $newSnapshot,
            eventsBetween: $eventsBetween,
            visibleDocs: $visibleDocs,
            redactedVersionIds: $redactedVersionIds,
            canViewDocuments: $capabilities->canViewDocuments,
            oldRevisionNumber: $oldRevisionNumber,
            newRevisionNumber: $newRevisionNumber,
        );

        // 2. Diff сметных сумм (СТРОГО при наличии EstimatePermission::View; без заголовков при !DocumentPermission::View).
        $estimateChanges = $capabilities->canViewEstimates
            ? $this->buildEstimateDiff(
                procurementId: $procurementId,
                oldSnapshot: $oldSnapshot,
                newSnapshot: $newSnapshot,
                visibleDocs: $visibleDocs,
                redactedVersionIds: $redactedVersionIds,
                actor: $resolvedActor,
                scope: $scope,
            )
            : [];

        // 3. Diff позиций потребности/требований и отделение операторских корректировок разметки.
        [$itemChanges, $operatorCorrections] = $this->buildItemDiffAndCorrections(
            procurementId: $procurementId,
            oldSnapshot: $oldSnapshot,
            newSnapshot: $newSnapshot,
            oldAsOf: $oldAsOfUtc,
            newAsOf: $newAsOfUtc,
            capabilities: $capabilities,
            redactedVersionIds: $redactedVersionIds,
            hasByteChanges: $hasByteChanges,
            subjectKind: $subjectKind,
        );

        return new PackageDiffResult(
            procurementId: $procurementId,
            oldRevisionNumber: $oldRevisionNumber,
            newRevisionNumber: $newRevisionNumber,
            oldAsOf: $oldAsOfUtc,
            newAsOf: $newAsOfUtc,
            historyStatus: PackageHistoryStatus::Available,
            oldHistoryAvailable: true,
            newHistoryAvailable: true,
            historyNotice: null,
            capabilities: $capabilities,
            cardChanges: $cardChanges,
            documentChanges: $documentChanges,
            itemChanges: $itemChanges,
            operatorCorrections: $operatorCorrections,
            estimateChanges: $estimateChanges,
            hasByteChanges: $hasByteChanges,
            hasRoundTripRevert: $hasRoundTripRevert,
            hasNewVersionWithoutRevision: $hasNewVersionWithoutRevision,
        );
    }

    /**
     * @param  list<array{
     *     id: int,
     *     document_id: int,
     *     document_version_id: ?int,
     *     event_kind: MembershipEventKind,
     *     content_hash: ?string,
     *     source_revision_ref: ?string,
     *     observed_at: DateTimeImmutable
     * }>  $eventsBetween
     * @param  array<int, array{id: int, title: string, extension: ?string}>  $visibleDocs
     * @param  array<int, true>  $redactedVersionIds
     * @return array{0: list<PackageDocumentChange>, 1: bool, 2: bool, 3: bool}
     */
    private function buildDocumentDiff(
        MembershipAsOfSnapshot $oldSnapshot,
        MembershipAsOfSnapshot $newSnapshot,
        array $eventsBetween,
        array $visibleDocs,
        array $redactedVersionIds,
        bool $canViewDocuments,
        ?int $oldRevisionNumber,
        ?int $newRevisionNumber,
    ): array {
        $oldByDoc = $oldSnapshot->membersByDocumentId();
        $newByDoc = $newSnapshot->membersByDocumentId();

        /** @var array<int, list<array{event_kind: MembershipEventKind, content_hash: ?string, source_revision_ref: ?string}>> $eventsByDoc */
        $eventsByDoc = [];
        foreach ($eventsBetween as $event) {
            $eventsByDoc[$event['document_id']][] = [
                'event_kind' => $event['event_kind'],
                'content_hash' => $event['content_hash'],
                'source_revision_ref' => $event['source_revision_ref'],
            ];
        }

        $allDocIds = array_values(array_unique([...array_keys($oldByDoc), ...array_keys($newByDoc)]));
        sort($allDocIds, SORT_NUMERIC);

        $changes = [];
        $hasByteChanges = false;
        $hasRoundTripRevert = false;
        $hasNewVersionWithoutRevision = false;

        foreach ($allDocIds as $docId) {
            $oldMember = $oldByDoc[$docId] ?? null;
            $newMember = $newByDoc[$docId] ?? null;

            if (
                ($oldMember !== null && $oldMember->documentVersionId !== null && isset($redactedVersionIds[$oldMember->documentVersionId]))
                || ($newMember !== null && $newMember->documentVersionId !== null && isset($redactedVersionIds[$newMember->documentVersionId]))
            ) {
                continue;
            }

            $title = $visibleDocs[$docId]['title'] ?? null;
            $isVisibleDoc = $canViewDocuments && isset($visibleDocs[$docId]);

            if ($oldMember === null && $newMember !== null) {
                $hasByteChanges = true;
                if ($isVisibleDoc) {
                    $kind = $newMember->lastEventKind === MembershipEventKind::Restored
                        ? PackageDocumentChangeKind::Restored
                        : PackageDocumentChangeKind::Added;

                    $changes[] = new PackageDocumentChange(
                        kind: $kind,
                        documentId: $docId,
                        title: $title,
                        oldVersionId: null,
                        newVersionId: $newMember->documentVersionId,
                        oldContentHash: null,
                        newContentHash: $newMember->contentHash,
                        sourceRevisionRef: $newMember->sourceRevisionRef,
                        bytesChanged: true,
                    );
                }

                continue;
            }

            if ($oldMember !== null && $newMember === null) {
                $hasByteChanges = true;
                if ($isVisibleDoc) {
                    $changes[] = new PackageDocumentChange(
                        kind: PackageDocumentChangeKind::Removed,
                        documentId: $docId,
                        title: $title,
                        oldVersionId: $oldMember->documentVersionId,
                        newVersionId: null,
                        oldContentHash: $oldMember->contentHash,
                        newContentHash: null,
                        sourceRevisionRef: $oldMember->sourceRevisionRef,
                        bytesChanged: true,
                    );
                }

                continue;
            }

            if ($oldMember === null) {
                continue;
            }

            $hashChanged = $oldMember->contentHash !== $newMember->contentHash;
            $versionChanged = $oldMember->documentVersionId !== $newMember->documentVersionId;

            if ($hashChanged || $versionChanged) {
                if ($hashChanged) {
                    $hasByteChanges = true;
                }

                $sameRevisionNumber = $oldRevisionNumber !== null
                    && $newRevisionNumber !== null
                    && $oldRevisionNumber === $newRevisionNumber;
                $sameSourceRevRef = $oldMember->sourceRevisionRef !== null
                    && $newMember->sourceRevisionRef !== null
                    && $oldMember->sourceRevisionRef === $newMember->sourceRevisionRef;
                $withoutNewNoticeRevision = $sameRevisionNumber || ($oldRevisionNumber === null && $newRevisionNumber === null && $sameSourceRevRef);

                if ($withoutNewNoticeRevision) {
                    $hasNewVersionWithoutRevision = true;
                }

                if ($isVisibleDoc) {
                    $changes[] = new PackageDocumentChange(
                        kind: $withoutNewNoticeRevision
                            ? PackageDocumentChangeKind::NewVersionWithoutRevision
                            : PackageDocumentChangeKind::VersionChanged,
                        documentId: $docId,
                        title: $title,
                        oldVersionId: $oldMember->documentVersionId,
                        newVersionId: $newMember->documentVersionId,
                        oldContentHash: $oldMember->contentHash,
                        newContentHash: $newMember->contentHash,
                        sourceRevisionRef: $newMember->sourceRevisionRef,
                        bytesChanged: $hashChanged,
                        note: $withoutNewNoticeRevision
                            ? 'Версия документа обновилась без нового номера редакции извещения.'
                            : null,
                    );
                }

                continue;
            }

            // Проверяем промежуточный возврат A → B → A (или снятие с последующим восстановлением того же файла).
            $hadRoundTrip = false;
            foreach ($eventsByDoc[$docId] ?? [] as $midEvent) {
                if (
                    $midEvent['event_kind'] === MembershipEventKind::Removed
                    || ($midEvent['content_hash'] !== null && $midEvent['content_hash'] !== $oldMember->contentHash)
                ) {
                    $hadRoundTrip = true;
                    break;
                }
            }

            if ($hadRoundTrip) {
                $hasRoundTripRevert = true;
                if ($isVisibleDoc) {
                    $changes[] = new PackageDocumentChange(
                        kind: PackageDocumentChangeKind::RevertedRoundTrip,
                        documentId: $docId,
                        title: $title,
                        oldVersionId: $oldMember->documentVersionId,
                        newVersionId: $newMember->documentVersionId,
                        oldContentHash: $oldMember->contentHash,
                        newContentHash: $newMember->contentHash,
                        sourceRevisionRef: $newMember->sourceRevisionRef,
                        bytesChanged: false,
                        hadIntermediateRoundTrip: true,
                        note: 'Документ изменялся в промежутке, но вернулся к исходному содержимому (A → B → A).',
                    );
                }
            }
        }

        return [$changes, $hasByteChanges, $hasRoundTripRevert, $hasNewVersionWithoutRevision];
    }

    /**
     * @param  array<int, array{id: int, title: string, extension: ?string}>  $visibleDocs
     * @param  array<int, true>  $redactedVersionIds
     * @return list<PackageEstimateChange>
     */
    private function buildEstimateDiff(
        int $procurementId,
        MembershipAsOfSnapshot $oldSnapshot,
        MembershipAsOfSnapshot $newSnapshot,
        array $visibleDocs,
        array $redactedVersionIds,
        ?User $actor,
        ?PackageReadScope $scope,
    ): array {
        $oldVersionIds = array_values(array_filter(
            $oldSnapshot->versionIds(),
            static fn (int $vid): bool => ! isset($redactedVersionIds[$vid]),
        ));
        $newVersionIds = array_values(array_filter(
            $newSnapshot->versionIds(),
            static fn (int $vid): bool => ! isset($redactedVersionIds[$vid]),
        ));
        $allVersionIds = array_values(array_unique([...$oldVersionIds, ...$newVersionIds]));
        if ($allVersionIds === []) {
            return [];
        }

        $estimatesByVersion = $this->membership->loadVisibleEstimateSummariesByVersions(
            procurementId: $procurementId,
            versionIds: $allVersionIds,
            actor: $actor,
            scope: $scope,
        );

        /** @var array<string, array{document_id: int, estimate_number: ?string, currency: string, amount: ?string, estimate_id: int}> $oldByKey */
        $oldByKey = [];
        foreach ($oldVersionIds as $vid) {
            foreach ($estimatesByVersion[$vid] ?? [] as $est) {
                $key = sprintf('%d|%s|%s', $est['document_id'], $est['estimate_number'] ?? ('#'.$est['ordinal']), $est['currency']);
                $oldByKey[$key] = [
                    'document_id' => $est['document_id'],
                    'estimate_number' => $est['estimate_number'],
                    'currency' => $est['currency'],
                    'amount' => $est['total_amount'],
                    'estimate_id' => $est['estimate_id'],
                ];
            }
        }

        /** @var array<string, array{document_id: int, estimate_number: ?string, currency: string, amount: ?string, estimate_id: int}> $newByKey */
        $newByKey = [];
        foreach ($newVersionIds as $vid) {
            foreach ($estimatesByVersion[$vid] ?? [] as $est) {
                $key = sprintf('%d|%s|%s', $est['document_id'], $est['estimate_number'] ?? ('#'.$est['ordinal']), $est['currency']);
                $newByKey[$key] = [
                    'document_id' => $est['document_id'],
                    'estimate_number' => $est['estimate_number'],
                    'currency' => $est['currency'],
                    'amount' => $est['total_amount'],
                    'estimate_id' => $est['estimate_id'],
                ];
            }
        }

        $allKeys = array_values(array_unique([...array_keys($oldByKey), ...array_keys($newByKey)]));
        sort($allKeys);

        $changes = [];
        foreach ($allKeys as $key) {
            $oldEst = $oldByKey[$key] ?? null;
            $newEst = $newByKey[$key] ?? null;

            $oldAmount = $oldEst['amount'] ?? null;
            $newAmount = $newEst['amount'] ?? null;

            if ($oldEst !== null && $newEst !== null) {
                if ($oldAmount === $newAmount) {
                    continue;
                }
                if ($oldAmount !== null && $newAmount !== null && is_numeric($oldAmount) && is_numeric($newAmount) && bccomp($oldAmount, $newAmount, 2) === 0) {
                    continue;
                }
            }

            $delta = ($oldAmount !== null && $newAmount !== null && is_numeric($oldAmount) && is_numeric($newAmount))
                ? bcsub($newAmount, $oldAmount, 2)
                : null;

            $docId = $newEst['document_id'] ?? $oldEst['document_id'] ?? 0;
            $changes[] = new PackageEstimateChange(
                documentId: $docId,
                documentTitle: $visibleDocs[$docId]['title'] ?? null,
                estimateNumber: $newEst['estimate_number'] ?? $oldEst['estimate_number'] ?? null,
                currency: $newEst['currency'] ?? $oldEst['currency'] ?? 'UNKNOWN',
                oldAmount: $oldAmount,
                newAmount: $newAmount,
                deltaAmount: $delta,
                oldEstimateId: $oldEst['estimate_id'] ?? null,
                newEstimateId: $newEst['estimate_id'] ?? null,
            );
        }

        return $changes;
    }

    /**
     * @param  array<int, true>  $redactedVersionIds
     * @return array{0: list<PackageItemChange>, 1: list<PackageItemChange>}
     */
    private function buildItemDiffAndCorrections(
        int $procurementId,
        MembershipAsOfSnapshot $oldSnapshot,
        MembershipAsOfSnapshot $newSnapshot,
        DateTimeImmutable $oldAsOf,
        DateTimeImmutable $newAsOf,
        PackageDiffCapabilities $capabilities,
        array $redactedVersionIds,
        bool $hasByteChanges,
        SubjectKindCode $subjectKind,
    ): array {
        if (! $capabilities->canViewAnalyses && ! $capabilities->canViewEstimates) {
            return [[], []];
        }

        $oldReview = $this->membership->findPackageReviewAsOf($procurementId, $oldAsOf, $subjectKind);
        $newReview = $this->membership->findPackageReviewAsOf($procurementId, $newAsOf, $subjectKind);

        /** @var array<string, LinkDecisionRecord> $previousDecisionsByKey */
        $previousDecisionsByKey = [];
        if ($oldReview !== null) {
            foreach ($this->linkDecisions->findForReview($oldReview->id) as $decision) {
                $previousDecisionsByKey[$decision->linkKey] = $decision;
            }
        }

        $oldVersionIds = array_values(array_filter(
            $oldSnapshot->versionIds(),
            static fn (int $vid): bool => ! isset($redactedVersionIds[$vid]),
        ));
        $newVersionIds = array_values(array_filter(
            $newSnapshot->versionIds(),
            static fn (int $vid): bool => ! isset($redactedVersionIds[$vid]),
        ));

        $oldSyntheses = $capabilities->canViewAnalyses
            ? $this->membership->loadSynthesesForVersions($oldVersionIds, $redactedVersionIds)
            : [];
        $newSyntheses = $capabilities->canViewAnalyses
            ? $this->membership->loadSynthesesForVersions($newVersionIds, $redactedVersionIds)
            : [];

        $incompletePageVersionIds = $this->detectIncompleteCoverageVersions($newSyntheses, $newReview);

        $oldItems = $this->extractNormalizedItems($oldReview, $oldSyntheses, $capabilities, $redactedVersionIds);
        $newItems = $this->extractNormalizedItems($newReview, $newSyntheses, $capabilities, $redactedVersionIds);

        // Контроль S05: если байты документов не менялись (`!$hasByteChanges`), любые изменения разметки
        // попадают в `operatorCorrections`, а список изменений заказчика остаётся пустым.
        $isCustomerChange = $hasByteChanges;

        $diffedItems = $this->itemDiffer->diff(
            oldItems: $oldItems,
            newItems: $newItems,
            previousDecisionsByKey: $previousDecisionsByKey,
            incompletePageVersionIds: $incompletePageVersionIds,
            isCustomerChange: $isCustomerChange,
        );

        $customerItemChanges = [];
        $operatorCorrections = [];

        foreach ($diffedItems as $change) {
            if ($change->isCustomerChange) {
                $customerItemChanges[] = $change;
            } else {
                $operatorCorrections[] = $change;
            }
        }

        // Явно добавляем применённые операторские коррекции из `prc_ai_corrections` (без изменения исходников).
        if (! $hasByteChanges && $capabilities->canViewAnalyses) {
            $appliedCorrections = $this->membership->loadAppliedCorrectionsForVersions(
                versionIds: $newVersionIds,
                fromExclusive: $oldAsOf,
                toInclusive: $newAsOf,
            );
            foreach ($appliedCorrections as $correction) {
                $operatorCorrections[] = new PackageItemChange(
                    kind: PackageItemChangeKind::OperatorCorrection,
                    itemKey: 'correction:'.$correction['correction_id'],
                    name: $correction['field_path'] !== null && $correction['field_path'] !== ''
                        ? $correction['field_path']
                        : 'Корректировка разметки #'.$correction['correction_id'],
                    origin: 'analysis',
                    oldRef: 'version:'.$correction['document_version_id'],
                    newRef: 'correction:'.$correction['correction_id'],
                    changedFields: [
                        'markup_correction' => [
                            'old' => null,
                            'new' => $correction['content'],
                        ],
                    ],
                    filterImpact: [],
                    reviewReason: $correction['reason'] ?? 'markup_correction_without_source_change',
                    isCustomerChange: false,
                );
            }
        }

        return [$customerItemChanges, $operatorCorrections];
    }

    /**
     * @param  array<int, ActiveSynthesisRead>  $syntheses
     * @param  array<int, true>  $redactedVersionIds
     * @return list<NormalizedDiffItem>
     */
    private function extractNormalizedItems(
        ?PackageReviewRecord $review,
        array $syntheses,
        PackageDiffCapabilities $capabilities,
        array $redactedVersionIds,
    ): array {
        $items = [];

        if ($review !== null) {
            $reconciledRaw = $review->summaryJson['reconciled_items'] ?? [];
            if (is_array($reconciledRaw) && $reconciledRaw !== []) {
                foreach ($reconciledRaw as $idx => $raw) {
                    if (! is_array($raw)) {
                        continue;
                    }
                    $docVerIds = is_array($raw['document_version_ids'] ?? null) ? $raw['document_version_ids'] : [];
                    foreach ($docVerIds as $vid) {
                        if (is_int($vid) && isset($redactedVersionIds[$vid])) {
                            continue 2;
                        }
                    }

                    $linkKey = is_string($raw['link_key'] ?? null) ? trim($raw['link_key']) : ('item_'.($idx + 1));
                    $origin = str_starts_with($linkKey, 'est:') ? 'estimate' : 'analysis';

                    if ($origin === 'analysis' && ! $capabilities->canViewAnalyses) {
                        continue;
                    }
                    if ($origin === 'estimate' && ! $capabilities->canViewEstimates) {
                        continue;
                    }

                    $name = is_string($raw['name'] ?? null) ? trim($raw['name']) : '';
                    if ($name === '') {
                        continue;
                    }

                    $qty = self::normalizeQuantityString($raw['resolved_quantity'] ?? ($raw['quantity'] ?? null));
                    $unit = is_string($raw['resolved_unit'] ?? null)
                        ? trim($raw['resolved_unit'])
                        : (is_string($raw['unit'] ?? null) ? trim($raw['unit']) : null);
                    $actor = is_string($raw['effective_actor'] ?? null)
                        ? strtolower(trim($raw['effective_actor']))
                        : (is_string($raw['actor'] ?? null) ? strtolower(trim($raw['actor'])) : null);

                    $evidenceRefs = is_array($raw['evidence_refs'] ?? null) ? $raw['evidence_refs'] : [];
                    $firstRef = is_string($evidenceRefs[0] ?? null) ? $evidenceRefs[0] : $linkKey;
                    $firstVerId = is_int($docVerIds[0] ?? null) ? $docVerIds[0] : null;

                    $rawParams = is_array($raw['params'] ?? null) ? $raw['params'] : [];
                    /** @var array<string, mixed> $params */
                    $params = [];
                    foreach ($rawParams as $pk => $pv) {
                        $params[(string) $pk] = $pv;
                    }

                    $items[] = [
                        'stable_key' => $linkKey,
                        'origin' => $origin,
                        'name' => $name,
                        'normalized_name' => PackageItemDiffer::normalizeText($name),
                        'object_ref' => is_string($raw['object_ref'] ?? null) && trim($raw['object_ref']) !== '' ? trim($raw['object_ref']) : null,
                        'lot_id' => is_int($raw['lot_id'] ?? null) ? $raw['lot_id'] : null,
                        'actor' => $actor !== '' ? $actor : null,
                        'unit' => $unit !== '' ? $unit : null,
                        'quantity' => $qty,
                        'demand_kind' => is_string($raw['demand_kind'] ?? null) ? trim($raw['demand_kind']) : null,
                        'code' => is_string($raw['code'] ?? null) && trim($raw['code']) !== '' ? trim($raw['code']) : null,
                        'params' => $params,
                        'row_index' => is_int($raw['row_index'] ?? null) ? $raw['row_index'] : null,
                        'ref' => $firstRef,
                        'document_version_id' => $firstVerId,
                        'status' => is_string($raw['status'] ?? null) ? trim($raw['status']) : null,
                    ];
                }
            } elseif (is_array($review->demandLines) && $review->demandLines !== []) {
                foreach ($review->demandLines as $idx => $line) {
                    $verId = is_int($line['document_version_id'] ?? null) ? $line['document_version_id'] : null;
                    if ($verId !== null && isset($redactedVersionIds[$verId])) {
                        continue;
                    }
                    $sourceOrigin = is_string($line['source_origin'] ?? null) ? $line['source_origin'] : 'estimate';
                    $origin = str_contains($sourceOrigin, 'spec') ? 'analysis' : 'estimate';

                    if ($origin === 'analysis' && ! $capabilities->canViewAnalyses) {
                        continue;
                    }
                    if ($origin === 'estimate' && ! $capabilities->canViewEstimates) {
                        continue;
                    }

                    $name = is_string($line['name'] ?? null) ? trim($line['name']) : '';
                    if ($name === '') {
                        continue;
                    }

                    $qtyArr = is_array($line['quantity'] ?? null) ? $line['quantity'] : [];
                    $qty = self::normalizeQuantityString($qtyArr['value_si'] ?? ($qtyArr['raw_value'] ?? null));
                    $unit = is_string($qtyArr['unit_base'] ?? null)
                        ? trim($qtyArr['unit_base'])
                        : (is_string($qtyArr['unit_raw'] ?? null) ? trim($qtyArr['unit_raw']) : null);
                    $lineKey = is_string($line['line_key'] ?? null) ? trim($line['line_key']) : ('line_'.($idx + 1));

                    $items[] = [
                        'stable_key' => $lineKey,
                        'origin' => $origin,
                        'name' => $name,
                        'normalized_name' => PackageItemDiffer::normalizeText($name),
                        'object_ref' => null,
                        'lot_id' => null,
                        'actor' => ($line['demand_subkind'] ?? null) === 'customer_supplied' ? 'customer' : 'contractor',
                        'unit' => $unit !== '' ? $unit : null,
                        'quantity' => $qty,
                        'demand_kind' => is_string($line['demand_kind'] ?? null) ? trim($line['demand_kind']) : null,
                        'code' => is_string($line['code'] ?? null) && trim($line['code']) !== '' ? trim($line['code']) : null,
                        'params' => [],
                        'row_index' => is_int($line['row_index'] ?? null) ? $line['row_index'] : null,
                        'ref' => $lineKey,
                        'document_version_id' => $verId,
                        'status' => null,
                    ];
                }
            }
        }

        // Если `PackageReview` ещё не построен для данной даты, извлекаем позиции напрямую из активных синтезов версий.
        if ($items === [] && $capabilities->canViewAnalyses && $syntheses !== []) {
            foreach ($syntheses as $verId => $synthesis) {
                $payload = $synthesis['payload'];
                if (! is_array($payload) || ! is_array($payload['sections'] ?? null)) {
                    continue;
                }
                foreach ($payload['sections'] as $section) {
                    if (! is_array($section)) {
                        continue;
                    }
                    $role = is_string($section['role'] ?? null) ? $section['role'] : '';
                    $status = is_string($section['status'] ?? null) ? $section['status'] : '';
                    if ($role !== SectionRoleCode::TechSpec->key()) {
                        continue;
                    }
                    if ($status !== SectionStatusCode::Accepted->key() && $status !== SectionStatusCode::Partial->key()) {
                        continue;
                    }

                    $sectionPayload = is_array($section['payload'] ?? null) ? $section['payload'] : [];
                    $claims = $sectionPayload['active_claims'] ?? ($sectionPayload['claims'] ?? []);
                    if (! is_array($claims)) {
                        continue;
                    }

                    foreach ($claims as $idx => $claim) {
                        if (! is_array($claim)) {
                            continue;
                        }
                        $name = is_string($claim['item'] ?? null)
                            ? trim($claim['item'])
                            : (is_string($claim['name'] ?? null) ? trim($claim['name']) : '');
                        if ($name === '') {
                            continue;
                        }
                        $claimId = is_string($claim['id'] ?? null) && trim($claim['id']) !== ''
                            ? trim($claim['id'])
                            : 'claim_'.($idx + 1);
                        $qty = self::normalizeQuantityString($claim['quantity'] ?? ($claim['value'] ?? null));
                        $unit = is_string($claim['unit'] ?? null)
                            ? trim($claim['unit'])
                            : (is_string($claim['unit_raw'] ?? null) ? trim($claim['unit_raw']) : null);
                        $actor = is_string($claim['actor'] ?? null) ? strtolower(trim($claim['actor'])) : null;
                        $rawParams = is_array($claim['params'] ?? null) ? $claim['params'] : [];
                        /** @var array<string, mixed> $params */
                        $params = [];
                        foreach ($rawParams as $pk => $pv) {
                            $params[(string) $pk] = $pv;
                        }

                        $items[] = [
                            'stable_key' => $claimId,
                            'origin' => 'analysis',
                            'name' => $name,
                            'normalized_name' => PackageItemDiffer::normalizeText($name),
                            'object_ref' => is_string($claim['object_ref'] ?? null) && trim($claim['object_ref']) !== '' ? trim($claim['object_ref']) : null,
                            'lot_id' => is_int($claim['lot_id'] ?? null) ? $claim['lot_id'] : $synthesis['lot_id'],
                            'actor' => $actor !== '' ? $actor : null,
                            'unit' => $unit !== '' ? $unit : null,
                            'quantity' => $qty,
                            'demand_kind' => $actor === 'customer' ? 'work_only' : 'supply',
                            'code' => is_string($claim['code'] ?? null) && trim($claim['code']) !== '' ? trim($claim['code']) : null,
                            'params' => $params,
                            'row_index' => is_int($claim['row_index'] ?? null) ? $claim['row_index'] : ((int) $idx + 1),
                            'ref' => $claimId,
                            'document_version_id' => $verId,
                            'status' => null,
                        ];
                    }
                }
            }
        }

        return $items;
    }

    /**
     * @param  array<int, ActiveSynthesisRead>  $newSyntheses
     * @return array<int, true>
     */
    private function detectIncompleteCoverageVersions(array $newSyntheses, ?PackageReviewRecord $newReview): array
    {
        $incomplete = [];

        foreach ($newSyntheses as $verId => $synthesis) {
            $payload = $synthesis['payload'];
            if (! is_array($payload)) {
                continue;
            }
            $coverage = is_array($payload['coverage'] ?? null) ? $payload['coverage'] : [];
            $pagesTotal = is_int($coverage['pages_total'] ?? null) ? $coverage['pages_total'] : null;
            $pagesCovered = is_int($coverage['pages_covered'] ?? null) ? $coverage['pages_covered'] : null;
            if ($pagesTotal !== null && $pagesCovered !== null && $pagesCovered < $pagesTotal) {
                $incomplete[$verId] = true;
            }
        }

        if ($newReview !== null && ($newReview->coverage['incomplete_pages'] ?? false) === true) {
            $incomplete[0] = true;
        }

        return $incomplete;
    }

    private function resolveActor(?User $actor, ?PackageReadScope $scope): ?User
    {
        if ($actor instanceof User) {
            return $actor;
        }

        if ($scope === null) {
            $authUser = Auth::user();

            return $authUser instanceof User ? $authUser : null;
        }

        return null;
    }

    private function resolveCapabilities(?User $actor, ?PackageReadScope $scope): PackageDiffCapabilities
    {
        $canViewDocuments = $actor instanceof User
            ? ($actor->hasPermission(DocumentPermission::View) && ($scope === null || $scope->documents !== null))
            : ($scope !== null && $scope->documents !== null);

        $canViewAnalyses = $canViewDocuments && (
            $actor instanceof User
                ? ($actor->hasPermission(AnalysisPermission::View) && ($scope === null || $scope->analyses !== null))
                : ($scope !== null && $scope->analyses !== null)
        );

        $canViewEstimates = $actor instanceof User
            ? ($actor->hasPermission(EstimatePermission::View) && ($scope === null || $scope->estimates !== null))
            : ($scope !== null && $scope->estimates !== null);

        return new PackageDiffCapabilities(
            canViewDocuments: $canViewDocuments,
            canViewAnalyses: $canViewAnalyses,
            canViewEstimates: $canViewEstimates,
        );
    }

    private function extractRevisionDetectedAt(ProcurementRevision $revision): DateTimeImmutable
    {
        $raw = $revision->getRawOriginal('detected_at');
        if ($raw instanceof DateTimeInterface) {
            return CarbonImmutable::instance($raw)->utc()->toDateTimeImmutable();
        }
        if (is_string($raw) && trim($raw) !== '') {
            return CarbonImmutable::parse($raw, 'UTC')->utc()->toDateTimeImmutable();
        }

        return CarbonImmutable::instance($revision->detected_at)->utc()->toDateTimeImmutable();
    }

    private function requireProcurementId(Procurement $procurement): int
    {
        $key = $procurement->getKey();
        if (is_int($key) && $key > 0) {
            return $key;
        }
        if (is_string($key) && ctype_digit($key) && (int) $key > 0) {
            return (int) $key;
        }

        throw new \InvalidArgumentException('Procurement must have a positive integer primary key.');
    }

    /**
     * @return numeric-string|null
     */
    private static function normalizeQuantityString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return number_format($value, 6, '.', '');
        }
        if (is_string($value)) {
            $normalized = str_replace(',', '.', trim($value));
            if ($normalized !== '' && is_numeric($normalized)) {
                return $normalized;
            }
        }

        return null;
    }
}

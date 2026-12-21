<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\RevisionsRelationManager;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementRevision;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEvent;
use App\Repositories\Procurement\Intelligence\Membership\MembershipEventKind;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipEventRepository;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipRepository;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionInput;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkDecisionStatus;
use App\Repositories\Procurement\Intelligence\Reconcile\LinkRelationCode;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewInput;
use App\Repositories\Procurement\Intelligence\Reconcile\PackageReviewRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Intelligence\Diff\PackageDiffPresenter;
use App\Services\Procurement\Intelligence\Diff\PackageDiffService;
use App\Services\Procurement\Intelligence\Diff\PackageDocumentChangeKind;
use App\Services\Procurement\Intelligence\Diff\PackageHistoryStatus;
use App\Services\Procurement\Intelligence\Diff\PackageItemChangeKind;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\RefreshesIntelDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshesIntelDatabase::class);

/**
 * Записывает одно событие членства H3-min в `intel.intel_package_membership_events`.
 */
function diffRecordMembershipEvent(
    int $procurementId,
    int $documentId,
    ?int $documentVersionId,
    MembershipEventKind $kind,
    CarbonImmutable $observedAt,
    ?string $contentHash = null,
    ?string $sourceRevisionRef = null,
): void {
    $utc = $observedAt->utc();
    app(IntelPartitionManager::class)->ensure($utc);

    $ok = app(PackageMembershipEventRepository::class)->recordBatchFailOpen([
        new MembershipEvent(
            epochMonth: $utc,
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $procurementId,
            documentId: $documentId,
            eventKind: $kind,
            observedAt: $utc,
            documentVersionId: $documentVersionId,
            contentHash: $contentHash,
            sourceRevisionRef: $sourceRevisionRef,
        ),
    ]);

    expect($ok)->toBeTrue();
}

/**
 * Создаёт активный синтез документа в `agelto_intel` для версии.
 *
 * @param  list<array<string, mixed>>  $sections
 * @param  array<string, mixed>  $coverage
 */
function diffRecordSynthesis(
    Procurement $procurement,
    Document $document,
    DocumentVersion $version,
    array $sections,
    CarbonImmutable $observedAt,
    array $coverage = ['pages_total' => 2, 'pages_covered' => 2],
): void {
    $utc = $observedAt->utc();
    app(IntelPartitionManager::class)->ensure($utc);
    $epochMonth = $utc->startOfMonth()->format('Y-m-d');

    $envelope = new DocumentExtractionEnvelope(
        sections: $sections,
        coverage: $coverage,
        sourceObservedAt: $utc->format('Y-m-d\TH:i:s\Z'),
    );

    $repo = app(IntelSynthesisRepository::class);
    $runId = ProcessUuid::derived('diff-synth-'.$version->id.'-'.Str::uuid7());
    $repo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: ContentHash::of('diff-content-'.$version->id),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('diff-recipe-'.$version->id),
        envelope: $envelope,
        piiState: PiiStateCode::Clean,
    );
    $repo->activateSynthesis($epochMonth, $version->id, $runId);
}

/**
 * Сохраняет зафиксированный срез `PackageReview` на конкретную дату `observedAt`.
 *
 * @param  list<array<string, mixed>>  $reconciledItems
 * @param  list<LinkDecisionInput>  $decisions
 */
function diffSavePackageReview(
    Procurement $procurement,
    CarbonImmutable $observedAt,
    array $reconciledItems,
    string $fingerprintSeed,
    array $decisions = [],
    array $coverage = [],
): void {
    $save = app(PackageReviewRepository::class)->saveActiveReview(
        input: new PackageReviewInput(
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $procurement->id,
            procurementId: $procurement->id,
            lotId: null,
            sourcePackageFingerprint: hash('sha256', $fingerprintSeed),
            rulesVersion: 'reconcile/1',
            coverage: array_merge(['documents_total' => 1], $coverage),
            conflictsCount: 0,
            summaryJson: [
                'rules_version' => 'reconcile/1',
                'procurement_id' => $procurement->id,
                'reconciled_items' => $reconciledItems,
            ],
            demandLines: [],
            observedAt: $observedAt->utc()->toDateTimeImmutable(),
            forceRebuild: true,
        ),
        linkDecisions: $decisions,
    );

    expect($save->review)->not->toBeNull();
}

test('AC-1: PackageMembershipRepository::membershipAsOf честно различает историю до первого события H3-min и пустой пакет после снятия, соблюдая tenant_id IS NULL', function (): void {
    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ТЗ.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $v1 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'v1')]);
    $v2 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'v2')]);

    $repo = app(PackageMembershipRepository::class);
    $t0 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(2);
    $t1 = $t0->addHour();
    $t2 = $t1->addHour();
    $t3 = $t2->addHour();

    // До записи каких-либо событий -> historyAvailable = false.
    $beforeAny = $repo->membershipAsOf($procurement->id, $t0->toDateTimeImmutable());
    expect($beforeAny->historyAvailable)->toBeFalse()
        ->and($beforeAny->firstEventAt)->toBeNull()
        ->and($beforeAny->members)->toBe([]);

    diffRecordMembershipEvent($procurement->id, $doc->id, $v1->id, MembershipEventKind::Added, $t1, hash('sha256', 'v1'), 'rev-1');
    diffRecordMembershipEvent($procurement->id, $doc->id, $v2->id, MembershipEventKind::HashChanged, $t2, hash('sha256', 'v2'), 'rev-2');
    diffRecordMembershipEvent($procurement->id, $doc->id, null, MembershipEventKind::Removed, $t3, null, 'rev-3');

    // Стороннее событие с tenant_id != NULL обязано игнорироваться (I9).
    DB::connection('intel')->table('intel_package_membership_events')->insert([
        'epoch_month' => $t1->startOfMonth()->format('Y-m-d'),
        'subject_kind_id' => SubjectKindCode::Procurement->value,
        'subject_id' => $procurement->id,
        'tenant_id' => 777,
        'document_id' => $doc->id + 9999,
        'document_version_id' => null,
        'event_kind_id' => MembershipEventKind::Added->value,
        'content_hash' => hash('sha256', 'tenant-leak'),
        'source_revision_ref' => 'tenant-rev',
        'observed_at' => $t0->format('Y-m-d H:i:s.u+00:00'),
    ]);

    // Дата до первого события (t0 < t1) -> historyAvailable = false (событие другого tenant_id не влияет).
    $snapBefore = $repo->membershipAsOf($procurement->id, $t0->toDateTimeImmutable());
    expect($snapBefore->historyAvailable)->toBeFalse()
        ->and($snapBefore->firstEventAt?->format('Y-m-d H:i:s'))->toBe($t1->format('Y-m-d H:i:s'))
        ->and($snapBefore->members)->toBe([]);

    // Дата t1 -> historyAvailable = true, 1 документ версии v1.
    $snapAtT1 = $repo->membershipAsOf($procurement->id, $t1->toDateTimeImmutable());
    expect($snapAtT1->historyAvailable)->toBeTrue()
        ->and($snapAtT1->members)->toHaveCount(1)
        ->and($snapAtT1->members[0]->documentVersionId)->toBe($v1->id)
        ->and($snapAtT1->members[0]->contentHash)->toBe(hash('sha256', 'v1'));

    // Дата t2 -> версия v2.
    $snapAtT2 = $repo->membershipAsOf($procurement->id, $t2->toDateTimeImmutable());
    expect($snapAtT2->historyAvailable)->toBeTrue()
        ->and($snapAtT2->members)->toHaveCount(1)
        ->and($snapAtT2->members[0]->documentVersionId)->toBe($v2->id);

    // Дата t3 -> история зафиксирована, но пакет честно пуст (документ снят).
    $snapAtT3 = $repo->membershipAsOf($procurement->id, $t3->toDateTimeImmutable());
    expect($snapAtT3->historyAvailable)->toBeTrue()
        ->and($snapAtT3->members)->toBe([]);
});

test('AC-1 негатив: историческая редакция до включения H3-min честно показывает «состав пакета на эту дату не зафиксирован» и не выдумывает добавленные документы', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create(['published_at' => now()->subDays(5)]);
    $tRev1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(1);
    $tRev2 = $tRev1->addDay();

    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Старое название', 'currency' => 'RUB'],
        'detected_at' => $tRev1,
    ]);
    $rev2 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Новое название', 'currency' => 'RUB'],
        'detected_at' => $tRev2,
    ]);

    // Событие H3-min появилось только на дате rev2 (rev1 была до включения H3-min!).
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Смета-1.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $ver = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'h1')]);
    diffRecordMembershipEvent($procurement->id, $doc->id, $ver->id, MembershipEventKind::Added, $tRev2, hash('sha256', 'h1'), '2');

    $diff = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev2, $analyst);

    expect($diff->historyStatus)->toBe(PackageHistoryStatus::UnavailableBeforeH3Min)
        ->and($diff->oldHistoryAvailable)->toBeFalse()
        ->and($diff->newHistoryAvailable)->toBeTrue()
        ->and($diff->historyNotice)->toBe('Состав пакета на эту дату не зафиксирован.')
        ->and($diff->documentChanges)->toBe([])
        ->and($diff->itemChanges)->toBe([])
        ->and($diff->estimateChanges)->toBe([])
        ->and($diff->cardChanges)->toHaveCount(1)
        ->and($diff->cardChanges[0]['key'])->toBe('title');

    $component = Livewire::test(RevisionsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->mountTableAction('comparePrevious', record: $rev2);

    $html = (string) $component->instance()->getMountedAction()?->getModalContent();
    expect($html)
        ->toContain('Старое название')
        ->toContain('Новое название')
        ->toContain('Состав пакета на эту дату не зафиксирован.')
        ->not->toContain('Добавлен документ')
        ->not->toContain('Смета-1.xlsx');
});

test('AC-1 конкурентность/партиции: сравнение редакций через границу месяцев prc_revisions и для первой редакции (previousRevision === null) работает без ошибок и идемпотентно', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    // Конец текущего месяца и начало следующего — две разные партиции prc_revisions и intel_package_membership_events!
    $boundary = CarbonImmutable::now('UTC')->startOfMonth()->addMonthNoOverflow();
    $tRev1 = $boundary->subMinutes(10);
    $tRev2 = $boundary->addMinutes(10);

    $procurement = Procurement::factory()->create(['published_at' => $tRev1->subHour()]);

    $rev1 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Редакция конца месяца', 'initial_price' => '100000.00'],
        'detected_at' => $tRev1,
    ]);
    $rev2 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Редакция начала следующего месяца', 'initial_price' => '125000.00'],
        'detected_at' => $tRev2,
    ]);

    $docKeep = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-01.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $verKeep1 = DocumentVersion::factory()->for($docKeep)->create(['content_hash' => hash('sha256', 'lsr-v1')]);
    $verKeep2 = DocumentVersion::factory()->for($docKeep)->create(['content_hash' => hash('sha256', 'lsr-v2')]);

    $docRemoved = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Старое приложение.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verRemoved = DocumentVersion::factory()->for($docRemoved)->create(['content_hash' => hash('sha256', 'old-app')]);

    $docAdded = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Новое приложение.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $verAdded = DocumentVersion::factory()->for($docAdded)->create(['content_hash' => hash('sha256', 'new-app')]);

    // Сметы по версиям (BCMath дельта: 125000.50 - 100000.25 = 25000.25 RUB).
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verKeep1->id,
        'estimate_number' => 'ЛСР-01',
        'total_amount' => '100000.25',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $verKeep2->id,
        'estimate_number' => 'ЛСР-01',
        'total_amount' => '125000.50',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    diffRecordMembershipEvent($procurement->id, $docKeep->id, $verKeep1->id, MembershipEventKind::Added, $tRev1, hash('sha256', 'lsr-v1'), '1');
    diffRecordMembershipEvent($procurement->id, $docRemoved->id, $verRemoved->id, MembershipEventKind::Added, $tRev1, hash('sha256', 'old-app'), '1');

    diffRecordMembershipEvent($procurement->id, $docKeep->id, $verKeep2->id, MembershipEventKind::HashChanged, $tRev2, hash('sha256', 'lsr-v2'), '2');
    diffRecordMembershipEvent($procurement->id, $docRemoved->id, null, MembershipEventKind::Removed, $tRev2, null, '2');
    diffRecordMembershipEvent($procurement->id, $docAdded->id, $verAdded->id, MembershipEventKind::Added, $tRev2, hash('sha256', 'new-app'), '2');

    // Первая редакция (previousRevision === null) -> без ошибки.
    $firstDiff = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev1, $analyst);
    expect($firstDiff->historyStatus)->toBe(PackageHistoryStatus::NoPreviousRevision)
        ->and($firstDiff->oldRevisionNumber)->toBeNull()
        ->and($firstDiff->newRevisionNumber)->toBe(1)
        ->and($firstDiff->cardChanges)->toBe([]);

    // Сравнение rev2 с rev1 через границу месяцев.
    $diff1 = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev2, $analyst);
    $diff2 = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev2, $analyst);

    expect($diff1->historyStatus)->toBe(PackageHistoryStatus::Available)
        ->and($diff1->oldRevisionNumber)->toBe(1)
        ->and($diff1->newRevisionNumber)->toBe(2)
        ->and($diff1->hasByteChanges)->toBeTrue()
        ->and($diff1->documentChanges)->toHaveCount(3)
        ->and(collect($diff1->documentChanges)->pluck('kind')->all())->toContain(
            PackageDocumentChangeKind::VersionChanged,
            PackageDocumentChangeKind::Removed,
            PackageDocumentChangeKind::Added,
        )
        ->and($diff1->estimateChanges)->toHaveCount(1)
        ->and($diff1->estimateChanges[0]->oldAmount)->toBe('100000.25')
        ->and($diff1->estimateChanges[0]->newAmount)->toBe('125000.50')
        ->and($diff1->estimateChanges[0]->deltaAmount)->toBe('25000.25')
        ->and($diff1->estimateChanges[0]->documentTitle)->toBe('ЛСР-01.xlsx');

    // Идемпотентность: повторный вызов детерминирован.
    $presenter = app(PackageDiffPresenter::class);
    expect((string) $presenter->toHtml($diff1))->toBe((string) $presenter->toHtml($diff2));
});

test('AC-1 S05/05.4: изменение стороны, смена единицы, перестановка строк, разделение позиции, возврат A->B->A, новая версия без редакции и операторская коррекция без изменения байтов', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Техническое задание.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $hashA = hash('sha256', 'tz-bytes-A');
    $hashB = hash('sha256', 'tz-bytes-B');
    $vA = DocumentVersion::factory()->for($doc)->create(['content_hash' => $hashA]);
    $vB = DocumentVersion::factory()->for($doc)->create(['content_hash' => $hashB]);

    $t1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(3);
    $t2 = $t1->addHours(2);
    $t3 = $t2->addHours(2);
    $t4 = $t3->addHours(2);

    $rev1 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Закупка насосного оборудования'],
        'detected_at' => $t1,
    ]);
    $rev2 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Закупка насосного оборудования'],
        'detected_at' => $t2,
    ]);
    $rev3 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 3,
        'snapshot' => ['title' => 'Закупка насосного оборудования (уточнение карточки)'],
        'detected_at' => $t3,
    ]);
    $rev4 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 4,
        'snapshot' => ['title' => 'Закупка насосного оборудования (коррекция разметки)'],
        'detected_at' => $t4,
    ]);

    // t1: A; t2: B (новая версия с изменением стороны, единицы, перестановкой, разделением);
    // t3: возврат к A (A -> B -> A); t4: без изменения байтов, но с операторской коррекцией разметки.
    diffRecordMembershipEvent($procurement->id, $doc->id, $vA->id, MembershipEventKind::Added, $t1, $hashA, '1');
    diffRecordMembershipEvent($procurement->id, $doc->id, $vB->id, MembershipEventKind::HashChanged, $t2, $hashB, '2');
    diffRecordMembershipEvent($procurement->id, $doc->id, $vA->id, MembershipEventKind::HashChanged, $t3, $hashA, '3');

    diffSavePackageReview(
        procurement: $procurement,
        observedAt: $t1,
        fingerprintSeed: 'rev1-items',
        reconciledItems: [
            [
                'link_key' => 'req:cabinet:floor2',
                'name' => 'Шкаф управления IP65',
                'object_ref' => 'этаж 2',
                'effective_actor' => 'customer',
                'resolved_quantity' => '3',
                'resolved_unit' => 'шт',
                'demand_kind' => 'work_only',
                'row_index' => 1,
                'evidence_refs' => ['t1'],
                'document_version_ids' => [$vA->id],
            ],
            [
                'link_key' => 'req:sensor:floor2',
                'name' => 'Датчик давления',
                'object_ref' => 'этаж 2',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '6',
                'resolved_unit' => 'шт',
                'demand_kind' => 'supply',
                'row_index' => 2,
                'evidence_refs' => ['t2'],
                'document_version_ids' => [$vA->id],
            ],
            [
                'link_key' => 'req:valve:floor2',
                'name' => 'Клапан обратный Ду50',
                'object_ref' => 'этаж 2',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '2',
                'resolved_unit' => 'шт',
                'demand_kind' => 'supply',
                'row_index' => 3,
                'evidence_refs' => ['t3'],
                'document_version_ids' => [$vA->id],
            ],
            [
                'link_key' => 'req:pump:floor1',
                'name' => 'Насос Д-200',
                'object_ref' => 'этаж 1',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '10',
                'resolved_unit' => 'шт',
                'demand_kind' => 'supply',
                'row_index' => 4,
                'evidence_refs' => ['t4'],
                'document_version_ids' => [$vA->id],
            ],
        ],
        decisions: [
            new LinkDecisionInput(
                linkKey: 'req:cabinet:floor2',
                status: LinkDecisionStatus::Linked,
                conflictKind: null,
                relation: LinkRelationCode::Clarifies,
                leftEvidenceRef: ['id' => 't1'],
                rightEvidenceRef: null,
                sourceVersionsHash: hash('sha256', 'vA-t1'),
                ruleVersion: 'reconcile/1',
            ),
        ],
    );

    diffSavePackageReview(
        procurement: $procurement,
        observedAt: $t2,
        fingerprintSeed: 'rev2-items',
        reconciledItems: [
            // Изменение стороны: customer -> contractor.
            [
                'link_key' => 'req:cabinet:floor2',
                'name' => 'Шкаф управления IP65',
                'object_ref' => 'этаж 2',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '3',
                'resolved_unit' => 'шт',
                'demand_kind' => 'supply',
                'row_index' => 1,
                'evidence_refs' => ['t1-v2'],
                'document_version_ids' => [$vB->id],
            ],
            // Смена единицы: шт -> компл (без наивной числовой дельты!).
            [
                'link_key' => 'req:sensor:floor2',
                'name' => 'Датчик давления',
                'object_ref' => 'этаж 2',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '2',
                'resolved_unit' => 'компл',
                'demand_kind' => 'supply',
                'row_index' => 2,
                'evidence_refs' => ['t2-v2'],
                'document_version_ids' => [$vB->id],
            ],
            // Перестановка строк: row_index 3 -> 5 без изменения содержания!
            [
                'link_key' => 'req:valve:floor2',
                'name' => 'Клапан обратный Ду50',
                'object_ref' => 'этаж 2',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '2',
                'resolved_unit' => 'шт',
                'demand_kind' => 'supply',
                'row_index' => 5,
                'evidence_refs' => ['t3-v2'],
                'document_version_ids' => [$vB->id],
            ],
            // Разделение позиции «Насос Д-200» (10 шт) -> 6 шт + 4 шт (сумма сходится!).
            [
                'link_key' => 'req:pump-main:floor1',
                'name' => 'Насос Д-200 основной',
                'object_ref' => 'этаж 1',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '6',
                'resolved_unit' => 'шт',
                'demand_kind' => 'supply',
                'row_index' => 3,
                'evidence_refs' => ['t4a'],
                'document_version_ids' => [$vB->id],
            ],
            [
                'link_key' => 'req:pump-reserve:floor1',
                'name' => 'Насос Д-200 резервный',
                'object_ref' => 'этаж 1',
                'effective_actor' => 'contractor',
                'resolved_quantity' => '4',
                'resolved_unit' => 'шт',
                'demand_kind' => 'supply',
                'row_index' => 4,
                'evidence_refs' => ['t4b'],
                'document_version_ids' => [$vB->id],
            ],
        ],
    );

    $service = app(PackageDiffService::class);
    $diff12 = $service->diffRevisions($procurement, $rev1, $rev2, $analyst);

    $itemsByKey = [];
    foreach ($diff12->itemChanges as $ic) {
        $itemsByKey[$ic->itemKey] = $ic;
    }

    expect($diff12->itemChanges)->toHaveCount(4)
        ->and($itemsByKey['req:cabinet:floor2']->kind)->toBe(PackageItemChangeKind::ActorChanged)
        ->and($itemsByKey['req:cabinet:floor2']->oldActor)->toBe('customer')
        ->and($itemsByKey['req:cabinet:floor2']->newActor)->toBe('contractor')
        ->and($itemsByKey['req:cabinet:floor2']->filterImpact)->toContain('actor', 'supply_total')
        ->and($itemsByKey['req:cabinet:floor2']->previousDecisionStatus)->toBe('linked')
        ->and($itemsByKey['req:sensor:floor2']->kind)->toBe(PackageItemChangeKind::UnitChanged)
        ->and($itemsByKey['req:sensor:floor2']->oldUnit)->toBe('шт')
        ->and($itemsByKey['req:sensor:floor2']->newUnit)->toBe('компл')
        ->and($itemsByKey['req:sensor:floor2']->quantityDelta)->toBeNull()
        ->and($itemsByKey['req:valve:floor2']->kind)->toBe(PackageItemChangeKind::Reordered)
        ->and($itemsByKey['req:valve:floor2']->filterImpact)->toBe([])
        ->and($itemsByKey['req:pump:floor1']->kind)->toBe(PackageItemChangeKind::Split)
        ->and($itemsByKey['req:pump:floor1']->quantityDelta)->toBe('0')
        ->and($itemsByKey['req:pump:floor1']->splitTargetRefs)->toBe(['t4a', 't4b']);

    // Проверка возврата A -> B -> A при сравнении rev1 (t1, A) и rev3 (t3, A).
    $diffRoundTrip = $service->diffRevisions($procurement, $rev1, $rev3, $analyst);
    expect($diffRoundTrip->hasRoundTripRevert)->toBeTrue()
        ->and($diffRoundTrip->hasByteChanges)->toBeFalse()
        ->and($diffRoundTrip->documentChanges)->toHaveCount(1)
        ->and($diffRoundTrip->documentChanges[0]->kind)->toBe(PackageDocumentChangeKind::RevertedRoundTrip)
        ->and($diffRoundTrip->documentChanges[0]->hadIntermediateRoundTrip)->toBeTrue();

    // Проверка новой версии без нового номера редакции извещения (diffTimestamps с тем же revision_number).
    $diffNoNewRev = $service->diffTimestamps(
        procurementId: $procurement->id,
        oldAsOf: $t1->toDateTimeImmutable(),
        newAsOf: $t2->toDateTimeImmutable(),
        actor: $analyst,
        oldRevisionNumber: 1,
        newRevisionNumber: 1,
    );
    expect($diffNoNewRev->hasNewVersionWithoutRevision)->toBeTrue()
        ->and($diffNoNewRev->documentChanges)->toHaveCount(1)
        ->and($diffNoNewRev->documentChanges[0]->kind)->toBe(PackageDocumentChangeKind::NewVersionWithoutRevision);

    // Проверка новой редакции без изменения байтов + корректировка разметки оператором (S05 контроль).
    $analysis = Analysis::factory()->create([
        'document_version_id' => $vA->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
    ]);
    Correction::factory()->create([
        'analysis_id' => $analysis->id,
        'field_path' => 'claims[0].actor',
        'reason' => CorrectionReason::WrongValue,
        'content' => 'Уточнена сторона поставки оператором без изменения файла',
        'applied_at' => $t3->addMinutes(30),
    ]);

    $diffNoBytes = $service->diffRevisions($procurement, $rev3, $rev4, $analyst);
    expect($diffNoBytes->hasByteChanges)->toBeFalse()
        ->and($diffNoBytes->documentChanges)->toBe([])
        ->and($diffNoBytes->itemChanges)->toBe([])
        ->and($diffNoBytes->operatorCorrections)->not->toBe([])
        ->and($diffNoBytes->operatorCorrections[0]->kind)->toBe(PackageItemChangeKind::OperatorCorrection)
        ->and($diffNoBytes->operatorCorrections[0]->isCustomerChange)->toBeFalse()
        ->and($diffNoBytes->cardChanges)->toHaveCount(1);
});

test('AC-1 S05: пропущенная страница в новом синтезе даёт unresolved вместо ложного удаления позиции', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create();
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Спецификация.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $v1 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'spec-1')]);
    $v2 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'spec-2')]);

    $t1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(4);
    $t2 = $t1->addHour();

    diffRecordMembershipEvent($procurement->id, $doc->id, $v1->id, MembershipEventKind::Added, $t1, hash('sha256', 'spec-1'), '1');
    diffRecordMembershipEvent($procurement->id, $doc->id, $v2->id, MembershipEventKind::HashChanged, $t2, hash('sha256', 'spec-2'), '2');

    diffRecordSynthesis(
        procurement: $procurement,
        document: $doc,
        version: $v1,
        observedAt: $t1,
        coverage: ['pages_total' => 5, 'pages_covered' => 5],
        sections: [[
            'role' => 'tech_spec',
            'fragment_span' => ['from' => 'p1', 'to' => 'p5'],
            'schema' => 'tech-spec/1',
            'status' => 'accepted',
            'null_reason' => null,
            'payload' => [
                'active_claims' => [[
                    'id' => 'c1',
                    'item' => 'Частотный преобразователь 15 кВт',
                    'quantity' => 2,
                    'unit' => 'шт',
                    'actor' => 'contractor',
                ]],
            ],
        ]],
    );

    diffRecordSynthesis(
        procurement: $procurement,
        document: $doc,
        version: $v2,
        observedAt: $t2,
        coverage: ['pages_total' => 5, 'pages_covered' => 3],
        sections: [[
            'role' => 'tech_spec',
            'fragment_span' => ['from' => 'p1', 'to' => 'p3'],
            'schema' => 'tech-spec/1',
            'status' => 'partial',
            'null_reason' => null,
            'payload' => ['active_claims' => []],
        ]],
    );

    $diff = app(PackageDiffService::class)->diffTimestamps(
        procurementId: $procurement->id,
        oldAsOf: $t1->toDateTimeImmutable(),
        newAsOf: $t2->toDateTimeImmutable(),
        actor: $analyst,
        oldRevisionNumber: 1,
        newRevisionNumber: 2,
    );

    expect($diff->itemChanges)->toHaveCount(1)
        ->and($diff->itemChanges[0]->kind)->toBe(PackageItemChangeKind::Unresolved)
        ->and($diff->itemChanges[0]->reviewReason)->toBe('missing_pages');
});

test('AC-2 негатив AzGuard: пользователь только с ProcurementPermission::View видит diff карточки, но 0 скрытых заголовков документов, 0 позиций и 0 сметных сумм', function (): void {
    $procurement = Procurement::factory()->create(['published_at' => now()->subDays(5)]);
    $t1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(5);
    $t2 = $t1->addHour();

    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Открытое старое название', 'currency' => 'RUB'],
        'detected_at' => $t1,
    ]);
    $rev2 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Открытое новое название', 'currency' => 'RUB'],
        'detected_at' => $t2,
    ]);

    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'СЕКРЕТНАЯ_СМЕТА_КОММЕРЧЕСКАЯ.xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $v1 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'sec-1')]);
    $v2 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'sec-2')]);

    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $v1->id,
        'estimate_number' => 'СЕКРЕТ-ЛСР-01',
        'total_amount' => '111111.11',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);
    Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $v2->id,
        'estimate_number' => 'СЕКРЕТ-ЛСР-01',
        'total_amount' => '222222.22',
        'currency' => 'RUB',
        'validation_status' => EstimateValidationStatus::Valid->value,
    ]);

    diffRecordMembershipEvent($procurement->id, $doc->id, $v1->id, MembershipEventKind::Added, $t1, hash('sha256', 'sec-1'), '1');
    diffRecordMembershipEvent($procurement->id, $doc->id, $v2->id, MembershipEventKind::HashChanged, $t2, hash('sha256', 'sec-2'), '2');

    diffSavePackageReview($procurement, $t1, [[
        'link_key' => 'req:secret-pump',
        'name' => 'СЕКРЕТНАЯ_ПОЗИЦИЯ_НАСОС',
        'effective_actor' => 'customer',
        'resolved_quantity' => '5',
        'resolved_unit' => 'шт',
        'document_version_ids' => [$v1->id],
    ]], 'sec-rev1');
    diffSavePackageReview($procurement, $t2, [[
        'link_key' => 'req:secret-pump',
        'name' => 'СЕКРЕТНАЯ_ПОЗИЦИЯ_НАСОС',
        'effective_actor' => 'contractor',
        'resolved_quantity' => '7',
        'resolved_unit' => 'шт',
        'document_version_ids' => [$v2->id],
    ]], 'sec-rev2');

    // 1. Пользователь только с ProcurementPermission::View (без Document / Analysis / Estimate).
    $procurementOnlyUser = User::factory()->create();
    $this->actingAsWithPermissions($procurementOnlyUser, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
    ]);

    $restrictedDiff = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev2, $procurementOnlyUser);
    expect($restrictedDiff->historyStatus)->toBe(PackageHistoryStatus::RestrictedByPermissions)
        ->and($restrictedDiff->cardChanges)->toHaveCount(1)
        ->and($restrictedDiff->documentChanges)->toBe([])
        ->and($restrictedDiff->itemChanges)->toBe([])
        ->and($restrictedDiff->operatorCorrections)->toBe([])
        ->and($restrictedDiff->estimateChanges)->toBe([]);

    $component = Livewire::test(RevisionsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->mountTableAction('comparePrevious', record: $rev2);

    $restrictedHtml = (string) $component->instance()->getMountedAction()?->getModalContent();
    expect($restrictedHtml)
        ->toContain('Открытое старое название')
        ->toContain('Открытое новое название')
        ->not->toContain('СЕКРЕТНАЯ_СМЕТА_КОММЕРЧЕСКАЯ.xlsx')
        ->not->toContain('СЕКРЕТНАЯ_ПОЗИЦИЯ_НАСОС')
        ->not->toContain('111111.11')
        ->not->toContain('222222.22')
        ->not->toContain('СЕКРЕТ-ЛСР-01');

    // 2. Пользователь с EstimatePermission::View, но без DocumentPermission::View и AnalysisPermission::View:
    //    видит изменение сметной суммы, но 0 заголовков документов и 0 извлечённых позиций ТЗ!
    $estimateOnlyUser = User::factory()->create();
    $this->actingAsWithPermissions($estimateOnlyUser, [
        ProcurementPermission::ViewAny,
        ProcurementPermission::View,
        EstimatePermission::ViewAny,
        EstimatePermission::View,
    ]);

    $estDiff = app(PackageDiffService::class)->diffWithPreviousRevision($procurement, $rev2, $estimateOnlyUser);
    expect($estDiff->documentChanges)->toBe([])
        ->and($estDiff->itemChanges)->toBe([])
        ->and($estDiff->estimateChanges)->toHaveCount(1)
        ->and($estDiff->estimateChanges[0]->documentTitle)->toBeNull()
        ->and($estDiff->estimateChanges[0]->deltaAmount)->toBe('111111.11');

    $estHtml = (string) app(PackageDiffPresenter::class)->toHtml($estDiff);
    expect($estHtml)
        ->toContain('222222.22')
        ->not->toContain('СЕКРЕТНАЯ_СМЕТА_КОММЕРЧЕСКАЯ.xlsx')
        ->not->toContain('СЕКРЕТНАЯ_ПОЗИЦИЯ_НАСОС');

    // 3. Аналитик с полными правами видит все 4 слоя в RevisionsRelationManager.
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $fullComponent = Livewire::test(RevisionsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->mountTableAction('comparePrevious', record: $rev2);

    $fullHtml = (string) $fullComponent->instance()->getMountedAction()?->getModalContent();
    expect($fullHtml)
        ->toContain('Открытое новое название')
        ->toContain('СЕКРЕТНАЯ_СМЕТА_КОММЕРЧЕСКАЯ.xlsx')
        ->toContain('СЕКРЕТНАЯ_ПОЗИЦИЯ_НАСОС')
        ->toContain('222222.22');
});

test('AC-1 и AC-2 негатив: HTML/JS-инъекция полностью экранируется через e(), а RevisionsRelationManager не содержит ->form( и write-экшенов', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create(['published_at' => now()->subDays(3)]);
    $t1 = CarbonImmutable::now('UTC')->startOfMonth()->addDays(6);
    $t2 = $t1->addHour();

    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => '<script>alert("old")</script>'],
        'detected_at' => $t1,
    ]);
    $rev2 = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => '<img src=x onerror=alert("new")>'],
        'detected_at' => $t2,
    ]);

    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => '<script>alert("doc-xss")</script>.pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $v1 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'xss-1')]);
    $v2 = DocumentVersion::factory()->for($doc)->create(['content_hash' => hash('sha256', 'xss-2')]);

    diffRecordMembershipEvent($procurement->id, $doc->id, $v1->id, MembershipEventKind::Added, $t1, hash('sha256', 'xss-1'), '1');
    diffRecordMembershipEvent($procurement->id, $doc->id, $v2->id, MembershipEventKind::HashChanged, $t2, hash('sha256', 'xss-2'), '2');

    diffSavePackageReview($procurement, $t1, [[
        'link_key' => 'req:xss-item',
        'name' => '<svg onload=alert("item-xss")>Насос',
        'effective_actor' => 'customer',
        'resolved_quantity' => '1',
        'resolved_unit' => 'шт',
        'document_version_ids' => [$v1->id],
    ]], 'xss-r1');
    diffSavePackageReview($procurement, $t2, [[
        'link_key' => 'req:xss-item',
        'name' => '<svg onload=alert("item-xss")>Насос',
        'effective_actor' => 'contractor',
        'resolved_quantity' => '2',
        'resolved_unit' => 'шт',
        'document_version_ids' => [$v2->id],
    ]], 'xss-r2');

    $component = Livewire::test(RevisionsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->mountTableAction('comparePrevious', record: $rev2);

    $html = (string) $component->instance()->getMountedAction()?->getModalContent();

    expect($html)
        ->not->toContain('<script>')
        ->not->toContain('<img ')
        ->not->toContain('<svg ')
        ->toContain('&lt;script&gt;alert(&quot;doc-xss&quot;)&lt;/script&gt;.pdf')
        ->toContain('&lt;svg onload=alert(&quot;item-xss&quot;)&gt;Насос')
        ->toContain('&lt;img src=x onerror=alert(&quot;new&quot;)&gt;');

    // Жёсткий S14-запрет в RevisionsRelationManager.php (дублирующий контракт ProcurementHistoryTest:105-119).
    $source = file_get_contents(app_path('Filament/Resources/Procurement/Procurements/RelationManagers/RevisionsRelationManager.php'));
    expect($source)
        ->not->toContain('CreateAction')
        ->not->toContain('EditAction')
        ->not->toContain('DeleteAction')
        ->not->toContain('DeleteBulkAction')
        ->not->toContain('->form(');
});

<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Exceptions\Procurement\Document\ManualRestoreSuperseded;
use App\Models\User;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-processing', 'document-storage-and-references');

beforeEach(function (): void {
    StoredDocumentFixtures::reset();
    ExecutionFixtures::authority([StageCode::Download, StageCode::Prepare]);
    $this->domain = DocumentStorageFixtures::domain();
    $this->documentId = DocumentStorageFixtures::document()->id;
    $this->revision = DocumentStorageFixtures::observe(
        new DocumentHead($this->documentId, 1, null),
        DocumentStorageFixtures::upload('%PDF-original', $this->domain),
    );
    DB::table('prc_documents')->where('id', $this->documentId)->update([
        'source_url' => null,
        'source_document_key' => 'fixture:reference',
        'source_key_version' => 1,
        'access_descriptor' => json_encode(['url' => 'https://fixture.example.test/file.pdf', 'expires_at' => null], JSON_THROW_ON_ERROR),
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'acquisition_cycle_seq' => 1,
        'next_revalidation_due_at' => now()->subMinute(),
    ]);
    app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
        ProcessUuid::random(), ContentHash::of('document-acquisition:'.$this->documentId.':1'),
        StageCode::Download, new SubjectKey(SubjectKind::Document, $this->documentId),
        ContentHash::of('semantic'), ContentHash::of('access'), 1, 1, IntentState::Terminal,
    ));
    $this->works = app(DocumentWorkRepository::class);
    $this->manual = app(ManualDocumentAnalysis::class);
    $this->actor = User::factory()->create()->id;
    $this->command = ProcessUuid::random();
    $this->context = new PinnedLlmContext('gemini', 'fixture-account', 'v1beta', 'selected-model', 'route/1', [], []);
});

function markManualRecoverySource(string $blob, bool $evicted): void
{
    DB::table('prc_document_blobs')->where('id', $blob)->update([
        'deletion_generation' => 1,
        'deletion_marked_at' => now()->subSecond(),
        'evicted_at' => $evicted ? now() : null,
    ]);
}

test('повторная проверка и автоматическое восстановление не возвращают очищенную копию', function (bool $evicted): void {
    $id = $this->documentId;
    expect($this->works->dueRevalidationDocumentIds())->toContain($id)
        ->and($this->works->missingPreparationDocumentIds())->toContain($id);
    markManualRecoverySource($this->revision->blob->id->value, $evicted);
    expect($this->works->dueRevalidationDocumentIds())->not->toContain($id)
        ->and($this->works->missingPreparationDocumentIds())->not->toContain($id)
        ->and($this->works->prepare($id))->toBe(0);
    app(ProcessTransaction::class)->run(function () use ($id): void {
        expect($this->works->allocateRevalidationLocked($id, ProcessUuid::random()))->toBeNull()
            ->and($this->works->ensureAnalysisDownloadLocked($id, ProcessUuid::random(), $this->revision->head->generation))->toBeFalse();
    });
    expect(DB::table('prc_operation_intents')->count())->toBe(1);
})->with([false, true]);

test('ожидание хранилища при подготовке не запускает загрузку после очистки', function (): void {
    expect($this->works->prepare($this->documentId))->toBe(1);
    DB::table('prc_process_work')->where('stage', 'prepare')->update([
        'state' => 'deferred', 'reason_code' => 'storage_unavailable', 'due_at' => now(),
    ]);
    expect($this->works->preparationStorageWaits())->toHaveCount(1);
    markManualRecoverySource($this->revision->blob->id->value, true);
    expect($this->works->preparationStorageWaits())->toBeEmpty();
});

test('незавершённое удаление запрещает ручной анализ даже при наличии файла', function (): void {
    markManualRecoverySource($this->revision->blob->id->value, false);
    expect(fn () => $this->manual->request($this->documentId, $this->command, $this->context, $this->actor))
        ->toThrow(InvalidArgumentException::class, 'Очистка исходного файла ещё не завершена.');
    expect(DB::table('prc_process_runs')->count())->toBe(0);
});

test('явная заявка без source_url создаёт одну повторную загрузку и не разрешает анализ изменённой версии', function (): void {
    $id = $this->documentId;
    $blob = $this->revision->blob;
    Storage::disk($blob->disk)->delete($blob->objectKey);
    markManualRecoverySource($blob->id->value, true);
    $this->manual->request($id, $this->command, $this->context, $this->actor);
    $runId = ProcessUuid::derived('analysis-command:'.$this->command->value);
    $run = DB::table('prc_process_runs')->where('id', $runId->value)->sole();
    expect(json_decode($run->configuration_snapshot, true, flags: JSON_THROW_ON_ERROR)['restore_version_id'])->toBe($this->revision->id)
        ->and($this->manual->reconcile())->toBe(0)
        ->and($this->manual->reconcile())->toBe(0)
        ->and($this->works->pendingManualDownloadDocumentIds())->toBe([$id])
        ->and($this->works->pendingDownloadDocumentIds())->toBe([$id]);
    $intent = DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->sole();
    expect($intent->cycle_seq)->toBe(2)
        ->and($intent->id)->toBe(ProcessUuid::derived('analysis-download:'.$runId->value)->value);
    $next = DocumentStorageFixtures::observe($this->revision->head, DocumentStorageFixtures::upload('%PDF-replaced', $this->domain));
    DB::table('prc_operation_intents')->where('id', $intent->id)->update(['state' => 'terminal', 'pending_reason' => null]);
    expect($next->id)->not->toBe($this->revision->id)
        ->and($this->manual->reconcile())->toBe(1)
        ->and(DB::table('prc_process_runs')->where('id', $runId->value)->value('discovery_reason_code'))->toBe('document_version_changed')
        ->and(DB::table('prc_analysis_runs')->count())->toBe(0)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    $this->manual->request($id, $this->command, $this->context, $this->actor);
    expect(DB::table('prc_process_runs')->count())->toBe(1)
        ->and(fn () => $this->manual->request($id, $this->command, $this->context, $this->actor + 1))
        ->toThrow(InvalidArgumentException::class, 'Параметры повторной команды отличаются.');
});

test('отмена ручной заявки до активации запрещает загрузку удалённой копии', function (): void {
    markManualRecoverySource($this->revision->blob->id->value, true);
    $this->manual->request($this->documentId, $this->command, $this->context, $this->actor);
    $this->manual->reconcile();
    expect($this->works->pendingDownloadDocumentIds())->toBe([$this->documentId]);
    DB::table('prc_process_runs')->where('kind', 'manual')->update(['cancel_requested_at' => now()]);
    expect($this->works->pendingDownloadDocumentIds())->toBeEmpty()
        ->and($this->works->activate($this->documentId))->toBe(0)
        ->and(DB::table('prc_process_work')->count())->toBe(0);
});

test('явное восстановление активируется один раз с политикой прежнего источника', function (): void {
    $id = $this->documentId;
    markManualRecoverySource($this->revision->blob->id->value, true);
    $this->manual->request($id, $this->command, $this->context, $this->actor);
    expect($this->manual->reconcile())->toBe(0);
    $pending = DB::table('prc_operation_intents')->where('state', 'pending')
        ->selectRaw("encode(access_policy_hash, 'hex') AS access, encode(semantic_policy_hash, 'hex') AS semantic")->sole();
    expect($pending->access)->toBe(ContentHash::of('access')->hex)
        ->and($pending->semantic)->toBe(ContentHash::of('semantic')->hex)
        ->and($this->works->activate($id))->toBe(1)
        ->and($this->works->activate($id))->toBe(0)
        ->and(DB::table('prc_process_work')->where('stage', 'download')->soleValue('document_id'))->toBe($id);
});

test('обычная заявка без restore_version_id сохраняет восстановление случайно потерянного файла', function (): void {
    $id = $this->documentId;
    $this->manual->request($id, $this->command, $this->context, $this->actor);
    $snapshot = DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('configuration_snapshot');
    expect(json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR))->not->toHaveKey('restore_version_id');
    $blob = $this->revision->blob;
    Storage::disk($blob->disk)->delete($blob->objectKey);
    $this->manual->request($id, $this->command, $this->context, $this->actor);
    expect($this->manual->reconcile())->toBe(0)
        ->and($this->works->pendingManualDownloadDocumentIds())->toBe([$id]);
});

test('отмена после активации отзывает разрешение до записи и после проверки байтов даже при новой заявке', function (bool $alreadyWriting): void {
    $id = $this->documentId;
    $blob = $this->revision->blob;
    markManualRecoverySource($blob->id->value, true);
    $this->manual->request($id, $this->command, $this->context, $this->actor);
    $this->manual->reconcile();
    expect($this->works->activate($id))->toBe(1);
    $work = new ProcessUuid(DB::table('prc_process_work')->where('stage', 'download')->soleValue('id'));
    $authorization = ArtifactRepairRepository::restoreAuthorization($work);
    expect($authorization?->blob)->toEqual($blob);
    $repairs = app(ArtifactRepairRepository::class);
    $durable = DB::table('prc_storage_domains')->where('id', $blob->domainId->value)->value('accounted_durable_bytes');
    $claim = $alreadyWriting ? $repairs->beginLocalRepair($blob, false, $authorization) : null;

    DB::table('prc_process_runs')->where('kind', 'manual')->update(['cancel_requested_at' => now()]);
    $this->manual->request($id, ProcessUuid::random(), $this->context, $this->actor);
    expect(fn () => ArtifactRepairRepository::restoreAuthorization($work))->toThrow(ManualRestoreSuperseded::class);
    if ($alreadyWriting) {
        expect($claim)->not->toBeNull()
            ->and(fn () => $repairs->finishVerifiedRepair($blob, $claim))->toThrow(ManualRestoreSuperseded::class);
    } else {
        expect(fn () => $repairs->beginLocalRepair($blob, false, $authorization))->toThrow(ManualRestoreSuperseded::class);
    }
    $reservation = DB::table('prc_storage_reservations')->where('id', $blob->id->value)->sole();
    expect($reservation->status)->toBe($alreadyWriting ? 'writing' : 'transferred')
        ->and($reservation->repair_restore_work_id)->toBe($alreadyWriting ? $work->value : null)
        ->and(DB::table('prc_document_blobs')->where('id', $blob->id->value)->value('evicted_at'))->not->toBeNull()
        ->and(DB::table('prc_storage_domains')->where('id', $blob->domainId->value)->value('accounted_durable_bytes'))->toBe($durable);
})->with([false, true]);

test('потерянный оригинал после анализа восстанавливается по команде только для прежней версии', function (): void {
    $text = DocumentStorageFixtures::upload('prepared', $this->domain);
    $representationId = app(ProcessTransaction::class)->run(function () use ($text): int {
        app(StorageCapacityRepository::class)->lockDomains([$this->domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $this->revision->head, $text, ContentHash::of('prepare'), RepresentationKind::Text,
            'complete', 'fixture/1', 'text/plain', new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
        );
    });
    $analysis = AiFixtures::pinScreening($representationId);
    $blob = $this->revision->blob;
    Storage::disk($blob->disk)->delete($blob->objectKey);
    $id = $this->documentId;
    app(ProcessTransaction::class)->run(function () use ($id): void {
        expect($this->works->ensureAnalysisDownloadLocked($id, ProcessUuid::random(), $this->revision->head->generation))->toBeFalse();
    });
    $this->manual->request($id, $this->command, $this->context, $this->actor);
    $runId = ProcessUuid::derived('analysis-command:'.$this->command->value);
    $run = DB::table('prc_process_runs')->where('id', $runId->value)->sole();
    expect(json_decode($run->configuration_snapshot, true, flags: JSON_THROW_ON_ERROR))
        ->toMatchArray(['restore_version_id' => $this->revision->id, 'previous_analysis_run_id' => $analysis->id->value])
        ->and($this->manual->reconcile())->toBe(0);
    $intent = DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->sole();
    DocumentStorageFixtures::observe($this->revision->head, DocumentStorageFixtures::upload('%PDF-replaced', $this->domain));
    DB::table('prc_operation_intents')->where('id', $intent->id)->update(['state' => 'terminal', 'pending_reason' => null]);
    expect($this->manual->reconcile())->toBe(1)
        ->and(DB::table('prc_process_runs')->where('id', $runId->value)->value('discovery_reason_code'))->toBe('document_version_changed')
        ->and(DB::table('prc_analysis_runs')->count())->toBe(1)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
});

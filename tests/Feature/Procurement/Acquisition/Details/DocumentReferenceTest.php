<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentReferenceLocks;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Settings\PipelineConcurrencySettings;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;

pest()->group('document-storage-and-references', 'run-state-reduction');

test('detail publication atomically hands references to pending document intent without dispatch', function (): void {
    DetailFixtures::bind();
    Queue::fake();
    $f = DetailFixtures::work();
    $reference = new DocumentReference($f['request']->identity, 'attachment', 'Estimate', new SafeUrl('https://example.org/a?token=first'), new SourceDocumentKey('attachment:1', 1));
    $s = DetailFixtures::snapshot($f['request'], 'documents');
    $s = new ProcurementSnapshot($s->identity, $s->title, $s->sourceStage, [], [], [], [$reference], $s->parts);
    $lease = FinalizeFixtures::running($f['work']);
    app(WorkFinalizer::class)->finish($lease, new StageSucceeded(new DetailResult($s, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable)));
    $document = DB::table('prc_documents')->first();
    expect($document)->not->toBeNull()->and($document->source_url)->toBeNull()
        ->and($document->first_seen_revision_id)->not->toBeNull()->toBe($f['p']->fresh()->current_revision_id)
        ->and($document->access_descriptor_version)->toBe(1)
        ->and(DB::table('prc_procurement_documents')->count())->toBe(1)
        ->and(DB::table('prc_operation_intents')->where('stage', 'download')->value('state'))->toBe('pending')
        ->and(DB::table('prc_operation_intents')->where('stage', 'download')->value('pending_reason'))->toBe('handler_not_activated');
    Queue::assertNothingPushed();
    // URL rotation changes the access descriptor, never the logical identity or pending intent.
    $rotated = new DocumentReference($reference->procurement, 'attachment', 'Estimate', new SafeUrl('https://example.org/a?token=second'), $reference->sourceKey);
    DB::transaction(function () use ($f, $rotated): void {
        $locks = new DocumentReferenceLocks($f['p']->platform_id, $f['p']->id, [$rotated]);
        $locks->lockIdentities();
        $locks->lockSubjects();
        app(DocumentCatalogRepository::class)->upsertReference($f['p'], $rotated, ContentHash::of('access'));
    });
    expect(DB::table('prc_documents')->count())->toBe(1)
        ->and(DB::table('prc_documents')->value('first_seen_revision_id'))->toBe($document->first_seen_revision_id)
        ->and(DB::table('prc_documents')->value('access_descriptor_version'))->toBe(2)
        ->and(DB::table('prc_operation_intents')->where('stage', 'download')->count())->toBe(1)
        ->and(json_decode(DB::table('prc_documents')->value('access_descriptor'), true)['url'])->toBe('https://example.org/a?token=second');
    DB::transaction(function () use ($f, $rotated): void {
        $locks = new DocumentReferenceLocks($f['p']->platform_id, $f['p']->id, [$rotated]);
        $locks->lockIdentities();
        $locks->lockSubjects();
        app(DocumentCatalogRepository::class)->upsertReference($f['p'], $rotated, ContentHash::of('access'));
    });
    expect(DB::table('prc_documents')->value('access_descriptor_version'))->toBe(2)
        ->and(DB::table('prc_documents')->value('head_generation'))->toBe($document->head_generation);
    expect(fn () => DB::transaction(fn () => DB::table('prc_documents')->where('id', $document->id)->update(['access_descriptor_version' => null])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('prc_documents')->where('id', $document->id)->update(['source_key_version' => null])))
        ->toThrow(QueryException::class);
    DB::transaction(fn () => app(DocumentCatalogRepository::class)->reconcile($f['p']->id, []));
    expect(DB::table('prc_procurement_documents')->value('removed_at'))->not->toBeNull()
        ->and(DB::table('prc_documents')->count())->toBe(1)
        ->and(DB::table('prc_events')->where('event_type', 'document_removed')->count())->toBe(1);
});

test('failure after reference persistence rolls back document link and pending intent', function (): void {
    DetailFixtures::bind();
    $f = DetailFixtures::work();
    $reference = new DocumentReference($f['request']->identity, 'attachment', 'Estimate', new SafeUrl('https://example.org/a'), new SourceDocumentKey('attachment:1', 1));
    expect(function () use ($f, $reference): void {
        DB::transaction(function () use ($f, $reference): void {
            $locks = new DocumentReferenceLocks($f['p']->platform_id, $f['p']->id, [$reference]);
            $locks->lockIdentities();
            $locks->lockSubjects();
            app(DocumentCatalogRepository::class)->upsertReference($f['p'], $reference, ContentHash::of('access'));
            throw new RuntimeException('publication fault');
        });
    })->toThrow(RuntimeException::class, 'publication fault');
    expect(DB::table('prc_documents')->count())->toBe(0)->and(DB::table('prc_procurement_documents')->count())->toBe(0)
        ->and(DB::table('prc_operation_intents')->where('stage', 'download')->count())->toBe(0);
});

test('a hundred references wait for analysis and resume as one download per document', function (): void {
    DetailFixtures::bind();
    Queue::fake();
    $settings = app(PipelineConcurrencySettings::class);
    $original = $settings->auto_analysis_enabled;
    try {
        $settings->auto_analysis_enabled = false;
        $settings->save();
        $f = DetailFixtures::work();
        $s = DetailFixtures::snapshot($f['request'], 'documents');
        $references = [];
        foreach (range(1, 100) as $n) {
            $references[] = new DocumentReference($s->identity, "attachment-{$n}", "File {$n}.pdf",
                new SafeUrl("https://example.org/{$n}.pdf"), new SourceDocumentKey("attachment:{$n}", 1));
        }
        $snapshot = new ProcurementSnapshot($s->identity, $s->title, $s->sourceStage, [], [], [], $references, $s->parts);
        app(WorkFinalizer::class)->finish(FinalizeFixtures::running($f['work']),
            new StageSucceeded(new DetailResult($snapshot, new DetailProgress, SnapshotConsistency::BoundedRevalidated, new DateTimeImmutable)));
        Queue::assertNothingPushed();
        $feeder = app(DocumentFeeder::class);
        $analysis = DocumentFeederFixtures::sourceProducer();
        $downloads = DB::table('prc_process_work')->where('stage', 'download');
        expect(DB::table('prc_procurement_documents')->count())->toBe(100)
            ->and(DB::table('prc_documents')->whereNotNull('access_descriptor')->whereNull('current_version_id')->count())->toBe(100)
            ->and(DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->count())->toBe(100)
            ->and($feeder->reconcile())->toBe(0)
            ->and($analysis->reconcile())->toBe(0)
            ->and($downloads->count())->toBe(0);

        $id = (int) DB::table('prc_documents')->max('id');
        $other = (int) DB::table('prc_documents')->min('id');
        $manual = app(ManualDocumentAnalysis::class);
        $context = new PinnedLlmContext('gemini', 'fixture-account', 'v1beta', 'selected-model', 'route/1', [], []);
        $actor = User::factory()->create();
        $manual->request($id, ProcessUuid::random(), $context, $actor->id);
        expect(app(DocumentWorkRepository::class)->activate($other, manualOnly: true))->toBe(0)
            ->and($feeder->reconcile())->toBe(1)
            ->and((int) (clone $downloads)->soleValue('document_id'))->toBe($id)
            ->and($feeder->reconcile())->toBe(0);

        $reads = app(DocumentAccessReadRepository::class);
        $workId = (string) (clone $downloads)->soleValue('id');
        expect($reads->manualDownload($workId, $id))->toBeTrue()
            ->and($reads->manualDownload($workId, $other))->toBeFalse();

        $settings->auto_analysis_enabled = true;
        $settings->save();
        foreach (['system', 'documents', 'documents:stage:download'] as $scope) {
            ExecutionFixtures::setMode($scope, ControlMode::Paused);
            try {
                expect($feeder->reconcile())->toBe(0)
                    ->and($analysis->reconcile())->toBe(0)
                    ->and(app(DocumentWorkRepository::class)->grantInitialDownloads(4))->toBe(0);
            } finally {
                ExecutionFixtures::setMode($scope, ControlMode::Enabled);
            }
        }
        $unavailable = Mockery::mock(AnalysisTargetSelector::class);
        $unavailable->expects('selectForLocalInput')->once()->andThrow(new OperationDenied('llm_all_routes_exhausted'));
        $denied = app()->makeWith(AnalysisFeeder::class, ['selector' => $unavailable]);
        expect($feeder->reconcile())->toBe(0)
            ->and($denied->reconcile())->toBe(0)
            ->and($downloads->count())->toBe(1);
        foreach (['prepare', 'screening', 'extraction', 'publication'] as $stage) {
            $scope = 'documents:stage:'.$stage;
            ExecutionFixtures::ensureWorkScopes(StageCode::from($stage), 'platform:eis');
            ExecutionFixtures::setMode($scope, ControlMode::Paused);
            try {
                expect($analysis->reconcile())->toBe(0)
                    ->and($reads->manualDownload($workId, $id))->toBeFalse()
                    ->and(app(DocumentWorkRepository::class)->grantInitialDownloads(4))->toBe(0);
            } finally {
                ExecutionFixtures::setMode($scope, ControlMode::Enabled);
            }
        }
        // The outstanding manual transfer shares the same four places.
        expect($analysis->reconcile())->toBe(3)
            ->and($analysis->reconcile())->toBe(0)
            ->and($feeder->reconcile())->toBe(0)
            ->and($downloads->count())->toBe(4)
            ->and(DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->count())->toBe(96);

        // Only one new document may enter when one previous demand leaves the queue.
        $released = (clone $downloads)->where('document_id', $other)->soleValue('id');
        ExecutionFixtures::authority([StageCode::Download]);
        ExecutionFixtures::ensureWorkScopes(StageCode::Download, (clone $downloads)->where('id', $released)->soleValue('cohort_key'));
        $cancellation = app(CancelWork::class)->execute(new WorkId(new ProcessUuid($released)), 'fixture cancellation');
        expect($cancellation->status->value)->toBe('applied')
            ->and((clone $downloads)->where('id', $released)->soleValue('state'))->toBe('cancelled');
        expect($analysis->reconcile())->toBe(1)
            ->and($analysis->reconcile())->toBe(0)
            ->and($downloads->count())->toBe(5)
            ->and($downloads->distinct()->count('document_id'))->toBe(5)
            ->and(DB::table('prc_storage_reservations')->count())->toBe(0);
    } finally {
        $settings->auto_analysis_enabled = $original;
        $settings->save();
    }
});

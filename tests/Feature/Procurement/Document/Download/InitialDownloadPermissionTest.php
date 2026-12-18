<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Registry;
use App\Models\User;
use App\Repositories\Procurement\Document\Admission\DetachedDemand;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Settings\PipelineConcurrencySettings;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('document-processing', 'document-storage-and-references');

beforeEach(function (): void {
    DetailFixtures::bind();
});

function initialDownloadReference(string $key): int
{
    $fixture = DetailFixtures::work(Registry::query()->where('code', 'fz44')->first(), value: $key);
    $reference = new DocumentReference($fixture['request']->identity, $key, 'source.pdf',
        new SafeUrl('https://example.test/source.pdf'), new SourceDocumentKey('source:'.$key, 1));

    return DB::transaction(fn () => app(DocumentCatalogRepository::class)
        ->upsertReference($fixture['p'], $reference, ContentHash::of('access'))->reference->value);
}

function requestInitialDownload(int $document): void
{
    $context = new PinnedLlmContext('gemini', 'fixture-account', 'v1beta', 'selected-model', 'route/1', [], []);
    app(ManualDocumentAnalysis::class)->request($document, ProcessUuid::random(), $context, User::factory()->create()->id);
}

test('отмена ручного анализа снимает разрешение и возвращает первую загрузку в планирование', function (bool $automatic): void {
    $id = initialDownloadReference('manual-revoked');
    requestInitialDownload($id);
    $settings = app(PipelineConcurrencySettings::class);
    $original = $settings->auto_analysis_enabled;
    try {
        $settings->auto_analysis_enabled = $automatic;
        $settings->save();
        $feeder = app(DocumentFeeder::class);
        expect($feeder->reconcile())->toBe(1);
        $work = DB::table('prc_process_work')->where('stage', 'download')->sole();
        ExecutionFixtures::authority([StageCode::Download]);
        ExecutionFixtures::ensureWorkScopes(StageCode::Download, $work->cohort_key);
        $reads = app(DocumentAccessReadRepository::class);
        expect($reads->permitsDownload($work->id, $id, $automatic))->toBeTrue();
        DB::table('prc_process_runs')->where('trigger_key', 'like', "document-analysis:$id:%")->update(['cancel_requested_at' => now()]);
        expect($reads->permitsDownload($work->id, $id, $automatic))->toBeFalse()
            ->and($feeder->reconcile())->toBe(1)
            ->and($feeder->reconcile())->toBe(0)
            ->and(DB::table('prc_process_work')->where('id', $work->id)->soleValue('state'))->toBe('cancelled')
            ->and(DB::table('prc_operation_intents')->where('id', $work->intent_id)->soleValue('state'))->toBe('terminal')
            ->and(DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->count())->toBe(1)
            ->and(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe($automatic ? 1 : 0);
    } finally {
        $settings->auto_analysis_enabled = $original;
        $settings->save();
    }
})->with([true, false]);

test('снятая с карточки ссылка закрывает первичную выдачу и отправку после активации', function (bool $manual): void {
    $id = initialDownloadReference('detached');
    if ($manual) {
        requestInitialDownload($id);
    }
    $producer = $manual ? app(DocumentFeeder::class) : DocumentFeederFixtures::sourceProducer();
    $link = DB::table('prc_procurement_documents')->where('document_id', $id);
    $link->update(['removed_at' => now()]);
    expect($producer->reconcile())->toBe(0);
    $link->update(['removed_at' => null]);
    expect($producer->reconcile())->toBe(1);
    $work = DB::table('prc_process_work')->where('stage', 'download')->soleValue('id');
    $reads = app(DocumentAccessReadRepository::class);
    expect($reads->permitsDownload($work, $id, true))->toBeTrue();
    $link->update(['removed_at' => now()]);
    expect($reads->permitsDownload($work, $id, true))->toBeFalse();
})->with([true, false]);

test('четыре заблокированные работы освобождают места для новых первичных загрузок', function (string $stage): void {
    $works = app(DocumentWorkRepository::class);
    $documents = array_map(fn (int $i) => initialDownloadReference("source-$i"), range(1, 4));
    expect($works->grantInitialDownloads(4))->toBe(4);
    $waiting = initialDownloadReference('waiting');
    $intent = DB::table('prc_operation_intents')->where('stage', 'download')->where('subject_id', (string) $waiting);
    expect($intent->soleValue('state'))->toBe('pending');

    if ($stage === 'screening') {
        DB::table('prc_process_work')->where('stage', 'download')->whereIn('document_id', $documents)->update(['state' => 'succeeded']);
        DB::table('prc_operation_intents')->where('stage', 'download')->whereIn('subject_id', array_map('strval', $documents))
            ->update(['state' => 'terminal']);
        foreach ($documents as $document) {
            $version = DocumentVersion::factory()->create(['document_id' => $document]);
            DB::table('prc_documents')->where('id', $document)->increment('head_generation', 1, ['status' => 'prepared']);
            $representation = DocumentRepresentation::factory()->create(['document_version_id' => $version->id]);
            $analysis = AiFixtures::pinScreening($representation->id);
            DB::transaction(fn () => LedgerFixtures::storeWork(new ScreeningInput(
                $version->id, $analysis->representationHash, $analysis->recipe->hash,
            )));
        }
    }

    expect($works->hasInitialDemandCapacity(4))->toBeFalse()
        ->and($works->grantInitialDownloads(4))->toBe(0);
    $batch = DB::table('prc_process_work')->where('stage', $stage)->where('state', 'ready');
    expect($batch->update(['state' => 'blocked', 'reason_code' => 'document_quality']))->toBe(4);

    if ($stage === 'screening') {
        // Заблокированные документы по-прежнему входят в лимит подготовленных документов.
        config(['documents.backpressure.max_prepared' => 4]);
        expect($works->hasInitialDemandCapacity(4))->toBeFalse()
            ->and($works->grantInitialDownloads(4))->toBe(0);
        config(['documents.backpressure.max_prepared' => 5]);
    }

    expect($works->hasInitialDemandCapacity(1))->toBeTrue()
        ->and($works->grantInitialDownloads(4))->toBe(1)
        ->and($intent->soleValue('state'))->toBe('active')
        ->and(DB::table('prc_process_work')->where('intent_id', $intent->soleValue('id'))->soleValue('state'))->toBe('ready')
        ->and(DB::table('prc_process_work')->where('stage', $stage)->where('state', 'blocked')->count())->toBe(4);
})->with(['download', 'screening']);

test('проверка первичного спроса не активирует загрузки, выдача пропускает утраченную ссылку', function (): void {
    $available = initialDownloadReference('available-source');
    $lost = initialDownloadReference('lost-source');
    DB::table('prc_procurement_documents')->where('document_id', $lost)->update(['removed_at' => now()]);
    $works = app(DocumentWorkRepository::class);
    $downloads = DB::table('prc_process_work')->where('stage', 'download');
    expect($works->hasInitialDemandCapacity(2))->toBeTrue()
        ->and($downloads->count())->toBe(0)
        ->and($works->grantInitialDownloads(2))->toBe(1)
        ->and($downloads->soleValue('document_id'))->toBe($available)
        ->and($works->grantInitialDownloads(2))->toBe(0);
});

test('закрытие снятого спроса повторно проверяет ссылку под блокировкой и допускает её возвращение', function (): void {
    $fixture = DetailFixtures::work(Registry::query()->where('code', 'fz44')->first(), value: 'retire-demand');
    $reference = new DocumentReference($fixture['request']->identity, 'detached', 'source.pdf',
        new SafeUrl('https://example.test/source.pdf'), new SourceDocumentKey('source:detached', 1));
    $observe = fn () => DB::transaction(fn () => app(DocumentCatalogRepository::class)
        ->upsertReference($fixture['p'], $reference, ContentHash::of('access')));
    $first = $observe();
    $document = $first->reference->value;
    $link = DB::table('prc_procurement_documents')->where('document_id', $document);
    $link->update(['removed_at' => now()]);
    $pass = app(DetachedDemand::class);
    $preview = $pass->preview();
    expect($preview)->toHaveCount(1);
    $generation = $preview[0]->int('head_generation');
    $observe();
    expect($pass->retire($document, $generation, $first->intent))->toBeNull();
    $link->update(['removed_at' => now()]);
    expect($pass->retire($document, $generation, $first->intent))->toBe('lost_reference')
        ->and($pass->retire($document, $generation, $first->intent))->toBeNull();
    $second = $observe();
    expect($second->intent)->not->toEqual($first->intent)
        ->and($second->disposition->value)->toBe('pending')
        ->and(DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->count())->toBe(1);
});

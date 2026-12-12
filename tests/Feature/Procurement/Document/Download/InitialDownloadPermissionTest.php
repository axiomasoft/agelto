<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Platform\Registry;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Settings\PipelineConcurrencySettings;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentFeederFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;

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

test('заблокированная загрузка сохраняет место до возобновления', function (): void {
    initialDownloadReference('blocked');
    expect(DocumentFeederFixtures::sourceProducer()->reconcile())->toBe(1);
    DB::table('prc_process_work')->where('stage', 'download')->update(['state' => 'blocked', 'reason_code' => 'document_quality']);
    initialDownloadReference('waiting');
    $works = app(DocumentWorkRepository::class);
    expect($works->hasInitialDemandCapacity(1))->toBeFalse()
        ->and($works->hasInitialDemandCapacity(2))->toBeTrue();
});

<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

test('CLI требует явную закупку, оператора и допустимый режим публикации', function (): void {
    config(['intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true]);
    $flags = ['--publish' => true, '--procurement-id' => '1', '--actor-id' => (string) User::factory()->create()->id];
    foreach (['--procurement-id', '--actor-id'] as $key) {
        expect(Artisan::call('intel:replay:from-ir', array_diff_key($flags, [$key => true])))->toBe(2);
    }
    foreach ([['--scope' => 'schedule'], ['--builder-version' => 'legacy'], ['--kind-hint' => 'estimate'], ['--actor-id' => str_repeat('9', 30)]] as $invalid) {
        expect(Artisan::call('intel:replay:from-ir', $invalid + $flags))->toBe(2);
    }
    expect(Artisan::call('intel:replay:from-ir', $flags))->toBe(1);
    Http::assertNothingSent();
});

test('CLI не подменяет отсутствующий скрининг, не переносит квитанцию и не выдает отозванный источник', function (): void {
    DocumentStorageFixtures::reset();
    ExecutionFixtures::truncateLedger();
    DB::connection()->setTransactionManager(app('db.transactions'));
    config(['intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true, 'intel.ir.storage' => 'inline_zstd']);
    $actor = User::factory()->create();
    $actor->assignRole(OperatorRole::class);
    $document = DocumentStorageFixtures::document();
    $text = "Техническое задание\nРазмер ограждения 2 метра.";
    $hash = hash('sha256', $text);
    $version = DocumentStorageFixtures::observe(new DocumentHead($document->id, 1, null), DocumentStorageFixtures::upload($text, DocumentStorageFixtures::domain()));
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, 'txt');
    expect(app(DocumentIrProof::class)->publish($version->id, $hash, $hash, $ir))->toBeTrue();
    Storage::fake('local');
    $call = static function () use ($actor, $document): array {
        $status = Artisan::call('intel:replay:from-ir', ['--publish' => true, '--procurement-id' => (string) $document->procurement_id,
            '--actor-id' => (string) $actor->id, '--json' => true]);
        $output = trim(Artisan::output());
        expect($status)->toBe(1)->and($output)->not->toContain('ограждения', 'sha256');

        return json_decode($output, true, flags: JSON_THROW_ON_ERROR)['by_scope'];
    };
    expect($call())->toBe(['tech_spec' => ['not_admitted' => 1]]);
    $receipt = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version->id)
        ->where('namespace', DocumentIrProof::KEY);
    $original = $receipt->soleValue('payload');
    $receipt->update(['payload->version' => $version->id + 1]);
    expect($call())->toBe(['all' => ['source_unavailable' => 1]]);
    $receipt->update(['payload' => $original]);
    app(IntelTakedownRepository::class)->recordTakedown($document->procurement_id, now()->startOfMonth()->toDateString());
    expect($call())->toBe(['all' => ['source_unavailable' => 1]])
        ->and(DB::table('prc_analysis_runs')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Http::assertNothingSent();
});

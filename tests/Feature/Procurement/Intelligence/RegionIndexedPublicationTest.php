<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Resources\Procurement\Documents\Pages\ViewDocument;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Regions\RegionCheckpoint;
use App\Repositories\Procurement\Intelligence\Regions\RegionEstimateBatch;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ToolContext;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

require_once __DIR__.'/../../../Support/ProcessCore/AnalysisStageFixtures.php';

test('повтор БИМ сохраняет работы, привязанные ресурсы и только один итог после удаления файлов', function (bool $panel): void {
    config(['intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true]);
    IntelPublicationRepository::clearPreparedCache();
    Storage::fake('local');
    $body = gzdecode(file_get_contents(resource_path('corpus/estimates/sources/EST-XLSX-LSR-005.xlsx.gz')));
    $file = tempnam(sys_get_temp_dir(), 'bim');
    try {
        file_put_contents($file, $body);
        $grid = app(TextGridRenderer::class)->render($file, 'xlsx', execution: ToolContext::make(), allowRust: false);
        expect($grid)->toBeArray();
    } finally {
        unlink($file);
    }
    $ctx = bootstrapTechSpecRun($grid['text'], RepresentationKind::TextGrid, false, gridRows: $grid['rows'], source: $body,
        meta: ['position_manifest' => PositionManifestBuilder::preparedGrid($grid['text'])]);
    $run = $ctx['run'];
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, $grid['text'], 'xlsx', meta: $grid);
    expect(app(DocumentIrProof::class)->publish($run->documentVersionId, hash('sha256', $body), $run->representationHash->hex, $ir))->toBeTrue();
    unset($ir, $grid, $body);
    $server = new WireFixture;
    try {
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);
        commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput([
            'document_type' => 'estimate', 'is_estimate_candidate' => true, 'estimate_cardinality' => 'single', 'estimate_subtype' => 'lsr_bim',
            'summary' => 'Базисно-индексная смета', 'classification_note' => 'Одна смета с ресурсами',
        ]));
    } finally {
        $server->stop();
    }
    $screening = ExecutionFixtures::work($ctx['screeningWork']);
    expect([$screening->state, $screening->reason_code])->toBe([WorkState::Succeeded->value, null]);
    expect(DB::table('prc_region_runs')->pluck('analysis_run_id')->all())->toBe([$run->id->value]);
    Storage::fake('local');
    IntelPublicationRepository::clearPreparedCache();
    expect(Storage::disk('local')->allFiles())->toBe([]);
    expect(app(RegionEstimateBatch::class)->documents($run, $ctx['procurement']->id, null))->toHaveCount(1);
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $requests = DB::table('llm_provider_requests')->count();
    $replay = static function (string $expected, int $exit = 0) use ($operator, $ctx, $requests): void {
        $status = Artisan::call('intel:replay:from-ir', ['--publish' => true, '--scope' => 'estimates', '--json' => true,
            '--procurement-id' => (string) $ctx['procurement']->id, '--actor-id' => (string) $operator->id]);
        $report = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
        expect($report['by_scope'])->toBe(['estimates' => [$expected => 1]])->and($status)->toBe($exit)
            ->and(DB::table('llm_provider_requests')->count())->toBe($requests)
            ->and(DB::table('prc_process_work')->where('stage', 'download')->count())->toBe(0);
    };
    if ($panel) {
        $this->actingAs($operator);
        $view = Livewire::test(ViewDocument::class, ['record' => $ctx['document']->id]);
        $view->assertActionVisible('resumeRegion')
            ->callAction('resumeRegion', ['run' => $run->id->value])
            ->assertHasNoActionErrors()->assertNotified('Публикация подтверждена');
        Livewire::test(ViewDocument::class, ['record' => $ctx['document']->id])->assertActionHidden('resumeRegion');
    } else {
        $replay('published');
    }
    $replay('verified');
    $gold = json_decode(file_get_contents(resource_path('corpus/mixed_packages/EST-XLSX-LSR-005.json')), true, flags: JSON_THROW_ON_ERROR);
    $cells = json_decode(file_get_contents(resource_path('corpus/common/gold/EST-XLSX-LSR-005.json')), true, flags: JSON_THROW_ON_ERROR)['parts'][0]['rows'];
    $region = $gold['regions'][0];
    $header = DB::table('prc_estimates')->where('analysis_run_id', $run->id->value)->sole();
    $total = DB::table('prc_estimate_totals')->where('estimate_id', $header->id)->sole();
    expect($header->calc_method)->toBe('base_index')
        ->and(bccomp($header->total_amount, (string) $gold['total'], 2))->toBe(0)
        ->and(bccomp($total->amount, (string) $gold['total'], 2))->toBe(0)
        ->and(json_decode($total->analysis_provenance, true, flags: JSON_THROW_ON_ERROR)['source_address'])->toBe($region['total_address']);
    $owners = [];
    foreach (['rows' => 'prc_estimate_items', 'resources' => 'prc_estimate_resources'] as $kind => $table) {
        $resource = $kind === 'resources';
        $facts = DB::table($table)->orderBy('id')->get();
        expect($facts)->toHaveCount(count($region[$kind]));
        foreach ($facts as $index => $fact) {
            $source = json_decode($fact->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
            $expected = $region[$kind][$index];
            $row = $cells[(int) explode('!A', $expected['address'])[1]];
            expect($source['source_address'])->toBe($expected['address'])
                ->and($fact->name)->toBe($expected['name'])->and($fact->code)->toBe($row[1])->and($fact->unit)->toBe($expected['unit'])
                ->and($resource ? $source['source_position_number'] : $fact->source_position_number)->toBe(rtrim($row[0], '.'))
                ->and($resource ? $fact->price_curr : $fact->unit_price_curr)->toBeNull()
                ->and(bccomp($fact->quantity, (string) $expected['quantity'], 7))->toBe(0)
                ->and(bccomp($resource ? $fact->price_base : $fact->unit_price_base, (string) $expected['base_price'], 6))->toBe(0)
                ->and(bccomp($fact->index_value, (string) $expected['index'], 6))->toBe(0)
                ->and(bccomp($resource ? $source['total_price_base'] : $fact->total_price_base, (string) $expected['base_amount'], 2))->toBe(0)
                ->and(bccomp($resource ? $source['total_price_curr'] : $fact->total_price_curr, (string) $expected['amount'], 2))->toBe(0);
            if ($resource) {
                expect($owners[$fact->item_id])->toBe($expected['owner'])->and($source['owner_address'])->toBe($expected['owner']);
            } else {
                $owners[$fact->id] = $expected['address'];
            }
        }
    }
    $checkpoint = array_values(RegionCheckpoint::verified($run->id->value))[0];
    expect($checkpoint['sources'])->toBe(['sheet:1!A4:L4', 'sheet:1!A5:L5', 'sheet:1!A6:L6', 'sheet:1!A7:L7', 'sheet:1!A8:L8', 'sheet:1!L9']);
    expect($checkpoint['kinds'])->toBe(['estimate_item', 'estimate_resource', 'estimate_total']);
    $amount = DB::table('prc_estimate_totals')->where('id', $total->id);
    expect($amount->update(['amount' => '1.00']))->toBe(1);
    $replay('checkpoint_mismatch', 1);
    expect($amount->update(['amount' => $total->amount]))->toBe(1);
    $replay('verified');
    $url = route('filament.admin.procurement.documents.regions', ['document' => $ctx['document']->id]);
    $search = $url.'?scope=package&fact_kind=estimate_resource';
    $this->actingAs($operator)->getJson($search)->assertOk()->assertJsonCount(1, 'documents');
    DB::beginTransaction();
    try {
        DB::table('prc_estimate_totals')->where('id', $total->id)->delete();
        expect(RegionCheckpoint::verified($run->id->value))->toBe([]);
    } finally {
        DB::rollBack();
    }
    expect(RegionCheckpoint::verified($run->id->value))->toHaveCount(1);
    expect(DB::table('prc_estimate_resources')->where('name', 'Каток')->delete())->toBe(1);
    expect(RegionCheckpoint::verified($run->id->value))->toBe([]);
    $replay('checkpoint_mismatch', 1);
    expect(DB::table('prc_estimate_resources')->count())->toBe(2);
    $this->getJson($url)->assertOk()->assertJsonPath('regions.0.status', 'unverified')
        ->assertJsonPath('regions.0.current', false)->assertJsonCount(0, 'regions.0.sources');
    $this->getJson($search)->assertOk()->assertJsonCount(0, 'documents');
})->with(['консоль' => false, 'карточка' => true]);

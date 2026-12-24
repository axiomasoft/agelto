<?php

declare(strict_types=1);

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\PublicationRepository;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Repositories\Procurement\Intelligence\Membership\PackageMembershipRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionCheckpoint;
use App\Repositories\Procurement\Intelligence\Regions\RegionEstimateBatch;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

require_once __DIR__.'/../../../Support/ProcessCore/AnalysisStageFixtures.php';

function regionProposal(bool $pdf): string
{
    return json_encode([
        'schema' => 'tech-spec-proposal/2',
        'claims' => $pdf ? [
            ['id' => 'c1', 'value_kind' => 'numeric_range', 'item' => 'n1', 'parameter' => 'высота ограждения',
                'operator' => 'gte', 'value' => '3', 'unit_raw' => 'м', 'provenance_tier' => 'text', 'null_reason' => null,
                'evidence' => [['fragment_id' => 'b2-1', 'quote' => 'Высота ограждения не менее 3 м.']]],
        ] : [
            ['id' => 'c1', 'value_kind' => 'quantity', 'item' => 'n1',
                'name' => 'Монтаж ограждения', 'role' => 'required', 'actor' => 'unknown',
                'provenance_tier' => 'text', 'null_reason' => null, 'quantity' => '5', 'unit_raw' => 'м',
                'evidence' => [['fragment_id' => 'b3-1', 'quote' => "Монтаж ограждения\tм\t5"]]],
            ['id' => 'c2', 'value_kind' => 'numeric_range', 'item' => 'n1', 'parameter' => 'высота ограждения',
                'operator' => 'gte', 'value' => '2', 'unit_raw' => 'м', 'provenance_tier' => 'text', 'null_reason' => null,
                'evidence' => [['fragment_id' => 'b4-1', 'quote' => 'высота ограждения не менее 2 м.']]],
        ],
        'tags' => [], 'review' => [], 'issues' => [],
    ], JSON_THROW_ON_ERROR);
}

// scripts/ops/regions-dump переносит только слепки двух синтетических файлов из отдельной БД после pg_restore.
function restoreMixedRegionIr(string $sha, string $digest): void
{
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/regions-restored.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($fixture['database'])->toBe('intel_universal_restored')
        ->and($fixture['source_absent'])->toBeTrue()->and($fixture['rows'])->toHaveCount(2);
    $row = array_column($fixture['rows'], null, 'content_sha256')[$sha];
    expect($row['ir_sha256'])->toBe($digest);
    $row['ir_zstd_inline'] = base64_decode($row['compressed'], true);
    unset($row['compressed']);
    $row['first_seen_month'] = $row['last_seen_month'] = '2026-12-01';
    expect(strlen($row['ir_zstd_inline']))->toBe($row['ir_bytes_compressed']);
    expect(DB::connection('intel')->table('intel_document_ir')->where('content_sha256', $sha)->delete())->toBe(1);
    expect(app(DocumentIrStore::class)->get($sha))->toBeNull();
    expect(app(DocumentIrRepository::class)->upsertIdempotent($row))->toBeTrue();
}

test('разделы смешанного документа проходят скрининг, извлечение и публикацию без замены общего указателя', function (string $primary, bool $pdf, bool $restore): void {
    config(['intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true, 'ai.tech_spec_extraction_enabled' => true,
        'ai.contract_draft_extraction_enabled' => true]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    IntelPublicationRepository::clearPreparedCache();
    Storage::fake('local');
    $code = $pdf ? 'MIX-PDF-001' : 'MIX-XLSX-001';
    if ($pdf) {
        require_once base_path('scripts/ops/universal-prepare.php');
        $body = gzdecode(file_get_contents(resource_path('corpus/common/sources/MIX-PDF-001.pdf.gz')));
        [$kind, $text, $meta] = app(BoundedToolProcess::class)
            ->inWorkspace('regional_', static function ($dir) use ($body) {
                file_put_contents($dir.'/file.pdf', $body);
                $details = [];

                return extractCorpusDocument($dir.'/file.pdf', 'pdf', $dir, $details);
            });
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $text);
        $positions = PositionManifestBuilder::pdf($stream, false);
        fclose($stream);
        expect($positions->confidence)->toBe('exact');
        $ctx = bootstrapTechSpecRun($text, $kind, false, source: $body, pages: 2, meta: ['position_manifest' => $positions->fields()]);
        $ir = app(DocumentIrBuilder::class)->build($kind, $text, 'pdf', meta: $meta);
    } else {
        $file = tempnam(sys_get_temp_dir(), 'mix');
        $output = tempnam(sys_get_temp_dir(), 'grid');
        try {
            $body = gzdecode(file_get_contents(resource_path('corpus/common/sources/MIX-XLSX-001.xlsx.gz')));
            file_put_contents($file, $body);
            expect(TextGridRenderer::runSubprocess($file, 'xlsx', 1000, 20000, $output))->toBe(0);
            $grid = json_decode(file_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            unlink($file);
            unlink($output);
        }
        $ctx = bootstrapTechSpecRun($grid['text'], RepresentationKind::TextGrid, false, gridRows: $grid['rows'], source: $body,
            meta: ['position_manifest' => PositionManifestBuilder::preparedGrid($grid['text'])]);
        $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, $grid['text'], 'xlsx', meta: $grid);
    }
    $run = $ctx['run'];
    config(['ai.tech_spec.pilot_procurement_ids' => [$ctx['procurement']->id]]);
    $sha = hash('sha256', $body);
    $digest = hash('sha256', $ir->toCanonicalJson());
    expect(app(DocumentIrProof::class)->publish($run->documentVersionId, $sha, $run->representationHash->hex, $ir))->toBeTrue();
    unset($ir, $body, $grid, $meta, $text, $positions);

    $path = getenv('PATH');
    $server = new WireFixture;
    try {
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);
        commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput([
            'document_type' => $primary, 'is_estimate_candidate' => $primary === 'estimate',
            'estimate_cardinality' => $primary === 'estimate' ? 'multiple' : 'none',
            'estimate_subtype' => $primary === 'estimate' ? 'other' : null, 'complexity_signals' => ['has_multiple_estimates' => $primary === 'estimate'],
            'summary' => 'Две сметы', 'classification_note' => 'Смешанная книга',
        ]));
        $screening = ExecutionFixtures::work($ctx['screeningWork']);
        expect([$screening->state, $screening->reason_code])->toBe([WorkState::Succeeded->value, null]);
        // С этого момента исходник и подготовленные байты недоступны.
        // Восстанавливаем сметную партию из intel уже после фиксации хеша в прогоне.
        expect(count(Storage::disk('local')->allFiles()))->toBeGreaterThanOrEqual(2);
        Storage::fake('local');
        IntelPublicationRepository::clearPreparedCache();
        expect(Storage::disk('local')->allFiles())->toBe([]);
        expect(DB::table('prc_document_version_runtime_states')->where('document_version_id', $run->documentVersionId)
            ->where('namespace', 'region_estimates_v1')->delete())->toBe(1);
        if ($restore) {
            // BoundedToolProcess не запустит ни один конвертер без Python.
            putenv('PATH=/no-converters');
            expect((new ExecutableFinder)->find('python3'))->toBeNull();
            restoreMixedRegionIr($sha, $digest);
        } else {
            expect(app(DocumentIrProof::class)->verifyExisting($run->documentVersionId, $sha, $run->representationHash->hex))->toBeTrue();
        }
        $server->respond('/v1beta/models/'.$ctx['llm']->model.':generateContent', geminiEnvelope(regionProposal($pdf)),
            headers: ['Content-Type' => 'application/json'], method: 'POST');
        $ids = DB::table('prc_region_runs as b')->join('prc_analysis_regions as r', 'b.region_id', 'r.id')
            ->where('b.parent_run_id', $run->id->value)->where('r.analyzer', 'estimate')->orderBy('r.id')->pluck('b.analysis_run_id');
        $gold = json_decode(file_get_contents(resource_path("corpus/mixed_packages/$code.json")), true, flags: JSON_THROW_ON_ERROR);
        expect($ids)->toHaveCount(count($gold['regions']));
        $operator = User::factory()->create();
        $operator->assignRole(OperatorRole::class);
        $replay = static function (string $scope, bool $dry = false, int $exit = 0) use ($ctx, $operator): array {
            $before = DB::table('llm_provider_requests')->count();
            $attempts = DB::table('prc_process_transitions')->count();
            $status = Artisan::call('intel:replay:from-ir', ['--publish' => true, '--actor-id' => (string) $operator->id,
                '--procurement-id' => (string) $ctx['procurement']->id, '--scope' => $scope, '--dry-run' => $dry, '--json' => true]);
            $report = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);
            expect([$status, $report['errors'] === 0 ? [] : $report['by_scope']])->toBe([$exit, $exit === 0 ? [] : $report['by_scope']])
                ->and($report['dry_run'])->toBe($dry)
                ->and(DB::table('llm_provider_requests')->count())->toBe($before)
                ->and(DB::table('prc_process_work')->where('stage', 'download')->count())->toBe(0);
            if ($dry) {
                expect(DB::table('prc_process_transitions')->count())->toBe($attempts);
            }

            return $report;
        };
        if ($restore) {
            ExecutionFixtures::ensureWorkScopes(StageCode::Publication, 'manual');
            ExecutionFixtures::setMode('documents:stage:publication', ControlMode::Paused);
            $paused = $replay('contract_draft', false, 1);
            expect($paused['by_scope']['contract_draft'])->toBe(['paused' => 1])
                ->and(DB::table('prc_contract_terms')->count())->toBe(0);
            ExecutionFixtures::setMode('documents:stage:publication', ControlMode::Enabled);
            $pins = DB::table('prc_analysis_run_states')->whereIn('analysis_run_id', $ids)
                ->where('namespace', 'region_estimates_v1');
            $pinned = (clone $pins)->first()->payload;
            $pins->update(['payload->hash' => hash('sha256', 'damaged')]);
            expect($replay('estimates', false, 1)['by_scope']['estimates'])->toBe(['validation_failed' => $ids->unique()->count()])
                ->and(DB::table('prc_document_version_runtime_states')->where('namespace', 'region_estimates_v1')->count())->toBe(0);
            $pins->update(['payload' => $pinned]);
            $preview = $replay('all', true, 1);
            expect($preview['by_scope']['tech_spec'])->toBe(['inline_candidate_required' => 1])
                ->and($preview['ready'])->toBe($ids->unique()->count() + 1)
                ->and(DB::table('prc_document_version_runtime_states')->where('namespace', 'region_estimates_v1')->count())->toBe(0)
                ->and(DB::table('prc_estimates')->count())->toBe(0);
            $live = $replay('all', false, 1);
            expect(DB::table('prc_document_version_runtime_states')->where('namespace', 'region_estimates_v1')->count())->toBe(1);
            expect($live['by_scope'])->toEqual([
                'tech_spec' => ['inline_candidate_required' => 1],
                'estimates' => ['published' => $ids->unique()->count()],
                'contract_draft' => ['published' => 1],
            ]);
        }
        foreach ($ids->unique() as $uuid) {
            $id = new ProcessUuid($uuid);
            $estimate = app(AnalysisRepository::class)->getRun($id);
            $publication = new WorkId(new ProcessUuid(DB::table('prc_process_work')
                ->where('stage', 'publication')->where('analysis_run_id', $uuid)->sole()->id));
            if ($restore) {
                expect(ExecutionFixtures::work($publication)->state)->toBe(WorkState::Succeeded->value);

                continue;
            }
            $lease = FinalizeFixtures::running($publication);
            $pub = new PublicationInput($id, $estimate->recipe->hash, $estimate->generation);
            $outcome = app(PublicationHandler::class)->execute($pub, app(ExecutionContextFactory::class)->open($lease));
            expect($outcome)->toBeInstanceOf(StageSucceeded::class);
            app(WorkFinalizer::class)->finish($lease, $outcome);
            expect(ExecutionFixtures::work($publication)->state)->toBe(WorkState::Succeeded->value);
            $repository = app(PublicationRepository::class);
            expect(DB::transaction(fn () => $repository->storeResult($pub, $outcome->result)))->toBe([]);
        }
        $headers = DB::table('prc_estimates')->whereIn('analysis_run_id', $ids)->orderBy('id')->get();
        expect($headers)->toHaveCount(count($gold['regions']))->and(bccomp((string) $headers->sum('total_amount'), (string) $gold['total'], 2))->toBe(0);
        foreach ($headers as $i => $header) {
            $items = DB::table('prc_estimate_items')->where('estimate_id', $header->id)->orderBy('row_index')->get();
            expect($items)->toHaveCount(count($gold['regions'][$i]['rows']));
            foreach ($items as $j => $item) {
                $source = json_decode($item->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
                $expected = $gold['regions'][$i]['rows'][$j];
                expect($source['source_address'])->toBe($expected['address'])
                    ->and($item->name)->toBe($expected['name'])->and($item->unit)->toBe($expected['unit'])
                    ->and(bccomp($item->quantity, (string) $expected['quantity'], 7))->toBe(0)
                    ->and(bccomp($item->unit_price_curr, (string) $expected['price'], 6))->toBe(0)
                    ->and(bccomp($item->total_price_curr, (string) $expected['amount'], 2))->toBe(0);
            }
        }
        $children = DB::table('prc_region_runs as b')->join('prc_analysis_regions as r', 'b.region_id', 'r.id')
            ->where('b.parent_run_id', $run->id->value)->where('b.analysis_run_id', '<>', $run->id->value)
            ->whereIn('r.analyzer', ['contract_draft', 'tech_spec'])->pluck('b.analysis_run_id', 'r.analyzer');
        expect($children)->toHaveCount(2);
        foreach (['contract_draft', 'tech_spec'] as $type) {
            $id = new ProcessUuid($children[$type]);
            $child = app(AnalysisRepository::class)->getRun($id);
            $work = fn (string $stage) => new WorkId(new ProcessUuid(DB::table('prc_process_work')
                ->where('stage', $stage)->where('analysis_run_id', $id->value)->sole()->id));
            $extraction = $work('extraction');
            if ($restore && $type === 'contract_draft') {
                expect(ExecutionFixtures::work($extraction)->state)->toBe(WorkState::Succeeded->value)
                    ->and(ExecutionFixtures::work($work('publication'))->state)->toBe(WorkState::Succeeded->value);

                continue;
            }
            $input = new DocumentExtractionInput($id, $child->recipe->hash);
            $lease = FinalizeFixtures::running($extraction);
            $outcome = app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
            if ($type === 'tech_spec') {
                expect($outcome)->toBeInstanceOf(StagePartial::class)
                    ->and($outcome->checkpoint->intelSynthesisId)->not->toBeNull();
                app(WorkFinalizer::class)->finish($lease, $outcome);
                $lease = FinalizeFixtures::rerun($extraction);
                $outcome = app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
            }
            expect($outcome)->toBeInstanceOf(StageSucceeded::class);
            app(WorkFinalizer::class)->finish($lease, $outcome);
            $publication = $work('publication');
            if ($restore) {
                expect($replay('tech_spec', true)['ready'])->toBe(1)
                    ->and($replay('tech_spec')['published'])->toBe(1)
                    ->and(ExecutionFixtures::work($publication)->state)->toBe(WorkState::Succeeded->value);

                continue;
            }
            $lease = FinalizeFixtures::running($publication);
            $pub = new PublicationInput($id, $child->recipe->hash, $child->generation);
            $outcome = app(PublicationHandler::class)->execute($pub, app(ExecutionContextFactory::class)->open($lease));
            expect($outcome)->toBeInstanceOf(StageSucceeded::class);
            app(WorkFinalizer::class)->finish($lease, $outcome);
            expect(ExecutionFixtures::work($publication)->state)->toBe(WorkState::Succeeded->value);
            $repository = app(IntelPublicationRepository::class);
            $repository->preparePublication($outcome->result);
            expect(DB::transaction(fn () => $repository->storeResult($pub, $outcome->result)))->toBe([]);
        }
        foreach (['contracts', 'technical_specs'] as $folder) {
            $gold = json_decode(file_get_contents(resource_path("corpus/$folder/$code.json")), true, flags: JSON_THROW_ON_ERROR);
            $records = DB::table($gold['table'])->whereIn('analysis_run_id', $children->values())->orderBy('ordinal')->get();
            $expected = $gold['regions'][0]['rows'];
            expect($records->pluck('source_address')->all())->toBe(array_column($expected, 'address'))
                ->and($records->pluck('analysis_run_id')->unique()->all())->toBe([$children[$gold['analyzer']]]);
            $facts = $records->map(fn ($row) => json_decode($row->fact, true, flags: JSON_THROW_ON_ERROR));
            if ($pdf) {
                if ($folder === 'contracts') {
                    expect($facts[0]['duration_value'])->toBe($expected[0]['days']);
                } else {
                    expect($facts[0]['parameter'])->toBe($expected[0]['name'])
                        ->and($facts[0]['operator'])->toBe('gte')
                        ->and($facts[0]['value'])->toBe((string) $expected[0]['min'])
                        ->and($facts[0]['unit_raw'])->toBe($expected[0]['unit']);
                }
            } elseif ($folder === 'contracts') {
                expect($facts[0]['duration_value'])->toBe($expected[0]['days'])
                    ->and($facts[0]['calendar_kind'])->toBe('calendar_days')
                    ->and($facts[1]['category'])->toBe('liability')
                    ->and($facts[1]['payment_amount'])->toBe((string) $expected[1]['amount']);
            } else {
                expect($facts[0]['name'])->toBe($expected[0]['name'])
                    ->and($facts[0]['quantity'])->toBe((string) $expected[0]['quantity'])
                    ->and($facts[0]['unit_raw'])->toBe($expected[0]['unit'])
                    ->and($facts[1]['parameter'])->toBe($expected[1]['name'])
                    ->and($facts[1]['operator'])->toBe('gte')
                    ->and($facts[1]['value'])->toBe((string) $expected[1]['min'])
                    ->and($facts[1]['unit_raw'])->toBe($expected[1]['unit']);
            }
        }
        expect(DB::table('prc_document_versions')->where('id', $run->documentVersionId)->value('current_analysis_run_id'))->toBe($run->id->value)
            ->and(DB::table('prc_document_versions')->where('id', $run->documentVersionId)->value('published_analysis_run_id'))->toBe($primary === 'estimate' ? $run->id->value : null);
        $calls = DB::table('prc_process_transitions')->count();
        expect($replay('all')['verified'])->toBe($ids->unique()->count() + 2)
            ->and(DB::table('prc_process_transitions')->count())->toBe($calls);
        $url = route('filament.admin.procurement.documents.regions', ['document' => $ctx['document']->id]);
        $report = $this->actingAs($operator)->getJson($url)->assertOk()->assertJsonCount(4, 'regions')
            ->assertJsonPath('coverage', 'checked')->assertDontSee('Монтаж')->json();
        expect(array_column($report['regions'], 'current'))->toBe($pdf ? [false, true, true, true] : [true, true, true, true])
            ->and(array_column($report['regions'], 'sources'))->toBe($pdf ? [
                [], ['page:1/block:3'], ['page:1/block:5'], ['page:1/block:8', 'page:2/block:2'],
            ] : [
                ['sheet:1!B3:D3', 'sheet:1!A4'], ['sheet:2!A3:F3'], ['sheet:2!A7:F7'], ['sheet:3!A2', 'sheet:3!A3'],
            ]);
        foreach ($report['regions'] as $region) {
            if ($region['current']) {
                expect(DB::table('prc_process_work')->where('id', $region['work'])->soleValue('analysis_run_id'))->toBe($region['run'])
                    ->and($region['next_address'])->toBe(count($region['addresses']))
                    ->and($region['fact_kinds'])->not->toBeEmpty();
            }
        }
        $this->getJson($url.'?scope=package&export=1&analyzer=tech_spec')->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="regions.json"')
            ->assertJsonCount(1, 'documents')->assertJsonPath('documents.0.document', $ctx['document']->id);
        $this->getJson($url.'?scope=package&analyzer=act')->assertOk()->assertJsonCount(0, 'documents');
        $checkpoints = DB::table('prc_analysis_run_states')->whereIn('analysis_run_id', [...$ids, ...$children->values()])
            ->where('namespace', RegionCheckpoint::KEY)->whereNull('expires_at')->where('locked', true)->get();
        expect($checkpoints)->toHaveCount($pdf ? 3 : 4);
        foreach ($checkpoints as $row) {
            $cursor = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            expect($cursor['version'])->toBe($run->documentVersionId)->and($cursor['ir'])->toBe($digest)
                ->and((string) $cursor['region'])->toBe($row->state_key)->and($cursor['run'])->toBe($row->analysis_run_id)
                ->and($cursor['next_fact'])->toBeGreaterThan(0);
        }
        $summary = static fn (?User $actor, ?PackageReadScope $scope = null) => app(PackageMembershipRepository::class)
            ->loadVisibleEstimateSummariesByVersions($ctx['procurement']->id, [$run->documentVersionId], $actor, $scope);
        $estimates = $summary($operator)[$run->documentVersionId] ?? [];
        expect(array_column($estimates, 'estimate_id'))->toBe($headers->pluck('id')->all())
            ->and(array_column($estimates, 'ordinal'))->toBe(range(1, $headers->count()))
            ->and($summary(User::factory()->create()))->toBe([])
            ->and($summary(null, new PackageReadScope(null, Document::query()->whereRaw('false'), null, Estimate::query())))->toBe([])
            ->and($summary(null, new PackageReadScope(null, Document::query(), null, Estimate::query()->whereRaw('false'))))->toBe([]);
        $search = $url.'?scope=package&export=1&fact_kind=numeric_range';
        $this->getJson($search.'&analyzer=tech_spec')->assertOk()->assertJsonCount(1, 'documents')->assertDontSee($digest);
        $this->getJson($search.'&analyzer=contract_draft')->assertOk()->assertJsonCount(0, 'documents');
        $this->getJson($url.'?scope=package&fact_kind[]=wrong')->assertStatus(422);

        // После потери одной строки восстановленного core старый digest прогона сам по себе не подтверждает факты.
        $tech = $children['tech_spec'];
        expect(DB::table('prc_technical_requirements')->where('analysis_run_id', $tech)->where('ordinal', 0)->delete())->toBe(1);
        $damagedReplay = $replay('all', false, 1);
        expect($damagedReplay['by_scope']['tech_spec'])->toBe(['checkpoint_mismatch' => 1])
            ->and($damagedReplay['verified'])->toBe($ids->unique()->count() + 1)
            ->and(DB::table('prc_process_transitions')->count())->toBe($calls);
        $this->getJson($search)->assertOk()->assertJsonCount(0, 'documents');
        $this->getJson($url.'?scope=package&fact_kind=estimate_item')->assertOk()->assertJsonCount(1, 'documents');
        $damaged = collect($this->getJson($url)->assertOk()->json('regions'))->firstWhere('run', $tech);
        expect($damaged['current'])->toBeFalse()->and($damaged['status'])->toBe('unverified')
            ->and($damaged['reason'])->toBe('checkpoint_mismatch')->and($damaged['sources'])->toBe([])
            ->and(fn () => DB::transaction(fn () => RegionCheckpoint::commitLocked($tech, replay: true)))
            ->toThrow(PublicationBlocked::class);
        // Потеря значения без изменения адреса тоже нарушает контрольную точку.
        expect(DB::table('prc_estimates')->where('id', $headers->first()->id)->update(['total_amount' => 0]))->toBe(1);
        $survivors = $summary($operator)[$run->documentVersionId] ?? [];
        expect(array_column($survivors, 'ordinal'))->toBe($primary === 'estimate' || $pdf ? [] : [2]);
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $this->getJson($search)->assertForbidden();
        $this->actingAs($operator);
        app(IntelTakedownRepository::class)
            ->recordTakedown($ctx['procurement']->id, now()->startOfMonth()->toDateString());
        expect($summary($operator))->toBe([]);
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'?scope=package&export=1&fact_kind=estimate_item')->assertNotFound();
        expect(fn () => app(RegionEstimateBatch::class)->verifySource($estimate))
            ->toThrow(PublicationBlocked::class);
    } finally {
        putenv($path === false ? 'PATH' : 'PATH='.$path);
        $server->stop();
    }
})->with([
    'xlsx' => ['contract_draft', false, false],
    'xlsx primary estimate' => ['estimate', false, false],
    'pdf' => ['contract_draft', true, false],
    'pg_restore xlsx' => ['contract_draft', false, true],
    'pg_restore pdf' => ['contract_draft', true, true],
]);

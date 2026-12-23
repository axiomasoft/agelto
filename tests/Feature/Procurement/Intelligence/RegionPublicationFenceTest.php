<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Intelligence\Regions\RegionCheckpoint;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

require_once __DIR__.'/../../../Support/ProcessCore/AnalysisStageFixtures.php';

test('сбой публикации второго проекта договора не вытесняет соседа', function (string $failure, WorkState $expected): void {
    config(['intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true, 'ai.contract_draft_extraction_enabled' => true,
        'ai.tech_spec_extraction_enabled' => true, 'ai.tech_spec.pilot_procurement_ids' => [], 'ai.tech_spec.pilot_document_ids' => []]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    IntelPublicationRepository::clearPreparedCache();
    Storage::fake('local');
    $last = $failure === 'empty' ? 'Сведения о смете приведены отдельно.' : 'Штраф за просрочку: 750,55 руб.';
    $text = "[page:1]\nПроект договора № 1\nСрок поставки: 12 рабочих дней.\nТехническое задание\nДлина 3 м.\nПроект договора № 2\n".$last;
    $ctx = bootstrapTechSpecRun($text, source: $text);
    $run = $ctx['run'];
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    $sha = hash('sha256', $text);
    expect(app(DocumentIrProof::class)->publish($run->documentVersionId, $sha, $sha, $ir))->toBeTrue();

    $server = new WireFixture;
    try {
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);
        expect(commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput([
            'document_type' => 'contract_draft', 'summary' => 'Два проекта договора',
        ])))->toBeNull();
        // Оригинал и подготовленный текст имеют один SHA в этом примере.
        // Скрываем их только на одноразовом диске теста.
        if ($failure === 'outage') {
            $rep = DB::table('prc_document_representations')->where('id', $run->representationId)->sole();
            expect($rep->disk)->toBe('local');
            Storage::disk('local')->move($rep->storage_path, 'hidden');
            expect(Storage::disk('local')->missing($rep->storage_path))->toBeTrue();
        }
        $calls = count($server->receipts());
        $bindings = DB::table('prc_region_runs')->where('parent_run_id', $run->id->value)->orderBy('region_id')->get();
        expect($bindings)->toHaveCount(3)
            ->and($bindings[1]->reason)->toBe('outside_pilot')
            ->and($bindings[1]->analysis_run_id)->toBeNull();
        $first = $bindings[0]->analysis_run_id;
        $second = $bindings[2]->analysis_run_id;
        $cursor = static fn (string $run) => DB::table('prc_analysis_run_states')
            ->where('analysis_run_id', $run)->where('namespace', RegionCheckpoint::KEY)->value('payload');
        $initial = null;
        foreach ([$first, $second] as $child) {
            $id = new ProcessUuid($child);
            $work = fn (string $stage) => new WorkId(new ProcessUuid(DB::table('prc_process_work')
                ->where('stage', $stage)->where('analysis_run_id', $child)->sole()->id));
            $candidate = app(AnalysisRepository::class)->getRun($id);
            $lease = FinalizeFixtures::running($work('extraction'));
            $result = app(ExtractionHandler::class)->execute(new DocumentExtractionInput($id, $candidate->recipe->hash),
                app(ExecutionContextFactory::class)->open($lease));
            expect($result)->toBeInstanceOf(StageSucceeded::class);
            app(WorkFinalizer::class)->finish($lease, $result);
            $publication = $work('publication');
            $lease = FinalizeFixtures::running($publication);
            $input = new PublicationInput($id, $candidate->recipe->hash, $candidate->generation);
            $handler = app(PublicationHandler::class);
            $result = $handler->execute($input, app(ExecutionContextFactory::class)->open($lease));
            expect($result)->toBeInstanceOf(StageSucceeded::class);
            if ($child === $second) {
                if ($failure === 'expired') {
                    DB::table('prc_document_version_runtime_states')->where('document_version_id', $run->documentVersionId)
                        ->where('namespace', DocumentIrProof::KEY)->update(['expires_at' => now()]);
                } elseif ($failure === 'late') {
                    $next = DocumentStorageFixtures::observe(
                        new DocumentHead($ctx['document']->id, $run->expectedDocumentHeadGeneration, $run->documentVersionId),
                        DocumentStorageFixtures::upload('new revision', DocumentStorageFixtures::domain()),
                    );
                    expect($next->id)->not->toBe($run->documentVersionId);
                } elseif ($failure === 'outage') {
                    $original = config('database.connections.intel');
                    config(['database.connections.intel.host' => '127.0.0.1', 'database.connections.intel.port' => 1]);
                    DB::purge('intel');
                    try {
                        app(WorkFinalizer::class)->finish($lease, $result);
                        expect(ExecutionFixtures::work($publication)->state)->toBe(WorkState::Deferred->value)
                            ->and($cursor($second))->toBeNull()->and($cursor($first))->toBe($initial)
                            ->and(DB::table('prc_contract_terms')->where('analysis_run_id', $second)->count())->toBe(0);
                    } finally {
                        config(['database.connections.intel' => $original]);
                        DB::purge('intel');
                    }
                    $lease = FinalizeFixtures::rerun($publication);
                    $result = $handler->execute($input, app(ExecutionContextFactory::class)->open($lease));
                }
            }
            app(WorkFinalizer::class)->finish($lease, $result);
            $row = ExecutionFixtures::work($publication);
            expect($row->state)->toBe($child === $first ? WorkState::Succeeded->value : $expected->value);
            if ($child === $first) {
                $initial = $cursor($first);
                expect($initial)->toBeString();
            } else {
                expect($cursor($first))->toBe($initial)->and($cursor($second) !== null)->toBe($expected === WorkState::Succeeded);
            }
            if ($child === $second && $expected === WorkState::Blocked) {
                expect($row->reason_code)->toBe(BlockedReason::ExtractionIncomplete->value);
            }
        }
        if ($failure === 'outage') {
            $term = json_decode(DB::table('prc_contract_terms')->where('analysis_run_id', $second)->sole()->fact, true, flags: JSON_THROW_ON_ERROR);
            expect($term['currency'])->toBe('RUB')
                ->and($term['payment_amount'])->toBe('750.55')
                ->and($term['document_status'])->toBe('draft')
                ->and($term['is_executed_fact'])->toBeFalse();
        }
        $facts = DB::table('prc_contract_terms')->where('analysis_run_id', $first)->sole();
        expect($facts->source_address)->toBe('page:1/block:2')
            ->and(json_decode($facts->fact, true, flags: JSON_THROW_ON_ERROR)['calendar_kind'])->toBe('working_days')
            ->and(DB::table('prc_technical_requirements')->whereIn('analysis_run_id', [$first, $second])->count())->toBe(0)
            ->and(DB::table('prc_contract_terms')->where('analysis_run_id', $second)->count())->toBe($failure === 'outage' ? 1 : 0)
            ->and($server->receipts())->toHaveCount($calls);
    } finally {
        $server->stop();
    }
})->with([
    'нет условий' => ['empty', WorkState::Blocked],
    'отзыв квитанции' => ['expired', WorkState::Blocked],
    'смена редакции' => ['late', WorkState::Superseded],
    'сбой intel перед фиксацией, адресный повтор' => ['outage', WorkState::Succeeded],
]);

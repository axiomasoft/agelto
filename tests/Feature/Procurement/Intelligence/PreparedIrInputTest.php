<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

test('планирование без файлов допускает только подтверждённый текст своей версии', function (string $case): void {
    FinancialFixtures::reset();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    config(['intel.ir.enabled' => true, 'intel.ir.storage' => 'inline_zstd']);
    $recipe = AiFixtures::recipe();
    $selector = Mockery::mock(AnalysisTargetSelector::class);
    $selector->allows('selectForDocument')->andReturn($recipe->llm);
    $selector->allows('selectForLocalInput')->andReturn($recipe->llm);
    app()->instance(AnalysisTargetSelector::class, $selector);

    $procurement = Procurement::factory()->create();
    $ext = $case === 'section' ? 'txt' : 'rtf';
    $doc = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id,
        'title' => 'Условия.'.$ext, 'extension' => $ext]);
    $domain = DocumentStorageFixtures::domain();
    $content = 'Delivery time 15 days.';
    $source = $ext === 'txt' ? $content : '{\rtf1\ansi '.$content.'}';
    $version = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload($source, $domain),
        new SourceDocumentMetadata('terms.'.$ext, $ext === 'txt' ? 'text/plain' : 'application/rtf', detectedExtension: $ext));
    $text = $ext === 'txt' ? $content : "[page:1]\n".$content;
    $upload = DocumentStorageFixtures::upload($text, $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $recipe, $ext): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        $coverage = $ext === 'txt'
            ? new RepresentationCoverage(CoverageUnit::Section, 1, [new DocumentRange(0, 1)], [])
            : new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [],
                [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
        app(DocumentRepresentationRepository::class)->storeLocked($version->head, $upload, $recipe->preparationHash,
            RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $coverage, []);
    });
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text, $ext,
        meta: ['prepare_recipe' => $case === 'recipe' ? hash('sha256', 'older recipe') : $recipe->preparationHash->hex]);
    expect(app(DocumentIrProof::class)->publish($version->id, hash('sha256', $source), $upload->hash->hex, $ir))->toBeTrue();
    Storage::fake('local');
    expect(Storage::disk('local')->allFiles())->toBe([]);
    $receipt = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version->id)
        ->where('namespace', DocumentIrProof::KEY);
    if ($case === 'expired') {
        $receipt->update(['expires_at' => now()]);
    } elseif ($case === 'partial') {
        $receipt->update(['payload->structure_checked' => false]);
    } elseif ($case === 'version') {
        $receipt->update(['payload->version' => $version->id + 1]);
    }
    $ok = in_array($case, ['exact', 'section'], true);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe($ok ? 1 : 0)
        ->and(DB::table('prc_process_work')->where('stage', 'download')->count())->toBe(0)
        ->and(DB::table('prc_analysis_runs')->count())->toBe($ok ? 1 : 0);
    if ($ok) {
        $run = app(AnalysisRepository::class)->getRun(new ProcessUuid(DB::table('prc_analysis_runs')->soleValue('id')));
        $reader = app(AnalysisRepresentation::class);
        expect($reader->text($run))->toBe($text);
        $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
        $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
        $lease = FinalizeFixtures::running($work);
        $result = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
        expect($result)->toBeInstanceOf(StagePartial::class)->and($result->checkpoint->preparedSource->pageCount)->toBe(1);
        $originalReceipt = $receipt->soleValue('payload');
        $receipt->update(['payload->parts' => 99]);
        expect(fn () => $reader->text($run))->toThrow(DependencyUnavailable::class);
        $receipt->update(['payload' => $originalReceipt]);
        expect($reader->text($run))->toBe($text);
        app(IntelTakedownRepository::class)->recordTakedown($procurement->id, now()->startOfMonth()->toDateString());
        expect(fn () => $reader->text($run))->toThrow(DependencyUnavailable::class);
    }
    expect(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with(['exact', 'section', 'expired', 'partial', 'version', 'recipe']);

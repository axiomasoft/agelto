<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Intelligence\Regions\RegionDispatch;
use App\Repositories\Procurement\Intelligence\Regions\RegionPlanRepository;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\ManifestHashDriftException;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Regions\RegionInput;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\BlobRetentionFixture;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

test('общая книга сохраняет координаты двух смет, ТЗ и договора после повтора', function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.disk' => 'local', 'documents.download.disk' => 'local',
        'intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true]);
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
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::TextGrid, $grid['text'], 'xlsx', meta: $grid);
    expect($ir->meta['gaps'])->toBe([])
        ->and($ir->meta['source_sheets'][1]['observations'])->toContain(['cell', 'D3', 'n', '0', "'Требования'!D3", '5', null]);
    $planner = app(RegionPlanner::class);
    $regions = $planner->plan($ir);
    expect(array_column($regions, 'analyzer'))->toBe(['tech_spec', 'estimate', 'estimate', 'contract_draft']);
    foreach (['technical_specs', 'mixed_packages', 'contracts'] as $folder) {
        $gold = json_decode(file_get_contents(resource_path("corpus/$folder/MIX-XLSX-001.json")), true, flags: JSON_THROW_ON_ERROR);
        $selected = array_filter($regions, fn ($region) => $region['analyzer'] === $gold['analyzer']);
        expect(array_column($selected, 'addresses'))->toBe(array_column($gold['regions'], 'addresses'));
    }

    $fixture = new BlobRetentionFixture('extract', $body, reversible: true);
    $version = $fixture->version->id;
    $source = hash('sha256', $body);
    $prepared = hash('sha256', $grid['text']);
    $proof = app(DocumentIrProof::class);
    expect($proof->publish($version, $source, $prepared, $ir))->toBeTrue()
        ->and($proof->verifyExisting($version, $source, $prepared))->toBeTrue()
        ->and($proof->recover($version, $source, $prepared))->toBe($grid['text'])
        ->and($planner->plan($proof->verifiedEnvelope($version, $source, $prepared)))->toBe($regions)
        ->and(app(DocumentIrStore::class)->part($source, 2))->toBe($ir->parts[2]);

    $plans = app(RegionPlanRepository::class);
    $rows = $plans->forVersion($version, $prepared);
    expect(array_column($rows, 'analyzer'))->toBe(array_column($regions, 'analyzer'))
        ->and($plans->forVersion($version, $source))->toBe([]);
    $text = $regions[3]['text'];
    $subject = SubjectRef::procurement($fixture->document->procurement_id);
    $manifest = FragmentManifest::fromRegion($subject, $version, $fixture->run->representationId, $text, $rows[3]['input_hash']);
    expect($manifest->parts[1]->locator()['source_address'])->toBe('sheet:3!A2:A2')
        ->and(fn () => FragmentManifest::fromRegion($subject, $version, $fixture->run->representationId, $text.'!', $rows[3]['input_hash']))
        ->toThrow(ManifestHashDriftException::class);
    $parent = $fixture->run->id->value;
    DB::transaction(function () use ($plans, $rows, $parent): void {
        $plans->bind($rows[1]['id'], $parent, $parent);
        $plans->skip($rows[0]['id'], $parent, 'review');
    });
    expect($plans->isBound($rows[1]['id'], $parent))->toBeTrue()
        ->and($plans->isBound($rows[0]['id'], $parent))->toBeTrue()
        ->and($plans->forChild($parent))->toBeNull();
    DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
        ->where('namespace', DocumentIrProof::KEY)->update(['expires_at' => now()]);
    expect($plans->forVersion($version, $prepared))->toBe([]);
});

test('кандидат договора получает только свой раздел, повтор не создаёт ещё один запуск', function (): void {
    StoredDocumentFixtures::reset();
    config(['documents.disk' => 'local', 'documents.download.disk' => 'local',
        'intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true, 'ai.contract_draft_extraction_enabled' => true]);
    $text = "[page:1]\nПроект договора\nСрок поставки 12 дней.\nЛокальная смета\nМонтаж";
    $f = new BlobRetentionFixture('extract', $text, reversible: true);
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $text);
    $sha = hash('sha256', $text);
    expect(app(DocumentIrProof::class)->publish($f->version->id, $sha, $sha, $ir))->toBeTrue();
    $schedule = fn () => DB::transaction(fn () => app(RegionDispatch::class)->schedule($f->run, AiDocumentType::Estimate,
        new ScreeningDecision(ScreeningDisposition::Extract, ScreeningDecisionReason::AnalyzerAvailable, true)));
    [$regional, $inputs] = $schedule();
    expect($regional)->toBeFalse()->and($inputs)->toHaveCount(1);
    $child = $inputs[0]->analysisRunId->value;
    $reader = app(RegionInput::class);
    expect($reader->text($child))->toContain('Срок поставки 12 дней.')->not->toContain('Монтаж')
        ->and($schedule())->toBe([false, []]);
    DB::table('prc_document_version_runtime_states')->where('document_version_id', $f->version->id)
        ->where('namespace', DocumentIrProof::KEY)->update(['expires_at' => now()]);
    expect($reader->text($child))->toBeNull();
});

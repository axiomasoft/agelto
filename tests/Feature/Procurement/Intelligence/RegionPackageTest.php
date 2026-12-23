<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Regions\RegionPlanRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\ProcessCore\StubPdfTools;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

require_once __DIR__.'/../../../../scripts/ops/universal-prepare.php';

test('копия в архиве и две закупки используют один IR книги, редакция и отзыв локальны', function (bool $replaceArchive): void {
    StoredDocumentFixtures::reset();
    DB::connection()->setTransactionManager(app('db.transactions'));
    config(['documents.disk' => 'local', 'documents.download.disk' => 'local', 'intel.ir.enabled' => true,
        'intel.ir.region_dispatch' => true]);
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $gold = json_decode(file_get_contents(resource_path('corpus/common/packages.json')), true, flags: JSON_THROW_ON_ERROR);
    $load = static fn (string $name) => gzdecode(file_get_contents(resource_path('corpus/common/sources/'.$name.'.gz')));
    $zip = new PrepareFixtures($load('MIX-ZIP-001.zip'), metadata: new SourceDocumentMetadata('package.zip', 'application/zip', detectedExtension: 'zip'));
    $context = $zip->context();
    $outcome = $zip->handler(new StubPdfTools(1))->execute($zip->input, $context);
    expect($outcome->result->detail ?? null)->toBeNull();
    expect($outcome->result ?? $outcome)->toBeInstanceOf(ExpandedArchiveResult::class);
    expect(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    $parent = $zip->input->documentVersionId;
    $archive = Document::query()->where('current_version_id', $parent)->sole();
    $copy = DB::table('prc_document_versions')->where('parent_version_id', $parent)->sole();
    $book = $load('MIX-XLSX-001.xlsx');
    $source = hash('sha256', $book);
    $domain = DocumentStorageFixtures::domain(2000000);
    $a = Document::factory()->create(['procurement_id' => $archive->procurement_id, 'platform_id' => $archive->platform_id]);
    $b = DocumentStorageFixtures::document();
    $observe = static fn (DocumentHead $head, string $bytes) => DocumentStorageFixtures::observe($head,
        DocumentStorageFixtures::upload($bytes, $domain), $bytes === $book ? new SourceDocumentMetadata('book.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', detectedExtension: 'xlsx') : null);
    $original = $observe(new DocumentHead($a->id, 1, null), $book);
    $other = $observe(new DocumentHead($b->id, 1, null), $book);
    $build = static fn (string $bytes, string $ext) => app(BoundedToolProcess::class)
        ->inWorkspace('package_', static function ($dir) use ($bytes, $ext) {
            file_put_contents($path = $dir.'/file.'.$ext, $bytes);
            $details = [];
            [$kind, $text, $meta] = extractCorpusDocument($path, $ext, $dir, $details);

            return app(DocumentIrBuilder::class)->build($kind, $text, $ext, meta: $meta);
        });
    $ir = $build($book, 'xlsx');
    $proof = app(DocumentIrProof::class);
    $prepared = $ir->meta['prepared_sha256'];
    expect($proof->publish($original->id, $source, $prepared, $ir))->toBeTrue()
        ->and($proof->verifyExisting($copy->id, $source, $prepared))->toBeTrue()
        ->and($proof->verifyExisting($other->id, $source, $prepared))->toBeTrue()
        ->and(DB::connection('intel')->table('intel_document_ir')->where('content_sha256', $source)->count())->toBe(1);
    $reviews = new LocalDocumentReview;
    $path = tempnam(sys_get_temp_dir(), 'mixed-review');
    try {
        file_put_contents($path, $book);
        $manual = $reviews->file($path);
    } finally {
        unlink($path);
    }
    $tables = (new RegionEstimates)->parse($ir);
    expect($manual['positions'])->toBe(2)
        ->and($manual['digest'])->toBe(hash('sha256', json_encode($tables, JSON_THROW_ON_ERROR)))
        ->and($reviews->stored($original->id, $source))->toBe($manual)
        ->and($reviews->stored($copy->id, $source))->toBe($manual);
    $ids = [$original->id, $copy->id, $other->id];
    expect(DB::table('prc_analysis_regions')->whereIn('document_version_id', $ids)->where('analyzer', 'estimate')->count())->toBe(6);

    $this->actingAs($operator);
    $locate = fn (int $document, int $version, string $value) => $this->postJson(
        route('filament.admin.procurement.documents.locate', ['document' => $document]), compact('version', 'value'));
    $locate($a->id, $original->id, 'ВЫСОТА')->assertOk()->assertExactJson([
        'version' => $original->id, 'scope' => 'display_cells_and_page_blocks', 'truncated' => false,
        'scanned' => 43,
        'addresses' => ['sheet:1!A4'],
    ]);
    $locate($a->id, $original->id, 'Локальная смета')->assertOk()->assertJsonPath('addresses', ['sheet:2!A1', 'sheet:2!A5']);
    $locate($a->id, $original->id, '600')->assertOk()->assertJsonPath('addresses', ['sheet:1!F3', 'sheet:2!F3', 'sheet:2!F7']);
    $locate($copy->document_id, $copy->id, 'штраф')->assertOk()->assertJsonPath('addresses', ['sheet:3!A3']);
    $locate($a->id, $other->id, 'высота')->assertNotFound();
    $locate($a->id, $original->id, '')->assertStatus(422);
    $locate($a->id, $original->id, '.*')->assertOk()->assertJsonPath('addresses', []);
    $url = static fn (int $id) => route('filament.admin.procurement.documents.regions', ['document' => $id]);
    $directory = $this->getJson($url($archive->id).'?export=1')->assertOk()
        ->assertJsonPath('directory_coverage', 'complete')->assertJsonPath('exact_replay', false)
        ->assertJsonPath('members.0.address', 'member:1')->assertJsonPath('members.0.status', 'read');
    expect($directory->getContent())->not->toContain('copy.xlsx', $source, 'sha256', 'version_id');
    $package = $this->getJson($url($a->id).'?scope=package&analyzer=estimate')->assertOk()->json('documents');
    expect(array_column($package, 'version'))->toEqualCanonicalizing([$original->id, $copy->id])
        ->and(array_column($package, 'same_content_as', 'version')[$copy->id])->toBe($original->id);

    // Даже при том же SHA перенос квитанции между закупками не подтверждает чужую версию.
    $receipt = static fn (int $id) => DB::table('prc_document_version_runtime_states')
        ->where('document_version_id', $id)->where('namespace', DocumentIrProof::KEY);
    $receipt($other->id)->update(['payload' => $receipt($original->id)->soleValue('payload')]);
    expect(app(RegionPlanRepository::class)->forVersion($other->id, $prepared))->toBe([]);
    $this->getJson($url($b->id))->assertNotFound();
    $locate($b->id, $other->id, 'штраф')->assertNotFound();
    expect($proof->verifyExisting($other->id, $source, $prepared))->toBeTrue();
    $this->getJson($url($b->id))->assertOk()->assertJsonCount(4, 'regions');

    $pdf = $load('MIX-PDF-001.pdf');
    $amendment = $observe($original->head, $pdf);
    expect(fn () => $reviews->stored($original->id, $source))->toThrow(RuntimeException::class);
    $replacement = $build($pdf, 'pdf');
    expect($proof->publish($amendment->id, hash('sha256', $pdf), $replacement->meta['prepared_sha256'], $replacement))->toBeTrue();
    $this->getJson($url($a->id))->assertOk()->assertJsonPath('version', $amendment->id)->assertJsonPath('revision', 2);
    $this->getJson($url($b->id))->assertOk()->assertJsonPath('version', $other->id);
    $locate($a->id, $original->id, 'высота')->assertNotFound();
    $locate($a->id, $amendment->id, 'высота')->assertOk()->assertJsonPath('addresses', ['page:1/block:3']);
    $locate($a->id, $amendment->id, 'окраска')->assertOk()->assertJsonPath('addresses', ['page:2/block:2']);
    foreach ([[$amendment->id, hash('sha256', $pdf)], [$other->id, $source]] as $i => [$version, $sha]) {
        $tables = app(RegionEstimates::class)->parse($proof->verifiedEnvelope($version, $sha));
        $total = '0';
        foreach ($tables as $table) {
            foreach ($table['rows'] as $row) {
                $total = bcadd($total, $row['amount'], 2);
            }
        }
        expect(bccomp($total, (string) $gold[$i]['expected_total'], 2))->toBe(0);
    }
    // Отзыв или замена ZIP закрывает дочерний путь, хотя SHA книги ещё разрешён.
    if ($replaceArchive) {
        $observe(new DocumentHead($archive->id, $archive->head_generation, $parent), $pdf);
    } else {
        app(DocumentIrStore::class)->redact(hash('sha256', $load('MIX-ZIP-001.zip')));
    }
    expect(fn () => $reviews->stored($copy->id, $source))->toThrow(RuntimeException::class)
        ->and($reviews->stored($other->id, $source))->toBe($manual);
    $locate($copy->document_id, $copy->id, 'штраф')->assertNotFound();
    $locate($b->id, $other->id, 'штраф')->assertOk()->assertJsonPath('addresses', ['sheet:3!A3']);
    $this->getJson($url($copy->document_id))->assertNotFound();
    $this->getJson($url($b->id))->assertOk();
    app(IntelTakedownRepository::class)->recordTakedown($archive->procurement_id, now()->startOfMonth()->toDateString());
    expect(fn () => $reviews->stored($copy->id, $source))->toThrow(RuntimeException::class)
        ->and($reviews->stored($other->id, $source))->toBe($manual);
    $locate($a->id, $amendment->id, 'высота')->assertNotFound();
    $this->getJson($url($archive->id).'?export=1')->assertNotFound();
    $this->getJson($url($a->id))->assertNotFound();
    $this->getJson($url($copy->document_id))->assertNotFound();
    $this->getJson($url($b->id))->assertOk()->assertJsonCount(4, 'regions');
})->with(['новая версия архива' => true, 'отзыв архива' => false]);

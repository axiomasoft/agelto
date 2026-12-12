<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\RestoredArchiveMember;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Exceptions\Procurement\Document\ManualRestoreSuperseded;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\PrepareFinalizer;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Support\Files\PipelineTemporaryFile;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-processing', 'document-storage-and-references');

test('восстановление члена архива проверяет владельца и возвращает только его байты', function (bool $cancel): void {
    StoredDocumentFixtures::reset();
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', 'prepare:'.$domain->value);
    config()->set('documents.prepare.temporary_domain', 'prepare-tmp:'.$tmp->value);
    ExecutionFixtures::authority([StageCode::Prepare]);
    $codec = new PrepareStageCodec;
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, $codec, app(PrepareFinalizer::class));

    $bytes = 'original content';
    $path = PipelineTemporaryFile::create(prefix: 'member_restore_', extension: 'zip');
    try {
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
        $zip->addFromString('dir/source.txt', $bytes);
        $zip->addFromString('other.txt', 'sibling');
        expect($zip->close())->toBeTrue();
        $parent = Document::factory()->create(['title' => 'parent.zip', 'extension' => 'zip']);
        $archive = DocumentStorageFixtures::observe(new DocumentHead($parent->id, 1, null),
            DocumentStorageFixtures::upload((string) file_get_contents($path), $domain),
            new SourceDocumentMetadata('parent.zip', 'application/zip', detectedExtension: 'zip'));
    } finally {
        @unlink($path);
    }
    DB::table('prc_documents')->where('id', $parent->id)->update(['status' => 'expanded']);
    $attrs = ['parent_document_id' => $parent->id, 'platform_id' => $parent->platform_id,
        'procurement_id' => $parent->procurement_id, 'archive_depth' => 1, 'source_url' => null];
    $child = Document::factory()->create($attrs);
    $sibling = Document::factory()->create($attrs);
    $revision = DocumentStorageFixtures::observe(new DocumentHead($child->id, 1, null),
        DocumentStorageFixtures::upload($bytes, $domain),
        new SourceDocumentMetadata('source.txt', 'text/plain', parentVersionId: $archive->id, normalizedEntryPath: 'dir/source.txt', childOrdinal: 0));
    DocumentStorageFixtures::observe(new DocumentHead($sibling->id, 1, null), DocumentStorageFixtures::upload('sibling', $domain),
        new SourceDocumentMetadata('other.txt', 'text/plain', parentVersionId: $archive->id, normalizedEntryPath: 'other.txt', childOrdinal: 1));
    DB::table('prc_documents')->where('id', $sibling->id)->update(['removed_at' => now()]);
    $blob = $revision->blob;
    Storage::disk($blob->disk)->delete($blob->objectKey);
    DB::table('prc_document_blobs')->where('id', $blob->id->value)->update([
        'deletion_generation' => 1, 'deletion_marked_at' => now()->subSecond(), 'evicted_at' => now(),
    ]);
    DB::table('prc_storage_domains')->where('id', $domain->value)->decrement('accounted_durable_bytes', $blob->sizeBytes);
    $manual = app(ManualDocumentAnalysis::class);
    $command = ProcessUuid::random();
    $manual->request($child->id, $command, new PinnedLlmContext('gemini', 'fixture-account', 'v1beta', 'selected-model', 'route/1', [], []), User::factory()->create()->id);
    expect($manual->reconcile())->toBe(0)->and($manual->reconcile())->toBe(0);
    $work = DB::table('prc_process_work')->sole();
    $workId = new ProcessUuid($work->id);
    expect($work->stage)->toBe('prepare')
        ->and(ArtifactRepairRepository::restoreAuthorization($workId)?->blob)->toEqual($blob);
    if ($cancel) {
        DB::table('prc_process_runs')->where('id', ProcessUuid::derived('analysis-command:'.$command->value)->value)->update(['cancel_requested_at' => now()]);
        expect(fn () => ArtifactRepairRepository::restoreAuthorization($workId))->toThrow(ManualRestoreSuperseded::class);
        Storage::disk($blob->disk)->assertMissing($blob->objectKey);

        return;
    }
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, $work->cohort_key);
    $ctx = app(ExecutionContextFactory::class)->open(FinalizeFixtures::running(new WorkId($workId)));
    $input = new PrepareInput($archive->id, app(PreparePolicy::class)->hash);
    $outcome = app(PrepareHandler::class)->execute($input, $ctx);
    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($codec->decodeResult($codec->encodeResult($outcome->result)))->toEqual(new RestoredArchiveMember($archive->id))
        ->and(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied)
        ->and(Storage::disk($blob->disk)->get($blob->objectKey))->toBe($bytes)
        ->and(DB::table('prc_document_blobs')->where('id', $blob->id->value)->value('deletion_marked_at'))->toBeNull()
        ->and(DB::table('prc_documents')->where('id', $sibling->id)->value('removed_at'))->not->toBeNull()
        ->and(DB::table('prc_document_versions')->count())->toBe(3)
        ->and(DB::table('prc_process_work')->count())->toBe(1);
})->with([true, false]);

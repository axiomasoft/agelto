<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Repositories\Procurement\Document\Storage\PartialPdfCheckpoint;
use App\Repositories\Procurement\Document\Storage\SourceVisibility;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Prepare\PartialPdfReview;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

pest()->group('pdf-preparation-coverage', 'document-processing');

test('при постоянной ошибке OCR сохраняется доступный слой после повторов без публикации complete', function (int $count): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    DB::connection()->setTransactionManager(app('db.transactions'));
    config(['intel.ir.enabled' => true]);
    $fixture = new PrepareFixtures;
    $tools = Mockery::mock(PdfPreparationTools::class);
    $tools->shouldReceive('pageCount')->andReturn($count);
    $calls = [];
    $tools->shouldReceive('batch')->andReturnUsing(static function ($source, $dir, PrepareRange $range) use (&$calls, $count): PdfBatchText {
        $calls[] = [$range->start, $range->end];
        $text = '';
        $pages = $geometry = [];
        for ($page = $range->start + 1; $page <= $range->end; $page++) {
            $text .= "[page:$page]\nNATIVE $page\n";
            if ($count > 1) {
                $geometry[] = ['page' => $page, 'rotation' => 0, 'source' => 'native', 'width' => 250, 'height' => 300,
                    'words' => [[0, 6, 20, 20, 60, 35], [7, 1, 65, 20, 72, 35]], 'unmapped' => 0];
            }
            $pages[] = $page === 1
                ? new PreparePage($page, PageTextStatus::Unrecognized, 'ocr_failed')
                : new PreparePage($page, PageTextStatus::NativeText);
        }

        return new PdfBatchText($text, $pages, 1, $geometry);
    });
    $manifest = null;
    for ($i = 0; $i < 12; $i++) {
        $ctx = $fixture->context();
        $result = $fixture->handler($tools)->execute($fixture->input, $ctx);
        if ($result instanceof StageBlocked) {
            // Контекст заново прочитан из БД, до завершения проверяем проверенный артефакт.
            $manifest = $ctx->lease()->checkpoint->stageProgress;
            expect($manifest)->toBeInstanceOf(PrepareOcrCheckpoint::class)
                ->and($manifest->pending)->toBe([])
                ->and($manifest->coverage()->complete())->toBeFalse()
                ->and($manifest->pages()[0]->evidence)->toBe('ocr_failed');
            $artifact = $manifest->batches[0]->artifact;
            $bytes = Storage::disk($artifact->reservation->disk)->get($artifact->reservation->objectKey());
            expect(hash('sha256', $bytes))->toBe($artifact->hash->hex)
                ->and($bytes)->toContain("[page:1]\nNATIVE 1\n");
        }
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $result)->status)->toBe(CompletionStatus::Applied);
        if (! $result instanceof StagePartial) {
            break;
        }
    }
    expect($manifest)->not->toBeNull()
        ->and($result)->toEqual(new StageBlocked(BlockedReason::DocumentQuality))
        ->and(array_slice($calls, 0, $count === 1 ? 2 : 3))->toBe($count === 1 ? [[0, 1], [0, 1]] : [[0, 5], [0, 2], [0, 1]])
        ->and(DB::table('prc_document_representations')->where('range_key', 'complete')->count())->toBe(0);

    $work = DB::table('prc_process_work')->where('id', $fixture->work->value->value)->sole();
    $saved = app(StageRegistry::class)->payloadCodec()->decodeCheckpoint(
        new VersionedPayload($work->checkpoint, $work->checkpoint_schema_version)
    )?->stageProgress;
    expect($work->state)->toBe('blocked')->and($saved)->toEqual($manifest);
    $gc = app(ArtifactGarbageCollector::class);
    $texts = '';
    foreach ($saved->batches as $batch) {
        $a = $batch->artifact;
        expect($gc->cleanup($a->reservation))->toBeFalse();
        $content = Storage::disk($a->reservation->disk)->get($a->reservation->objectKey());
        expect(strlen($content))->toBe($a->sizeBytes)->and(hash('sha256', $content))->toBe($a->hash->hex);
        $texts .= $content;
    }
    foreach (range(1, $count) as $page) {
        expect($texts)->toContain("[page:$page]\nNATIVE $page\n");
    }

    $version = DB::table('prc_document_versions')->where('id', $fixture->input->documentVersionId)->sole();
    $doc = DB::table('prc_documents')->where('id', $version->document_id)->sole();
    $reader = app(PartialPdfReview::class);
    $review = static fn () => $reader->read($doc->procurement_id, $doc->id, $version->id, $work->id);
    // В изолированном тесте оригинал недоступен. Повторный запуск конвертера невозможен.
    Storage::disk($version->disk)->delete($version->storage_path);
    Storage::disk($version->disk)->assertMissing($version->storage_path);
    config(['ai.tools.ocrmypdf_bin' => '/missing/ocr', 'ai.tools.pdftotext_bin' => '/missing/pdftotext']);
    expect(app(SourceVisibility::class)->visible($version->id, $doc->procurement_id, $doc->id))->toBeTrue();
    $current = app(PartialPdfCheckpoint::class)->current($doc->procurement_id, $doc->id, $version->id, new ProcessUuid($work->id));
    expect($current['manifest'] ?? null)->toEqual($manifest);
    $ir = $review();
    expect($ir)->toBeInstanceOf(DocumentIrEnvelope::class)
        ->and($ir->ocrQuality)->toBe(DocumentIrEnvelope::OCR_LOW)
        ->and($ir->meta['gaps'])->toContain('ocr_incomplete', 'ocr_failed:1')
        ->and(PreparedIrBytes::restore($ir, $ir->meta['prepared_sha256']))->toBeNull()
        ->and($ir->parts)->toHaveCount($count)
        ->and($review()?->toCanonicalJson())->toBe($ir->toCanonicalJson())
        ->and(DB::table('prc_document_representations')->count())->toBe(0)
        ->and(DB::connection('intel')->table('intel_document_ir')->count())->toBe(0);
    foreach ($ir->parts as $index => $part) {
        expect($part['page'])->toBe($index + 1)
            ->and(array_column($part['blocks'], 'text'))->toBe(['NATIVE '.($index + 1)]);
        if ($count > 1) {
            expect($part['geometry']['words'])->toHaveCount(2);
        }
    }

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $options = [
        '--scope' => 'partial_pdf', '--work-id' => $work->id, '--document-id' => $doc->id,
        '--version-id' => $version->id, '--procurement-id' => $doc->procurement_id, '--actor-id' => $operator->id,
    ];
    $this->artisan('intel:document:inspect', $options)
        ->expectsOutputToContain('"complete":false')->assertSuccessful();
    $this->artisan('intel:document:inspect', ['--version-id' => $version->id + 1] + $options)->assertExitCode(1);
    $this->artisan('intel:document:inspect', ['--actor-id' => User::factory()->create()->id] + $options)->assertExitCode(1);

    expect($reader->read($doc->procurement_id + 1, $doc->id, $version->id, $work->id))->toBeNull()
        ->and($reader->read($doc->procurement_id, $doc->id + 1, $version->id, $work->id))->toBeNull()
        ->and($reader->read($doc->procurement_id, $doc->id, $version->id + 1, $work->id))->toBeNull()
        ->and($reader->read($doc->procurement_id, $doc->id, $version->id, 'invalid'))->toBeNull();
    config(['intel.ir.enabled' => false]);
    expect($review())->toBeNull();
    config(['intel.ir.enabled' => true]);
    $first = $saved->batches[0]->artifact->reservation;
    $disk = Storage::disk($first->disk);
    $original = $disk->get($first->objectKey());
    foreach ([substr($original, 0, -1), str_replace('NATIVE', 'TAMPER', $original)] as $corrupted) {
        $disk->put($first->objectKey(), $corrupted);
        expect($review())->toBeNull();
    }
    $disk->put($first->objectKey(), $original);
    $job = DB::table('prc_process_work')->where('id', $work->id);
    $checkpoint = json_decode($work->checkpoint, true, flags: JSON_THROW_ON_ERROR);
    $forged = $checkpoint;
    $forged['stage_progress']['payload']['batches'][0]['artifact']['work'] = '00000000-0000-0000-0000-000000000001';
    $job->update(['checkpoint' => json_encode($forged, JSON_THROW_ON_ERROR)]);
    expect($review())->toBeNull();
    if ($count === 1) {
        // Даже согласованная с изменённым файлом сумма не даёт права подменить адрес страницы.
        $wrong = str_replace('[page:1]', '[page:2]', $original);
        $disk->put($first->objectKey(), $wrong);
        $checkpoint['stage_progress']['payload']['batches'][0]['artifact']['hash'] = hash('sha256', $wrong);
        $job->update(['checkpoint' => json_encode($checkpoint, JSON_THROW_ON_ERROR)]);
        expect($review())->toBeNull();
        $disk->put($first->objectKey(), $original);
    }
    $job->update(['checkpoint' => $work->checkpoint]);
    expect($review())->not->toBeNull();
    if ($count === 1) {
        DocumentStorageFixtures::observe(new DocumentHead($doc->id, $doc->head_generation, $version->id),
            DocumentStorageFixtures::upload('%PDF-replaced', DocumentStorageFixtures::domain()));
    } else {
        app(IntelTakedownRepository::class)->recordTakedown($doc->procurement_id, now()->startOfMonth()->toDateString());
    }
    expect($review())->toBeNull();
    $this->artisan('intel:document:inspect', $options)->assertExitCode(1);

    // Имитируем завершившуюся отмену только в тестовом реестре.
    DB::table('prc_process_work')->where('id', $work->id)->update([
        'state' => 'cancelled', 'reason_code' => 'cancelled', 'checkpoint' => null, 'checkpoint_schema_version' => null,
    ]);
    foreach ($saved->batches as $batch) {
        $reservation = $batch->artifact->reservation;
        expect($gc->cleanup($reservation))->toBeTrue();
        Storage::disk($reservation->disk)->assertMissing($reservation->objectKey());
    }
})->with([1, 5]);

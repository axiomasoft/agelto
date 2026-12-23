<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;

pest()->group('pdf-preparation-coverage', 'document-processing');

test('при постоянной ошибке OCR сохраняется доступный слой после повторов без публикации complete', function (int $count): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $fixture = new PrepareFixtures;
    $tools = Mockery::mock(PdfPreparationTools::class);
    $tools->shouldReceive('pageCount')->andReturn($count);
    $calls = [];
    $tools->shouldReceive('batch')->andReturnUsing(static function ($source, $dir, PrepareRange $range) use (&$calls): PdfBatchText {
        $calls[] = [$range->start, $range->end];
        $text = '';
        $pages = [];
        for ($page = $range->start + 1; $page <= $range->end; $page++) {
            $text .= "[page:$page]\nNATIVE $page\n";
            $pages[] = $page === 1
                ? new PreparePage($page, PageTextStatus::Unrecognized, 'ocr_failed')
                : new PreparePage($page, PageTextStatus::NativeText);
        }

        return new PdfBatchText($text, $pages, 1);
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

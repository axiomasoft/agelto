<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Prepare\Dispatcher\PdfPrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\StalledOcrCheckpoint;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Settings\DocumentAcquisitionSettings;
use Tests\Support\ProcessCore\StubPdfTools;
use Tests\Support\ProcessCore\ToolContext;

test('изменение разбиения без новых страниц не сбрасывает счётчик между доставками', function (): void {
    $hash = ContentHash::of('pdf');
    $codec = new PrepareStageCodec;
    $original = new PrepareOcrCheckpoint($hash, $hash, 8, 8, [new PrepareRange(0, 8)], resourceFailures: 1);
    $before = $codec->decodeCheckpoint($codec->encodeCheckpoint($original));
    expect($before)->toEqual($original);
    foreach ([4, 2, 1] as $i => $mid) {
        $split = new PrepareOcrCheckpoint($hash, $hash, 8, 8, [new PrepareRange(0, $mid), new PrepareRange($mid, 8)], resourceFailures: 1);
        $next = StalledOcrCheckpoint::advance($before, $split);
        $before = $codec->decodeCheckpoint($codec->encodeCheckpoint($next));
        expect($before)->toEqual($next)->and($before->consecutive)->toBe($i + 1)
            ->and($before->manifest->resourceFailures)->toBe(1);
    }
    expect($before->consecutive)->toBe(StalledOcrCheckpoint::LIMIT)
        ->and(fn () => new StalledOcrCheckpoint($original, 4))->toThrow(InvalidArgumentException::class);
});

test('завершённая страница сбрасывает серию, пропуск исключает публикацию', function (): void {
    $hash = ContentHash::of('pdf');
    $first = new PrepareOcrCheckpoint($hash, $hash, 2, 2, [new PrepareRange(0, 2)]);
    $next = new PrepareOcrCheckpoint($hash, $hash, 2, 2, [new PrepareRange(1, 2)], failed: [new PreparePage(1, PageTextStatus::Failed)]);
    $reset = StalledOcrCheckpoint::advance(new StalledOcrCheckpoint($first, 2), $next);
    expect($reset)->toBe($next)->and(StalledOcrCheckpoint::advance($reset, $next)->consecutive)->toBe(1)
        ->and(fn () => StalledOcrCheckpoint::advance($next, $first))->toThrow(LogicException::class);
});

test('границы допуска и завершения процесса prepare проверяются независимо', function (string $key, int $seconds): void {
    expect(new PreparePolicy(config()))->toBeInstanceOf(PreparePolicy::class);
    config([$key => $seconds]);
    expect(fn () => new PreparePolicy(config()))->toThrow(InvalidArgumentException::class);
})->with([['process.queues.prepare.job_timeout', 240], ['process.stages.prepare.claim_visibility', 260],
    ['process.stages.prepare.lease', 370], ['documents.prepare.kill_grace_seconds', 80]]);

test('резерв подготовки покрывает распаковку с округлением вверх, конвертер и растр', function (): void {
    $policy = new PreparePolicy(config());
    expect($policy->workspaceBytes(200000000, 500000001, 100000000))->toBe(1500000002)
        ->and($policy->workspaceBytes(1, 1, 1))->toBe($policy->tmpBytes)
        ->and(fn () => $policy->workspaceBytes(1, 1, 0))->toThrow(InvalidArgumentException::class);
});

test('PDF с повторными таймаутами не создаёт четвёртую попытку без продвижения', function (): void {
    $settings = (new ReflectionClass(DocumentAcquisitionSettings::class))->newInstanceWithoutConstructor();
    $settings->prepare_max_ocr_pages = 300;
    $settings->prepare_ocr_languages = 'rus+eng';
    $settings->prepare_quality_threshold = 0.1;
    app()->instance(DocumentAcquisitionSettings::class, $settings);
    $hash = ContentHash::of('pdf');
    $tools = new StubPdfTools(5, 1);
    $clock = Mockery::mock(ProcessClock::class);
    $clock->shouldReceive('dbNow')->andReturnUsing(fn () => new DbInstant(new DateTimeImmutable));
    $clock->shouldReceive('monotonicNs')->andReturn(0);
    $keeper = Mockery::mock(LeaseKeeper::class);
    $keeper->shouldReceive('checkpoint')->times(4)->andReturnUsing(function ($lease, $progress, $seq) {
        $codec = new PrepareStageCodec;
        $restored = $codec->decodeCheckpoint($codec->encodeCheckpoint($progress));

        return CheckpointResult::saved($seq + 1, new DbInstant($lease->leaseUntil), new WorkCheckpointEnvelope($restored, new NoProviderRecovery));
    });
    $lease = ToolContext::make()->lease();
    $source = new PrepareSource(new DocumentHead(1, 1, 1), new BlobReference(ProcessUuid::random(), ProcessUuid::random(), $hash, 'local', 'fixture', 1), 'application/pdf');
    $reservation = new StorageReservationRequest(ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random(), 1, 1024, StoragePhase::Prepare, 'local');
    $reservations = new PrepareReservations($reservation, $reservation, $reservation);
    for ($i = 1; $i <= 3; $i++) {
        $ctx = new ExecutionContext($lease, $keeper, $clock, Duration::seconds(240), Duration::seconds(360),
            Duration::seconds(15), Duration::seconds(30), Duration::seconds(30));
        $manifest = $lease->checkpoint?->stageProgress->manifest ?? new PrepareOcrCheckpoint;
        $result = app(PdfPrepareStrategy::class)->executePdf($source, $manifest, $hash, $reservations, '/tmp', $ctx, 200, 30, $tools, $clock);
        $lease = $ctx->lease();
        expect($lease->checkpoint->stageProgress->consecutive)->toBe($i);
        if ($i < 3) {
            expect($result)->toBeInstanceOf(StagePartial::class);
        } else {
            expect($result)->toEqual(new StageBlocked(BlockedReason::DocumentQuality));
        }
    }
    expect($tools->calls)->toBe([[0, 5], [0, 2], [0, 1]]);
});

<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\BrowseHub\BrowseHubTaskRepository;
use App\Services\Procurement\Prepare\Archive\ArchiveAdapterSupport;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Dispatcher\NativeEstimatePrepareStrategy;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\PageBatchOcr;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Time\Monotonic;
use BrowseHub\Contracts\Storage\MultipartArtifactStorage;
use BrowseHub\Database\SchemaTables;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\RuntimeException as SymfonyProcessRuntimeException;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ToolContext;

beforeEach(function (): void {
    $this->dir = storage_path('app/testing/b4-'.bin2hex(random_bytes(6)));
    mkdir($this->dir, 0700, true);
});

afterEach(function (): void {
    File::deleteDirectory($this->dir);
});

test('BoundedToolProcess не маскирует ошибку start() и удаляет active-маркер', function (): void {
    $activeDir = $this->dir.'/active';
    mkdir($activeDir, 0700, true);
    $missingDir = $this->dir.'/does-not-exist';

    expect(fn () => (new BoundedToolProcess)->run(
        ['/bin/echo', 'ok'],
        $missingDir,
        null,
        Monotonic::seconds() + 5,
        activeDirectory: $activeDir,
    ))->toThrow(SymfonyProcessRuntimeException::class);

    expect(glob($activeDir.'/*'))->toBe([]);
});

test('BoundedToolProcess сохраняет SliceExhausted и DependencyUnavailable при прерывании tick()', function (): void {
    $tools = new BoundedToolProcess;
    $ctx = ToolContext::make(false);

    $sliceClock = new class implements ProcessClock
    {
        private int $calls = 0;

        public function dbNow(): DbInstant
        {
            return new DbInstant(new DateTimeImmutable);
        }

        public function monotonicNs(): int
        {
            return (++$this->calls >= 2) ? 5_000_000_000 : 1_000_000;
        }

        public function sleep(Duration $duration): void {}
    };
    $renewingKeeper = new class implements LeaseKeeper
    {
        public function heartbeat(ExecutionLease $lease): LeaseRenewal
        {
            return LeaseRenewal::renewed(new DbInstant(new DateTimeImmutable('+360 seconds')));
        }

        public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
        {
            throw new LogicException('Not used');
        }
    };
    $sliceCtx = new ExecutionContext($ctx->lease(), $renewingKeeper, $sliceClock, Duration::seconds(1), Duration::seconds(360), new Duration(100), Duration::seconds(30), Duration::seconds(30));

    expect(fn () => $tools->run(
        ['python3', base_path('tests/Support/ProcessCore/tool-tree.py'), $this->dir],
        $this->dir,
        $sliceCtx,
        Monotonic::seconds() + 10,
    ))->toThrow(SliceExhausted::class);

    expect(glob($this->dir.'/*.active'))->toBe([]);

    $depKeeper = new class($this->dir) implements LeaseKeeper
    {
        public function __construct(private string $dir) {}

        public function heartbeat(ExecutionLease $lease): LeaseRenewal
        {
            if (str_contains((string) @file_get_contents($this->dir.'/pids'), ' ')) {
                throw new DependencyUnavailable(Dependency::Database);
            }

            return LeaseRenewal::renewed(new DbInstant(new DateTimeImmutable('+360 seconds')));
        }

        public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
        {
            throw new LogicException('Not used');
        }
    };
    $depCtx = new ExecutionContext($ctx->lease(), $depKeeper, app(ProcessClock::class), Duration::seconds(240), Duration::seconds(360), new Duration(100), Duration::seconds(30), Duration::seconds(30));

    expect(fn () => $tools->run(
        ['python3', base_path('tests/Support/ProcessCore/tool-tree.py'), $this->dir],
        $this->dir,
        $depCtx,
        Monotonic::seconds() + 10,
    ))->toThrow(DependencyUnavailable::class);

    expect(glob($this->dir.'/*.active'))->toBe([]);
});

test('BoundedToolProcess поддерживает allowedExitCodes', function (): void {
    $tools = new BoundedToolProcess;

    $output = $tools->run(
        ['python3', '-c', 'import sys; print("ok"); sys.exit(2)'],
        $this->dir,
        null,
        Monotonic::seconds() + 5,
        allowedExitCodes: [0, 2],
    );

    expect(trim($output))->toBe('ok');

    expect(fn () => $tools->run(
        ['python3', '-c', 'import sys; sys.exit(1)'],
        $this->dir,
        null,
        Monotonic::seconds() + 5,
        allowedExitCodes: [0, 2],
    ))->toThrow(ToolFailed::class);
});

test('ArchiveAdapterSupport переводит page_timeout до общего дедлайна в ArchiveValidationException(ResourceLimit)', function (): void {
    config(['ai.prepare.archive.timeout_seconds' => 1]);
    $archive = $this->dir.'/dummy.bin';
    file_put_contents($archive, 'dummy');

    $caught = null;
    try {
        ArchiveAdapterSupport::runTool(
            tools: new BoundedToolProcess,
            command: ['python3', '-c', 'import time; time.sleep(5)'],
            archivePath: $archive,
            deadlineAt: microtime(true) + 300,
        );
    } catch (ArchiveValidationException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(ArchiveValidationException::class)
        ->and($caught?->violation)->toBe(ArchiveViolation::ResourceLimit);
});

test('NativeEstimatePrepareStrategy::settings() пробрасывает PolicyUnavailableException при QueryException', function (): void {
    app()->bind(DocumentAcquisitionSettings::class, static function (): never {
        throw new QueryException('pgsql', 'SELECT 1', [], new PDOException('db down'));
    });

    $document = Document::factory()->create(['archive_depth' => 0]);
    $version = DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'extension' => 'gsfx',
    ]);

    $strategy = app(NativeEstimatePrepareStrategy::class);
    $source = new PrepareSource(
        new DocumentHead(
            $document->id,
            1,
            $version->id,
        ),
        new BlobReference(ProcessUuid::random(), ProcessUuid::random(), ContentHash::of('x'), 'local', 'documents/x', 1),
        'application/zip',
    );
    $dummyRes = new StorageReservationRequest(ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random(), 1, 10, StoragePhase::Prepare, 'local');
    $reservations = new PrepareReservations($dummyRes, $dummyRes, $dummyRes);
    $evidence = new DocumentFormatEvidence(DocumentFormat::Gsfx, 'gsfx', 'application/zip', 'gsfx', null, null);

    expect(fn () => $strategy->execute($source, $evidence, $reservations, $this->dir, ToolContext::make(), Monotonic::seconds() + 60))
        ->toThrow(PolicyUnavailableException::class);
});

test('PageBatchOcr не удаляет временные файлы при активном или неподтверждённом инструменте в workspace', function (): void {
    $source = base_path('tests/Fixtures/ProcessCore/Documents/mixed-native-scan-blank.pdf');
    $workspace = $this->dir.'/ocr-unconfirmed';
    mkdir($workspace, 0700, true);

    file_put_contents($workspace.'/tool-stuck.active', 'unconfirmed');

    $ocr = app(PageBatchOcr::class);
    $batch = $ocr->batch($source, $workspace, new PrepareRange(0, 1), ToolContext::make(), Monotonic::seconds() + 30);

    expect($batch->pages)->toHaveCount(1)
        ->and(glob($workspace.'/batch-*.pdf'))->not->toBe([]);
});

test('BrowseHubTaskRepository::reapAbandoned() вызывает deleteStaging даже при ошибке abort() и логирует оба сбоя', function (): void {
    ExecutionFixtures::truncateLedger();
    DB::table('prc_browsehub_task_links')->delete();
    DB::table(SchemaTables::table('tasks'))->delete();

    ExecutionFixtures::authority([StageCode::StatusRefresh]);
    $workId = ExecutionFixtures::statusWork();
    DB::update("UPDATE prc_process_work SET state = 'cancelled', reason_code = 'cancelled' WHERE id = ?", [$workId->value->value]);

    $taskId = (string) Str::uuid();
    $multipartKey = 'staging/'.(string) Str::uuid().'.zip';
    $uploadId = 'upload-123';

    DB::table(SchemaTables::table('tasks'))->insert([
        'id' => $taskId,
        'consumer_key' => 'procurement',
        'consumer_ref' => $workId->value->value,
        'idempotency_key' => 'b4-resilience-'.$taskId,
        'operation_kind' => 'fetch_binary',
        'namespace' => 'eis',
        'target_url' => 'https://example.test/doc.zip',
        'allowed_redirect_hosts' => '[]',
        'route_pool_key' => 'eis-download',
        'max_bytes' => 1048576,
        'context_payload' => '{}',
        'status' => 'pending',
        'multipart_upload' => json_encode(['key' => $multipartKey, 'upload_id' => $uploadId], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('prc_browsehub_task_links')->insert([
        'task_id' => $taskId,
        'work_id' => $workId->value->value,
        'task_kind' => 'listing_csv',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $storage = Mockery::mock(MultipartArtifactStorage::class);
    $storage->shouldReceive('isEnabled')->once()->andReturnTrue();
    $storage->shouldReceive('abort')->once()->with($multipartKey, $uploadId)->andThrow(new RuntimeException('abort failed'));
    $storage->shouldReceive('deleteStaging')->once()->with($multipartKey)->andThrow(new RuntimeException('delete failed'));
    app()->instance(MultipartArtifactStorage::class, $storage);

    Log::shouldReceive('warning')->twice();

    $reaped = app(BrowseHubTaskRepository::class)->reconcileTerminalOwnerTasks(10);

    expect($reaped)->toBe(1);
});

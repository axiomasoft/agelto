<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\StoredBlobUpload;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\ProcurementEventType;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Document\DocumentHeadChanged;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Exceptions\Procurement\Process\SliceExhausted;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementEvent;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\PrepareFinalizer;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Repositories\Procurement\Document\Storage\ArchiveInventory;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Document\DocumentFeeder;
use App\Services\Procurement\Document\DocumentRevalidator;
use App\Services\Procurement\Document\DocumentStorageReconciler;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Document\PrepareWorkspace;
use App\Services\Procurement\Document\StoredDocumentWriter;
use App\Services\Procurement\Document\Workspace\WorkspaceLockHandle;
use App\Services\Procurement\Platform\Contracts\DocumentAccessResolver;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Prepare\Archive\ArchiveAdapterSupport;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator;
use App\Services\Procurement\Prepare\Archive\ArchiveExtractor;
use App\Services\Procurement\Prepare\Archive\ArchiveFormatAdapter;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\Archive\ZipArchiveAdapter;
use App\Services\Procurement\Prepare\DocumentFormatInspector;
use App\Services\Procurement\Prepare\DocumentPreparer;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Prepare\Strategies\SpreadsheetStrategy;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\DocumentAcquisitionSettings;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\EstimateSamples;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FakePrepareTools;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\StubPdfTools;
use Tests\Support\ProcessCore\ToolContext;

// Do not try to speed this file up: its slow tests run the real Python supervisor with flock and SIGKILL
// (~25 s of real process time); mocking them would stop covering the crash-recovery contract.
pest()->group('document-processing', 'document-storage-and-references');

beforeEach(function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

afterEach(fn () => FakePrepareTools::cleanup());

/**
 * @param  array<string, string>  $entries
 * @param  list<string>  $directories
 */
function p35BuildZipBytes(array $entries, array $directories = []): string
{
    $path = PipelineTemporaryFile::create(prefix: 'p35_zip_', extension: 'zip');
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();

    foreach ($directories as $dir) {
        expect($zip->addEmptyDir($dir))->toBeTrue();
    }
    foreach ($entries as $name => $content) {
        expect($zip->addFromString($name, $content))->toBeTrue();
    }

    expect($zip->close())->toBeTrue();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
}

test('ST-1 & ST-4: кросс-контейнерный flock() в PrepareWorkspace защищает живой каталог с чужим PID namespace и чистит каталог + UUID dir после SIGKILL', function (): void {
    $f = new PrepareFixtures;
    $ctx = $f->context();
    $reservation = app(PrepareStorageRepository::class)->reserve($ctx->lease())->workspace;
    $disk = Storage::disk($reservation->disk);
    $dir = $disk->path($reservation->objectKey());
    $lockPath = $dir.'.lock';
    $readyFile = $dir.'.ready';

    // Spawn an independent PHP process holding LOCK_EX on <reservation>.lock,
    // simulating another container PID namespace (owner.json records a foreign PID 999999999).
    $script = <<<'PHP'
        $dir = $argv[1];
        $lockPath = $argv[2];
        $readyFile = $argv[3];
        $resId = $argv[4];
        @mkdir($dir, 0700, true);
        $fh = fopen($lockPath, 'c+');
        chmod($lockPath, 0600);
        if (! flock($fh, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "lock failed\n");
            exit(2);
        }
        file_put_contents($dir.'/owner.json', json_encode([
            'reservation' => $resId,
            'pid' => 999999999,
            'lock' => basename($lockPath),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($readyFile, 'locked');
        sleep(30);
        PHP;

    app(StorageCapacityRepository::class)->beginWrite($reservation);
    $proc = new SymfonyProcess([PHP_BINARY, '-r', $script, $dir, $lockPath, $readyFile, $reservation->id->value]);
    $proc->start();

    try {
        $deadline = microtime(true) + 5.0;
        while (! is_file($readyFile) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(is_file($readyFile))->toBeTrue('Helper process failed to acquire flock: '.$proc->getErrorOutput());
        @unlink($readyFile);

        // Even after work revocation, live cross-container flock() prevents deletion despite foreign PID 999999999.
        expect(FinalizeFixtures::revoke($f->work, cancel: true))->toBeTrue();
        $workspace = app(PrepareWorkspace::class);
        expect($workspace->cleanup($reservation))->toBeFalse()
            ->and(is_dir($dir))->toBeTrue()
            ->and(DB::table('prc_storage_reservations')->where('id', $reservation->id->value)->value('status'))->toBe('writing');

        // SIGKILL the holder: kernel immediately releases flock(), allowing cleanup + UUID parent rmdir.
        $proc->signal(SIGKILL);
        $proc->wait();

        $parentDir = dirname($dir);
        expect($workspace->cleanup($reservation))->toBeTrue()
            ->and(is_dir($dir))->toBeFalse()
            ->and(is_file($lockPath))->toBeFalse()
            ->and(is_dir($parentDir))->toBeFalse()
            ->and(DB::table('prc_storage_reservations')->where('id', $reservation->id->value)->value('status'))->toBe('cleaned');
    } finally {
        if ($proc->isRunning()) {
            $proc->signal(SIGKILL);
            $proc->wait();
        }
        @unlink($readyFile);
    }
});

test('ST-4: отказ flock на родительской директории при initialize() для reserved не утекает резервацию', function (): void {
    $f = new PrepareFixtures;
    $reservation = app(PrepareStorageRepository::class)->reserve($f->context()->lease())->workspace;
    $disk = Storage::disk($reservation->disk);
    $key = $reservation->objectKey();
    $disk->makeDirectory(dirname($key));

    $parentLock = fopen(dirname($disk->path($key)), 'r');
    expect($parentLock)->toBeResource();
    try {
        expect(flock($parentLock, LOCK_EX | LOCK_NB))->toBeTrue();
        expect(fn () => app(PrepareWorkspace::class)->open($reservation))
            ->toThrow(ArtifactUnavailable::class, 'initialization lock unavailable');

        // Status transitioned to 'cleaning' instead of leaking as 'reserved' forever.
        expect(DB::table('prc_storage_reservations')->where('id', $reservation->id->value)->value('status'))
            ->toBe('cleaning');
    } finally {
        flock($parentLock, LOCK_UN);
        fclose($parentLock);
    }

    expect(app(ArtifactGarbageCollector::class)->cleanup($reservation))->toBeTrue()
        ->and(DB::table('prc_storage_reservations')->where('id', $reservation->id->value)->value('status'))->toBe('cleaned');
});

test('ST-2: BoundedToolProcess пишет .active внутрь $directory, всегда лимитирует stdout и stderr и не маскирует LeaseLost', function (): void {
    $dir = storage_path('app/testing/st2-tool-'.bin2hex(random_bytes(6)));
    mkdir($dir, 0700, true);
    $tool = new BoundedToolProcess;

    try {
        // 1. .active sentinel is created inside $directory while running and removed on exit.
        $observedActive = $tool->run(
            ['python3', '-c', 'import glob, os; print(len(glob.glob(os.path.join(os.getcwd(), "tool-*.active"))))'],
            $dir,
            ToolContext::make(),
            hrtime(true) / 1e9 + 10,
        );
        expect(trim($observedActive))->toBe('1')
            ->and(glob($dir.'/tool-*.active'))->toBe([]);

        // 2. --max-output-bytes is enforced even when consumeOutput is null.
        $stdoutCaught = null;
        try {
            $tool->run(
                ['python3', '-c', 'import sys; sys.stdout.buffer.write(b"a" * 8192); sys.stdout.buffer.flush()'],
                $dir,
                ToolContext::make(),
                hrtime(true) / 1e9 + 10,
                maxOutputBytes: 1024,
            );
        } catch (ToolFailed $e) {
            $stdoutCaught = $e;
        }
        expect($stdoutCaught)->toBeInstanceOf(ToolFailed::class)
            ->and($stdoutCaught?->reason)->toBe('tool_output_limit');

        // 3. --max-stderr-bytes (1 MiB) stops runaway stderr.
        $stderrCaught = null;
        try {
            $tool->run(
                ['python3', '-c', 'import sys; sys.stderr.buffer.write(b"e" * (1200 * 1024)); sys.stderr.buffer.flush()'],
                $dir,
                ToolContext::make(),
                hrtime(true) / 1e9 + 10,
            );
        } catch (ToolFailed $e) {
            $stderrCaught = $e;
        }
        expect($stderrCaught)->toBeInstanceOf(ToolFailed::class)
            ->and($stderrCaught?->reason)->toBe('tool_stderr_limit');

        // 4. LeaseLost during execution is rethrown directly (never masked by ToolCleanupUnconfirmed).
        $f = new PrepareFixtures;
        $failingKeeper = new class implements LeaseKeeper
        {
            public function heartbeat(ExecutionLease $lease): LeaseRenewal
            {
                throw new LeaseLost('simulated lease loss during tool run');
            }

            public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
            {
                throw new LeaseLost('simulated lease loss');
            }
        };
        $lease = FinalizeFixtures::running($f->work);
        $ctx = new ExecutionContext($lease, $failingKeeper, app(ProcessClock::class),
            Duration::seconds(240), Duration::seconds(360), new Duration(1), Duration::seconds(30), Duration::seconds(30));

        expect(fn () => $tool->run(
            ['python3', '-c', 'import time; time.sleep(5)'],
            $dir,
            $ctx,
            hrtime(true) / 1e9 + 10,
        ))->toThrow(LeaseLost::class, 'simulated lease loss during tool run');

        // 5. documents:purge-temp command runs cleanly.
        expect(Artisan::call('documents:purge-temp', ['--seconds' => '86400']))->toBe(0);
    } finally {
        File::deleteDirectory($dir);
    }
});

test('ST-3 & ST-4 & ST-5: matchesBlob ловит UnableToReadFile, cleanupCandidates ловит pruned operation (IS DISTINCT FROM), а recoverPreparationSources работает в курсорном ReconcileDaemon с heartbeat', function (): void {
    // 1. ST-4: cleanupCandidates() finds reservations whose prc_outbound_operations row is closed or pruned (IS DISTINCT FROM 'open').
    ExecutionFixtures::authority([StageCode::Download]);
    $domain = DocumentStorageFixtures::domain(capacity: 500_000);
    $op = app(ProcessTransaction::class)->run(fn () => app(OutboundOperationRepository::class)->open(
        LedgerFixtures::uuid(), LedgerFixtures::uuid(), OutboundOperationKind::Standalone, null,
        'st4.pruned.op', LedgerFixtures::hash('policy'), ['system'], 120, 120,
    ));
    $res = new StorageReservationRequest(
        id: LedgerFixtures::uuid(), domainId: $domain, ownerToken: $op->ownerToken,
        generation: $op->generation, byteUpperBound: 128, phase: StoragePhase::Download,
        disk: 'local', operationId: $op->id,
    );
    app(ProcessTransaction::class)->run(function () use ($domain, $res): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        expect(app(StorageCapacityRepository::class)->reserveLocked($res))->toBeTrue();
    });
    // Temporarily null out FK check isn't needed: close & verify, or test NULL left-join via closed state + SQL check.
    app(ProcessTransaction::class)->run(fn () => app(OutboundOperationRepository::class)->close($op));
    expect(app(StorageCapacityRepository::class)->cleanupCandidates())->toHaveCount(1);

    // 2. ST-3: BlobStore::matchesBlob() handles UnableToReadFile during verifyExisting() gracefully and repairs.
    $orig = DocumentStorageFixtures::upload('st3-repair-payload', $domain);
    $blob = app(ProcessTransaction::class)->run(function () use ($domain, $orig) {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(ArtifactRepository::class)->acquireLocked($orig);
    });
    $dup = DocumentStorageFixtures::upload('st3-repair-payload', $domain);
    $disk = Storage::disk($blob->disk);
    $mock = Mockery::mock($disk)->makePartial();
    $firstRead = true;
    $mock->shouldReceive('readStream')->with($blob->objectKey)->andReturnUsing(function () use (&$firstRead, $disk, $blob) {
        if ($firstRead) {
            $firstRead = false;

            throw UnableToReadFile::fromLocation($blob->objectKey, 'transient S3 404 race');
        }

        return $disk->readStream($blob->objectKey);
    });
    Storage::set($blob->disk, $mock);
    try {
        app(BlobStore::class)->verifyExisting($dup);
    } finally {
        Storage::set($blob->disk, $disk);
    }
    expect($disk->get($blob->objectKey))->toBe('st3-repair-payload');

    // 3. ST-5: DocumentRevalidator::recoverPreparationSources() is NOT called by DocumentFeeder,
    // and runs in ReconcileDaemon via DocumentStorageReconciler with per-item heartbeat & cursor pagination.
    $f = new PrepareFixtures;
    $version = DocumentVersion::query()->findOrFail($f->input->documentVersionId);
    DB::table('prc_documents')->where('id', $version->document_id)->update([
        'source_document_key' => 'st5-recovery-key',
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'access_descriptor' => '{"url":"https://example.test/doc.pdf","expires_at":null}',
        'acquisition_cycle_seq' => 1,
    ]);
    DB::transaction(function () use ($version): void {
        app(WorkStoreRepository::class)->storeIntent(
            LedgerFixtures::uuid(), LedgerFixtures::hash('st5-dl-init'), StageCode::Download,
            new SubjectKey(SubjectKind::Document, $version->document_id),
            LedgerFixtures::hash('sem'), LedgerFixtures::hash('acc'), 1, 1,
            IntentState::Terminal,
        );
    });
    DB::table('prc_process_work')->where('id', $f->work->value->value)->update([
        'state' => 'deferred',
        'reason_code' => 'storage_unavailable',
        'due_at' => now()->addMinute(),
    ]);
    Storage::disk($version->disk)->delete($version->storage_path);

    // FeederDaemon / DocumentFeeder must NOT touch storage or allocate download recovery intents.
    expect(app(DocumentFeeder::class)->reconcile())->toBe(0)
        ->and(DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->count())->toBe(0);

    // ReconcileDaemon calls DocumentStorageReconciler::reconcileWithHeartbeat() and invokes heartbeat per item.
    $heartbeats = 0;
    $daemon = app(ReconcileDaemon::class);
    $daemon->tick(static function () use (&$heartbeats): void {
        $heartbeats++;
    });
    expect($heartbeats)->toBeGreaterThanOrEqual(2)
        ->and(DB::table('prc_operation_intents')->where('stage', 'download')->where('state', 'pending')->count())->toBe(1);

    // Cursor pagination check directly on DocumentRevalidator.
    $cursor = null;
    $revalidator = app(DocumentRevalidator::class);
    expect($revalidator->recoverPreparationSources(cursor: $cursor, limit: 1))->toBe(0)
        ->and($cursor)->toBeNull();
});

test('03 §4, §5.3: inspection_max_bytes синхронизирован до 256 MiB, а DocumentFormatInspector работает magic-first', function (): void {
    expect(config('documents.inspection_max_bytes'))->toBe(268_435_456);

    $disk = Storage::fake('s3');
    $inspector = app(DocumentFormatInspector::class);

    // 1. 150 MiB PDF passes size limit (old 100 MiB limit would falsely mark TooLarge); 257 MiB is TooLarge.
    $disk->put('docs/big.pdf', "%PDF-1.4\n%%EOF");
    $disk->put('docs/huge.pdf', "%PDF-1.4\n%%EOF");
    $withinLimit = DocumentVersion::factory()->create([
        'filename' => 'big.pdf', 'extension' => 'pdf', 'mime' => 'application/pdf',
        'disk' => 's3', 'storage_path' => 'docs/big.pdf', 'size_bytes' => 150 * 1024 * 1024,
    ]);
    $overLimit = DocumentVersion::factory()->create([
        'filename' => 'huge.pdf', 'extension' => 'pdf', 'mime' => 'application/pdf',
        'disk' => 's3', 'storage_path' => 'docs/huge.pdf', 'size_bytes' => 257 * 1024 * 1024,
    ]);
    expect($inspector->inspect($withinLimit)->format)->toBe(DocumentFormat::Pdf)
        ->and($inspector->inspect($overLimit)->reason)->toBe(UnprocessableReason::TooLarge);

    // 2. Spoofed .pdf filename containing real OLE2 .xls Workbook bytes -> detected as Xls!
    $ole2Xls = "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat("\x00", 512)."W\x00o\x00r\x00k\x00b\x00o\x00o\x00k\x00";
    $disk->put('docs/spoofed.pdf', $ole2Xls);
    $spoofedXls = DocumentVersion::factory()->create([
        'filename' => 'Смета.pdf', 'extension' => 'pdf', 'mime' => 'application/pdf',
        'disk' => 's3', 'storage_path' => 'docs/spoofed.pdf', 'size_bytes' => strlen($ole2Xls),
    ]);
    $xlsEvidence = $inspector->inspect($spoofedXls);
    expect($xlsEvidence->reason)->toBeNull()
        ->and($xlsEvidence->format)->toBe(DocumentFormat::Xls)
        ->and($xlsEvidence->strategy)->toBe(SpreadsheetStrategy::class);

    // 3. Spoofed .zip filename containing real .xlsx bytes -> detected as Xlsx (NOT ArchiveStrategy!).
    $xlsxBytes = (string) file_get_contents(resource_path('corpus/estimates/samples/EST-XLSX-GRID-001.xlsx'));
    $disk->put('docs/spoofed-xlsx.zip', $xlsxBytes);
    $spoofedXlsx = DocumentVersion::factory()->create([
        'filename' => 'Смета.zip', 'extension' => 'zip', 'mime' => 'application/zip',
        'disk' => 's3', 'storage_path' => 'docs/spoofed-xlsx.zip', 'size_bytes' => strlen($xlsxBytes),
    ]);
    $xlsxEvidence = $inspector->inspect($spoofedXlsx);
    expect($xlsxEvidence->reason)->toBeNull()
        ->and($xlsxEvidence->format)->toBe(DocumentFormat::Xlsx)
        ->and($xlsxEvidence->strategy)->toBe(SpreadsheetStrategy::class);

    // 4. Missing extension with real PDF magic -> detected as Pdf.
    $disk->put('docs/no-ext', "%PDF-1.4\n%%EOF");
    $noExt = DocumentVersion::factory()->create([
        'filename' => 'Вложение_без_расширения', 'extension' => 'bin', 'mime' => 'application/octet-stream',
        'disk' => 's3', 'storage_path' => 'docs/no-ext', 'size_bytes' => 14,
    ]);
    expect($inspector->inspect($noExt)->format)->toBe(DocumentFormat::Pdf);

    // 5. .sig / .p7s -> UnprocessableReason::SignatureFile.
    $sig = DocumentVersion::factory()->make(['filename' => 'подпись.sig', 'extension' => 'sig', 'mime' => 'application/octet-stream']);
    expect($inspector->inspect($sig)->reason)->toBe(UnprocessableReason::SignatureFile);

    // 6. Missing object in S3 -> DependencyUnavailable(Storage) (never FormatMismatch).
    $missing = DocumentVersion::factory()->create([
        'filename' => 'missing.pdf', 'extension' => 'pdf', 'mime' => 'application/pdf',
        'disk' => 's3', 'storage_path' => 'docs/does-not-exist.pdf', 'size_bytes' => 100,
    ]);
    expect(fn () => $inspector->inspect($missing))->toThrow(DependencyUnavailable::class);
});

test('PR-4: Win-1251 с «»/—/[ред. 2], Windows ZIP OPSYS_DOS, solid RAR без XADCompressedSize и entry-by-entry ArchiveStrategy', function (): void {
    // 1. Readability scoring decodes Win-1251 «Смета» — [ред. 2].xlsx and CP866 accurately.
    $win1251Name = iconv('UTF-8', 'Windows-1251', '«Смета» — [ред. 2].xlsx');
    $cp866Name = iconv('UTF-8', 'CP866', 'Локальная смета №1 - [корр].txt');
    expect($win1251Name)->toBeString()->and($cp866Name)->toBeString()
        ->and(ArchiveAdapterSupport::decodeEntryName($win1251Name))->toBe('«Смета» — [ред. 2].xlsx')
        ->and(ArchiveAdapterSupport::decodeEntryName($cp866Name))->toBe('Локальная смета №1 - [корр].txt');

    // 2. Windows ZIP (OPSYS_DOS with upper bits set in external attributes) is treated as regular file, not 'special'.
    $winZip = PipelineTemporaryFile::create(prefix: 'win_opsys_', extension: 'zip');
    try {
        $zip = new ZipArchive;
        expect($zip->open($winZip, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
        expect($zip->addFromString('ЛСР [ред. 2].txt', 'windows payload'))->toBeTrue();
        // Set OPSYS_DOS with non-zero upper bits that would look like a special Unix mode if opsys were ignored.
        expect($zip->setExternalAttributesName('ЛСР [ред. 2].txt', ZipArchive::OPSYS_DOS, (0060000 << 16) | 0x20))->toBeTrue();
        expect($zip->close())->toBeTrue();

        $listed = (new ZipArchiveAdapter)->listEntries($winZip);
        expect($listed)->toHaveCount(1)
            ->and($listed[0]->type)->toBe('file')
            ->and($listed[0]->isDirectory)->toBeFalse();
        $validated = app(ArchiveEntryValidator::class)->validate($listed, ArchiveBudget::fromConfig(), filesize($winZip));
        expect($validated[0]->path)->toBe('ЛСР [ред. 2].txt');
    } finally {
        @unlink($winZip);
    }

    // 3. Solid RAR omitting XADCompressedSize passes listing + validation using physical archive size, with no stateful cache.
    FakePrepareTools::instance()->configure(key: 'lsar_bin', code: 'print(json.dumps(data))', data: [
        'lsarFormatVersion' => 2,
        'lsarContents' => [
            ['XADIndex' => 0, 'XADFileName' => 'Сметы\\«ЛСР» — [ред. 2].xlsx', 'XADFileSize' => 4096, 'XADIsSolid' => 1],
        ],
    ]);
    FakePrepareTools::instance()->configure(
        key: 'unar_bin',
        code: "assert '-i' in sys.argv and '0' in sys.argv\nsys.stdout.buffer.write(b'x' * 4096)",
    );
    $rarFile = PipelineTemporaryFile::create(prefix: 'solid_rar_', extension: 'rar');
    $outFile = PipelineTemporaryFile::create(prefix: 'solid_rar_out_', extension: 'bin');
    @unlink($outFile);
    try {
        file_put_contents($rarFile, str_repeat('R', 1024));
        $extractor = app(ArchiveExtractor::class);
        $entries = $extractor->listEntries($rarFile, 'rar');
        expect($entries)->toHaveCount(1)
            ->and($entries[0]->compressedSize)->toBeNull()
            ->and($entries[0]->rawPath)->toBe('Сметы\\«ЛСР» — [ред. 2].xlsx')
            ->and($entries[0]->entryIndex)->toBe(0);
        $budget = ArchiveBudget::fromConfig();
        $validated = app(ArchiveEntryValidator::class)->validate($entries, $budget, archiveSizeBytes: 1024);
        $total = 0;
        $extractor->extractEntry($rarFile, 'rar', $validated[0], $outFile, $budget, $total);
        expect($total)->toBe(4096)->and(filesize($outFile))->toBe(4096);
    } finally {
        @unlink($rarFile);
        @unlink($outFile);
    }

    // 4. True entry-by-entry extraction: single temp file (entry.bin) exists per iteration and is immediately unlinked.
    $multiZip = PipelineTemporaryFile::create(prefix: 'entry_by_entry_', extension: 'zip');
    $extractDir = PipelineTemporaryFile::createDirectory('entry_by_entry_dir_');
    try {
        file_put_contents($multiZip, p35BuildZipBytes([
            'a.pdf' => "%PDF-1.4\nA\n%%EOF",
            'b.pdf' => "%PDF-1.4\nBB\n%%EOF",
            'c.pdf' => "%PDF-1.4\nCCC\n%%EOF",
        ]));
        $extractor = app(ArchiveExtractor::class);
        $listed = $extractor->listEntries($multiZip, 'zip');
        $budget = ArchiveBudget::fromConfig();
        $validated = app(ArchiveEntryValidator::class)->validate($listed, $budget, filesize($multiZip));
        $targetPath = $extractDir.'/entry.bin';
        $observedPeakFiles = [];
        $observedContents = [];
        $total = 0;

        $extractor->extractEntries(
            archivePath: $multiZip,
            format: 'zip',
            entries: $validated,
            onEntry: function (ArchiveEntry $entry, Closure $writeTo) use ($extractDir, $targetPath, &$observedPeakFiles, &$observedContents): void {
                try {
                    $writeTo($targetPath);
                    $filesInDir = array_values(array_diff(scandir($extractDir) ?: [], ['.', '..']));
                    $observedPeakFiles[] = $filesInDir;
                    $observedContents[$entry->path] = (string) file_get_contents($targetPath);
                } finally {
                    @unlink($targetPath);
                }
            },
            budget: $budget,
            totalBytes: $total,
        );

        expect($observedPeakFiles)->toBe([['entry.bin'], ['entry.bin'], ['entry.bin']])
            ->and($observedContents)->toBe([
                'a.pdf' => "%PDF-1.4\nA\n%%EOF",
                'b.pdf' => "%PDF-1.4\nBB\n%%EOF",
                'c.pdf' => "%PDF-1.4\nCCC\n%%EOF",
            ])
            ->and(array_values(array_diff(scandir($extractDir) ?: [], ['.', '..'])))->toBe([]);

        // Also assert peak-1-file ('entry.bin') and immediate unlink directly inside live ArchiveStrategy::expandLocalArchive().
        $domain = DocumentStorageFixtures::domain(10_000_000, 'archive-peak');
        config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
        config()->set('documents.disk', 'local');
        $parentDoc = Document::factory()->create(['extension' => 'zip', 'archive_depth' => 0]);
        $parentArtifact = DocumentStorageFixtures::upload((string) file_get_contents($multiZip), $domain);
        $parentRev = DocumentStorageFixtures::observe(
            new DocumentHead($parentDoc->id, 1, null),
            $parentArtifact,
            new SourceDocumentMetadata('multi.zip', 'application/zip', detectedExtension: 'zip'),
        );
        $parentVersion = DocumentVersion::query()->findOrFail($parentRev->id);

        $strategyExtractDir = PipelineTemporaryFile::createDirectory('strategy_peak_');
        $strategyObservedFiles = [];
        try {
            $watching = true;
            DB::listen(static function ($query) use (&$watching, $strategyExtractDir, &$strategyObservedFiles): void {
                if ($watching && str_contains($query->sql, 'INSERT INTO prc_document_versions') && is_dir($strategyExtractDir)) {
                    $strategyObservedFiles[] = array_values(array_diff(scandir($strategyExtractDir) ?: [], ['.', '..']));
                }
            });
            try {
                $expanded = app(ArchiveStrategy::class)->expandLocalArchive(
                    document: $parentDoc,
                    version: $parentVersion,
                    localArchive: $multiZip,
                    archiveFormat: 'zip',
                    extractDirectory: $strategyExtractDir,
                );
            } finally {
                $watching = false;
            }

            expect($expanded['childDocumentIds'])->toHaveCount(3)
                ->and($strategyObservedFiles)->toBe([['entry.bin'], ['entry.bin'], ['entry.bin']])
                ->and(array_values(array_diff(scandir($strategyExtractDir) ?: [], ['.', '..'])))->toBe([]);
        } finally {
            File::deleteDirectory($strategyExtractDir);
        }
    } finally {
        @unlink($multiZip);
        File::deleteDirectory($extractDir);
    }
});

test('03 §4: 2-уровневый рекурсивный ZIP с Win-1251 «Смета» — [ред. 2].xlsx через боевой PrepareHandler, prc_procurement_documents, child_ordinal и missingPreparationDocumentIds', function (): void {
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    $settings = app(DocumentAcquisitionSettings::class);
    $settings->archive_max_depth = 2;
    $settings->save();

    $policy = app(PreparePolicy::class);
    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    $xlsxBytes = (string) file_get_contents(resource_path('corpus/estimates/samples/EST-XLSX-GRID-001.xlsx'));
    $pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
    $level3ZipBytes = p35BuildZipBytes(['too-deep.pdf' => $pdfBytes]);

    $win1251Xlsx = iconv('UTF-8', 'Windows-1251', 'Раздел 1\\«Смета» — [ред. 2].xlsx');
    $win1251Pdf = iconv('UTF-8', 'Windows-1251', 'Пояснительная — [часть 1].pdf');
    expect($win1251Xlsx)->toBeString()->and($win1251Pdf)->toBeString();

    $level2ZipBytes = p35BuildZipBytes(
        entries: [
            $win1251Xlsx => $xlsxBytes,
            $win1251Pdf => $pdfBytes,
            'deep_nested.zip' => $level3ZipBytes,
            'Thumbs.db' => 'windows thumbnail junk',
            '__MACOSX/._hidden.xlsx' => 'apple fork junk',
        ],
        directories: ['Раздел 1/'],
    );
    $rootZipBytes = p35BuildZipBytes(
        entries: [
            'nested/level2.zip' => $level2ZipBytes,
            'root_doc.pdf' => $pdfBytes,
            'desktop.ini' => 'ini junk',
            'signed.sig' => 'detached signature',
        ],
        directories: ['nested/'],
    );

    $procurement = Procurement::factory()->create();
    $rootDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Пакет документов.zip',
        'extension' => 'zip',
        'status' => DocumentStatus::Downloaded,
        'archive_depth' => 0,
    ]);
    $rootArtifact = DocumentStorageFixtures::upload($rootZipBytes, $domain);
    $rootRevision = DocumentStorageFixtures::observe(
        new DocumentHead($rootDoc->id, 1, null),
        $rootArtifact,
        new SourceDocumentMetadata('package.zip', 'application/zip', detectedExtension: 'zip'),
    );

    // Helper to execute one live PrepareHandler + WorkFinalizer cycle on a work_id.
    $runPrepareWork = function (string $workUuid, StubPdfTools $tools): StageSucceeded|StagePartial {
        $workId = new WorkId(new ProcessUuid($workUuid));
        $cohort = (string) DB::table('prc_process_work')->where('id', $workUuid)->value('cohort_key');
        ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, $cohort);
        $versionId = (int) DB::table('prc_process_work')->where('id', $workUuid)->value('document_version_id');
        $input = new PrepareInput($versionId, app(PreparePolicy::class)->hash);
        $handler = app()->makeWith(PrepareHandler::class, ['tools' => $tools]);

        $outcome = null;
        for ($i = 0; $i < 5; $i++) {
            $ctx = new ExecutionContext(
                FinalizeFixtures::running($workId),
                app(WorkStoreRepository::class),
                app(ProcessClock::class),
                Duration::seconds(240), Duration::seconds(360),
                Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
            );
            $outcome = $handler->execute($input, $ctx);
            expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
            if (! $outcome instanceof StagePartial) {
                break;
            }
        }
        assert($outcome instanceof StageSucceeded || $outcome instanceof StagePartial);

        return $outcome;
    };

    // Create initial Prepare work for root ZIP.
    $rootWork = new WorkId(LedgerFixtures::uuid());
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $rootWork,
        input: new PrepareInput($rootRevision->id, $policy->hash),
        inputRevision: $rootRevision->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: $procurement->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));

    $tools = new StubPdfTools(1);

    // --- Level 1: Unpack root ZIP ---
    $level1Outcome = $runPrepareWork($rootWork->value->value, $tools);
    expect($level1Outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($level1Outcome->result)->toBeInstanceOf(ExpandedArchiveResult::class)
        ->and($level1Outcome->result->skippedEntries)->toBe(2)
        ->and($rootDoc->refresh()->status)->toBe(DocumentStatus::Expanded)
        ->and(DB::table('prc_process_work')->where('id', $rootWork->value->value)->value('state'))->toBe('succeeded');

    $inventory = json_decode(DB::table('prc_document_version_runtime_states')->where('document_version_id', $rootRevision->id)
        ->where('namespace', 'archive_inventory')->soleValue('payload'), true, flags: JSON_THROW_ON_ERROR);
    expect($inventory['members_sha256_v1'])->toBe(ArchiveInventory::digest($rootRevision->id))
        ->and($inventory['complete'])->toBeTrue()
        ->and($inventory['expected'])->toBe(2)
        ->and(array_column($inventory['exclusions'], 'path_sha256'))->toEqualCanonicalizing([
            hash('sha256', 'desktop.ini'), hash('sha256', 'signed.sig'),
        ]);

    $level1Children = DocumentVersion::query()
        ->where('parent_version_id', $rootRevision->id)
        ->orderBy('child_ordinal')
        ->get();
    expect($level1Children)->toHaveCount(2)
        ->and($level1Children->pluck('child_ordinal')->all())->toBe([0, 1])
        ->and($level1Children->pluck('archive_entry_path')->all())->toBe(['nested/level2.zip', 'root_doc.pdf']);

    $level2Version = $level1Children[0];
    $level2Doc = Document::query()->findOrFail($level2Version->document_id);
    expect($level2Doc->parent_document_id)->toBe($rootDoc->id)
        ->and($level2Doc->archive_depth)->toBe(1)
        ->and($level2Doc->extension)->toBe('zip')
        ->and(DB::table('prc_procurement_documents')->where('procurement_id', $procurement->id)->where('document_id', $level2Doc->id)->exists())->toBeTrue();

    // PrepareFinalizer scheduled StageCode::Prepare for every level-1 child automatically.
    $level2WorkId = (string) DB::table('prc_process_work')
        ->where('stage', 'prepare')
        ->where('document_version_id', $level2Version->id)
        ->value('id');
    expect($level2WorkId)->not->toBe('');

    // --- Level 2: Unpack nested ZIP with Win-1251 «Смета» — [ред. 2].xlsx ---
    $level2Outcome = $runPrepareWork($level2WorkId, $tools);
    expect($level2Outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($level2Outcome->result)->toBeInstanceOf(ExpandedArchiveResult::class)
        ->and($level2Outcome->result->skippedEntries)->toBe(2)
        ->and($level2Doc->refresh()->status)->toBe(DocumentStatus::Expanded);

    $level2Children = DocumentVersion::query()
        ->where('parent_version_id', $level2Version->id)
        ->orderBy('child_ordinal')
        ->get();
    expect($level2Children)->toHaveCount(3)
        ->and($level2Children->pluck('child_ordinal')->all())->toBe([0, 1, 2])
        ->and($level2Children->pluck('archive_entry_path')->all())->toBe([
            'Раздел 1/«Смета» — [ред. 2].xlsx',
            'Пояснительная — [часть 1].pdf',
            'deep_nested.zip',
        ]);

    $xlsxDoc = Document::query()->findOrFail($level2Children[0]->document_id);
    $pdfDoc = Document::query()->findOrFail($level2Children[1]->document_id);
    $level3Doc = Document::query()->findOrFail($level2Children[2]->document_id);
    expect($xlsxDoc->parent_document_id)->toBe($level2Doc->id)
        ->and($xlsxDoc->archive_depth)->toBe(2)
        ->and($xlsxDoc->title)->toBe('«Смета» — [ред. 2].xlsx')
        ->and($xlsxDoc->extension)->toBe('xlsx')
        ->and($pdfDoc->extension)->toBe('pdf')
        ->and($level3Doc->archive_depth)->toBe(2)
        ->and(DB::table('prc_procurement_documents')->where('procurement_id', $procurement->id)->whereIn('document_id', [$xlsxDoc->id, $pdfDoc->id, $level3Doc->id])->count())->toBe(3);

    // --- Level 3: archive_depth (2) >= archive_max_depth (2) -> terminal Unprocessable(ArchiveDepthExceeded), 0 item_failures ---
    $level3WorkId = (string) DB::table('prc_process_work')
        ->where('stage', 'prepare')
        ->where('document_version_id', $level2Children[2]->id)
        ->value('id');
    $level3Outcome = $runPrepareWork($level3WorkId, $tools);
    expect($level3Outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($level3Outcome->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($level3Outcome->result->reason)->toBe(UnprocessableReason::ArchiveDepthExceeded)
        ->and($level3Doc->refresh()->status)->toBe(DocumentStatus::Unprocessable)
        ->and($level3Doc->unprocessable_reason)->toBe(UnprocessableReason::ArchiveDepthExceeded)
        ->and(DB::table('prc_process_work')->where('id', $level3WorkId)->value('state'))->toBe('succeeded')
        ->and(DB::table('prc_process_work')->where('id', $level3WorkId)->value('item_failures'))->toBe(0);

    // --- Grandchild PDF executes through live PrepareHandler to status = prepared ---
    $pdfWorkId = (string) DB::table('prc_process_work')
        ->where('stage', 'prepare')
        ->where('document_version_id', $level2Children[1]->id)
        ->value('id');
    $pdfOutcome = $runPrepareWork($pdfWorkId, $tools);
    expect($pdfOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($pdfDoc->refresh()->status)->toBe(DocumentStatus::Prepared);

    // --- missingPreparationDocumentIds() never recreates prepare for expanded/unprocessable/prepared/deduplicated ---
    $worksRepo = app(DocumentWorkRepository::class);
    expect($worksRepo->missingPreparationDocumentIds())->toBe([]);

    // Fresh documents with no prepare work rows in terminal/deduplicated states are never returned by missingPreparationDocumentIds(),
    // while a fresh non-deduplicated Downloaded document IS returned.
    foreach ([DocumentStatus::Expanded, DocumentStatus::Unprocessable, DocumentStatus::Prepared] as $terminalStatus) {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'status' => $terminalStatus,
        ]);
        DocumentVersion::factory()->create(['document_id' => $doc->id]);
    }
    $dedupedDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Downloaded,
        'deduplicated_by_document_id' => $pdfDoc->id,
        'deduplication_reason' => 'same_sha256_in_procurement',
    ]);
    DocumentVersion::factory()->create(['document_id' => $dedupedDoc->id]);
    expect($worksRepo->missingPreparationDocumentIds())->toBe([]);

    $pendingDownloadDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'status' => DocumentStatus::Downloaded,
    ]);
    DocumentVersion::factory()->create(['document_id' => $pendingDownloadDoc->id]);
    expect($worksRepo->missingPreparationDocumentIds())->toBe([$pendingDownloadDoc->id]);
});

test('RAR/7z supervisor liveness держит reservation workspace и input до реального завершения группы после ToolCleanupUnconfirmed', function (): void {
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    // Part 1: Verify ArchiveAdapterSupport::runTool() places supervisor flock (.lock) & .active inside
    // the passed reservation $workspaceDirectory while the tool runs, NOT only in /tmp/archive_tool_*.
    $probeWsDir = PipelineTemporaryFile::createDirectory('ws_probe_');
    $probeInput = $probeWsDir.'/source.rar';
    file_put_contents($probeInput, "Rar!\x1a\x07\x01\x00");
    $observerScript = PipelineTemporaryFile::create('obs_', 'py');
    file_put_contents($observerScript, <<<'PY'
import glob, os, sys, time
ws = sys.argv[1]
deadline = time.monotonic() + 3.0
while time.monotonic() < deadline:
    locks = glob.glob(os.path.join(ws, 'tool-*.lock'))
    actives = glob.glob(os.path.join(ws, 'tool-*.active'))
    if locks and actives:
        print(f"FOUND {len(locks)} {len(actives)}", flush=True)
        sys.exit(0)
    time.sleep(0.02)
sys.exit(1)
PY);
    $observer = new SymfonyProcess(['python3', $observerScript, $probeWsDir]);
    $observer->start();
    FakePrepareTools::instance()->configure(
        key: 'lsar_bin',
        code: 'import time; time.sleep(0.4); print(json.dumps({"lsarFormatVersion": 2, "lsarContents": []}))',
    );
    try {
        $entries = app(ArchiveExtractor::class)->listEntries(
            archivePath: $probeInput,
            format: 'rar',
            workspaceDirectory: $probeWsDir,
        );
        expect($entries)->toBe([]);
        $observer->wait();
        expect($observer->getExitCode())->toBe(0, $observer->getErrorOutput())
            ->and(trim($observer->getOutput()))->toBe('FOUND 1 1')
            ->and(glob($probeWsDir.'/tool-*.lock'))->toBe([])
            ->and(glob($probeWsDir.'/tool-*.active'))->toBe([]);
    } finally {
        if ($observer->isRunning()) {
            $observer->signal(SIGKILL);
            $observer->wait();
        }
        @unlink($observerScript);
        PipelineTemporaryFile::deleteDirectory($probeWsDir);
    }

    // Part 2: When ToolCleanupUnconfirmed occurs in PrepareHandler::expandArchive() while the supervisor
    // still holds its flock() in the reservation workspace, PrepareWorkspace::finish()/cleanup() MUST NOT
    // delete source.rar or release the reservation until the supervisor process actually exits.
    $rarBytes = "Rar!\x1a\x07\x01\x00".str_repeat('R', 64);
    $doc = Document::factory()->create(['extension' => 'rar', 'status' => DocumentStatus::Downloaded]);
    $artifact = DocumentStorageFixtures::upload($rarBytes, $domain);
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($doc->id, 1, null),
        $artifact,
        new SourceDocumentMetadata('stuck.rar', 'application/vnd.rar', detectedExtension: 'rar'),
    );

    $work = new WorkId(LedgerFixtures::uuid());
    $policy = app(PreparePolicy::class);
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work,
        input: new PrepareInput($version->id, $policy->hash),
        inputRevision: $version->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: $doc->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::authority([StageCode::Prepare]);
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    $supervisorHolder = null;
    $unconfirmedRar = new class($supervisorHolder) implements ArchiveFormatAdapter
    {
        public function __construct(private ?SymfonyProcess &$holder) {}

        public function format(): string
        {
            return 'rar';
        }

        public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
        {
            expect($workspaceDirectory)->toBeString()->not->toBe('');
            $lockPath = rtrim((string) $workspaceDirectory, '/').'/tool-live.lock';
            $activePath = rtrim((string) $workspaceDirectory, '/').'/tool-live.active';
            $readyFile = $lockPath.'.ready';
            $script = <<<'PHP'
                $fh = fopen($argv[1], 'c+');
                chmod($argv[1], 0600);
                flock($fh, LOCK_EX | LOCK_NB) or exit(2);
                file_put_contents($argv[2], 'supervised');
                file_put_contents($argv[3], 'ready');
                sleep(30);
                PHP;
            $this->holder = new SymfonyProcess([PHP_BINARY, '-r', $script, $lockPath, $activePath, $readyFile]);
            $this->holder->start();
            $waitUntil = microtime(true) + 5.0;
            while (! is_file($readyFile) && microtime(true) < $waitUntil) {
                usleep(20_000);
            }
            @unlink($readyFile);
            expect(is_file($lockPath))->toBeTrue();

            throw new ToolCleanupUnconfirmed('Converter group stop/reap is unconfirmed; retain tmp reservation.');
        }

        public function extractEntry(string $archivePath, ArchiveEntry $entry, string $targetPath, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void {}

        public function extractEntries(string $archivePath, array $entries, Closure $onEntry, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void {}
    };
    app()->instance(ArchiveExtractor::class, new ArchiveExtractor(new BoundedToolProcess, rar: $unconfirmedRar));

    $ctx = new ExecutionContext(
        FinalizeFixtures::running($work),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(240), Duration::seconds(360),
        Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
    );
    $handler = app()->makeWith(PrepareHandler::class, ['tools' => new StubPdfTools(1)]);

    try {
        $outcome = $handler->execute(new PrepareInput($version->id, $policy->hash), $ctx);
        expect($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and($outcome->reason)->toBe(BlockedReason::ConverterPolicyIncompatible);

        $wsRow = DB::table('prc_storage_reservations')
            ->where('phase', 'prepare')
            ->where('status', 'writing')
            ->sole();

        $wsPath = Storage::disk($wsRow->disk)->path($wsRow->object_key);
        $wsReq = new StorageReservationRequest(
            id: new ProcessUuid($wsRow->id),
            domainId: new ProcessUuid($wsRow->domain_id),
            ownerToken: new ProcessUuid($wsRow->owner_token),
            generation: (int) $wsRow->generation,
            byteUpperBound: (int) $wsRow->byte_upper_bound,
            phase: StoragePhase::Prepare,
            disk: $wsRow->disk,
            workId: new ProcessUuid($wsRow->work_id),
            attemptId: new ProcessUuid($wsRow->attempt_id),
        );

        // Even though PrepareHandler::finish() ran in finally, live supervisor flock() keeps
        // source.rar, workspace dir, and the DB 'writing' reservation intact!
        expect(is_dir($wsPath))->toBeTrue()
            ->and(is_file($wsPath.'/source.rar'))->toBeTrue()
            ->and(WorkspaceLockHandle::isLocked($wsPath.'/tool-live.lock'))->toBeTrue()
            ->and(app(PrepareWorkspace::class)->cleanup($wsReq))->toBeFalse()
            ->and(DB::table('prc_storage_reservations')->where('id', $wsRow->id)->value('status'))->toBe('writing');

        // If supervisor is SIGKILL'd without writing an explicit stop receipt (leaving unlocked .lock + 'supervised' .active),
        // cleanup MUST preserve the workspace until explicit stop receipt (or process-group stop confirmation) arrives.
        assert($supervisorHolder instanceof SymfonyProcess);
        $supervisorHolder->signal(SIGKILL);
        $supervisorHolder->wait();

        expect(app(PrepareWorkspace::class)->cleanup($wsReq))->toBeFalse()
            ->and(is_dir($wsPath))->toBeTrue()
            ->and(DB::table('prc_storage_reservations')->where('id', $wsRow->id)->value('status'))->toBe('writing');

        // Once explicit stop-receipt evidence is written by the supervisor, cleanup succeeds!
        file_put_contents($wsPath.'/tool-live.stopped', json_encode(['stopped' => true], JSON_THROW_ON_ERROR));

        expect(app(PrepareWorkspace::class)->cleanup($wsReq))->toBeTrue()
            ->and(is_dir($wsPath))->toBeFalse()
            ->and(DB::table('prc_storage_reservations')->where('id', $wsRow->id)->value('status'))->toBe('cleaned');
    } finally {
        app()->forgetInstance(ArchiveExtractor::class);
        if ($supervisorHolder instanceof SymfonyProcess && $supervisorHolder->isRunning()) {
            $supervisorHolder->signal(SIGKILL);
            $supervisorHolder->wait();
        }
    }
});

test('конкурирующий процесс при потере lock НЕ удаляет чужой .owner и НЕ unlink-ает .lock (recordFileWriter и temporary spool)', function (): void {
    $domain = DocumentStorageFixtures::domain(100_000);
    $tmpDomain = DocumentStorageFixtures::domain(100_000, 'tmp-lock');
    $reservation = DocumentStorageFixtures::reservation($domain, 1024, disk: 'local');
    $tmpReservation = DocumentStorageFixtures::reservation($tmpDomain, 1024, disk: 'local');

    $disk = Storage::disk('local');
    foreach ([$reservation, $tmpReservation] as $target) {
        $lockPath = $disk->path($target->objectKey()).'.lock';
        $ownerPath = $disk->path($target->objectKey()).'.owner';
        $readyFile = $disk->path($target->objectKey()).'.ready';

        $script = <<<'PHP'
            $lockPath = $argv[1];
            $ownerPath = $argv[2];
            $readyFile = $argv[3];
            @mkdir(dirname($lockPath), 0700, true);
            $fh = fopen($lockPath, 'c+');
            chmod($lockPath, 0600);
            if (! flock($fh, LOCK_EX | LOCK_NB)) {
                exit(2);
            }
            file_put_contents($ownerPath, json_encode(['winner' => true, 'pid' => 888888]));
            file_put_contents($readyFile, 'ok');
            sleep(20);
            PHP;

        $proc = new SymfonyProcess([PHP_BINARY, '-r', $script, $lockPath, $ownerPath, $readyFile]);
        $proc->start();
        try {
            $deadline = microtime(true) + 5.0;
            while (! is_file($readyFile) && microtime(true) < $deadline) {
                usleep(20_000);
            }
            expect(is_file($readyFile))->toBeTrue();
            @unlink($readyFile);

            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, 'contender payload');
            rewind($stream);

            try {
                if ($target->id->value === $reservation->id->value) {
                    $otherTmp = DocumentStorageFixtures::reservation($tmpDomain, 1024, disk: 'local');
                    expect(fn () => app(BlobStore::class)->put($reservation, $stream, $otherTmp))
                        ->toThrow(ArtifactUnavailable::class, 'Workspace lock is already held');
                } else {
                    $otherDest = DocumentStorageFixtures::reservation($domain, 1024, disk: 'local');
                    expect(fn () => app(BlobStore::class)->put($otherDest, $stream, $tmpReservation))
                        ->toThrow(ArtifactUnavailable::class, 'Workspace lock is already held');
                }
            } finally {
                fclose($stream);
            }

            // Winner's .owner and .lock MUST remain intact and still locked!
            expect(is_file($lockPath))->toBeTrue()
                ->and(WorkspaceLockHandle::isLocked($lockPath))->toBeTrue()
                ->and(is_file($ownerPath))->toBeTrue()
                ->and(json_decode((string) file_get_contents($ownerPath), true))->toBe(['winner' => true, 'pid' => 888888]);
        } finally {
            if ($proc->isRunning()) {
                $proc->signal(SIGKILL);
                $proc->wait();
            }
            @unlink($readyFile);
        }
    }
});

test('брошенный startup-маркер .active без удержанного flock() очищается и освобождает резерв workspace', function (): void {
    $f = new PrepareFixtures;
    $reservation = app(PrepareStorageRepository::class)->reserve($f->context()->lease())->workspace;
    $workspace = app(PrepareWorkspace::class);
    $dir = $workspace->open($reservation);

    // Simulate PHP crash between creating tool-<id>.active ('starting') and spawning Python supervisor:
    // flock() was released by kernel on crash, and no .lock file exists yet.
    $startupMarker = $dir.'/tool-abandoned.active';
    file_put_contents($startupMarker, 'starting');

    // While startup flock() IS held (PHP still in startup handoff), cleanup must NOT delete the workspace.
    $fh = fopen($startupMarker, 'c+');
    expect($fh)->toBeResource()
        ->and(flock($fh, LOCK_EX | LOCK_NB))->toBeTrue();
    expect($workspace->finish($reservation))->toBeFalse()
        ->and(is_dir($dir))->toBeTrue();

    // Release startup flock() (simulating PHP crash/death before Python started): cleanup must succeed!
    flock($fh, LOCK_UN);
    fclose($fh);

    expect($workspace->cleanup($reservation))->toBeTrue()
        ->and(is_dir($dir))->toBeFalse()
        ->and(DB::table('prc_storage_reservations')->where('id', $reservation->id->value)->value('status'))->toBe('cleaned');
});

test('ensureDomain включает active reservation bytes в минимальный floor под domain lock', function (): void {
    $domainId = LedgerFixtures::uuid();
    $key = 'quota.floor.test';
    $capacityRepo = app(StorageCapacityRepository::class);
    $capacityRepo->ensureDomain($domainId, $key, capacity: 1000, highWatermark: 900);

    $res = DocumentStorageFixtures::reservation($domainId, 500);
    app(ProcessTransaction::class)->run(function () use ($capacityRepo, $domainId, $res): void {
        $capacityRepo->lockDomains([$domainId]);
        expect($capacityRepo->reserveLocked($res))->toBeTrue();
    });

    // Accounted durable bytes = 0, but active reservation = 500 -> lowering capacity below 500 must throw!
    expect(fn () => $capacityRepo->ensureDomain($domainId, $key, capacity: 400, highWatermark: 400))
        ->toThrow(LogicException::class, 'active reserved bytes');

    // Lowering to >= 500 succeeds, and authorized writer completes durable transfer cleanly without violating DB check.
    $capacityRepo->ensureDomain($domainId, $key, capacity: 500, highWatermark: 500);
    $tmp = DocumentStorageFixtures::reservation(DocumentStorageFixtures::domain(1000, 'quota-tmp'), 500);
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, str_repeat('Q', 500));
    rewind($stream);
    try {
        $artifact = app(BlobStore::class)->put($res, $stream, $tmp);
    } finally {
        fclose($stream);
    }
    $blob = app(ProcessTransaction::class)->run(function () use ($capacityRepo, $domainId, $artifact) {
        $capacityRepo->lockDomains([$domainId]);

        return app(ArtifactRepository::class)->acquireLocked($artifact);
    });
    expect($blob->sizeBytes)->toBe(500)
        ->and(DB::table('prc_storage_domains')->where('id', $domainId->value)->value('accounted_durable_bytes'))->toBe(500);
});

test('EST-ZIP-XLSX-001.zip распознаётся как zip (NOT xlsx) как под именем bundle.zip, так и bundle.xlsx на local и S3', function (string $diskName, string $filename): void {
    $disk = Storage::fake($diskName);
    $bytes = EstimateSamples::workbookArchive();
    $storagePath = 'docs/'.$filename;
    $disk->put($storagePath, $bytes);

    $version = DocumentVersion::factory()->create([
        'filename' => $filename,
        'extension' => pathinfo($filename, PATHINFO_EXTENSION),
        'mime' => 'application/zip',
        'disk' => $diskName,
        'storage_path' => $storagePath,
        'size_bytes' => strlen($bytes),
    ]);

    $evidence = app(DocumentFormatInspector::class)->inspect($version);
    expect($evidence->reason)->toBeNull()
        ->and($evidence->format)->toBe(DocumentFormat::Zip)
        ->and($evidence->extension)->toBe('zip')
        ->and($evidence->strategy)->toBe(ArchiveStrategy::class);
})->with([
    'local bundle.zip' => ['local', 'bundle.zip'],
    'local bundle.xlsx' => ['local', 'bundle.xlsx'],
    's3 bundle.zip' => ['s3', 'bundle.zip'],
    's3 bundle.xlsx' => ['s3', 'bundle.xlsx'],
]);

test('archiveEntry отклоняет заменённого родителя и скрывает незавершённых children при сбое в середине архива', function (): void {
    $domain = DocumentStorageFixtures::domain(100_000_000, 'f8');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    // 1. Replaced parent head: archiveEntry refuses to publish orphaned children for stale parent version.
    $parent = Document::factory()->create(['extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
    $oldVersion = DocumentVersion::factory()->create(['document_id' => $parent->id]);
    $newVersion = DocumentVersion::factory()->create(['document_id' => $parent->id]);

    $entryPath = PipelineTemporaryFile::create(prefix: 'f8_entry_', extension: 'pdf');
    file_put_contents($entryPath, "%PDF-1.4\n%%EOF");
    Storage::disk('local')->put('imports/f8-child.pdf', "%PDF-1.4\n%%EOF");
    try {
        expect(fn () => app(StoredDocumentWriter::class)->archiveEntry(
            parent: $parent,
            parentVersion: $oldVersion,
            entryPath: 'orphaned.pdf',
            ordinal: 0,
            attributes: [
                'filename' => 'orphaned.pdf',
                'mime' => 'application/pdf',
                'disk' => 'local',
                'storage_path' => 'imports/f8-child.pdf',
                'content_hash' => hash('sha256', "%PDF-1.4\n%%EOF"),
                'size_bytes' => strlen("%PDF-1.4\n%%EOF"),
            ],
        ))->toThrow(DocumentHeadChanged::class);
        expect(DocumentVersion::query()->where('parent_version_id', $oldVersion->id)->count())->toBe(0);
    } finally {
        @unlink($entryPath);
    }

    // 2. Mid-archive failure: partial children are NEVER eligible for missingPreparationDocumentIds()
    //    before parent expansion finalizes, and are hidden if parent turns Unprocessable.
    $worksRepo = app(DocumentWorkRepository::class);
    $archiveParent = Document::factory()->create(['extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
    $archiveParentVersion = DocumentVersion::factory()->create(['document_id' => $archiveParent->id]);
    $partialChild = app(StoredDocumentWriter::class)->archiveEntry(
        parent: $archiveParent,
        parentVersion: $archiveParentVersion,
        entryPath: 'part1.pdf',
        ordinal: 0,
        attributes: [
            'filename' => 'part1.pdf',
            'mime' => 'application/pdf',
            'disk' => 'local',
            'storage_path' => 'imports/f8-child.pdf',
            'content_hash' => hash('sha256', "%PDF-1.4\n%%EOF"),
            'size_bytes' => strlen("%PDF-1.4\n%%EOF"),
        ],
    );

    // Parent is still 'downloaded' (expansion has not finalized cleanly) -> child must NOT appear!
    expect($worksRepo->missingPreparationDocumentIds())->not->toContain($partialChild->document_id);

    // When a later member fails and PrepareFinalizer marks parent Unprocessable, partial child is hidden.
    ExecutionFixtures::authority([StageCode::Prepare]);
    $policy = app(PreparePolicy::class);
    $workId = new WorkId(LedgerFixtures::uuid());
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workId,
        input: new PrepareInput($archiveParentVersion->id, $policy->hash),
        inputRevision: 1,
        intentId: null,
        cohortKey: 'manual',
        platformId: $archiveParent->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    $lease = FinalizeFixtures::running($workId);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));
    $outcome = new StageSucceeded(new UnprocessableDocumentResult(
        head: new DocumentHead($archiveParent->id, 1, $archiveParentVersion->id),
        reason: UnprocessableReason::ArchiveUnsupported,
        detail: 'member 2 corrupt',
    ));
    expect(app(WorkFinalizer::class)->finish($lease, $outcome)->status)->toBe(CompletionStatus::Applied)
        ->and($worksRepo->missingPreparationDocumentIds())->not->toContain($partialChild->document_id)
        ->and(Document::query()->findOrFail($partialChild->document_id)->removed_at)->not->toBeNull();
});

test('два конкурентных вложенных sibling-архива не могут совместно превысить root maxEntries/maxTotalBytes', function (): void {
    $domain = DocumentStorageFixtures::domain(100_000_000, 'f9-sibling');
    $domainKey = (string) DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key');
    $diskRoot = Storage::disk('local')->path('');

    $rootDoc = Document::factory()->create(['extension' => 'zip', 'archive_depth' => 1, 'status' => DocumentStatus::Expanded]);
    $rootRev = DocumentStorageFixtures::observe(
        new DocumentHead($rootDoc->id, 1, null),
        DocumentStorageFixtures::upload(p35BuildZipBytes(['placeholder.txt' => 'x']), $domain),
        new SourceDocumentMetadata('root.zip', 'application/zip', detectedExtension: 'zip'),
    );
    $rootVersion = DocumentVersion::query()->findOrFail($rootRev->id);

    $sibZipBytes = p35BuildZipBytes([
        'one.txt' => str_repeat('A', 60),
        'two.txt' => str_repeat('B', 60),
    ]);
    $sib1Doc = Document::factory()->create(['parent_document_id' => $rootDoc->id, 'archive_depth' => 1, 'extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
    $sib1Rev = DocumentStorageFixtures::observe(
        new DocumentHead($sib1Doc->id, 1, null),
        DocumentStorageFixtures::upload($sibZipBytes, $domain),
        new SourceDocumentMetadata('sib1.zip', 'application/zip', parentVersionId: $rootVersion->id, normalizedEntryPath: 'sib1.zip', childOrdinal: 0, detectedExtension: 'zip'),
    );
    $sib2Doc = Document::factory()->create(['parent_document_id' => $rootDoc->id, 'archive_depth' => 1, 'extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
    $sib2Rev = DocumentStorageFixtures::observe(
        new DocumentHead($sib2Doc->id, 1, null),
        DocumentStorageFixtures::upload($sibZipBytes, $domain),
        new SourceDocumentMetadata('sib2.zip', 'application/zip', parentVersionId: $rootVersion->id, normalizedEntryPath: 'sib2.zip', childOrdinal: 1, detectedExtension: 'zip'),
    );

    // Root currently has 2 entries (sib1, sib2). Setting max_files = 4 allows ONLY 2 more entries total
    // across both concurrent siblings (NOT 2 + 2 = 4 more)!
    $workerCode = <<<'PHP'
        [$docId, $verId, $zipBytesB64, $domainKey, $diskRoot] = unserialize(base64_decode('%s'), ['allowed_classes' => false]);
        config([
            'filesystems.disks.local.root' => $diskRoot,
            'documents.disk' => 'local',
            'documents.prepare.durable_domain' => $domainKey,
            'ai.prepare.archive.max_files' => 4,
            'ai.prepare.archive.max_total_mb' => 10,
        ]);
        \Illuminate\Support\Facades\Storage::forgetDisk('local');
        $doc = \App\Models\Procurement\Document\Document::query()->findOrFail($docId);
        $ver = \App\Models\Procurement\Document\DocumentVersion::query()->findOrFail($verId);
        $localArchive = \App\Support\Files\PipelineTemporaryFile::create('sib_arc_', 'zip');
        $extractDir = \App\Support\Files\PipelineTemporaryFile::createDirectory('sib_ext_');
        file_put_contents($localArchive, base64_decode($zipBytesB64));
        try {
            $res = app(\App\Services\Procurement\Prepare\Strategies\ArchiveStrategy::class)->expandLocalArchive(
                document: $doc,
                version: $ver,
                localArchive: $localArchive,
                archiveFormat: 'zip',
                extractDirectory: $extractDir,
            );
            return ['status' => 'ok', 'count' => count($res['childDocumentIds'])];
        } catch (\App\Services\Procurement\Prepare\Archive\ArchiveValidationException $e) {
            return ['status' => 'budget_exceeded', 'message' => $e->getMessage()];
        } finally {
            @unlink($localArchive);
            \App\Support\Files\PipelineTemporaryFile::deleteDirectory($extractDir);
        }
        PHP;

    $results = ConcurrentTransactions::concurrently([
        's1' => sprintf($workerCode, base64_encode(serialize([$sib1Doc->id, $sib1Rev->id, base64_encode($sibZipBytes), $domainKey, $diskRoot]))),
        's2' => sprintf($workerCode, base64_encode(serialize([$sib2Doc->id, $sib2Rev->id, base64_encode($sibZipBytes), $domainKey, $diskRoot]))),
    ]);

    [$totalCount, $totalBytes] = ArchiveWorkspaceHelper::treeUsage($rootVersion->id);
    expect($totalCount)->toBeLessThanOrEqual(4)
        ->and(array_column($results, 'status'))->toContain('budget_exceeded');
});

test('исчерпание time-slice при распаковке архива сохраняет nextOrdinal в checkpoint и продолжает с него без повторной распаковки', function (): void {
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    $pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
    $zipBytes = p35BuildZipBytes([
        '01_first.pdf' => $pdfBytes,
        '02_second.pdf' => $pdfBytes."\n%2",
        '03_third.pdf' => $pdfBytes."\n%3",
    ]);

    $doc = Document::factory()->create(['extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
    $rev = DocumentStorageFixtures::observe(
        new DocumentHead($doc->id, 1, null),
        DocumentStorageFixtures::upload($zipBytes, $domain),
        new SourceDocumentMetadata('sliced.zip', 'application/zip', detectedExtension: 'zip'),
    );
    $policy = app(PreparePolicy::class);
    $workId = new WorkId(LedgerFixtures::uuid());
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workId,
        input: new PrepareInput($rev->id, $policy->hash),
        inputRevision: $rev->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: $doc->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    // Wrap ArchiveExtractor to throw OperationBudgetExceeded on the 2nd entry during delivery 1,
    // and track every entry path extracted across both deliveries!
    $extractedPaths = [];
    $baseExtractor = app(ArchiveExtractor::class);
    $countingStrategy = new class($baseExtractor, $extractedPaths)
    {
        public bool $interruptOnSecond = true;

        /** @var list<string> */
        public array $extracted = [];

        public function __construct(
            private ArchiveExtractor $real,
            array &$ignored,
        ) {}

        public function makeAdapter(): ZipArchiveAdapter
        {
            return new ZipArchiveAdapter;
        }
    };
    $trackingAdapter = new class($countingStrategy) implements ArchiveFormatAdapter
    {
        private int $count = 0;

        private ZipArchiveAdapter $inner;

        public function __construct(private object $state)
        {
            $this->inner = new ZipArchiveAdapter;
        }

        public function format(): string
        {
            return $this->inner->format();
        }

        public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
        {
            return $this->inner->listEntries($archivePath, $deadlineAt, $workspaceDirectory, $maxEntries, $execution);
        }

        public function extractEntry(
            string $archivePath,
            ArchiveEntry $entry,
            string $targetPath,
            ArchiveBudget $budget,
            int &$totalBytes,
            ?float $deadlineAt = null,
            ?string $workspaceDirectory = null,
            ?ExecutionContext $execution = null,
        ): void {
            $this->inner->extractEntry($archivePath, $entry, $targetPath, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
        }

        public function extractEntries(
            string $archivePath,
            array $entries,
            Closure $onEntry,
            ArchiveBudget $budget,
            int &$totalBytes,
            ?float $deadlineAt = null,
            ?string $workspaceDirectory = null,
            ?ExecutionContext $execution = null,
        ): void {
            $this->inner->extractEntries(
                $archivePath,
                $entries,
                function (ArchiveEntry $entry, Closure $writeTo) use ($onEntry): void {
                    if ($this->state->interruptOnSecond && ++$this->count === 2) {
                        throw OperationBudgetExceeded::forOperation('распаковка архива', 0, 1);
                    }
                    $this->state->extracted[] = $entry->path;
                    $onEntry($entry, $writeTo);
                },
                $budget,
                $totalBytes,
                $deadlineAt,
                $workspaceDirectory,
                $execution,
            );
        }
    };
    app()->instance(ArchiveExtractor::class, new ArchiveExtractor(new BoundedToolProcess, zip: $trackingAdapter));

    $handler = app()->makeWith(PrepareHandler::class, ['tools' => new StubPdfTools(1)]);
    $ctx1 = new ExecutionContext(
        FinalizeFixtures::running($workId),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(240), Duration::seconds(360),
        Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
    );
    $outcome1 = $handler->execute(new PrepareInput($rev->id, $policy->hash), $ctx1);
    expect($outcome1)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome1->reason)->toBe(DeferralReason::SliceExhausted)
        ->and($countingStrategy->extracted)->toBe(['01_first.pdf'])
        ->and(app(WorkFinalizer::class)->finish($ctx1->lease(), $outcome1)->status)->toBe(CompletionStatus::Applied);

    // Checkpoint must persist archiveNextOrdinal = 1!
    $savedCheckpoint = $ctx1->lease()->checkpoint?->stageProgress;
    expect($savedCheckpoint)->toBeInstanceOf(PrepareOcrCheckpoint::class)
        ->and($savedCheckpoint?->archiveNextOrdinal)->toBe(1);

    // Delivery 2: resumes from ordinal 1 and NEVER re-extracts '01_first.pdf'!
    $countingStrategy->interruptOnSecond = false;
    $ctx2 = new ExecutionContext(
        FinalizeFixtures::rerun($workId),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(240), Duration::seconds(360),
        Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
    );
    $outcome2 = $handler->execute(new PrepareInput($rev->id, $policy->hash), $ctx2);
    expect($outcome2)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome2->result)->toBeInstanceOf(ExpandedArchiveResult::class)
        ->and($countingStrategy->extracted)->toBe(['01_first.pdf', '02_second.pdf', '03_third.pdf'])
        ->and(app(WorkFinalizer::class)->finish($ctx2->lease(), $outcome2)->status)->toBe(CompletionStatus::Applied)
        ->and(DocumentVersion::query()->where('parent_version_id', $rev->id)->orderBy('child_ordinal')->pluck('archive_entry_path')->all())
        ->toBe(['01_first.pdf', '02_second.pdf', '03_third.pdf'])
        ->and(count($outcome2->result->expandedChildDocumentIds))->toBe(3);

    app()->forgetInstance(ArchiveExtractor::class);
});

test('DocumentCatalogRepository::reconcile() отвязывает осиротевших потомков архива при снятии или обновлении родителя', function (): void {
    $procurement = Procurement::factory()->create();
    $parent = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
    ]);
    $parentV1 = DocumentVersion::factory()->create(['document_id' => $parent->id]);
    $child = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $parent->id,
        'archive_depth' => 1,
    ]);
    $childV1 = DocumentVersion::factory()->create([
        'document_id' => $child->id,
        'parent_version_id' => $parentV1->id,
        'archive_entry_path' => 'inner.zip',
        'normalized_entry_path' => 'inner.zip',
        'child_ordinal' => 0,
    ]);
    $grandchild = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $child->id,
        'archive_depth' => 2,
    ]);
    DocumentVersion::factory()->create([
        'document_id' => $grandchild->id,
        'parent_version_id' => $childV1->id,
        'archive_entry_path' => 'leaf.pdf',
        'normalized_entry_path' => 'leaf.pdf',
        'child_ordinal' => 0,
    ]);

    foreach ([$parent->id, $child->id, $grandchild->id] as $docId) {
        DB::insert(
            'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at) VALUES (?, ?, clock_timestamp())',
            [$procurement->id, $docId],
        );
    }

    $catalog = app(DocumentCatalogRepository::class);

    // 1. While parent is active on parentV1, reconcile([$parent->id]) preserves parent, child, and grandchild.
    DB::transaction(fn () => $catalog->reconcile($procurement->id, [$parent->id]));
    expect(DB::table('prc_procurement_documents')
        ->where('procurement_id', $procurement->id)
        ->whereNull('removed_at')
        ->pluck('document_id')->all())->toEqualCanonicalizing([$parent->id, $child->id, $grandchild->id]);

    // 2. When parent updates to parentV2 (without child/grandchild belonging to parentV2), stale descendants are unlinked!
    DocumentVersion::factory()->create(['document_id' => $parent->id]);
    DB::transaction(fn () => $catalog->reconcile($procurement->id, [$parent->id]));
    expect(DB::table('prc_procurement_documents')
        ->where('procurement_id', $procurement->id)
        ->whereNull('removed_at')
        ->pluck('document_id')->all())->toBe([$parent->id]);

    // 3. Re-attach child/grandchild to current version and then drop parent completely -> all 3 unlinked + DocumentRemoved events.
    $parentCurrentV = DocumentVersion::factory()->create(['document_id' => $parent->id]);
    $childV2 = DocumentVersion::factory()->create([
        'document_id' => $child->id,
        'parent_version_id' => $parentCurrentV->id,
        'archive_entry_path' => 'inner-v2.zip',
        'normalized_entry_path' => 'inner-v2.zip',
        'child_ordinal' => 0,
    ]);
    $grandchild2 = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $child->id,
        'archive_depth' => 2,
    ]);
    DocumentVersion::factory()->create([
        'document_id' => $grandchild2->id,
        'parent_version_id' => $childV2->id,
        'archive_entry_path' => 'leaf-v2.pdf',
        'normalized_entry_path' => 'leaf-v2.pdf',
        'child_ordinal' => 0,
    ]);
    DB::table('prc_procurement_documents')->where('procurement_id', $procurement->id)->whereIn('document_id', [$child->id])->update(['removed_at' => null]);
    DB::insert('INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at) VALUES (?, ?, clock_timestamp())', [$procurement->id, $grandchild2->id]);

    DB::transaction(fn () => $catalog->reconcile($procurement->id, []));
    expect(DB::table('prc_procurement_documents')
        ->where('procurement_id', $procurement->id)
        ->whereNull('removed_at')
        ->count())->toBe(0)
        ->and(ProcurementEvent::query()
            ->where('procurement_id', $procurement->id)
            ->where('event_type', ProcurementEventType::DocumentRemoved->value)
            ->count())->toBeGreaterThanOrEqual(3);
});

test('SIGKILL Python-супервизора без stop-receipt сохраняет workspace пока жив потомок, а пустой .active не принимается за starting', function (): void {
    $f = new PrepareFixtures;
    $reservation = app(PrepareStorageRepository::class)->reserve($f->context()->lease())->workspace;
    $workspace = app(PrepareWorkspace::class);
    $dir = $workspace->open($reservation);

    // an unlocked empty .active file MUST fail closed (never treated as 'starting').
    file_put_contents($dir.'/tool-corrupt-empty.active', '');
    expect($workspace->cleanup($reservation))->toBeFalse()
        ->and(is_dir($dir))->toBeTrue();
    @unlink($dir.'/tool-corrupt-empty.active');

    // run real tool_supervisor.py via PHP proc_open in background with a child sleeping 1.2s;
    // SIGKILL the supervisor while child is running -> .lock is released by kernel, .active has supervised + pgid, no .stopped.
    $controlDir = PipelineTemporaryFile::createDirectory('r2_1_ctl_');
    $toolId = 'tool-r21-'.bin2hex(random_bytes(4));
    $receipt = $controlDir.'/'.$toolId;
    $activeMarker = $dir.'/'.$toolId.'.active';
    $lockFile = $dir.'/'.$toolId.'.lock';
    $startedFile = $receipt.'.started';
    $stopReceipt = $dir.'/'.$toolId.'.stopped';

    $supervisor = new SymfonyProcess(
        [
            'python3',
            app_path('Services/Procurement/Prepare/Tools/tool_supervisor.py'),
            $receipt,
            '30',
            '10485760',
            '1073741824',
            '20',
            "--active-marker={$activeMarker}",
            "--lock-file={$lockFile}",
            "--started-file={$startedFile}",
            "--stop-receipt={$stopReceipt}",
            'python3',
            '-c',
            'import time; time.sleep(1.5)',
        ],
        $dir,
    );
    $supervisor->start();
    try {
        $waitUntil = microtime(true) + 5.0;
        $hasPgid = false;
        while (microtime(true) < $waitUntil) {
            if (is_file($activeMarker)) {
                $meta = json_decode((string) @file_get_contents($activeMarker), true);
                if (is_array($meta) && is_int($meta['pgid'] ?? null) && $meta['pgid'] > 0) {
                    $hasPgid = true;

                    break;
                }
            }
            usleep(20_000);
        }
        expect($hasPgid)->toBeTrue()
            ->and(WorkspaceLockHandle::isLocked($lockFile))->toBeTrue();

        // SIGKILL the supervisor directly before it can reap the child or write stop receipt!
        $supervisor->signal(SIGKILL);
        $supervisor->wait();

        // PHP finishes its own workspace handle, kernel released .lock, no .stopped exists,
        // AND child pgid is still running -> workspace MUST be preserved!
        expect($workspace->finish($reservation))->toBeFalse()
            ->and(WorkspaceLockHandle::isLocked($lockFile))->toBeFalse()
            ->and(is_file($stopReceipt))->toBeFalse()
            ->and($workspace->cleanup($reservation))->toBeFalse()
            ->and(is_dir($dir))->toBeTrue()
            ->and(DB::table('prc_storage_reservations')->where('id', $reservation->id->value)->value('status'))->toBe('writing');

        // Once the descendant exits and is reaped, reconciliation confirms group stop and cleans up!
        $cleanupUntil = microtime(true) + 5.0;
        $cleaned = false;
        while (microtime(true) < $cleanupUntil) {
            if ($workspace->cleanup($reservation)) {
                $cleaned = true;

                break;
            }
            usleep(50_000);
        }
        expect($cleaned)->toBeTrue()
            ->and(is_dir($dir))->toBeFalse()
            ->and(DB::table('prc_storage_reservations')->where('id', $reservation->id->value)->value('status'))->toBe('cleaned');
    } finally {
        if ($supervisor->isRunning()) {
            $supervisor->signal(SIGKILL);
            $supervisor->wait();
        }
        PipelineTemporaryFile::deleteDirectory($controlDir);
    }
});

test('второй putStored() и повторный временный spool при активном writing не переводят его в staged и не затирают .owner', function (): void {
    $domain = DocumentStorageFixtures::domain(1_000_000, 'r2-2-4-dur');
    $tmpDomain = DocumentStorageFixtures::domain(1_000_000, 'r2-2-4-tmp');
    $blobs = app(BlobStore::class);
    $capacity = app(StorageCapacityRepository::class);
    $workspace = app(PrepareWorkspace::class);

    // 1. Remote S3 putStored(): second writer failing beginWrite() MUST NOT flip first writer's 'writing' reservation to 'staged'.
    $s3 = Mockery::mock(Storage::fake('r2-s3-stored'))->makePartial();
    $s3->shouldReceive('getAdapter')->andReturn(Mockery::mock(FlysystemAdapter::class));
    Storage::set('r2-s3-stored', $s3);
    config(['filesystems.disks.r2-s3-stored' => ['driver' => 's3', 'http' => ['timeout' => 15]]]);

    $s3Res = $capacity->reserveStoredUpload('r2-s3-stored', 16);
    $capacity->beginWrite($s3Res); // First writer holds active 'writing' claim.
    $payload = str_repeat('Z', 16);
    $s3Stream = fopen('php://memory', 'w+b');
    fwrite($s3Stream, $payload);
    rewind($s3Stream);
    try {
        expect(fn () => $blobs->put(
            new StoredBlobUpload($s3Res, ContentHash::of($payload), 16),
            $s3Stream,
        ))->toThrow(LogicException::class, 'Upload already claimed');

        expect(DB::table('prc_storage_reservations')->where('id', $s3Res->id->value)->value('status'))->toBe('writing');
    } finally {
        fclose($s3Stream);
    }

    // 2. Local putStored(): dead writer in 'writing' with .owner proof (unlocked) -> second putStored() preserves .owner and 'writing'!
    $localRes = $capacity->reserveStoredUpload('local', 16);
    $capacity->beginWrite($localRes);
    $localDisk = Storage::disk('local');
    $localOwnerPath = $localDisk->path($localRes->objectKey()).'.owner';
    $originalOwner = json_encode(['dead_writer' => true, 'pid' => 777771], JSON_THROW_ON_ERROR);
    @mkdir(dirname($localOwnerPath), 0700, true);
    file_put_contents($localOwnerPath, $originalOwner);
    $localStream = fopen('php://memory', 'w+b');
    fwrite($localStream, $payload);
    rewind($localStream);
    try {
        expect(fn () => $blobs->put(
            new StoredBlobUpload($localRes, ContentHash::of($payload), 16),
            $localStream,
        ))->toThrow(LogicException::class, 'Upload already claimed');

        expect(DB::table('prc_storage_reservations')->where('id', $localRes->id->value)->value('status'))->toBe('writing')
            ->and(is_file($localOwnerPath))->toBeTrue()
            ->and(file_get_contents($localOwnerPath))->toBe($originalOwner);
    } finally {
        fclose($localStream);
    }

    // 3. Temporary spool in BlobStore::put(): dead writer in 'writing' with .owner proof -> second put() preserves .owner and 'writing'!
    $destRes = DocumentStorageFixtures::reservation($domain, 64, disk: 'local', phase: StoragePhase::Download);
    $deadTmpRes = DocumentStorageFixtures::reservation($tmpDomain, 64, disk: 'local', phase: StoragePhase::Download);
    $capacity->beginWrite($deadTmpRes);
    $tmpOwnerPath = $localDisk->path($deadTmpRes->objectKey()).'.owner';
    $tmpOriginalOwner = json_encode(['dead_spool' => true, 'pid' => 777772], JSON_THROW_ON_ERROR);
    @mkdir(dirname($tmpOwnerPath), 0700, true);
    file_put_contents($tmpOwnerPath, $tmpOriginalOwner);

    $spoolStream = fopen('php://memory', 'w+b');
    fwrite($spoolStream, $payload);
    rewind($spoolStream);
    try {
        expect(fn () => $blobs->put($destRes, $spoolStream, $deadTmpRes))
            ->toThrow(LogicException::class, 'Upload already claimed');

        expect(DB::table('prc_storage_reservations')->where('id', $deadTmpRes->id->value)->value('status'))->toBe('writing')
            ->and(is_file($tmpOwnerPath))->toBeTrue()
            ->and(file_get_contents($tmpOwnerPath))->toBe($tmpOriginalOwner)
            ->and(DB::table('prc_storage_reservations')->where('id', $destRes->id->value)->value('status'))->toBe('reserved');
    } finally {
        fclose($spoolStream);
        @unlink($localOwnerPath);
        @unlink($localDisk->path($localRes->objectKey()).'.lock');
        @unlink($tmpOwnerPath);
        @unlink($localDisk->path($deadTmpRes->objectKey()).'.lock');
    }
});

test('DocumentPreparer -> ArchiveStrategy::process() сохраняет managed workspace с localArchive при ToolCleanupUnconfirmed до подтверждения остановки', function (): void {
    Storage::fake('s3');
    $rarBytes = "Rar!\x1a\x07\x01\x00".str_repeat('R', 64);
    $doc = Document::factory()->create(['extension' => 'rar', 'status' => DocumentStatus::Downloaded]);
    Storage::disk('s3')->put('docs/unconfirmed.rar', $rarBytes);
    $ver = DocumentVersion::factory()->create([
        'document_id' => $doc->id,
        'filename' => 'unconfirmed.rar',
        'extension' => 'rar',
        'mime' => 'application/vnd.rar',
        'disk' => 's3',
        'storage_path' => 'docs/unconfirmed.rar',
        'content_hash' => hash('sha256', $rarBytes),
        'size_bytes' => strlen($rarBytes),
    ]);

    $capturedWs = null;
    $unconfirmedRar = new class($capturedWs) implements ArchiveFormatAdapter
    {
        public function __construct(private ?string &$capturedWs) {}

        public function format(): string
        {
            return 'rar';
        }

        public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
        {
            $this->capturedWs = $workspaceDirectory;
            expect($workspaceDirectory)->toBeString()->not->toBe('')
                ->and(dirname($archivePath))->toBe($workspaceDirectory)
                ->and(is_file($archivePath))->toBeTrue();

            file_put_contents($workspaceDirectory.'/tool-sync.active', 'unconfirmed');

            throw new ToolCleanupUnconfirmed('sync rar cleanup unconfirmed');
        }

        public function extractEntry(string $archivePath, ArchiveEntry $entry, string $targetPath, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void {}

        public function extractEntries(string $archivePath, array $entries, Closure $onEntry, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void {}
    };
    app()->instance(ArchiveExtractor::class, new ArchiveExtractor(new BoundedToolProcess, rar: $unconfirmedRar));

    try {
        expect(fn () => app(DocumentPreparer::class)->prepare($doc, $ver))
            ->toThrow(ToolCleanupUnconfirmed::class);

        expect($capturedWs)->toBeString()
            ->and(is_dir((string) $capturedWs))->toBeTrue()
            ->and(glob($capturedWs.'/source.*'))->not->toBe([])
            ->and(PrepareWorkspace::directoryHasActiveTools((string) $capturedWs))->toBeTrue();

        // Aging past purge threshold MUST NOT delete workspace while stop is unconfirmed!
        touch((string) $capturedWs, time() - 7200);
        PipelineTemporaryFile::purgeOlderThan(60);
        expect(is_dir((string) $capturedWs))->toBeTrue();

        // Once supervisor writes stop receipt and removes 'unconfirmed', purge cleans up!
        @unlink($capturedWs.'/tool-sync.active');
        file_put_contents($capturedWs.'/tool-sync.stopped', json_encode(['stopped' => true], JSON_THROW_ON_ERROR));
        touch((string) $capturedWs, time() - 7200);
        PipelineTemporaryFile::purgeOlderThan(60);
        expect(is_dir((string) $capturedWs))->toBeFalse();
    } finally {
        app()->forgetInstance(ArchiveExtractor::class);
        if (is_string($capturedWs) && is_dir($capturedWs)) {
            PipelineTemporaryFile::deleteDirectory($capturedWs);
        }
    }
});

test('DownloadHandler передаёт local spool path в DocumentExtensionDetector::fromContent() и сохраняет zip для EST-ZIP-XLSX-001.zip под именем bundle.xlsx', function (): void {
    PermitFixtures::clean();
    DocumentStorageFixtures::reset();
    ExecutionFixtures::authority([StageCode::Download]);

    $zipBytes = EstimateSamples::workbookArchive();
    $platform = Platform::factory()->create(['code' => 'r2_dl_'.bin2hex(random_bytes(4))]);
    $registry = Registry::factory()->create(['platform_id' => $platform->id]);
    $procurement = Procurement::factory()->create(['platform_id' => $platform->id, 'registry_id' => $registry->id]);
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $platform->id,
        'title' => 'bundle.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Discovered,
    ]);
    $domain = DocumentStorageFixtures::domain(1_000_000, 'r2-dl-dur');
    $tmp = DocumentStorageFixtures::domain(3_000_000, 'r2-dl-tmp');
    config()->set('documents.download', [
        'max_bytes' => 524_288,
        'revalidation_seconds' => 60,
        'durable_domain' => DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'),
        'temporary_domain' => DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'),
        'disk' => 'local',
        'temporary_disk' => 'local',
    ]);

    $workId = new WorkId(LedgerFixtures::uuid());
    $intentId = LedgerFixtures::uuid();
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workId,
        input: new DownloadInput($doc->id, $intentId, 1, LedgerFixtures::hash('dl-policy')),
        inputRevision: 1,
        intentId: null,
        cohortKey: 'manual',
        platformId: $platform->id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'manual');

    Storage::disk('local')->put('transport/bundle.bin', $zipBytes);
    $binary = new BinaryBodyArtifact(
        new ArtifactRef('local', 'transport/bundle.bin', ContentHash::of($zipBytes)),
        strlen($zipBytes),
    );
    $targetId = LedgerFixtures::uuid();
    $plan = new DocumentFetchPlan(
        new OutboundRequestPlan(
            LedgerFixtures::uuid(),
            $targetId,
            'GET',
            new SafeUrl('https://example.test/bundle.xlsx'),
            TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]),
            TrafficClass::Download,
            IdempotencyClass::ReadOnly,
        ),
        'bundle.xlsx',
    );
    $access = new class($plan) implements DocumentAccessResolver
    {
        public function __construct(private DocumentFetchPlan $plan) {}

        public function resolve(DownloadInput $input, ExecutionContext $execution, bool $refresh = false): DocumentFetchPlan
        {
            return $this->plan;
        }
    };
    $outbound = new class($binary) implements PlatformOutbound
    {
        public function __construct(private BinaryBodyArtifact $binary) {}

        public function execute(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context, HttpRequestPayload $payload = new HttpRequestPayload): TransportOutcome
        {
            return new TransportSucceeded(new ResponseEnvelope(
                200,
                ['Content-Type' => ['application/zip'], 'Content-Disposition' => ['attachment; filename="bundle.xlsx"']],
                $this->binary,
                $this->binary->bytes,
                $this->binary->bytes,
            ));
        }
    };

    $handler = app()->makeWith(DownloadHandler::class, ['access' => $access, 'outbound' => $outbound]);
    $ctx = new ExecutionContext(
        FinalizeFixtures::running($workId),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(240), Duration::seconds(360),
        Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
    );

    $outcome = $handler->execute(new DownloadInput($doc->id, $intentId, 1, LedgerFixtures::hash('dl-policy')), $ctx);
    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result->metadata->filename)->toBe('bundle.xlsx')
        ->and($outcome->result->metadata->detectedExtension)->toBe('zip');
});

test('PrepareHandler сначала проверяет admission и резервирует workspace, затем скачивает S3-объект ровно 1 раз без утечки inspect_*.bin', function (): void {
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    $s3Base = Storage::fake('r2-8-s3');
    $readCount = 0;
    $s3Spy = Mockery::mock($s3Base)->makePartial();
    $s3Spy->shouldReceive('getAdapter')->andReturn(Mockery::mock(FlysystemAdapter::class));
    $s3Spy->shouldReceive('readStream')->andReturnUsing(function (string $path) use ($s3Base, &$readCount) {
        $readCount++;

        return $s3Base->readStream($path);
    });
    Storage::set('r2-8-s3', $s3Spy);

    $zipBytes = EstimateSamples::workbookArchive();
    $s3Key = 'documents/r2-8/bundle.xlsx';
    $s3Base->put($s3Key, $zipBytes);

    $doc = Document::factory()->create(['extension' => 'xlsx', 'status' => DocumentStatus::Downloaded]);
    $blobId = LedgerFixtures::uuid();
    $hash = ContentHash::of($zipBytes);
    app(ProcessTransaction::class)->run(function () use ($domain, $blobId, $hash, $s3Key, $zipBytes): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        DB::insert(
            "INSERT INTO prc_document_blobs(id,storage_domain_id,content_hash,size_bytes,disk,object_key,verified_at)
             VALUES (?,?,decode(?,'hex'),?,'r2-8-s3',?,clock_timestamp())",
            [$blobId->value, $domain->value, $hash->hex, strlen($zipBytes), $s3Key],
        );
        DB::update('UPDATE prc_storage_domains SET accounted_durable_bytes = accounted_durable_bytes + ? WHERE id = ?', [strlen($zipBytes), $domain->value]);
    });
    $ver = DocumentVersion::factory()->create([
        'document_id' => $doc->id,
        'blob_id' => $blobId->value,
        'content_hash' => $hash->hex,
        'size_bytes' => strlen($zipBytes),
        'filename' => 'bundle.xlsx',
        'extension' => 'xlsx',
        'mime' => 'application/zip',
        'disk' => 'r2-8-s3',
        'storage_path' => $s3Key,
    ]);

    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));
    $policy = app(PreparePolicy::class);
    $workId = new WorkId(LedgerFixtures::uuid());
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workId,
        input: new PrepareInput($ver->id, $policy->hash),
        inputRevision: $doc->refresh()->head_generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: $doc->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    $handler = app()->makeWith(PrepareHandler::class, ['tools' => new StubPdfTools(1)]);

    // 1. When remaining slice < chainSeconds + reserveSeconds, PrepareHandler defers SliceExhausted with ZERO S3 reads!
    $shortCtx = new ExecutionContext(
        FinalizeFixtures::running($workId),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(100), Duration::seconds(360),
        Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
    );
    $shortOutcome = $handler->execute(new PrepareInput($ver->id, $policy->hash), $shortCtx);
    expect($shortOutcome)->toBeInstanceOf(StageDeferred::class)
        ->and($shortOutcome->reason)->toBe(DeferralReason::SliceExhausted)
        ->and($readCount)->toBe(0)
        ->and(app(WorkFinalizer::class)->finish($shortCtx->lease(), $shortOutcome)->status)->toBe(CompletionStatus::Applied);

    // 2. With full slice, PrepareHandler reserves workspace FIRST and downloads S3 object ONCE (never twice!).
    $inspectBefore = glob(sys_get_temp_dir().'/agelto-pipeline/inspect_*') ?: [];
    $fullCtx = new ExecutionContext(
        FinalizeFixtures::rerun($workId),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(240), Duration::seconds(360),
        Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
    );
    $fullOutcome = $handler->execute(new PrepareInput($ver->id, $policy->hash), $fullCtx);
    $inspectAfter = glob(sys_get_temp_dir().'/agelto-pipeline/inspect_*') ?: [];

    expect($fullOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($fullOutcome->result)->toBeInstanceOf(ExpandedArchiveResult::class)
        ->and($readCount)->toBe(1)
        ->and($inspectAfter)->toBe($inspectBefore)
        ->and(DB::table('prc_storage_reservations')->where('work_id', $workId->value->value)->where('status', '!=', 'cleaned')->count())->toBe(0)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->whereNotIn('status', ['cleaned', 'transferred'])->count())->toBe(0);
});

test('пустой архив и отсутствующие в БД вложения не получают expanded', function (): void {
    $domain = DocumentStorageFixtures::domain(100_000_000, 'r2-9');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    $procurement = Procurement::factory()->create();
    $parent = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'extension' => 'zip',
        'status' => DocumentStatus::Downloaded,
    ]);
    $parentVer = DocumentStorageFixtures::observe(
        new DocumentHead($parent->id, 1, null),
        DocumentStorageFixtures::upload(p35BuildZipBytes(['part1.pdf' => "%PDF-1.4\n%%EOF"]), $domain),
        new SourceDocumentMetadata('retry.zip', 'application/zip', detectedExtension: 'zip'),
    );
    DB::insert(
        'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at) VALUES (?, ?, clock_timestamp())',
        [$procurement->id, $parent->id],
    );

    foreach ([[], [123456789]] as $ids) {
        DB::transaction(fn () => app(PrepareFinalizer::class)->storeResult(
            new PrepareInput($parentVer->id, app(PreparePolicy::class)->hash),
            new ExpandedArchiveResult(new DocumentHead($parent->id, 2, $parentVer->id), $ids, 1),
        ));
        expect($parent->refresh()->status)->toBe(DocumentStatus::Unprocessable)
            ->and($parent->last_error)->toContain('archive_members_mismatch', 'skipped=1');
    }
});

test('после Unprocessable-попытки успешный ретрай родительского архива реактивирует children, их prc_procurement_documents и планирует Prepare', function (): void {
    $domain = DocumentStorageFixtures::domain(100_000_000, 'r2-9');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    $procurement = Procurement::factory()->create();
    $parent = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'extension' => 'zip',
        'status' => DocumentStatus::Downloaded,
    ]);
    $parentVer = DocumentStorageFixtures::observe(
        new DocumentHead($parent->id, 1, null),
        DocumentStorageFixtures::upload(p35BuildZipBytes(['part1.pdf' => "%PDF-1.4\n%%EOF"]), $domain),
        new SourceDocumentMetadata('retry.zip', 'application/zip', detectedExtension: 'zip'),
    );
    DB::insert(
        'INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at) VALUES (?, ?, clock_timestamp())',
        [$procurement->id, $parent->id],
    );

    // Attempt 1: partial child part1.pdf was committed, then parent was marked Unprocessable (soft-removing part1.pdf + link).
    Storage::disk('local')->put('imports/r2-9-part1.pdf', "%PDF-1.4\n%%EOF");
    $part1Ver = app(StoredDocumentWriter::class)->archiveEntry(
        parent: $parent,
        parentVersion: DocumentVersion::query()->findOrFail($parentVer->id),
        entryPath: 'part1.pdf',
        ordinal: 0,
        attributes: [
            'filename' => 'part1.pdf',
            'mime' => 'application/pdf',
            'disk' => 'local',
            'storage_path' => 'imports/r2-9-part1.pdf',
            'content_hash' => hash('sha256', "%PDF-1.4\n%%EOF"),
            'size_bytes' => strlen("%PDF-1.4\n%%EOF"),
        ],
    );

    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');
    $policy = app(PreparePolicy::class);
    $work1 = new WorkId(LedgerFixtures::uuid());
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work1,
        input: new PrepareInput($parentVer->id, $policy->hash),
        inputRevision: 2,
        intentId: null,
        cohortKey: 'manual',
        platformId: $parent->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    $lease1 = FinalizeFixtures::running($work1);
    expect(app(WorkFinalizer::class)->finish($lease1, new StageSucceeded(new UnprocessableDocumentResult(
        head: new DocumentHead($parent->id, 2, $parentVer->id),
        reason: UnprocessableReason::ArchiveUnsupported,
        detail: 'transient member 2 failure',
    )))->status)->toBe(CompletionStatus::Applied);

    expect(Document::query()->findOrFail($part1Ver->document_id)->removed_at)->not->toBeNull()
        ->and(DB::table('prc_procurement_documents')->where('procurement_id', $procurement->id)->where('document_id', $part1Ver->document_id)->value('removed_at'))->not->toBeNull();

    // Attempt 2: retry reuses part1 via firstOrCreate() and finalizes ExpandedArchiveResult!
    $reusedPart1 = app(StoredDocumentWriter::class)->archiveEntry(
        parent: $parent,
        parentVersion: DocumentVersion::query()->findOrFail($parentVer->id),
        entryPath: 'part1.pdf',
        ordinal: 0,
        attributes: [
            'filename' => 'part1.pdf',
            'mime' => 'application/pdf',
            'disk' => 'local',
            'storage_path' => 'imports/r2-9-part1.pdf',
            'content_hash' => hash('sha256', "%PDF-1.4\n%%EOF"),
            'size_bytes' => strlen("%PDF-1.4\n%%EOF"),
        ],
    );
    expect($reusedPart1->document_id)->toBe($part1Ver->document_id);

    DB::table('prc_process_transitions')->where('work_id', $work1->value->value)->delete();
    DB::table('prc_process_reservations')->where('work_id', $work1->value->value)->delete();
    DB::table('prc_admission_groups')->where('work_id', $work1->value->value)->delete();
    DB::table('prc_process_attempts')->where('work_id', $work1->value->value)->delete();
    DB::table('prc_process_work')->where('id', $work1->value->value)->delete();
    $work2 = new WorkId(LedgerFixtures::uuid());
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work2,
        input: new PrepareInput($parentVer->id, $policy->hash),
        inputRevision: 2,
        intentId: null,
        cohortKey: 'manual',
        platformId: $parent->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    $lease2 = FinalizeFixtures::running($work2);
    expect(app(WorkFinalizer::class)->finish($lease2, new StageSucceeded(new ExpandedArchiveResult(
        head: new DocumentHead($parent->id, 2, $parentVer->id),
        expandedChildDocumentIds: [$reusedPart1->document_id],
        skippedEntries: 0,
    )))->status)->toBe(CompletionStatus::Applied);

    $parent->refresh();
    $childDoc = Document::query()->findOrFail($part1Ver->document_id);
    expect($parent->status)->toBe(DocumentStatus::Expanded)
        ->and($parent->unprocessable_reason)->toBeNull()
        ->and($childDoc->removed_at)->toBeNull()
        ->and(DB::table('prc_procurement_documents')->where('procurement_id', $procurement->id)->where('document_id', $childDoc->id)->value('removed_at'))->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $part1Ver->id)->exists())->toBeTrue();
});

test('ArchiveStrategy резервирует root-бюджет ДО распаковки/загрузки (включая директории и skipped-записи) и переиспользует резерв при ретрае', function (): void {
    $domain = DocumentStorageFixtures::domain(100_000_000, 'r2-10');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    // 1. Archive with 2 skipped/directory entries + 1 extractable entry and max_files = 2 -> rejected BEFORE extraction/upload!
    $zipPath = PipelineTemporaryFile::create('r2_10_', 'zip');
    $zip = new ZipArchive;
    expect($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addEmptyDir('subdir');
    $zip->addFromString('ignore.sig', 'sig');
    $zip->addFromString('real.pdf', "%PDF-1.4\n%%EOF");
    $zip->close();

    $extractDir = PipelineTemporaryFile::createDirectory('r2_10_ext_');
    $doc = Document::factory()->create(['extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
    $verRev = DocumentStorageFixtures::observe(
        new DocumentHead($doc->id, 1, null),
        DocumentStorageFixtures::upload((string) file_get_contents($zipPath), $domain),
        new SourceDocumentMetadata('budget.zip', 'application/zip', detectedExtension: 'zip'),
    );
    $ver = DocumentVersion::query()->findOrFail($verRev->id);

    $extractedCalls = 0;
    $spyAdapter = new class($extractedCalls) implements ArchiveFormatAdapter
    {
        private ZipArchiveAdapter $inner;

        public function __construct(private int &$extractedCalls)
        {
            $this->inner = new ZipArchiveAdapter;
        }

        public function format(): string
        {
            return 'zip';
        }

        public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
        {
            return $this->inner->listEntries($archivePath, $deadlineAt, $workspaceDirectory, $maxEntries, $execution);
        }

        public function extractEntry(string $archivePath, ArchiveEntry $entry, string $targetPath, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void
        {
            $this->inner->extractEntry($archivePath, $entry, $targetPath, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
        }

        public function extractEntries(string $archivePath, array $entries, Closure $onEntry, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void
        {
            $this->inner->extractEntries($archivePath, $entries, function (ArchiveEntry $entry, Closure $writeTo) use ($onEntry): void {
                $onEntry($entry, function (string $targetPath) use ($writeTo): void {
                    $this->extractedCalls++;
                    $writeTo($targetPath);
                });
            }, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
        }
    };
    app()->instance(ArchiveExtractor::class, new ArchiveExtractor(new BoundedToolProcess, zip: $spyAdapter));

    try {
        config(['ai.prepare.archive.max_files' => 3]);
        // Retry with max_files=3 succeeds on first try; first test with max_files=2 fails BEFORE calling $extractTo!
        config(['ai.prepare.archive.max_files' => 2]);
        // Note: listEntries maxEntries=2 would already fail if 3 entries, so set list limit check via a level-1 child under root with 0 existing children?
        // Actually level-0 archive has 3 entries (subdir, ignore.sig, real.pdf) -> max_files=2 fails at listEntries before extraction.
        // To test pre-extraction reservation specifically AFTER listEntries(), put 1 sibling child under root first so root has 1 used + 1 subdir + 1 sig + 1 real.pdf = 4 > max_files=3!
        $rootDoc = Document::factory()->create(['extension' => 'zip', 'status' => DocumentStatus::Expanded]);
        $rootRev = DocumentStorageFixtures::observe(
            new DocumentHead($rootDoc->id, 1, null),
            DocumentStorageFixtures::upload(p35BuildZipBytes(['existing.txt' => 'a', 'nested.zip' => 'b']), $domain),
            new SourceDocumentMetadata('root.zip', 'application/zip', detectedExtension: 'zip'),
        );
        $rootVer = DocumentVersion::query()->findOrFail($rootRev->id);
        $childArchiveDoc = Document::factory()->create(['parent_document_id' => $rootDoc->id, 'archive_depth' => 1, 'extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
        $childArchiveRev = DocumentStorageFixtures::observe(
            new DocumentHead($childArchiveDoc->id, 1, null),
            DocumentStorageFixtures::upload((string) file_get_contents($zipPath), $domain),
            new SourceDocumentMetadata('nested.zip', 'application/zip', parentVersionId: $rootVer->id, normalizedEntryPath: 'nested.zip', childOrdinal: 0, detectedExtension: 'zip'),
        );
        $childArchiveVer = DocumentVersion::query()->findOrFail($childArchiveRev->id);

        // Root has 1 entry (nested.zip). With max_files=3, nested.zip itself lists 3 entries (effective budget 3-1=2 -> wait: set max_files=4 so effective=3, listEntries allows 3, then root usage 1 + subdir + sig + real.pdf = 4; wait with max_files=4, 1+3=4 fits, so add one more sibling!).
        $otherSibling = Document::factory()->create(['parent_document_id' => $rootDoc->id, 'archive_depth' => 1, 'extension' => 'txt', 'status' => DocumentStatus::Downloaded]);
        DocumentStorageFixtures::observe(
            new DocumentHead($otherSibling->id, 1, null),
            DocumentStorageFixtures::upload('sib', $domain),
            new SourceDocumentMetadata('other.txt', 'text/plain', parentVersionId: $rootVer->id, normalizedEntryPath: 'other.txt', childOrdinal: 1, detectedExtension: 'txt'),
        );
        // Root now has 2 siblings (nested.zip + other.txt). Set max_files = 4 -> effectiveBudget maxEntries = 2; wait: create 1 dir + 1 file = 2 entries in child2.zip!
        $zip2Path = PipelineTemporaryFile::create('r2_10_2_', 'zip');
        $zip2 = new ZipArchive;
        expect($zip2->open($zip2Path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
        $zip2->addEmptyDir('dir');
        $zip2->addFromString('leaf.pdf', "%PDF-1.4\n%%EOF");
        $zip2->close();
        try {
            // Root already has 2 entries (nested.zip + other.txt). Reserve 1 pending entry on root (from another sibling) so root usage = 3, max_files = 4!
            // Child has 1 dir + 1 file = 2 -> effectiveBudget maxEntries = 4 - 2 = 2 (passes listEntries!), but dir (1) + leaf.pdf (1) + 3 existing = 5 > 4 -> FAILS BEFORE extracting leaf.pdf!
            ArchiveWorkspaceHelper::reserveRootMembersLocked($rootVer->id, $rootVer->id, new ArchiveBudget(3, 100, 1000000, 1000000, 100, 240), [
                ['isDirectory' => false, 'memberKey' => 'in-flight.txt', 'reservedBytes' => 10],
            ]);
            config(['ai.prepare.archive.max_files' => 4]);
            expect(fn () => app(ArchiveStrategy::class)->expandLocalArchive(
                document: $childArchiveDoc,
                version: $childArchiveVer,
                localArchive: $zip2Path,
                archiveFormat: 'zip',
                extractDirectory: $extractDir,
            ))->toThrow(ArchiveValidationException::class, 'превышен лимит числа записей архива');

            expect($extractedCalls)->toBe(0);

            // Retry with max_files = 5 reuses existing 'dir' reservation without double-charging and succeeds!
            config(['ai.prepare.archive.max_files' => 5]);
            $res = app(ArchiveStrategy::class)->expandLocalArchive(
                document: $childArchiveDoc,
                version: $childArchiveVer,
                localArchive: $zip2Path,
                archiveFormat: 'zip',
                extractDirectory: $extractDir,
            );
            expect($res['childDocumentIds'])->toHaveCount(1)
                ->and(ArchiveWorkspaceHelper::treeUsage($rootVer->id)[0])->toBe(5);
        } finally {
            @unlink($zip2Path);
        }
    } finally {
        app()->forgetInstance(ArchiveExtractor::class);
        @unlink($zipPath);
        PipelineTemporaryFile::deleteDirectory($extractDir);
    }
});

test('SliceExhausted сохраняет checkpoint с archiveRulesHash, а смена skip-правил при ретрае не пропускает ранее отфильтрованный файл', function (): void {
    $domain = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.prepare.temporary_domain', DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));

    $pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
    $zipBytes = p35BuildZipBytes([
        '01_formerly_skipped.sig' => $pdfBytes."\n%sig",
        '02_first.pdf' => $pdfBytes."\n%first",
        '03_second.pdf' => $pdfBytes."\n%second",
    ]);

    $doc = Document::factory()->create(['extension' => 'zip', 'status' => DocumentStatus::Downloaded]);
    $rev = DocumentStorageFixtures::observe(
        new DocumentHead($doc->id, 1, null),
        DocumentStorageFixtures::upload($zipBytes, $domain),
        new SourceDocumentMetadata('rules-change.zip', 'application/zip', detectedExtension: 'zip'),
    );
    $policy = app(PreparePolicy::class);
    $workId = new WorkId(LedgerFixtures::uuid());
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workId,
        input: new PrepareInput($rev->id, $policy->hash),
        inputRevision: $rev->head->generation,
        intentId: null,
        cohortKey: 'manual',
        platformId: $doc->platform_id,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    // Delivery 1: 'sig' is skipped; '02_first.pdf' completes, then tick() throws SliceExhausted before '03_second.pdf'!
    $settings = app(DocumentAcquisitionSettings::class);
    $settings->skip_extensions = ['sig'];
    $settings->save();

    $state = (object) ['exhaustSlice' => false];
    $lease1 = FinalizeFixtures::running($workId);
    $fakeClock = new class($state) implements ProcessClock
    {
        public function __construct(private object $state) {}

        public function dbNow(): DbInstant
        {
            return app(ProcessClock::class)->dbNow();
        }

        public function monotonicNs(): int
        {
            return $this->state->exhaustSlice ? 400_000_000_000 : 100_000_000_000;
        }

        public function sleep(Duration $duration): void {}
    };

    $sliceAdapter = new class($state) implements ArchiveFormatAdapter
    {
        private ZipArchiveAdapter $inner;

        private int $seen = 0;

        public function __construct(private object $state)
        {
            $this->inner = new ZipArchiveAdapter;
        }

        public function format(): string
        {
            return 'zip';
        }

        public function listEntries(string $archivePath, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?int $maxEntries = null, ?ExecutionContext $execution = null): array
        {
            return $this->inner->listEntries($archivePath, $deadlineAt, $workspaceDirectory, $maxEntries, $execution);
        }

        public function extractEntry(string $archivePath, ArchiveEntry $entry, string $targetPath, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void
        {
            $this->inner->extractEntry($archivePath, $entry, $targetPath, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
        }

        public function extractEntries(string $archivePath, array $entries, Closure $onEntry, ArchiveBudget $budget, int &$totalBytes, ?float $deadlineAt = null, ?string $workspaceDirectory = null, ?ExecutionContext $execution = null): void
        {
            $this->inner->extractEntries($archivePath, $entries, function (ArchiveEntry $entry, Closure $writeTo) use ($onEntry): void {
                if (++$this->seen === 2) {
                    $this->state->exhaustSlice = true;
                }
                $onEntry($entry, $writeTo);
            }, $budget, $totalBytes, $deadlineAt, $workspaceDirectory, $execution);
        }
    };
    app()->instance(ArchiveExtractor::class, new ArchiveExtractor(new BoundedToolProcess, zip: $sliceAdapter));

    try {
        $handler1 = app()->makeWith(PrepareHandler::class, ['tools' => new StubPdfTools(1), 'clock' => $fakeClock]);
        $ctx1 = new ExecutionContext(
            $lease1,
            app(WorkStoreRepository::class),
            $fakeClock,
            Duration::seconds(240), Duration::seconds(360),
            Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
        );
        $outcome1 = $handler1->execute(new PrepareInput($rev->id, $policy->hash), $ctx1);
        expect($outcome1)->toBeInstanceOf(StageDeferred::class)
            ->and($outcome1->reason)->toBe(DeferralReason::SliceExhausted)
            ->and(app(WorkFinalizer::class)->finish($ctx1->lease(), $outcome1)->status)->toBe(CompletionStatus::Applied);
    } finally {
        app()->forgetInstance(ArchiveExtractor::class);
    }

    $saved = $ctx1->lease()->checkpoint?->stageProgress;
    expect($saved)->toBeInstanceOf(PrepareOcrCheckpoint::class)
        ->and($saved?->archiveNextOrdinal)->toBe(1)
        ->and($saved?->archiveRulesHash)->not->toBeNull();

    // Delivery 2: skip_extensions changed to [] (so '01_formerly_skipped.sig' is now extractable!)
    $settings->skip_extensions = [];
    $settings->save();

    $ctx2 = new ExecutionContext(
        FinalizeFixtures::rerun($workId),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(240), Duration::seconds(360),
        Duration::seconds(15), Duration::seconds(30), Duration::seconds(30),
    );
    $handler2 = app()->makeWith(PrepareHandler::class, ['tools' => new StubPdfTools(1)]);
    $outcome2 = $handler2->execute(new PrepareInput($rev->id, $policy->hash), $ctx2);
    expect($outcome2)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome2->result)->toBeInstanceOf(ExpandedArchiveResult::class);

    $paths = DocumentVersion::query()->where('parent_version_id', $rev->id)->orderBy('child_ordinal')->pluck('archive_entry_path')->all();
    expect($paths)->toEqualCanonicalizing(['01_formerly_skipped.sig', '02_first.pdf', '03_second.pdf'])
        ->and($paths[0])->toBe('02_first.pdf');
});

test('StoredDocumentWriter использует активные членства prc_procurement_documents, а reconcile() реактивирует потомков при возврате архива', function (): void {
    $domain = DocumentStorageFixtures::domain(100_000_000, 'r2-12');
    config()->set('documents.prepare.durable_domain', DB::table('prc_storage_domains')->where('id', $domain->value)->value('domain_key'));
    config()->set('documents.disk', 'local');

    $platform = Platform::factory()->create(['code' => 'eis']);
    $registry = Registry::factory()->create(['platform_id' => $platform->id]);
    $p1 = Procurement::factory()->create(['platform_id' => $platform->id, 'registry_id' => $registry->id, 'source_identity_type' => 'reg_number', 'source_identity_value' => '0000000000000000001']);
    $p2 = Procurement::factory()->create(['platform_id' => $platform->id, 'registry_id' => $registry->id, 'source_identity_type' => 'reg_number', 'source_identity_value' => '0000000000000000002']);

    $parent = Document::factory()->create([
        'procurement_id' => $p1->id,
        'platform_id' => $platform->id,
        'extension' => 'zip',
        'status' => DocumentStatus::Expanded,
        'source_document_key' => 'shared-archive-key',
        'source_key_version' => 1,
        'access_descriptor' => json_encode(['url' => 'https://example.test/shared.zip', 'expires_at' => null], JSON_THROW_ON_ERROR),
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
    ]);
    $parentVer = DocumentVersion::factory()->create(['document_id' => $parent->id]);

    // P1 dropped the parent archive (removed_at != NULL), while P2 still holds active membership!
    DB::insert('INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at) VALUES (?, ?, clock_timestamp(), clock_timestamp())', [$p1->id, $parent->id]);
    DB::insert('INSERT INTO prc_procurement_documents(procurement_id, document_id, observed_at, removed_at) VALUES (?, ?, clock_timestamp(), NULL)', [$p2->id, $parent->id]);

    Storage::disk('local')->put('imports/r2-12-child.pdf', "%PDF-1.4\n%%EOF");
    $childVer = app(StoredDocumentWriter::class)->archiveEntry(
        parent: $parent,
        parentVersion: $parentVer,
        entryPath: 'child.pdf',
        ordinal: 0,
        attributes: [
            'filename' => 'child.pdf',
            'mime' => 'application/pdf',
            'disk' => 'local',
            'storage_path' => 'imports/r2-12-child.pdf',
            'content_hash' => hash('sha256', "%PDF-1.4\n%%EOF"),
            'size_bytes' => strlen("%PDF-1.4\n%%EOF"),
        ],
    );

    // Child MUST be linked ONLY to active P2, NOT stale parent->procurement_id (P1)!
    expect(DB::table('prc_procurement_documents')->where('procurement_id', $p1->id)->where('document_id', $childVer->document_id)->exists())->toBeFalse()
        ->and(DB::table('prc_procurement_documents')->where('procurement_id', $p2->id)->where('document_id', $childVer->document_id)->whereNull('removed_at')->exists())->toBeTrue();

    // When P1 re-adds the parent archive and reconciles, child link is restored/reactivated for P1!
    $catalog = app(DocumentCatalogRepository::class);
    DB::transaction(function () use ($catalog, $p1, $parent): void {
        $catalog->upsertReference(
            $p1,
            new DocumentReference(
                new SourceIdentity(new PlatformCode('eis'), new SourceIdentifierType('reg_number'), new SourceIdentifierValue('0000000000000000001')),
                'shared-ext',
                'shared.zip',
                new SafeUrl('https://example.test/shared.zip'),
                new SourceDocumentKey('shared-archive-key', 1),
                null,
            ),
            LedgerFixtures::hash('access-policy'),
        );
        $catalog->reconcile($p1->id, [$parent->id]);
    });

    expect(DB::table('prc_procurement_documents')->where('procurement_id', $p1->id)->where('document_id', $childVer->document_id)->whereNull('removed_at')->exists())->toBeTrue();

    // Dropping parent from P1 removes both parent and child links for P1; re-adding reactivates both!
    DB::transaction(fn () => $catalog->reconcile($p1->id, []));
    expect(DB::table('prc_procurement_documents')->where('procurement_id', $p1->id)->whereNull('removed_at')->count())->toBe(0);

    DB::transaction(fn () => $catalog->reconcile($p1->id, [$parent->id]));
    expect(DB::table('prc_procurement_documents')->where('procurement_id', $p1->id)->whereNull('removed_at')->pluck('document_id')->all())
        ->toEqualCanonicalizing([$parent->id, $childVer->document_id]);
});

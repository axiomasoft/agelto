<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Llm\ReceiptOutcome;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Services\Llm\Providers\GeminiAssetReceiptPolicy;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Prepare\Archive\ArchiveAdapterSupport;
use App\Services\Procurement\Prepare\DocumentFormatInspector;
use App\Services\Procurement\Process\Diagnostics\ProcessDiagnosticsInspector;
use App\Services\Procurement\Process\Diagnostics\StageQueueInspector;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\DatabaseFailureClassifier;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Horizon\Contracts\SupervisorRepository;
use League\Flysystem\UnableToReadFile;
use PDOException;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

test('DatabaseFailureClassifier считает исчерпанную конкуренцию за блокировки временной ошибкой БД', function (): void {
    foreach (['40P01', '40001', '55P03'] as $state) {
        $pdo = new PDOException("SQLSTATE[{$state}]: lock contention");
        $pdo->errorInfo = [$state, 0, 'lock contention'];
        $query = new QueryException('pgsql', 'SELECT 1', [], $pdo);

        expect(DatabaseFailureClassifier::isTransient($query))->toBeTrue()
            ->and(DatabaseFailureClassifier::isTransient($pdo))->toBeTrue();
    }

    $constraint = new PDOException('SQLSTATE[23505]: unique violation');
    $constraint->errorInfo = ['23505', 0, 'unique violation'];
    expect(DatabaseFailureClassifier::isTransient($constraint))->toBeFalse();
});

test('ProcessDiagnosticsInspector редактирует секреты в ошибках проверок и обнаруживает падение Horizon и исторический handler_hold', function (): void {
    $brokenSupervisors = Mockery::mock(SupervisorRepository::class);
    $brokenSupervisors->shouldReceive('all')
        ->andThrow(new RuntimeException('Connection failed: redis://:top-secret-pass@redis:6379 Bearer super-secret-token'));
    $this->instance(SupervisorRepository::class, $brokenSupervisors);

    $findings = app(ProcessDiagnosticsInspector::class)->inspectAll();
    expect($findings)->toHaveKey('stage_queues')
        ->and($findings['stage_queues'])->not->toContain('top-secret-pass')
        ->and($findings['stage_queues'])->not->toContain('super-secret-token')
        ->and($findings['stage_queues'])->toContain('RuntimeException');

    // Исторический hold на старую версию historical-v0 не должен ослеплять мониторинг при активной версии active-v2 и пустом Horizon.
    if (app(StageRegistry::class)->handlerVersion(StageCode::Listing) === null) {
        app(StageRegistry::class)->register(StageCode::Listing, 'active-v2');
    }
    $work = ExecutionFixtures::listingWork();
    DB::table('prc_process_work')->where('id', $work->value->value)->update([
        'state' => 'ready',
        'created_at' => DB::raw("clock_timestamp() - interval '2 minutes'"),
        'updated_at' => DB::raw("clock_timestamp() - interval '2 minutes'"),
    ]);
    $histIncidentId = app(ProcessTransaction::class)->run(fn (): ProcessUuid => app(IncidentRepository::class)->open(
        fingerprint: ContentHash::of('hist-hold-incident'),
        scopeKey: 'stage:listing',
        kind: 'handler_hold',
        evidence: ['stage' => 'listing'],
        incidentId: LedgerFixtures::uuid(),
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    ));
    DB::table('prc_process_handler_holds')->insert([
        'id' => LedgerFixtures::uuid()->value,
        'stage' => StageCode::Listing->value,
        'handler_version' => 'historical-v0',
        'state' => 'held',
        'fault_signature' => DB::raw("decode('".LedgerFixtures::hash('hist-fault')->hex."', 'hex')"),
        'incident_id' => $histIncidentId->value,
        'held_at' => DB::raw('clock_timestamp()'),
    ]);

    $emptySupervisors = Mockery::mock(SupervisorRepository::class);
    $emptySupervisors->shouldReceive('all')->andReturn([]);
    $this->instance(SupervisorRepository::class, $emptySupervisors);

    $stageFindings = app(StageQueueInspector::class)->stageQueueCoverage();
    expect($stageFindings)->toHaveKey('horizon_down')
        ->and($stageFindings['horizon_down'])->toContain('listing(1)');
});

test('IncidentRepository откладывает запись в лог до commit и не откатывает транзакцию при сбое логгера', function (): void {
    $repo = app(IncidentRepository::class);
    $tx = app(ProcessTransaction::class);

    // 1. При откате транзакции incident_opened не логируется.
    Log::spy();
    try {
        $tx->run(function () use ($repo): void {
            $repo->open(
                fingerprint: ContentHash::of('rollback-incident-test'),
                scopeKey: 'system',
                kind: 'test_rollback',
                evidence: ['k' => 'v'],
                incidentId: LedgerFixtures::uuid(),
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            );

            throw new RuntimeException('force rollback');
        });
    } catch (RuntimeException) {
    }
    Log::shouldNotHaveReceived('log');

    // 2. После commit инцидент фиксируется в БД.
    $committedId = $tx->run(fn (): ProcessUuid => $repo->open(
        fingerprint: ContentHash::of('committed-incident-test'),
        scopeKey: 'system',
        kind: 'test_committed',
        evidence: ['k' => 'v'],
        incidentId: LedgerFixtures::uuid(),
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    ));

    expect(DB::table('prc_process_incidents')->where('id', $committedId->value)->exists())->toBeTrue();
});

test('GeminiAssetReceiptPolicy корректно оценивает HTTP 200 без candidatesTokenCount при SAFETY и thinking-only MAX_TOKENS', function (): void {
    $policy = new GeminiAssetReceiptPolicy;

    $safetyBody = json_encode([
        'candidates' => [['finishReason' => 'SAFETY']],
        'usageMetadata' => ['promptTokenCount' => 1000, 'totalTokenCount' => 1000],
        'modelVersion' => 'gemini-2.5-flash',
    ], JSON_THROW_ON_ERROR);
    $safety = $policy->assess(OperationPurpose::Generate, 200, $safetyBody);
    expect($safety->outcome)->toBe(ReceiptOutcome::Success)
        ->and($safety->finishReason)->toBe('SAFETY')
        ->and($safety->usage->output)->toBe(0)
        ->and($safety->usage->uncachedInput)->toBe(1000);

    $thinkingMaxBody = json_encode([
        'candidates' => [['finishReason' => 'MAX_TOKENS']],
        'usageMetadata' => ['promptTokenCount' => 1000, 'thoughtsTokenCount' => 2048, 'totalTokenCount' => 3048],
        'modelVersion' => 'gemini-2.5-pro',
    ], JSON_THROW_ON_ERROR);
    $thinkingMax = $policy->assess(OperationPurpose::Generate, 200, $thinkingMaxBody);
    expect($thinkingMax->outcome)->toBe(ReceiptOutcome::Success)
        ->and($thinkingMax->finishReason)->toBe('MAX_TOKENS')
        ->and($thinkingMax->usage->output)->toBe(0)
        ->and($thinkingMax->usage->thinking)->toBe(2048);
});

test('AnalysisSendPolicy переводит invalid_receipt_capture в ProviderResultUnknown, а LLM-соединения скрывают секреты', function (): void {
    $outcome = app(AnalysisSendPolicy::class)->deniedOutcome(
        new OperationDenied('invalid_receipt_capture'),
        new ExtractionProgress,
    );
    expect($outcome)->toBeInstanceOf(StageBlocked::class)
        ->and($outcome->reason)->toBe(BlockedReason::ProviderResultUnknown);

    $context = new PinnedLlmContext('openai', 'acc-1', 'responses', 'gpt-5', 'v1', [], []);
    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'v1',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 10000,
        outputMaxTokens: 4000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: false,
        inputPerMillion: 100,
        outputPerMillion: 200,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'test',
        validUntil: '2027-01-01T00:00:00Z',
    );
    $profile = new RequestProfile('llm.test', 5, 10, 30, 1024, 1024, 0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1);
    $conn = new AnalysisProviderConnection($context, 'https://api.openai.com', $pricing, 'period-1', $profile, 'sk-super-secret-key');

    expect(var_export($conn->__debugInfo(), true))->not->toContain('sk-super-secret-key')
        ->and(fn () => serialize($conn))->toThrow(LogicException::class);

    expect(config('filesystems.disks.s3.stream_reads'))->toBeTrue()
        ->and(config('filesystems.disks.estimates_s3.stream_reads'))->toBeTrue()
        ->and(config('filesystems.disks.s3.throw'))->toBeTrue()
        ->and(config('filesystems.disks.estimates_s3.throw'))->toBeTrue();

    // Истёкший deadline распаковки архива бросает OperationBudgetExceeded, а не ArchiveValidationException (ZipBomb).
    expect(fn () => ArchiveAdapterSupport::assertWithinDeadline(microtime(true) - 10.0))
        ->toThrow(OperationBudgetExceeded::class);
});

test('DocumentFormatInspector отличает сбой объектного хранилища от отсутствия файла', function (): void {
    $version = (new DocumentVersion)->forceFill([
        'id' => 101,
        'disk' => 's3',
        'storage_path' => 'docs/sample.pdf',
        'filename' => 'sample.pdf',
        'mime' => 'application/pdf',
        'size_bytes' => 128,
    ]);

    $failingDisk = Mockery::mock(FilesystemAdapter::class);
    $failingDisk->shouldReceive('fileExists')->with('docs/sample.pdf')->andThrow(UnableToReadFile::fromLocation('docs/sample.pdf', 'S3 timeout'));
    Storage::shouldReceive('disk')->with('s3')->andReturn($failingDisk);

    expect(fn () => app(DocumentFormatInspector::class)->inspect($version))
        ->toThrow(DependencyUnavailable::class);

    $missingDisk = Mockery::mock(FilesystemAdapter::class);
    $missingDisk->shouldReceive('fileExists')->with('docs/missing.pdf')->andReturn(false);
    Storage::shouldReceive('disk')->with('s3_missing')->andReturn($missingDisk);

    $missingVersion = (new DocumentVersion)->forceFill([
        'id' => 102,
        'disk' => 's3_missing',
        'storage_path' => 'docs/missing.pdf',
        'filename' => 'missing.pdf',
        'mime' => 'application/pdf',
        'size_bytes' => 128,
    ]);

    $evidence = app(DocumentFormatInspector::class)->inspect($missingVersion);
    expect($evidence->reason)->toBe(UnprocessableReason::FormatMismatch);
});

test('консольные команды диагностики и управления валидируют аргументы и выдают понятные ошибки', function (): void {
    $this->artisan('app:readiness', ['--only' => ','])->assertExitCode(2);
    $this->artisan('app:readiness', ['--only' => 'nonexistent_code'])->assertExitCode(2);
    $this->artisan('process:diagnose', ['platform' => 'eis', '--kind' => 'invalid_kind'])->assertExitCode(2);
    $this->artisan('process:platform-readiness', ['platform' => 'unknown_platform_xyz'])->assertExitCode(2);
    $this->artisan('proxyma:cutover', ['action' => 'inventory', 'id' => '1'])->assertExitCode(2);
    $this->artisan('process:sync-analysis', [
        '--agenthub' => 'missing-hub',
        '--period-start' => '2026-01-01',
        '--period-end' => '2026-02-01',
        '--cap' => '10',
        '--reason' => 'test',
    ])->assertExitCode(2);

    User::factory()->create(['email' => 'operator-case@example.test']);
    $this->artisan('process:control', [
        'action' => 'pause',
        'target' => 'system',
        '--user' => 'OPERATOR-CASE@Example.Test',
        '--reason' => '',
        '--expected' => '1',
    ])->assertExitCode(2);
});

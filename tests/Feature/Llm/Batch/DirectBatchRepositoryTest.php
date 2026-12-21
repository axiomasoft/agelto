<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Batch\DirectBatchCompatibilityKey;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use Carbon\CarbonImmutable;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function batchCompatKey(string $provider = 'openai', string $accountId = 'acc-batch-1', string $suffix = 'a'): DirectBatchCompatibilityKey
{
    return new DirectBatchCompatibilityKey(
        provider: $provider,
        accountId: $accountId,
        catalogAccountId: null,
        model: $provider === 'openai' ? 'gpt-4o-mini' : 'gemini-2.5-flash',
        apiVersion: 'v1',
        origin: $provider === 'openai' ? 'https://api.openai.com' : 'https://generativelanguage.googleapis.com',
        contextJson: '{"options":{"max_output_tokens":1024}}',
        promptFamily: "rows:estimate.rows:v1:{$suffix}",
    );
}

/**
 * @return array{
 *     physical_call_id: string,
 *     logical_request_id: string,
 *     reservation_id: string,
 *     work_id: string,
 *     analysis_run_id: string,
 *     owner_attempt_id: string,
 *     recipe_hash: string,
 *     expected_input_hash: string,
 *     logical_key: string
 * }
 */
function seedBatchItemLinkage(string $providerCode = 'openai', string $accountId = 'acc-batch-1'): array
{
    $provider = Provider::query()->firstOrCreate(
        ['code' => $providerCode],
        [
            'driver' => $providerCode,
            'transport_kind' => 'http',
            'base_url' => $providerCode === 'openai' ? 'https://api.openai.com' : 'https://generativelanguage.googleapis.com',
            'is_active' => true,
        ],
    );

    $budget = app(FinancialReservationRepository::class);
    $budget->configureAccount($accountId, 'USD', 1, null, 'test', 'direct batch repository test');
    $periodId = DB::table('llm_budget_periods')->where('account_id', $accountId)->value('id')
        ?? $budget->openPeriod($accountId, 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '1000.00000000');

    $platformId = DB::table('prc_platforms')->where('code', 'eis')->value('id');
    if ($platformId === null) {
        $platformId = DB::table('prc_platforms')->insertGetId([
            'uuid' => ProcessUuid::random()->value,
            'code' => 'eis',
            'name' => 'ЕИС',
            'is_active' => true,
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $domainId = DB::table('prc_storage_domains')->where('domain_key', 'local-default')->value('id');
    if ($domainId === null) {
        $domainId = ProcessUuid::random()->value;
        DB::table('prc_storage_domains')->insert([
            'id' => $domainId,
            'domain_key' => 'local-default',
            'capacity_bytes' => 10_000_000_000,
            'high_watermark_bytes' => 9_000_000_000,
            'accounted_durable_bytes' => 0,
            'policy_version' => 1,
        ]);
    }

    $blobId = ProcessUuid::random()->value;
    $repBlobId = ProcessUuid::random()->value;
    $blobHash = hash('sha256', 'blob:'.$blobId);
    $repHash = hash('sha256', 'rep:'.$repBlobId);
    $prepHash = hash('sha256', 'prep:'.$blobId);

    DB::table('prc_document_blobs')->insert([
        [
            'id' => $blobId,
            'storage_domain_id' => $domainId,
            'content_hash' => DB::raw("decode('{$blobHash}', 'hex')"),
            'disk' => 'local',
            'object_key' => "documents/{$blobId}.pdf",
            'size_bytes' => 1024,
            'verified_at' => now(),
        ],
        [
            'id' => $repBlobId,
            'storage_domain_id' => $domainId,
            'content_hash' => DB::raw("decode('{$repHash}', 'hex')"),
            'disk' => 'local',
            'object_key' => "documents/{$repBlobId}.txt",
            'size_bytes' => 512,
            'verified_at' => now(),
        ],
    ]);

    $docId = DB::table('prc_documents')->insertGetId([
        'uuid' => ProcessUuid::random()->value,
        'platform_id' => $platformId,
        'title' => 'Смета.pdf',
        'status' => 'downloaded',
        'head_generation' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $verId = DB::table('prc_document_versions')->insertGetId([
        'document_id' => $docId,
        'revision_no' => 1,
        'blob_id' => $blobId,
        'first_seen_at' => now(),
        'content_hash' => DB::raw("decode('{$blobHash}', 'hex')"),
        'size_bytes' => 1024,
        'filename' => 'smeta.pdf',
        'extension' => 'pdf',
        'mime' => 'application/pdf',
        'storage_path' => "documents/{$blobId}.pdf",
        'disk' => 'local',
        'downloaded_at' => now(),
        'analysis_generation' => 1,
    ]);
    DB::table('prc_documents')->where('id', $docId)->update(['current_version_id' => $verId]);

    $repId = DB::table('prc_document_representations')->insertGetId([
        'document_version_id' => $verId,
        'kind' => 'text',
        'blob_id' => $repBlobId,
        'preparation_recipe_hash' => DB::raw("decode('{$prepHash}', 'hex')"),
        'content_hash' => DB::raw("decode('{$repHash}', 'hex')"),
        'range_key' => 'full',
        'tool_version' => 'prepare/1',
        'coverage_manifest' => json_encode(['source_units' => 1, 'covered' => [[0, 1]], 'missing' => []], JSON_THROW_ON_ERROR),
        'coverage_manifest_schema_version' => 1,
        'storage_path' => "documents/{$repBlobId}.txt",
        'disk' => 'local',
        'size_bytes' => 512,
        'mime' => 'text/plain',
        'page_count' => 1,
        'generated_at' => now(),
    ]);

    $modelKey = $providerCode === 'openai' ? 'gpt-4o-mini' : 'gemini-2.5-flash';
    $recipe = new AnalysisRecipe(
        preparationHash: new ContentHash($prepHash),
        analyzerVersion: AnalysisRecipe::BOUNDED_DISCOVERY_ANALYZER,
        tasks: new TaskManifest([
            new TaskSnapshot(
                TaskPurpose::Rows,
                new PromptSnapshot('Extract estimate', 1),
                new CanonicalSchema((object) ['type' => 'object', 'additionalProperties' => false, 'properties' => (object) []]),
            ),
        ]),
        llm: new PinnedLlmContext($providerCode, $accountId, 'v1', $modelKey, 'direct/1', [], []),
        coverage: new CoverageStrategy(200, 10),
        currency: 'RUB',
        locale: 'ru_RU',
    );
    $runId = (string) Str::uuid7();
    $recipeHash = $recipe->hash->hex;
    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
         VALUES (decode(?, 'hex'), ?::jsonb, clock_timestamp())
         ON CONFLICT (recipe_hash) DO NOTHING",
        [$recipeHash, $recipe->json],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs
         (id, document_version_id, representation_id, representation_hash, recipe_schema_version, recipe_hash, generation, expected_document_head_generation, expected_analysis_generation, requested_reason, publication_status, run_role, input_mode)
         VALUES (?, ?, ?, decode(?, 'hex'), ?, decode(?, 'hex'), 1, 1, 1, 'initial', 'unpublished', 'default', 'windowed_structured')",
        [$runId, $verId, $repId, $repHash, AnalysisRecipe::CODEC_VERSION, $recipeHash],
    );

    $workId = (string) Str::uuid7();
    $attemptId = (string) Str::uuid7();
    $inputHash = hash('sha256', 'work-input:'.$workId);
    $workKey = hash('sha256', 'work-key:'.$workId);

    DB::insert(
        "INSERT INTO prc_process_work
         (id, stage, work_key, work_identity, work_identity_schema_version, input_revision, input_hash, input_payload, input_schema_version, state, cohort_key, origin_run_id, analysis_run_id, generation, created_at, updated_at)
         VALUES (?, 'extraction', decode(?, 'hex'), '{}'::jsonb, 1, 1, decode(?, 'hex'), '{}'::jsonb, 1, 'ready', 'test', NULL, ?, 1, clock_timestamp(), clock_timestamp())",
        [$workId, $workKey, $inputHash, $runId],
    );

    DB::insert(
        "INSERT INTO prc_process_attempts
         (id, work_id, generation, owner_token_fingerprint, handler_version, started_at, worker_host, worker_pid)
         VALUES (?, ?, 1, decode(?, 'hex'), 'test/1', clock_timestamp(), 'localhost', 1234)",
        [$attemptId, $workId, hash('sha256', 'token:'.$attemptId)],
    );

    $logicalId = (string) Str::uuid7();
    $physicalId = (string) Str::uuid7();
    $reservationId = (string) Str::uuid7();
    $logicalKey = hash('sha256', 'logical:'.$logicalId);

    DB::insert(
        "INSERT INTO llm_provider_requests
         (logical_request_id, logical_key, recipe_hash, input_hash, purpose, semantic_reask_ordinal, replay_intent_id, state, request_epoch, consumer_correlation_id, context_json, context_schema_version, max_physical_attempts)
         VALUES (?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'), 'generate', 0, ?, 'sending', 1, ?, '{}'::jsonb, 1, 3)",
        [$logicalId, $logicalKey, $recipeHash, $inputHash, (string) Str::uuid7(), 'corr:'.$logicalId],
    );

    DB::insert(
        "INSERT INTO llm_provider_calls
         (physical_call_id, logical_request_id, ordinal, provider_id, account_id, api_surface, model, request_epoch, owner_attempt_id, owner_work_generation, send_authorization_token, send_claimed_at, usage_status, cost_estimate, receipt_id, receipt_state, receipt_upload_key, receipt_disk, reservation_id)
         VALUES (?, ?, 1, ?, ?, 'v1', ?, 1, ?, 1, ?, clock_timestamp(), 'unknown', 1.00000000, ?, 'pending', ?, 'local', ?)",
        [$physicalId, $logicalId, $provider->id, $accountId, $modelKey, $attemptId, (string) Str::uuid7(), (string) Str::uuid7(), 'llm-receipts/v2/test/'.$physicalId.'.json.gz', $reservationId],
    );

    DB::insert(
        "INSERT INTO llm_budget_reservations
         (id, operation_id, period_id, upper_bound, state, pricing_snapshot, pricing_snapshot_schema_version)
         VALUES (?, ?, ?, 1.00000000, 'reserved', '{}'::jsonb, 2)",
        [$reservationId, $physicalId, $periodId],
    );

    DB::insert(
        "INSERT INTO prc_analysis_llm_requests
         (id, analysis_run_id, work_id, attempt_id, logical_request_id, physical_call_id, expected_input_hash, recipe_hash, recovery_active)
         VALUES (?, ?, ?, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), true)",
        [(string) Str::uuid7(), $runId, $workId, $attemptId, $logicalId, $physicalId, $inputHash, $recipeHash],
    );

    return [
        'physical_call_id' => $physicalId,
        'logical_request_id' => $logicalId,
        'reservation_id' => $reservationId,
        'work_id' => $workId,
        'analysis_run_id' => $runId,
        'owner_attempt_id' => $attemptId,
        'recipe_hash' => $recipeHash,
        'expected_input_hash' => $inputHash,
        'logical_key' => $logicalKey,
    ];
}

test('DirectBatchRepository переиспользует collecting партию и соблюдает max_active_batches_per_account', function (): void {
    $repo = new DirectBatchRepository;
    $keyA = batchCompatKey('openai', 'acc-limit', 'a');
    $keyB = batchCompatKey('openai', 'acc-limit', 'b');
    $keyC = batchCompatKey('openai', 'acc-limit', 'c');

    $batchA1 = DB::transaction(fn () => $repo->findOrCreateCollectingLocked($keyA, 86400, 90000, 100800, 2));
    $batchA2 = DB::transaction(fn () => $repo->findOrCreateCollectingLocked($keyA, 86400, 90000, 100800, 2));

    expect($batchA2->id)->toBe($batchA1->id)
        ->and($batchA1->state)->toBe(DirectBatchState::Collecting)
        ->and($batchA1->revision)->toBe(1)
        ->and($repo->countActiveBatchesForAccount('openai', 'acc-limit'))->toBe(1);

    $batchB = DB::transaction(fn () => $repo->findOrCreateCollectingLocked($keyB, 86400, 90000, 100800, 2));
    expect($batchB->id)->not->toBe($batchA1->id)
        ->and($repo->countActiveBatchesForAccount('openai', 'acc-limit'))->toBe(2);

    expect(DB::transaction(fn () => $repo->findOrCreateCollectingLocked($keyA, 86400, 90000, 100800, 2))->id)
        ->toBe($batchA1->id);

    expect(fn () => DB::transaction(fn () => $repo->findOrCreateCollectingLocked($keyC, 86400, 90000, 100800, 2)))
        ->toThrow(OperationDenied::class, 'direct_batch_account_limit_reached');
});

test('DirectBatchRepository выполняет полный жизненный цикл, lease claim/release, unique remote job и защиту reconcile', function (): void {
    $repo = new DirectBatchRepository;
    $key = batchCompatKey('openai', 'acc-lifecycle', 'main');
    $linkage = seedBatchItemLinkage('openai', 'acc-lifecycle');

    $batch = DB::transaction(fn () => $repo->findOrCreateCollectingLocked($key, 86400, 90000, 100800, 4));
    $wireSha = hash('sha256', 'wire-envelope');
    $wireFp = hash('sha256', 'wire-fp');

    $item = DB::transaction(fn () => $repo->appendItemLocked(
        batchId: $batch->id,
        physicalCallId: $linkage['physical_call_id'],
        logicalRequestId: $linkage['logical_request_id'],
        reservationId: $linkage['reservation_id'],
        workId: $linkage['work_id'],
        analysisRunId: $linkage['analysis_run_id'],
        ownerAttemptId: $linkage['owner_attempt_id'],
        authorizedWorkGeneration: 1,
        requestEpoch: 1,
        recipeHash: $linkage['recipe_hash'],
        expectedInputHash: $linkage['expected_input_hash'],
        logicalKey: $linkage['logical_key'],
        wireFingerprint: $wireFp,
        wireDisk: 'local',
        wireKey: "direct-batch-wires/v1/{$linkage['physical_call_id']}.json",
        wireSha256: $wireSha,
        wireBytes: 2048,
        wireMetaJson: '{"method":"POST"}',
    ));

    $updatedBatch = $repo->findBatch($batch->id);
    expect($updatedBatch)->not->toBeNull()
        ->and($updatedBatch->itemCount)->toBe(1)
        ->and($updatedBatch->totalWireBytes)->toBe(2048)
        ->and($item->recipeHash)->toBe($linkage['recipe_hash'])
        ->and($item->expectedInputHash)->toBe($linkage['expected_input_hash'])
        ->and($item->financialState)->toBe(DirectBatchItemFinancialState::Queued)
        ->and($item->consumerState)->toBe(DirectBatchItemConsumerState::Waiting)
        ->and($repo->findItemByPhysicalCall($linkage['physical_call_id'])?->id)->toBe($item->id)
        ->and($repo->findActiveItemForWork($linkage['work_id'])?->id)->toBe($item->id)
        ->and($repo->itemsForBatch($batch->id))->toHaveCount(1)
        ->and($repo->isBatchUnresolvedForReconcile($linkage['physical_call_id']))->toBeTrue();

    expect($repo->sealDueCollecting(maxItems: 1, maxOpenAiBytes: 8_000_000, maxGeminiBytes: 4_000_000, collectWindowSeconds: 3600))
        ->toBe(1);
    $sealed = $repo->findBatch($batch->id);
    expect($sealed?->state)->toBe(DirectBatchState::Sealed)
        ->and($sealed?->sealedAt)->not->toBeNull()
        ->and($repo->nextActionableBatchIds())->toContain($batch->id);

    expect(fn () => DB::transaction(fn () => $repo->appendItemLocked(
        batchId: $batch->id,
        physicalCallId: $linkage['physical_call_id'],
        logicalRequestId: $linkage['logical_request_id'],
        reservationId: $linkage['reservation_id'],
        workId: $linkage['work_id'],
        analysisRunId: $linkage['analysis_run_id'],
        ownerAttemptId: $linkage['owner_attempt_id'],
        authorizedWorkGeneration: 1,
        requestEpoch: 1,
        recipeHash: $linkage['recipe_hash'],
        expectedInputHash: $linkage['expected_input_hash'],
        logicalKey: $linkage['logical_key'],
        wireFingerprint: $wireFp,
        wireDisk: 'local',
        wireKey: 'k',
        wireSha256: $wireSha,
        wireBytes: 100,
        wireMetaJson: '{}',
    )))->toThrow(OperationDenied::class, 'direct_batch_not_collecting');

    $worker1 = (string) Str::uuid7();
    $worker2 = (string) Str::uuid7();
    $claimed = $repo->claimProcessorLease($batch->id, $worker1, 120);
    expect($claimed)->not->toBeNull()
        ->and($claimed->processorToken)->toBe($worker1)
        ->and($repo->claimProcessorLease($batch->id, $worker2, 120))->toBeNull()
        ->and($repo->nextActionableBatchIds())->not->toContain($batch->id);

    $repo->releaseProcessorLease($batch->id, $worker1);
    $reclaimed = $repo->claimProcessorLease($batch->id, $worker2, 120);
    expect($reclaimed)->not->toBeNull()
        ->and($reclaimed->processorToken)->toBe($worker2);

    $manifestHash = hash('sha256', 'manifest-1');
    $rev = $reclaimed->revision;
    $b1 = DB::transaction(fn () => $repo->markSealedLocked($batch->id, $manifestHash, $rev));
    expect($b1->manifestHash)->toBe($manifestHash);

    expect(fn () => DB::transaction(fn () => $repo->markUploadingLocked($batch->id, $rev)))
        ->toThrow(LogicException::class, 'revision fence mismatch');

    $b2 = DB::transaction(fn () => $repo->markUploadingLocked($batch->id, $b1->revision));
    $b3 = DB::transaction(fn () => $repo->saveUploadedFileLocked($batch->id, 'file-in-123', $b2->revision, 200));
    expect($b3->state)->toBe(DirectBatchState::Uploaded)
        ->and($b3->remoteInputFileId)->toBe('file-in-123');

    $submitAttemptId = (string) Str::uuid7();
    $b4 = DB::transaction(fn () => $repo->markSubmittingLocked($batch->id, $submitAttemptId, $b3->revision));
    expect($b4->state)->toBe(DirectBatchState::Submitting)
        ->and($b4->submitAttemptId)->toBe($submitAttemptId)
        ->and($b4->submitStartedAt)->not->toBeNull();

    $repo->releaseProcessorLease($batch->id, $worker2);
    expect($repo->nextActionableBatchIds())->toContain($batch->id);

    $nextPoll = CarbonImmutable::now('UTC')->subSecond();
    $b5 = DB::transaction(fn () => $repo->markSubmitReconcilingLocked($batch->id, $nextPoll, $b4->revision, 502, 'bad_gateway'));
    expect($b5->state)->toBe(DirectBatchState::SubmitReconciling)
        ->and($b5->reconcileAttempts)->toBe(1)
        ->and($b5->lastHttpStatus)->toBe(502)
        ->and($b5->lastErrorCode)->toBe('bad_gateway');

    $b6 = DB::transaction(fn () => $repo->markPollingLocked($batch->id, 'batch_abc123', 'in_progress', $nextPoll, $b5->revision, 200));
    expect($b6->state)->toBe(DirectBatchState::Polling)
        ->and($b6->remoteJobId)->toBe('batch_abc123')
        ->and($b6->pollAttempts)->toBe(0)
        ->and($repo->existsRemoteJobBinding('openai', 'acc-lifecycle', 'batch_abc123'))->toBeTrue()
        ->and($repo->existsRemoteJobBinding('openai', 'other-acc', 'batch_abc123'))->toBeFalse();

    expect(fn () => DB::transaction(fn () => DB::insert(
        "INSERT INTO prc_direct_batches
         (id, compatibility_key, provider, account_id, model, api_version, origin, context_json, prompt_family, state, remote_job_id, provider_deadline_at, work_wait_deadline_at, financial_recovery_deadline_at)
         VALUES (?, ?, 'openai', 'acc-lifecycle', 'gpt-4o-mini', 'v1', 'https://api.openai.com', '{}'::jsonb, 'rows:default:v1:dup', 'polling', 'batch_abc123', clock_timestamp(), clock_timestamp(), clock_timestamp())",
        [(string) Str::uuid7(), hash('sha256', 'dup-remote-job')],
    )))->toThrow(QueryException::class);

    $b7 = DB::transaction(fn () => $repo->markDownloadingLocked($batch->id, 'completed', 'file-out-1', 'file-err-1', $nextPoll, $b6->revision, 200));
    expect($b7->state)->toBe(DirectBatchState::Downloading)
        ->and($b7->remoteOutputFileId)->toBe('file-out-1')
        ->and($b7->remoteErrorFileId)->toBe('file-err-1');

    $jobSha = hash('sha256', 'job-json');
    $outSha = hash('sha256', 'out-jsonl');
    $b8 = DB::transaction(fn () => $repo->saveArtifactMetadataLocked(
        batchId: $batch->id,
        expectedRevision: $b7->revision,
        jobArtifactDisk: 'local',
        jobArtifactKey: 'job.json',
        jobArtifactSha256: $jobSha,
        outputArtifactDisk: 'local',
        outputArtifactKey: 'out.jsonl',
        outputArtifactSha256: $outSha,
    ));
    expect($b8->remoteJobArtifactSha256)->toBe($jobSha)
        ->and($b8->remoteOutputArtifactSha256)->toBe($outSha);

    $b9 = DB::transaction(fn () => $repo->markSettlingLocked($batch->id, $b8->revision));
    expect($b9->state)->toBe(DirectBatchState::Settling);

    $settledItem = DB::transaction(fn () => $repo->updateItemFinancialStateLocked($item->id, DirectBatchItemFinancialState::ReceiptRecorded, 'success'));
    $consumedItem = DB::transaction(fn () => $repo->updateItemConsumerStateLocked($item->id, DirectBatchItemConsumerState::Consumed));
    expect($settledItem->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
        ->and($settledItem->receiptOutcome)->toBe('success')
        ->and($settledItem->settledAt)->not->toBeNull()
        ->and($consumedItem->consumerState)->toBe(DirectBatchItemConsumerState::Consumed)
        ->and($repo->findActiveItemForWork($linkage['work_id']))->toBeNull();

    $b10 = DB::transaction(fn () => $repo->markTerminalLocked($batch->id, DirectBatchState::Completed, $b9->revision, 'completed', 200));
    expect($b10->state)->toBe(DirectBatchState::Completed)
        ->and($b10->completedAt)->not->toBeNull()
        ->and($b10->processorToken)->toBeNull()
        ->and($repo->countActiveBatchesForAccount('openai', 'acc-lifecycle'))->toBe(0)
        ->and($repo->isBatchUnresolvedForReconcile($linkage['physical_call_id']))->toBeFalse();
});

test('isBatchUnresolvedForReconcile защищает unknown_unresolved до financial_recovery_deadline_at', function (): void {
    $repo = new DirectBatchRepository;
    $key = batchCompatKey('gemini', 'acc-gemini-reconcile', 'g1');
    $linkage = seedBatchItemLinkage('gemini', 'acc-gemini-reconcile');

    $batch = DB::transaction(fn () => $repo->findOrCreateCollectingLocked($key, 3600, 3600, 7200, 4));
    $item = DB::transaction(fn () => $repo->appendItemLocked(
        batchId: $batch->id,
        physicalCallId: $linkage['physical_call_id'],
        logicalRequestId: $linkage['logical_request_id'],
        reservationId: $linkage['reservation_id'],
        workId: $linkage['work_id'],
        analysisRunId: $linkage['analysis_run_id'],
        ownerAttemptId: $linkage['owner_attempt_id'],
        authorizedWorkGeneration: 1,
        requestEpoch: 1,
        recipeHash: $linkage['recipe_hash'],
        expectedInputHash: $linkage['expected_input_hash'],
        logicalKey: $linkage['logical_key'],
        wireFingerprint: hash('sha256', 'fp'),
        wireDisk: 'local',
        wireKey: 'wire-key',
        wireSha256: hash('sha256', 'sha'),
        wireBytes: 512,
        wireMetaJson: '{}',
    ));

    DB::transaction(function () use ($repo, $batch, $item): void {
        $repo->updateItemFinancialStateLocked($item->id, DirectBatchItemFinancialState::UnknownUnresolved, 'unknown');
        $repo->markTerminalLocked($batch->id, DirectBatchState::AmbiguousUnknown, $batch->revision, null, 500, 'ambiguous');
    });

    expect($repo->isBatchUnresolvedForReconcile($linkage['physical_call_id']))->toBeTrue();

    DB::table('prc_direct_batches')->where('id', $batch->id)->update([
        'financial_recovery_deadline_at' => DB::raw("clock_timestamp() - interval '1 second'"),
    ]);

    expect($repo->isBatchUnresolvedForReconcile($linkage['physical_call_id']))->toBeFalse();
});

<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchCompatibilityKey;
use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Dto\Procurement\Ai\Batch\DirectBatchRecord;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Batch\DirectBatchDenial;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchProvider;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Support\Database\SqlRow;
use ControLlm\Errors\OperationDenied;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * SQL-репозиторий жизненного цикла партий `prc_direct_batches` и элементов `prc_direct_batch_items`.
 */
final readonly class DirectBatchRepository
{
    private const string ITEM_SELECT_COLUMNS = "*, encode(recipe_hash, 'hex') AS recipe_hash_hex, encode(expected_input_hash, 'hex') AS expected_input_hash_hex";

    public function findOrCreateCollectingLocked(
        DirectBatchCompatibilityKey $key,
        int $providerDeadlineSeconds,
        int $workWaitDeadlineSeconds,
        int $financialRecoveryDeadlineSeconds,
        int $maxActiveBatchesPerAccount,
        ?string $batchId = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch collecting lookup or creation');

        if ($providerDeadlineSeconds < 1 || $workWaitDeadlineSeconds < 1 || $financialRecoveryDeadlineSeconds < 1 || $maxActiveBatchesPerAccount < 1) {
            throw new InvalidArgumentException('DirectBatch deadlines and account limit must be positive.');
        }

        $resolvedId = $batchId ?? (string) Str::uuid7();
        self::assertUuid($resolvedId, 'batchId');

        $existing = SqlRow::one(
            "SELECT *
             FROM prc_direct_batches
             WHERE compatibility_key = ?
               AND state = '".DirectBatchState::Collecting->value."'
             FOR UPDATE",
            [$key->hash],
        );
        if ($existing !== null) {
            return DirectBatchRecord::fromRow($existing);
        }

        DB::selectOne(
            'SELECT pg_advisory_xact_lock(hashtext(?))',
            ['direct_batch_account:'.$key->provider.':'.$key->accountId],
        );

        $existingAfterLock = SqlRow::one(
            "SELECT *
             FROM prc_direct_batches
             WHERE compatibility_key = ?
               AND state = '".DirectBatchState::Collecting->value."'
             FOR UPDATE",
            [$key->hash],
        );
        if ($existingAfterLock !== null) {
            return DirectBatchRecord::fromRow($existingAfterLock);
        }

        if ($this->countActiveBatchesForAccount($key->provider, $key->accountId) >= $maxActiveBatchesPerAccount) {
            throw new OperationDenied(OperationDenialCode::DirectBatchAccountLimitReached->value);
        }

        $inserted = SqlRow::one(
            "INSERT INTO prc_direct_batches (
                id,
                compatibility_key,
                provider,
                account_id,
                catalog_account_id,
                model,
                api_version,
                origin,
                context_json,
                prompt_family,
                state,
                revision,
                item_count,
                total_wire_bytes,
                next_poll_at,
                provider_deadline_at,
                work_wait_deadline_at,
                financial_recovery_deadline_at,
                poll_attempts,
                reconcile_attempts,
                created_at,
                updated_at
            )
            SELECT
                ?::uuid,
                ?,
                ?,
                ?,
                ?::uuid,
                ?,
                ?,
                ?,
                ?::jsonb,
                ?,
                '".DirectBatchState::Collecting->value."',
                1,
                0,
                0,
                n.t,
                n.t + make_interval(secs => ?::integer),
                n.t + make_interval(secs => ?::integer),
                n.t + make_interval(secs => ?::integer),
                0,
                0,
                n.t,
                n.t
            FROM (SELECT clock_timestamp() AS t) n
            ON CONFLICT (compatibility_key) WHERE state = '".DirectBatchState::Collecting->value."'
            DO NOTHING
            RETURNING *",
            [
                $resolvedId,
                $key->hash,
                $key->provider,
                $key->accountId,
                $key->catalogAccountId,
                $key->model,
                $key->apiVersion,
                $key->origin,
                $key->contextJson,
                $key->promptFamily,
                $providerDeadlineSeconds,
                $workWaitDeadlineSeconds,
                $financialRecoveryDeadlineSeconds,
            ],
        );

        if ($inserted !== null) {
            return DirectBatchRecord::fromRow($inserted);
        }

        $concurrent = SqlRow::one(
            "SELECT *
             FROM prc_direct_batches
             WHERE compatibility_key = ?
               AND state = '".DirectBatchState::Collecting->value."'
             FOR UPDATE",
            [$key->hash],
        );

        return $concurrent !== null
            ? DirectBatchRecord::fromRow($concurrent)
            : throw new LogicException('Collecting DirectBatch missing after conflict.');
    }

    public function appendItemLocked(
        string $batchId,
        string $physicalCallId,
        string $logicalRequestId,
        string $reservationId,
        string $workId,
        string $analysisRunId,
        string $ownerAttemptId,
        int $authorizedWorkGeneration,
        int $requestEpoch,
        string $recipeHash,
        string $expectedInputHash,
        string $logicalKey,
        string $wireFingerprint,
        string $wireDisk,
        string $wireKey,
        string $wireSha256,
        int $wireBytes,
        string $wireMetaJson,
        ?string $itemId = null,
    ): DirectBatchItemRecord {
        CallerTransaction::require('DirectBatch item append');

        $resolvedItemId = $itemId ?? (string) Str::uuid7();
        self::assertUuid($resolvedItemId, 'itemId');
        self::assertUuid($batchId, 'batchId');
        self::assertUuid($physicalCallId, 'physicalCallId');
        self::assertUuid($logicalRequestId, 'logicalRequestId');
        self::assertUuid($reservationId, 'reservationId');
        self::assertUuid($workId, 'workId');
        self::assertUuid($analysisRunId, 'analysisRunId');
        self::assertUuid($ownerAttemptId, 'ownerAttemptId');

        if ($authorizedWorkGeneration < 1 || $requestEpoch < 1 || $wireBytes < 1) {
            throw new InvalidArgumentException('DirectBatch item generation, epoch and wireBytes must be positive.');
        }

        $recipeHex = self::assertSha256Hex($recipeHash, 'recipeHash');
        $inputHex = self::assertSha256Hex($expectedInputHash, 'expectedInputHash');
        $logicalKeyHex = self::assertSha256Hex($logicalKey, 'logicalKey');
        $fingerprintHex = self::assertSha256Hex($wireFingerprint, 'wireFingerprint');
        $wireShaHex = self::assertSha256Hex($wireSha256, 'wireSha256');

        if ($wireDisk === '' || $wireKey === '') {
            throw new InvalidArgumentException('DirectBatch item requires wireDisk and wireKey.');
        }

        $batchRow = SqlRow::one(
            'SELECT id, state, item_count FROM prc_direct_batches WHERE id = ?::uuid FOR UPDATE',
            [$batchId],
        );
        if ($batchRow === null) {
            throw new LogicException("DirectBatch not found: {$batchId}.");
        }
        if ($batchRow->string('state') !== DirectBatchState::Collecting->value) {
            throw new OperationDenied(DirectBatchDenial::NotCollecting->value);
        }
        if ($batchRow->int('item_count') >= 1000) {
            throw new OperationDenied(DirectBatchDenial::ItemLimitReached->value);
        }

        $itemRow = SqlRow::one(
            'INSERT INTO prc_direct_batch_items (
                id,
                batch_id,
                physical_call_id,
                logical_request_id,
                reservation_id,
                work_id,
                analysis_run_id,
                owner_attempt_id,
                authorized_work_generation,
                request_epoch,
                recipe_hash,
                expected_input_hash,
                logical_key,
                wire_fingerprint,
                wire_disk,
                wire_key,
                wire_sha256,
                wire_bytes,
                wire_meta_json,
                financial_state,
                consumer_state,
                created_at,
                updated_at
            )
            SELECT
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?::uuid,
                ?,
                ?,
                decode(?, \'hex\'),
                decode(?, \'hex\'),
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?::jsonb,
                ?,
                ?,
                n.t,
                n.t
            FROM (SELECT clock_timestamp() AS t) n
            RETURNING '.self::ITEM_SELECT_COLUMNS,
            [
                $resolvedItemId,
                $batchId,
                $physicalCallId,
                $logicalRequestId,
                $reservationId,
                $workId,
                $analysisRunId,
                $ownerAttemptId,
                $authorizedWorkGeneration,
                $requestEpoch,
                $recipeHex,
                $inputHex,
                $logicalKeyHex,
                $fingerprintHex,
                $wireDisk,
                $wireKey,
                $wireShaHex,
                $wireBytes,
                $wireMetaJson,
                DirectBatchItemFinancialState::Queued->value,
                DirectBatchItemConsumerState::Waiting->value,
            ],
        ) ?? throw new LogicException('DirectBatch item insert returned no row.');

        $updated = DB::affectingStatement(
            "UPDATE prc_direct_batches
             SET item_count = item_count + 1,
                 total_wire_bytes = total_wire_bytes + ?,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND state = '".DirectBatchState::Collecting->value."'
               AND item_count < 1000",
            [$wireBytes, $batchId],
        );
        if ($updated !== 1) {
            throw new LogicException('DirectBatch item count update conflict.');
        }

        return DirectBatchItemRecord::fromRow($itemRow);
    }

    public function countActiveBatchesForAccount(string $provider, string $accountId): int
    {
        $directBatchStateTerminal = DirectBatchStateSql::TERMINAL;
        $row = LedgerRow::one(
            "SELECT COUNT(*) AS cnt
             FROM prc_direct_batches
             WHERE provider = ?
               AND account_id = ?
               AND state NOT IN ({$directBatchStateTerminal})",
            [$provider, $accountId],
        );

        return $row?->int('cnt') ?? 0;
    }

    public function sealDueCollecting(int $maxItems, int $maxOpenAiBytes, int $maxGeminiBytes, int $collectWindowSeconds): int
    {
        if ($maxItems < 1 || $maxOpenAiBytes < 1 || $maxGeminiBytes < 1 || $collectWindowSeconds < 0) {
            throw new InvalidArgumentException('DirectBatch seal thresholds are invalid.');
        }

        $directBatchProviderGemini = DirectBatchProvider::Gemini->value;
        $directBatchProviderOpenAi = DirectBatchProvider::OpenAi->value;
        $batchCollecting = DirectBatchState::Collecting->value;
        $batchSealed = DirectBatchState::Sealed->value;

        return DB::affectingStatement(
            "UPDATE prc_direct_batches
             SET state = '{$batchSealed}',
                 sealed_at = COALESCE(sealed_at, clock_timestamp()),
                 next_poll_at = clock_timestamp(),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE state = '{$batchCollecting}'
               AND item_count > 0
               AND (
                   item_count >= ?
                   OR (provider = '{$directBatchProviderOpenAi}' AND total_wire_bytes >= ?)
                   OR (provider = '{$directBatchProviderGemini}' AND total_wire_bytes >= ?)
                   OR created_at + make_interval(secs => ?::integer) <= clock_timestamp()
               )",
            [$maxItems, $maxOpenAiBytes, $maxGeminiBytes, $collectWindowSeconds],
        );
    }

    /** @return list<string> */
    public function nextActionableBatchIds(int $limit = 10): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('DirectBatch actionable limit must be positive.');
        }

        $batchSubmitting = DirectBatchState::Submitting->value;
        $batchUploading = DirectBatchState::Uploading->value;
        $batchSettling = DirectBatchState::Settling->value;
        $batchDownloading = DirectBatchState::Downloading->value;
        $batchPolling = DirectBatchState::Polling->value;
        $batchSubmitReconciling = DirectBatchState::SubmitReconciling->value;
        $batchUploaded = DirectBatchState::Uploaded->value;
        $batchSealed = DirectBatchState::Sealed->value;
        $rows = LedgerRow::all(
            "SELECT id
             FROM prc_direct_batches
             WHERE state IN ('{$batchSealed}', '{$batchUploading}', '{$batchUploaded}', '{$batchSubmitting}', '{$batchSubmitReconciling}', '{$batchPolling}', '{$batchDownloading}', '{$batchSettling}')
               AND (processor_lease_until IS NULL OR processor_lease_until <= clock_timestamp())
               AND (state IN ('{$batchUploading}', '{$batchSubmitting}') OR next_poll_at <= clock_timestamp())
             ORDER BY next_poll_at ASC, created_at ASC, id ASC
             LIMIT ?",
            [$limit],
        );

        return array_map(static fn (LedgerRow $row): string => $row->string('id'), $rows);
    }

    public function claimProcessorLease(string $batchId, string $processorToken, int $leaseSeconds): ?DirectBatchRecord
    {
        self::assertUuid($batchId, 'batchId');
        self::assertUuid($processorToken, 'processorToken');
        if ($leaseSeconds < 1) {
            throw new InvalidArgumentException('DirectBatch processor lease must be positive.');
        }

        $directBatchStateTerminal = DirectBatchStateSql::TERMINAL;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET processor_token = ?::uuid,
                 processor_lease_until = clock_timestamp() + make_interval(secs => ?::integer),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND state NOT IN ({$directBatchStateTerminal})
               AND (processor_lease_until IS NULL OR processor_lease_until <= clock_timestamp())
             RETURNING *",
            [$processorToken, $leaseSeconds, $batchId],
        );

        return $row === null ? null : DirectBatchRecord::fromRow($row);
    }

    public function releaseProcessorLease(string $batchId, string $processorToken): void
    {
        self::assertUuid($batchId, 'batchId');
        self::assertUuid($processorToken, 'processorToken');

        DB::affectingStatement(
            'UPDATE prc_direct_batches
             SET processor_token = NULL,
                 processor_lease_until = NULL,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND processor_token = ?::uuid',
            [$batchId, $processorToken],
        );
    }

    public function findBatch(string $batchId): ?DirectBatchRecord
    {
        self::assertUuid($batchId, 'batchId');
        $row = SqlRow::one('SELECT * FROM prc_direct_batches WHERE id = ?::uuid', [$batchId]);

        return $row === null ? null : DirectBatchRecord::fromRow($row);
    }

    public function lockBatch(string $batchId): ?DirectBatchRecord
    {
        CallerTransaction::require('DirectBatch row lock');
        self::assertUuid($batchId, 'batchId');
        $row = SqlRow::one('SELECT * FROM prc_direct_batches WHERE id = ?::uuid FOR UPDATE', [$batchId]);

        return $row === null ? null : DirectBatchRecord::fromRow($row);
    }

    /** @return list<DirectBatchItemRecord> */
    public function itemsForBatch(string $batchId): array
    {
        self::assertUuid($batchId, 'batchId');
        $rows = SqlRow::all(
            'SELECT '.self::ITEM_SELECT_COLUMNS.'
             FROM prc_direct_batch_items
             WHERE batch_id = ?::uuid
             ORDER BY logical_key ASC, id ASC',
            [$batchId],
        );

        return array_map(DirectBatchItemRecord::fromRow(...), $rows);
    }

    public function findItemByPhysicalCall(string $physicalCallId): ?DirectBatchItemRecord
    {
        self::assertUuid($physicalCallId, 'physicalCallId');
        $row = SqlRow::one(
            'SELECT '.self::ITEM_SELECT_COLUMNS.'
             FROM prc_direct_batch_items
             WHERE physical_call_id = ?::uuid',
            [$physicalCallId],
        );

        return $row === null ? null : DirectBatchItemRecord::fromRow($row);
    }

    public function lockItemByPhysicalCall(string $physicalCallId): ?DirectBatchItemRecord
    {
        CallerTransaction::require('DirectBatch item row lock');
        self::assertUuid($physicalCallId, 'physicalCallId');
        $row = SqlRow::one(
            'SELECT '.self::ITEM_SELECT_COLUMNS.'
             FROM prc_direct_batch_items
             WHERE physical_call_id = ?::uuid
             FOR UPDATE',
            [$physicalCallId],
        );

        return $row === null ? null : DirectBatchItemRecord::fromRow($row);
    }

    public function activeRequestLinkForItem(string $physicalCallId): ?LedgerRow
    {
        CallerTransaction::require('DirectBatch request linkage check');
        self::assertUuid($physicalCallId, 'physicalCallId');

        return LedgerRow::one(
            "SELECT id, analysis_run_id, work_id, attempt_id, logical_request_id, physical_call_id,
                    encode(expected_input_hash, 'hex') AS expected_input_hash,
                    encode(recipe_hash, 'hex') AS recipe_hash,
                    recovery_active
             FROM prc_analysis_llm_requests
             WHERE physical_call_id = ?::uuid
             FOR SHARE",
            [$physicalCallId],
        );
    }

    public function lockGlobalBudgetAdvisory(string $lockPrefix): void
    {
        CallerTransaction::require('DirectBatch global budget advisory lock');
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$lockPrefix.':global_budget']);
    }

    public function findActiveItemForWork(string $workId): ?DirectBatchItemRecord
    {
        self::assertUuid($workId, 'workId');
        $row = SqlRow::one(
            'SELECT '.self::ITEM_SELECT_COLUMNS."
             FROM prc_direct_batch_items
             WHERE work_id = ?::uuid
               AND consumer_state IN ('".DirectBatchItemConsumerState::Waiting->value."', '".DirectBatchItemConsumerState::Woken->value."')
             ORDER BY created_at DESC, id DESC
             LIMIT 1",
            [$workId],
        );

        return $row === null ? null : DirectBatchItemRecord::fromRow($row);
    }

    public function markSealedLocked(string $batchId, string $manifestHash, int $expectedRevision): DirectBatchRecord
    {
        CallerTransaction::require('DirectBatch seal');
        self::assertUuid($batchId, 'batchId');
        $manifestHex = self::assertSha256Hex($manifestHash, 'manifestHash');

        $batchSealed = DirectBatchState::Sealed->value;
        $batchCollecting = DirectBatchState::Collecting->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchSealed}',
                 manifest_hash = ?,
                 sealed_at = COALESCE(sealed_at, clock_timestamp()),
                 next_poll_at = clock_timestamp(),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchCollecting}', '{$batchSealed}')
             RETURNING *",
            [$manifestHex, $batchId, $expectedRevision],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch seal transition or revision fence mismatch.');
    }

    public function markUploadingLocked(string $batchId, int $expectedRevision): DirectBatchRecord
    {
        CallerTransaction::require('DirectBatch uploading');
        self::assertUuid($batchId, 'batchId');

        $batchUploading = DirectBatchState::Uploading->value;
        $batchSealed = DirectBatchState::Sealed->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchUploading}',
                 submit_started_at = clock_timestamp(),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchSealed}', '{$batchUploading}')
             RETURNING *",
            [$batchId, $expectedRevision],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch uploading transition or revision fence mismatch.');
    }

    public function saveUploadedFileLocked(
        string $batchId,
        string $remoteInputFileId,
        int $expectedRevision,
        ?int $lastHttpStatus = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch uploaded file');
        self::assertUuid($batchId, 'batchId');
        if ($remoteInputFileId === '') {
            throw new InvalidArgumentException('DirectBatch remote_input_file_id must be non-empty.');
        }

        $batchUploading = DirectBatchState::Uploading->value;
        $batchSealed = DirectBatchState::Sealed->value;
        $batchUploaded = DirectBatchState::Uploaded->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchUploaded}',
                 remote_input_file_id = ?,
                 last_http_status = COALESCE(?::smallint, last_http_status),
                 last_error_code = NULL,
                 next_poll_at = clock_timestamp(),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchSealed}', '{$batchUploading}')
             RETURNING *",
            [$remoteInputFileId, $lastHttpStatus, $batchId, $expectedRevision],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch uploaded transition or revision fence mismatch.');
    }

    public function markSubmittingLocked(string $batchId, string $submitAttemptId, int $expectedRevision): DirectBatchRecord
    {
        CallerTransaction::require('DirectBatch submitting');
        self::assertUuid($batchId, 'batchId');
        self::assertUuid($submitAttemptId, 'submitAttemptId');

        $batchSubmitReconciling = DirectBatchState::SubmitReconciling->value;
        $batchSubmitting = DirectBatchState::Submitting->value;
        $batchUploaded = DirectBatchState::Uploaded->value;
        $batchSealed = DirectBatchState::Sealed->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchSubmitting}',
                 submit_attempt_id = ?::uuid,
                 submit_started_at = clock_timestamp(),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchSealed}', '{$batchUploaded}', '{$batchSubmitting}', '{$batchSubmitReconciling}')
             RETURNING *",
            [$submitAttemptId, $batchId, $expectedRevision],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch submitting transition or revision fence mismatch.');
    }

    public function markPollingLocked(
        string $batchId,
        string $remoteJobId,
        string $remoteStatus,
        DateTimeInterface $nextPollAt,
        int $expectedRevision,
        ?int $lastHttpStatus = null,
        ?DateTimeInterface $submittedAt = null,
        ?int $pollAttempts = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch polling');
        self::assertUuid($batchId, 'batchId');
        if ($remoteJobId === '' || $remoteStatus === '') {
            throw new InvalidArgumentException('DirectBatch polling requires remoteJobId and remoteStatus.');
        }

        $batchPolling = DirectBatchState::Polling->value;
        $batchSubmitReconciling = DirectBatchState::SubmitReconciling->value;
        $batchSubmitting = DirectBatchState::Submitting->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchPolling}',
                 remote_job_id = ?,
                 remote_status = ?,
                 submitted_at = COALESCE(submitted_at, ?::timestamptz, clock_timestamp()),
                 next_poll_at = ?::timestamptz,
                 poll_attempts = COALESCE(?::integer, CASE WHEN state = '{$batchPolling}' THEN poll_attempts + 1 ELSE 0 END),
                 last_http_status = COALESCE(?::smallint, last_http_status),
                 last_error_code = NULL,
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchSubmitting}', '{$batchSubmitReconciling}', '{$batchPolling}')
             RETURNING *",
            [
                $remoteJobId,
                $remoteStatus,
                $submittedAt?->format('Y-m-d H:i:s.uP'),
                $nextPollAt->format('Y-m-d H:i:s.uP'),
                $pollAttempts,
                $lastHttpStatus,
                $batchId,
                $expectedRevision,
            ],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch polling transition or revision fence mismatch.');
    }

    public function markSubmitReconcilingLocked(
        string $batchId,
        DateTimeInterface $nextPollAt,
        int $expectedRevision,
        ?int $lastHttpStatus = null,
        ?string $lastErrorCode = null,
        ?int $reconcileAttempts = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch submit reconcile');
        self::assertUuid($batchId, 'batchId');

        $batchSubmitReconciling = DirectBatchState::SubmitReconciling->value;
        $batchSubmitting = DirectBatchState::Submitting->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchSubmitReconciling}',
                 reconcile_attempts = COALESCE(?::integer, reconcile_attempts + 1),
                 next_poll_at = ?::timestamptz,
                 last_http_status = COALESCE(?::smallint, last_http_status),
                 last_error_code = COALESCE(?::text, last_error_code),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchSubmitting}', '{$batchSubmitReconciling}')
             RETURNING *",
            [
                $reconcileAttempts,
                $nextPollAt->format('Y-m-d H:i:s.uP'),
                $lastHttpStatus,
                $lastErrorCode,
                $batchId,
                $expectedRevision,
            ],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch submit_reconciling transition or revision fence mismatch.');
    }

    public function markDownloadingLocked(
        string $batchId,
        string $remoteStatus,
        ?string $remoteOutputFileId,
        ?string $remoteErrorFileId,
        DateTimeInterface $nextPollAt,
        int $expectedRevision,
        ?int $lastHttpStatus = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch downloading');
        self::assertUuid($batchId, 'batchId');
        if ($remoteStatus === '') {
            throw new InvalidArgumentException('DirectBatch downloading requires remoteStatus.');
        }

        $batchDownloading = DirectBatchState::Downloading->value;
        $batchPolling = DirectBatchState::Polling->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchDownloading}',
                 remote_status = ?,
                 remote_output_file_id = COALESCE(?::text, remote_output_file_id),
                 remote_error_file_id = COALESCE(?::text, remote_error_file_id),
                 next_poll_at = ?::timestamptz,
                 last_http_status = COALESCE(?::smallint, last_http_status),
                 last_error_code = NULL,
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchPolling}', '{$batchDownloading}')
             RETURNING *",
            [
                $remoteStatus,
                $remoteOutputFileId,
                $remoteErrorFileId,
                $nextPollAt->format('Y-m-d H:i:s.uP'),
                $lastHttpStatus,
                $batchId,
                $expectedRevision,
            ],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch downloading transition or revision fence mismatch.');
    }

    public function saveArtifactMetadataLocked(
        string $batchId,
        int $expectedRevision,
        ?string $jobArtifactDisk = null,
        ?string $jobArtifactKey = null,
        ?string $jobArtifactSha256 = null,
        ?string $outputArtifactDisk = null,
        ?string $outputArtifactKey = null,
        ?string $outputArtifactSha256 = null,
        ?string $errorArtifactDisk = null,
        ?string $errorArtifactKey = null,
        ?string $errorArtifactSha256 = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch artifact metadata');
        self::assertUuid($batchId, 'batchId');

        foreach ([
            'jobArtifactSha256' => $jobArtifactSha256,
            'outputArtifactSha256' => $outputArtifactSha256,
            'errorArtifactSha256' => $errorArtifactSha256,
        ] as $field => $sha) {
            if ($sha !== null) {
                self::assertSha256Hex($sha, $field);
            }
        }

        $row = SqlRow::one(
            'UPDATE prc_direct_batches
             SET remote_job_artifact_disk = COALESCE(?::text, remote_job_artifact_disk),
                 remote_job_artifact_key = COALESCE(?::text, remote_job_artifact_key),
                 remote_job_artifact_sha256 = COALESCE(?::char(64), remote_job_artifact_sha256),
                 remote_output_artifact_disk = COALESCE(?::text, remote_output_artifact_disk),
                 remote_output_artifact_key = COALESCE(?::text, remote_output_artifact_key),
                 remote_output_artifact_sha256 = COALESCE(?::char(64), remote_output_artifact_sha256),
                 remote_error_artifact_disk = COALESCE(?::text, remote_error_artifact_disk),
                 remote_error_artifact_key = COALESCE(?::text, remote_error_artifact_key),
                 remote_error_artifact_sha256 = COALESCE(?::char(64), remote_error_artifact_sha256),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
             RETURNING *',
            [
                $jobArtifactDisk,
                $jobArtifactKey,
                $jobArtifactSha256 === null ? null : strtolower($jobArtifactSha256),
                $outputArtifactDisk,
                $outputArtifactKey,
                $outputArtifactSha256 === null ? null : strtolower($outputArtifactSha256),
                $errorArtifactDisk,
                $errorArtifactKey,
                $errorArtifactSha256 === null ? null : strtolower($errorArtifactSha256),
                $batchId,
                $expectedRevision,
            ],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch artifact metadata update or revision fence mismatch.');
    }

    public function markSettlingLocked(string $batchId, int $expectedRevision, ?string $remoteStatus = null): DirectBatchRecord
    {
        CallerTransaction::require('DirectBatch settling');
        self::assertUuid($batchId, 'batchId');

        $batchSettling = DirectBatchState::Settling->value;
        $batchDownloading = DirectBatchState::Downloading->value;
        $batchPolling = DirectBatchState::Polling->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '{$batchSettling}',
                 remote_status = COALESCE(?::text, remote_status),
                 next_poll_at = clock_timestamp(),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state IN ('{$batchPolling}', '{$batchDownloading}', '{$batchSettling}')
             RETURNING *",
            [$remoteStatus, $batchId, $expectedRevision],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch settling transition or revision fence mismatch.');
    }

    public function markTerminalLocked(
        string $batchId,
        DirectBatchState $terminalState,
        int $expectedRevision,
        ?string $remoteStatus = null,
        ?int $lastHttpStatus = null,
        ?string $lastErrorCode = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch terminal transition');
        self::assertUuid($batchId, 'batchId');

        if (! $terminalState->isTerminal()) {
            throw new InvalidArgumentException("DirectBatch state {$terminalState->value} is not terminal.");
        }

        $directBatchStateTerminal = DirectBatchStateSql::TERMINAL;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = ?,
                 remote_status = COALESCE(?::text, remote_status),
                 last_http_status = COALESCE(?::smallint, last_http_status),
                 last_error_code = COALESCE(?::text, last_error_code),
                 completed_at = COALESCE(completed_at, clock_timestamp()),
                 processor_token = NULL,
                 processor_lease_until = NULL,
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state NOT IN ({$directBatchStateTerminal})
             RETURNING *",
            [
                $terminalState->value,
                $remoteStatus,
                $lastHttpStatus,
                $lastErrorCode,
                $batchId,
                $expectedRevision,
            ],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch terminal transition or revision fence mismatch.');
    }

    public function updateItemFinancialStateLocked(
        string $itemId,
        DirectBatchItemFinancialState $financialState,
        ?string $receiptOutcome = null,
        ?bool $markSettled = null,
    ): DirectBatchItemRecord {
        CallerTransaction::require('DirectBatch item financial state');
        self::assertUuid($itemId, 'itemId');

        $settled = $markSettled ?? in_array($financialState, [
            DirectBatchItemFinancialState::ReceiptRecorded,
            DirectBatchItemFinancialState::NotSent,
        ], true);

        $row = SqlRow::one(
            'UPDATE prc_direct_batch_items
             SET financial_state = ?,
                 receipt_outcome = COALESCE(?::text, receipt_outcome),
                 settled_at = CASE WHEN ?::boolean THEN COALESCE(settled_at, clock_timestamp()) ELSE settled_at END,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
             RETURNING '.self::ITEM_SELECT_COLUMNS,
            [$financialState->value, $receiptOutcome, $settled, $itemId],
        );

        return $row !== null
            ? DirectBatchItemRecord::fromRow($row)
            : throw new LogicException("DirectBatch item not found: {$itemId}.");
    }

    public function updateItemConsumerStateLocked(
        string $itemId,
        DirectBatchItemConsumerState $consumerState,
    ): DirectBatchItemRecord {
        CallerTransaction::require('DirectBatch item consumer state');
        self::assertUuid($itemId, 'itemId');

        $row = SqlRow::one(
            'UPDATE prc_direct_batch_items
             SET consumer_state = ?,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
             RETURNING '.self::ITEM_SELECT_COLUMNS,
            [$consumerState->value, $itemId],
        );

        return $row !== null
            ? DirectBatchItemRecord::fromRow($row)
            : throw new LogicException("DirectBatch item not found: {$itemId}.");
    }

    public function existsRemoteJobBinding(string $provider, string $accountId, string $remoteJobId): bool
    {
        if ($provider === '' || $accountId === '' || $remoteJobId === '') {
            return false;
        }

        return LedgerRow::one(
            'SELECT 1 AS found
             FROM prc_direct_batches
             WHERE provider = ?
               AND account_id = ?
               AND remote_job_id = ?
             LIMIT 1',
            [$provider, $accountId, $remoteJobId],
        ) !== null;
    }

    public function isBatchUnresolvedForReconcile(string $physicalCallId): bool
    {
        self::assertUuid($physicalCallId, 'physicalCallId');

        $financialUnknownUnresolved = DirectBatchItemFinancialState::UnknownUnresolved->value;
        $financialClaimed = DirectBatchItemFinancialState::Claimed->value;
        $financialQueued = DirectBatchItemFinancialState::Queued->value;
        $directBatchStateTerminal = DirectBatchStateSql::TERMINAL;

        return LedgerRow::one(
            "SELECT 1 AS protected
             FROM prc_direct_batch_items i
             JOIN prc_direct_batches b ON b.id = i.batch_id
             WHERE i.physical_call_id = ?::uuid
               AND (
                   b.state NOT IN ({$directBatchStateTerminal})
                   OR i.financial_state IN ('{$financialQueued}', '{$financialClaimed}')
                   OR (i.financial_state = '{$financialUnknownUnresolved}' AND b.financial_recovery_deadline_at > clock_timestamp())
               )
             LIMIT 1",
            [$physicalCallId],
        ) !== null;
    }

    /** @return list<string> */
    public function collectingBatchIdsWithInvalidItems(int $limit = 10): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('DirectBatch invalid-collecting limit must be positive.');
        }

        $intentActive = IntentState::Active->value;
        $deferWaitingRemoteJob = DeferralReason::WaitingRemoteJob->value;
        $workDeferred = WorkState::Deferred->value;
        $consumerWaiting = DirectBatchItemConsumerState::Waiting->value;
        $financialQueued = DirectBatchItemFinancialState::Queued->value;
        $batchCollecting = DirectBatchState::Collecting->value;
        $rows = LedgerRow::all(
            "SELECT DISTINCT b.id
             FROM prc_direct_batches b
             JOIN prc_direct_batch_items i ON i.batch_id = b.id
             LEFT JOIN prc_process_work w ON w.id = i.work_id
             LEFT JOIN prc_operation_intents oi ON oi.id = w.intent_id
             LEFT JOIN prc_analysis_llm_requests r ON r.physical_call_id = i.physical_call_id
             WHERE b.state = '{$batchCollecting}'
               AND (b.processor_lease_until IS NULL OR b.processor_lease_until <= clock_timestamp())
               AND (
                   i.financial_state <> '{$financialQueued}'
                   OR i.consumer_state <> '{$consumerWaiting}'
                   OR w.id IS NULL
                   OR w.state <> '{$workDeferred}'
                   OR w.reason_code IS DISTINCT FROM '{$deferWaitingRemoteJob}'
                   OR encode(w.input_hash, 'hex') <> encode(i.expected_input_hash, 'hex')
                   OR (w.intent_id IS NOT NULL AND oi.state IS DISTINCT FROM '{$intentActive}')
                   OR r.physical_call_id IS NULL
                   OR r.recovery_active = false
               )
             ORDER BY b.id ASC
             LIMIT ?",
            [$limit],
        );

        return array_map(static fn (LedgerRow $row): string => $row->string('id'), $rows);
    }

    /** @return array<string, LedgerRow> */
    public function findItemValidationRowsForBatch(string $batchId): array
    {
        self::assertUuid($batchId, 'batchId');

        $rows = LedgerRow::all(
            "SELECT i.id,
                    i.physical_call_id,
                    i.work_id,
                    i.financial_state,
                    i.consumer_state,
                    encode(i.expected_input_hash, 'hex') AS expected_input_hash,
                    w.id AS live_work_id,
                    w.state AS work_state,
                    w.reason_code AS work_reason_code,
                    encode(w.input_hash, 'hex') AS work_input_hash,
                    w.intent_id,
                    oi.state AS intent_state,
                    COALESCE(r.recovery_active, false) AS recovery_active
             FROM prc_direct_batch_items i
             LEFT JOIN prc_process_work w ON w.id = i.work_id
             LEFT JOIN prc_operation_intents oi ON oi.id = w.intent_id
             LEFT JOIN prc_analysis_llm_requests r ON r.physical_call_id = i.physical_call_id
             WHERE i.batch_id = ?::uuid
             ORDER BY i.physical_call_id ASC",
            [$batchId],
        );

        $byCallId = [];
        foreach ($rows as $row) {
            $byCallId[$row->string('physical_call_id')] = $row;
        }

        return $byCallId;
    }

    /** @return list<DirectBatchItemRecord> */
    public function lockItemsForBatch(string $batchId): array
    {
        CallerTransaction::require('DirectBatch batch items lock');
        self::assertUuid($batchId, 'batchId');

        $rows = SqlRow::all(
            'SELECT '.self::ITEM_SELECT_COLUMNS.'
             FROM prc_direct_batch_items
             WHERE batch_id = ?::uuid
             ORDER BY physical_call_id ASC
             FOR UPDATE',
            [$batchId],
        );

        return array_map(DirectBatchItemRecord::fromRow(...), $rows);
    }

    public function deleteUnclaimedItemLocked(string $itemId): bool
    {
        CallerTransaction::require('DirectBatch unclaimed item delete');
        self::assertUuid($itemId, 'itemId');

        return DB::affectingStatement(
            "DELETE FROM prc_direct_batch_items
             WHERE id = ?::uuid
               AND financial_state IN ('".DirectBatchItemFinancialState::Queued->value."', '".DirectBatchItemFinancialState::NotSent->value."')",
            [$itemId],
        ) === 1;
    }

    public function recountActiveItemsLocked(string $batchId, int $expectedRevision): DirectBatchRecord
    {
        CallerTransaction::require('DirectBatch recount active items');
        self::assertUuid($batchId, 'batchId');

        $batchSealed = DirectBatchState::Sealed->value;
        $batchCollecting = DirectBatchState::Collecting->value;
        $financialNotSent = DirectBatchItemFinancialState::NotSent->value;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches b
             SET item_count = COALESCE(counts.cnt, 0),
                 total_wire_bytes = COALESCE(counts.bytes, 0),
                 revision = b.revision + 1,
                 updated_at = clock_timestamp()
             FROM (
                 SELECT COUNT(*)::integer AS cnt,
                        COALESCE(SUM(wire_bytes), 0)::bigint AS bytes
                 FROM prc_direct_batch_items
                 WHERE batch_id = ?::uuid
                   AND financial_state <> '{$financialNotSent}'
             ) counts
             WHERE b.id = ?::uuid
               AND b.revision = ?
               AND b.state IN ('{$batchCollecting}', '{$batchSealed}')
               AND b.manifest_hash IS NULL
             RETURNING b.*",
            [$batchId, $batchId, $expectedRevision],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch recount transition or revision fence mismatch.');
    }

    public function rescheduleNextPollLocked(
        string $batchId,
        DateTimeInterface $nextPollAt,
        int $expectedRevision,
        ?int $lastHttpStatus = null,
        ?string $lastErrorCode = null,
        bool $incrementPollAttempts = false,
        bool $incrementReconcileAttempts = false,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch next poll reschedule');
        self::assertUuid($batchId, 'batchId');

        $directBatchStateTerminal = DirectBatchStateSql::TERMINAL;
        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET next_poll_at = ?::timestamptz,
                 last_http_status = COALESCE(?::smallint, last_http_status),
                 last_error_code = COALESCE(?::text, last_error_code),
                 poll_attempts = CASE WHEN ?::boolean THEN poll_attempts + 1 ELSE poll_attempts END,
                 reconcile_attempts = CASE WHEN ?::boolean THEN reconcile_attempts + 1 ELSE reconcile_attempts END,
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state NOT IN ({$directBatchStateTerminal})
             RETURNING *",
            [
                $nextPollAt->format('Y-m-d H:i:s.uP'),
                $lastHttpStatus,
                $lastErrorCode,
                $incrementPollAttempts,
                $incrementReconcileAttempts,
                $batchId,
                $expectedRevision,
            ],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch reschedule or revision fence mismatch.');
    }

    public function revertUploadingToSealedLocked(
        string $batchId,
        DateTimeInterface $nextPollAt,
        int $expectedRevision,
        ?int $lastHttpStatus = null,
        ?string $lastErrorCode = null,
    ): DirectBatchRecord {
        CallerTransaction::require('DirectBatch upload retry revert');
        self::assertUuid($batchId, 'batchId');

        $row = SqlRow::one(
            "UPDATE prc_direct_batches
             SET state = '".DirectBatchState::Sealed->value."',
                 next_poll_at = ?::timestamptz,
                 last_http_status = COALESCE(?::smallint, last_http_status),
                 last_error_code = COALESCE(?::text, last_error_code),
                 revision = revision + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?::uuid
               AND revision = ?
               AND state = '".DirectBatchState::Uploading->value."'
             RETURNING *",
            [
                $nextPollAt->format('Y-m-d H:i:s.uP'),
                $lastHttpStatus,
                $lastErrorCode,
                $batchId,
                $expectedRevision,
            ],
        );

        return $row !== null
            ? DirectBatchRecord::fromRow($row)
            : throw new LogicException('DirectBatch revert uploading transition or revision fence mismatch.');
    }

    private static function assertUuid(string $value, string $field): void
    {
        if (! Str::isUuid($value)) {
            throw new InvalidArgumentException("Invalid DirectBatch UUID for {$field}.");
        }
    }

    private static function assertSha256Hex(string $value, string $field): string
    {
        if (preg_match('/^[0-9a-fA-F]{64}$/D', $value) !== 1) {
            throw new InvalidArgumentException("Invalid DirectBatch SHA-256 hex for {$field}.");
        }

        return strtolower($value);
    }
}

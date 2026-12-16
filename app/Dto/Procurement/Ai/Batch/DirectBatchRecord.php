<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Batch;

use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Support\Database\SqlRow;

/**
 * Снимок строки таблицы `prc_direct_batches`.
 */
final readonly class DirectBatchRecord
{
    public function __construct(
        public string $id,
        public string $compatibilityKey,
        public string $provider,
        public string $accountId,
        public ?string $catalogAccountId,
        public string $model,
        public string $apiVersion,
        public string $origin,
        public string $contextJson,
        public string $promptFamily,
        public DirectBatchState $state,
        public int $revision,
        public ?string $processorToken,
        public ?string $processorLeaseUntil,
        public ?string $manifestHash,
        public ?string $submitAttemptId,
        public int $itemCount,
        public int $totalWireBytes,
        public ?string $remoteInputFileId,
        public ?string $remoteJobId,
        public ?string $remoteStatus,
        public ?string $remoteOutputFileId,
        public ?string $remoteErrorFileId,
        public ?string $remoteJobArtifactDisk,
        public ?string $remoteJobArtifactKey,
        public ?string $remoteJobArtifactSha256,
        public ?string $remoteOutputArtifactDisk,
        public ?string $remoteOutputArtifactKey,
        public ?string $remoteOutputArtifactSha256,
        public ?string $remoteErrorArtifactDisk,
        public ?string $remoteErrorArtifactKey,
        public ?string $remoteErrorArtifactSha256,
        public ?string $submitStartedAt,
        public ?string $submittedAt,
        public string $nextPollAt,
        public string $providerDeadlineAt,
        public string $workWaitDeadlineAt,
        public string $financialRecoveryDeadlineAt,
        public int $pollAttempts,
        public int $reconcileAttempts,
        public ?int $lastHttpStatus,
        public ?string $lastErrorCode,
        public ?string $sealedAt,
        public ?string $completedAt,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    public static function fromRow(SqlRow $row): self
    {
        return new self(
            id: $row->string('id'),
            compatibilityKey: $row->string('compatibility_key'),
            provider: $row->string('provider'),
            accountId: $row->string('account_id'),
            catalogAccountId: $row->nullableString('catalog_account_id'),
            model: $row->string('model'),
            apiVersion: $row->string('api_version'),
            origin: $row->string('origin'),
            contextJson: $row->string('context_json'),
            promptFamily: $row->string('prompt_family'),
            state: DirectBatchState::from($row->string('state')),
            revision: $row->int('revision'),
            processorToken: $row->nullableString('processor_token'),
            processorLeaseUntil: $row->nullableString('processor_lease_until'),
            manifestHash: $row->nullableString('manifest_hash'),
            submitAttemptId: $row->nullableString('submit_attempt_id'),
            itemCount: $row->int('item_count'),
            totalWireBytes: $row->int('total_wire_bytes'),
            remoteInputFileId: $row->nullableString('remote_input_file_id'),
            remoteJobId: $row->nullableString('remote_job_id'),
            remoteStatus: $row->nullableString('remote_status'),
            remoteOutputFileId: $row->nullableString('remote_output_file_id'),
            remoteErrorFileId: $row->nullableString('remote_error_file_id'),
            remoteJobArtifactDisk: $row->nullableString('remote_job_artifact_disk'),
            remoteJobArtifactKey: $row->nullableString('remote_job_artifact_key'),
            remoteJobArtifactSha256: $row->nullableString('remote_job_artifact_sha256'),
            remoteOutputArtifactDisk: $row->nullableString('remote_output_artifact_disk'),
            remoteOutputArtifactKey: $row->nullableString('remote_output_artifact_key'),
            remoteOutputArtifactSha256: $row->nullableString('remote_output_artifact_sha256'),
            remoteErrorArtifactDisk: $row->nullableString('remote_error_artifact_disk'),
            remoteErrorArtifactKey: $row->nullableString('remote_error_artifact_key'),
            remoteErrorArtifactSha256: $row->nullableString('remote_error_artifact_sha256'),
            submitStartedAt: $row->nullableString('submit_started_at'),
            submittedAt: $row->nullableString('submitted_at'),
            nextPollAt: $row->string('next_poll_at'),
            providerDeadlineAt: $row->string('provider_deadline_at'),
            workWaitDeadlineAt: $row->string('work_wait_deadline_at'),
            financialRecoveryDeadlineAt: $row->string('financial_recovery_deadline_at'),
            pollAttempts: $row->int('poll_attempts'),
            reconcileAttempts: $row->int('reconcile_attempts'),
            lastHttpStatus: $row->nullableInt('last_http_status'),
            lastErrorCode: $row->nullableString('last_error_code'),
            sealedAt: $row->nullableString('sealed_at'),
            completedAt: $row->nullableString('completed_at'),
            createdAt: $row->string('created_at'),
            updatedAt: $row->string('updated_at'),
        );
    }
}

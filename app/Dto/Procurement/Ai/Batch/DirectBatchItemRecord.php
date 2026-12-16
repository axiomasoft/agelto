<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Batch;

use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Support\Database\SqlRow;

/**
 * Снимок строки таблицы `prc_direct_batch_items`.
 */
final readonly class DirectBatchItemRecord
{
    public function __construct(
        public string $id,
        public string $batchId,
        public string $physicalCallId,
        public string $logicalRequestId,
        public string $reservationId,
        public string $workId,
        public string $analysisRunId,
        public string $ownerAttemptId,
        public int $authorizedWorkGeneration,
        public int $requestEpoch,
        public string $recipeHash,
        public string $expectedInputHash,
        public string $logicalKey,
        public string $wireFingerprint,
        public string $wireDisk,
        public string $wireKey,
        public string $wireSha256,
        public int $wireBytes,
        public string $wireMetaJson,
        public DirectBatchItemFinancialState $financialState,
        public DirectBatchItemConsumerState $consumerState,
        public ?string $receiptOutcome,
        public ?string $settledAt,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    public static function fromRow(SqlRow $row): self
    {
        return new self(
            id: $row->string('id'),
            batchId: $row->string('batch_id'),
            physicalCallId: $row->string('physical_call_id'),
            logicalRequestId: $row->string('logical_request_id'),
            reservationId: $row->string('reservation_id'),
            workId: $row->string('work_id'),
            analysisRunId: $row->string('analysis_run_id'),
            ownerAttemptId: $row->string('owner_attempt_id'),
            authorizedWorkGeneration: $row->int('authorized_work_generation'),
            requestEpoch: $row->int('request_epoch'),
            recipeHash: $row->string('recipe_hash_hex'),
            expectedInputHash: $row->string('expected_input_hash_hex'),
            logicalKey: $row->string('logical_key'),
            wireFingerprint: $row->string('wire_fingerprint'),
            wireDisk: $row->string('wire_disk'),
            wireKey: $row->string('wire_key'),
            wireSha256: $row->string('wire_sha256'),
            wireBytes: $row->int('wire_bytes'),
            wireMetaJson: $row->string('wire_meta_json'),
            financialState: DirectBatchItemFinancialState::from($row->string('financial_state')),
            consumerState: DirectBatchItemConsumerState::from($row->string('consumer_state')),
            receiptOutcome: $row->nullableString('receipt_outcome'),
            settledAt: $row->nullableString('settled_at'),
            createdAt: $row->string('created_at'),
            updatedAt: $row->string('updated_at'),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Ai\Execution\RecoveredProviderAsset;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Provider\ConsumesProviderOperation;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;

/** The proposed chunk is transient; the persisted checkpoint contains references only. */
final readonly class ExtractionProgress implements ConsumesProviderOperation, StageCheckpoint
{
    /**
     * @param  list<ValidatedChunk>  $chunks
     * @param  array<string,int>  $depths
     * @param  array<string,int>  $reasks
     * @param  ?array{account: string, catalog_account_id?: ?string, model: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, scope: string, used_tokens?: ?int}  $geminiContinuation
     * @param  array<string,mixed>|null  $repairPayload
     */
    public function __construct(
        public ?ExtractionCheckpoint $checkpoint = null,
        public array $depths = [],
        public array $reasks = [],
        public ?BlockedReason $blocked = null,
        public array $chunks = [],
        public ?ProcessUuid $physicalCallId = null,
        public ?VerifiedReceipt $receipt = null,
        public RowRange|PageRange|PositionRange|null $consumedRange = null,
        public ?RecoveredProviderAsset $recoveredAsset = null,
        public ?array $geminiContinuation = null,
        public int $repairAttempts = 0,
        public string $primaryCostUsd = '0.00000000',
        public string $cumulativeRepairCostUsd = '0.00000000',
        public ?string $repairReason = null,
        public ?array $repairPayload = null,
        public ?string $pendingFallbackChunkJson = null,
        public ?string $consumedRepairTargetIdentity = null,
        public int $calls = 0,
        public bool $local = false,
    ) {
        if ($calls < 0 || $calls > 511 || count($chunks) > 40) {
            throw new \InvalidArgumentException('Invalid extraction batch.');
        }
        if ($repairAttempts < 0 || $repairAttempts > 2) {
            throw new \InvalidArgumentException('Invalid bounded repair attempts.');
        }
        foreach ([$depths, $reasks] as $index => $map) {
            if (count($map) > 511) {
                throw new \InvalidArgumentException('Extraction progress map exceeds the split tree bound.');
            }
            foreach ($map as $key => $ordinal) {
                if (preg_match('/^[a-f0-9]{64}$/D', $key) !== 1 || $ordinal < 0 || $ordinal > ($index === 0 ? 16 : 1)) {
                    throw new \InvalidArgumentException('Invalid bounded extraction progress.');
                }
            }
        }
        if ($local && ($chunks === [] || $physicalCallId !== null || $receipt !== null || $calls !== 0 || $consumedRange !== null)) {
            throw new \InvalidArgumentException('Local output cannot consume an extraction receipt.');
        }
        if ($chunks !== [] && ($checkpoint === null || ($physicalCallId === null && ! $local && ! in_array($repairReason, RepairDeclined::REASONS, true)))) {
            throw new \InvalidArgumentException('Chunk requires explicit progress and operation consumption.');
        }
        if ($recoveredAsset !== null && ($chunks !== [] || $consumedRange !== null || $blocked !== null
            || $receipt !== $recoveredAsset->receipt || $physicalCallId?->value !== $receipt->call->authorization->physicalCallId)) {
            throw new \InvalidArgumentException('Asset recovery cannot accept model output.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }

    public function consumedPhysicalCallId(): ?ProcessUuid
    {
        return $this->physicalCallId;
    }

    public function withRecoveredAsset(RecoveredProviderAsset $recovery): self
    {
        return new self($this->checkpoint, $this->depths, $this->reasks, $this->blocked, physicalCallId: new ProcessUuid($recovery->receipt->call->authorization->physicalCallId), receipt: $recovery->receipt, recoveredAsset: $recovery, geminiContinuation: $this->geminiContinuation,
            repairAttempts: $this->repairAttempts, primaryCostUsd: $this->primaryCostUsd, cumulativeRepairCostUsd: $this->cumulativeRepairCostUsd,
            repairReason: $this->repairReason, repairPayload: $this->repairPayload, pendingFallbackChunkJson: $this->pendingFallbackChunkJson, calls: $this->calls);
    }
}

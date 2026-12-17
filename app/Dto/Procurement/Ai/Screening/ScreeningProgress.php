<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Dto\Procurement\Ai\Execution\RecoveredProviderAsset;
use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Provider\ConsumesProviderOperation;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;

final readonly class ScreeningProgress implements ConsumesProviderOperation, StageCheckpoint
{
    /**
     * @param  array<string, mixed>|null  $hybridResultPayload
     * @param  array<string, mixed>|null  $hybridEscalationPayload
     * @param  ?array{account: string, catalog_account_id?: ?string, model: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, scope: string, used_tokens?: ?int}  $geminiContinuation
     * @param  array<string, mixed>|null  $secondOpinionSummary
     */
    public function __construct(
        public int $reaskOrdinal = 0,
        public ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult|null $result = null,
        public ?BlockedReason $blocked = null,
        public ?ProcessUuid $physicalCallId = null,
        public ?VerifiedReceipt $receipt = null,
        public ?RecoveredProviderAsset $recoveredAsset = null,
        public ?DiscoveryCheckpoint $discovery = null,
        public ?PageRange $consumedRange = null,
        public ?PageSourceManifest $preparedSource = null,
        public bool $deterministicNative = false,
        public int $columnMapperReaskOrdinal = 0,
        public bool $hybridExcelCompleted = false,
        public bool $hybridExcelEscalated = false,
        public ?string $hybridEscalationReason = null,
        public ?TaskPurpose $consumedPurpose = null,
        public ?string $hybridOutputHash = null,
        public ?array $hybridResultPayload = null,
        public ?array $hybridEscalationPayload = null,
        public ?array $geminiContinuation = null,
        public bool $secondOpinionAttempted = false,
        public bool $secondOpinionCall = false,
        public ?bool $secondOpinionAvailable = null,
        public ?array $secondOpinionSummary = null,
        public ?string $escalationBranchReason = null,
    ) {
        if ($reaskOrdinal < 0 || $reaskOrdinal > 1
            || $columnMapperReaskOrdinal < 0 || $columnMapperReaskOrdinal > 1
            || ($hybridExcelCompleted && $hybridExcelEscalated)
            || ($result !== null && $blocked !== null && $discovery === null && ! $hybridExcelEscalated && ! $secondOpinionCall)
            || (($physicalCallId === null) !== ($receipt === null))) {
            throw new \InvalidArgumentException('Invalid bounded screening progress.');
        }
        if ($deterministicNative && ($physicalCallId !== null || $recoveredAsset !== null || $discovery !== null || $consumedRange !== null || $preparedSource !== null || $hybridExcelCompleted || $hybridExcelEscalated || $secondOpinionCall)) {
            throw new \InvalidArgumentException('Deterministic native screening cannot mix with LLM provider operations.');
        }
        if ($recoveredAsset !== null && ($blocked !== null || $consumedRange !== null || $receipt !== $recoveredAsset->receipt
            || $physicalCallId?->value !== $receipt->call->authorization->physicalCallId)) {
            throw new \InvalidArgumentException('Asset recovery cannot accept screening output.');
        }
        if ($preparedSource !== null && ($result !== null || $blocked !== null || $physicalCallId !== null || $discovery !== null || $hybridExcelCompleted || $hybridExcelEscalated || $secondOpinionCall)) {
            throw new \InvalidArgumentException('Source materialization precedes every provider operation.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Screening;
    }

    public function consumedPhysicalCallId(): ?ProcessUuid
    {
        return $this->physicalCallId;
    }

    public function withRecoveredAsset(RecoveredProviderAsset $recovery): self
    {
        return new self(
            reaskOrdinal: $this->reaskOrdinal,
            result: $this->result,
            physicalCallId: new ProcessUuid($recovery->receipt->call->authorization->physicalCallId),
            receipt: $recovery->receipt,
            recoveredAsset: $recovery,
            discovery: $this->discovery,
            columnMapperReaskOrdinal: $this->columnMapperReaskOrdinal,
            hybridExcelCompleted: $this->hybridExcelCompleted,
            hybridExcelEscalated: $this->hybridExcelEscalated,
            hybridEscalationReason: $this->hybridEscalationReason,
            hybridOutputHash: $this->hybridOutputHash,
            hybridResultPayload: $this->hybridResultPayload,
            hybridEscalationPayload: $this->hybridEscalationPayload,
            geminiContinuation: $this->geminiContinuation,
            secondOpinionAttempted: $this->secondOpinionAttempted,
            secondOpinionAvailable: $this->secondOpinionAvailable,
            secondOpinionSummary: $this->secondOpinionSummary,
            escalationBranchReason: $this->escalationBranchReason,
        );
    }
}

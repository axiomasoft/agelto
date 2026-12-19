<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use App\Dto\Procurement\Ai\Batch\DirectBatchItemRecord;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use InvalidArgumentException;

final readonly class BatchWireReader
{
    public function __construct(
        private DirectBatchWireStorage $wires,
    ) {}

    /**
     * @param  list<DirectBatchItemRecord>  $items
     * @return non-empty-list<ProviderWireRequest>
     */
    public function restoreWires(array $items): array
    {
        $wires = [];
        foreach ($items as $item) {
            $wires[] = $this->wires->restore($item);
        }
        if ($wires === []) {
            throw new InvalidArgumentException('DirectBatch requires at least one item.');
        }

        return $wires;
    }

    public function buildAuxiliaryPlan(
        DirectBatch $directBatch,
        ProviderWireRequest $firstWire,
        string $batchId,
        OperationPurpose $purpose,
        ?string $remoteId,
    ): ProviderOperationPlan {
        $basePricing = $firstWire->operation->pricing;
        $auxPricing = new PricingSnapshot(
            currency: $basePricing->currency,
            version: $basePricing->version,
            purpose: $purpose,
            inputMaxTokens: $basePricing->inputMaxTokens,
            outputMaxTokens: $basePricing->outputMaxTokens,
            thinkingMaxTokens: 0,
            thinkingIncludedInOutput: true,
            inputPerMillion: 0,
            outputPerMillion: 0,
            thinkingPerMillion: 0,
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: $basePricing->boundEvidence,
            validUntil: $basePricing->validUntil,
            schemaVersion: $basePricing->schemaVersion,
            tierMultiplier: '1.0',
        );

        return new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $firstWire->operation->identity->recipeHash,
                inputHash: $directBatch->inputHash($purpose, $remoteId),
                purpose: $purpose,
                semanticReaskOrdinal: 0,
                replayIntentId: $batchId,
            ),
            context: $firstWire->operation->context,
            pricing: $auxPricing,
            consumerCorrelationId: $batchId,
            maxPhysicalAttempts: 1,
        );
    }
}

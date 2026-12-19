<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;

final readonly class PreparedGeneration
{
    /** @param list<ProviderFileAsset> $geminiFiles */
    public function __construct(
        public ProviderOperationPlan $plan,
        public RowRange|PageRange|PositionRange|null $targetRange,
        public RowRange|PageRange|PositionRange|null $visionRange,
        public array $geminiFiles,
        public ?string $previousInteractionId,
        public bool $isolated,
        public bool $requiresRawPdfVision,
    ) {}
}

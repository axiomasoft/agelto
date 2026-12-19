<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

final readonly class LiveEstimateSession
{
    /** @param numeric-string $capUsd */
    public function __construct(
        public AnalysisRunSnapshot $run,
        public AnalysisProviderConnection $connection,
        public ProcessUuid $targetId,
        public string $periodId,
        public PageSourceManifest $manifest,
        public StructuredTaskValidator $validator,
        public AnalysisCallCoordinator $coordinator,
        public RequestRepository $requests,
        public ReceiptStore $receipts,
        public string $capUsd,
    ) {}
}

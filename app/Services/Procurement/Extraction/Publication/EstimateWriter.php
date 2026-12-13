<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Repositories\Procurement\Estimate\Publication\EstimateMaterializationRepository;

final readonly class EstimateWriter
{
    public function __construct(private EstimateMaterializationRepository $materialization = new EstimateMaterializationRepository) {}

    public function writeEstimate(CanonicalEstimateDocument $estimate): void
    {
        $this->materialization->writeEstimate($estimate);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;

final readonly class DefaultEnvTargetSelector implements AnalysisTargetSelector
{
    public function __construct(private AnalysisProviderConnections $connections) {}

    public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
    {
        return $this->connections->preferred()->context;
    }
}

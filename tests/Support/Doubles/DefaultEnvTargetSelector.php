<?php

declare(strict_types=1);

namespace Tests\Support\Doubles;

use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;

/** Test double: always selects the preferred configured provider connection. */
final readonly class DefaultEnvTargetSelector implements AnalysisTargetSelector
{
    public function __construct(private AnalysisProviderConnections $connections) {}

    public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
    {
        return $this->connections->preferred()->context;
    }

    public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
    {
        return $this->connections->preferred()->context;
    }
}

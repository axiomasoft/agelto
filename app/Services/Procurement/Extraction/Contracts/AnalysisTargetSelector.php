<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Contracts;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;

interface AnalysisTargetSelector
{
    public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext;
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Contracts;

use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;

interface AnalysisTargetSelector
{
    public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext;

    /**
     * Same screening-triage routing as selectForDocument(), for a prepared text that is not
     * stored as a document representation (CLI dry-run). Nothing is recorded for it.
     */
    public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext;
}

<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Authority;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\ProcessValue;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;

/** Mutable head реальной subject row, прочитанный уже под её FOR UPDATE lock. */
final readonly class LockedSubject
{
    public function __construct(public SubjectKey $subject, public int $headGeneration, public ?int $inputRevision, public ?int $currentDocumentVersionId = null,
        public ?int $analysisGeneration = null, public ?ProcessUuid $currentAnalysisRunId = null,
        public ?ContentHash $recipeHash = null, public ?int $expectedDocumentHeadGeneration = null, public ?int $expectedAnalysisGeneration = null,
        public ?ContentHash $currentAnalysisRecipeHash = null, public ?ContentHash $currentAnalysisRepresentationHash = null,
        public AnalysisRunRole $runRole = AnalysisRunRole::Default, public ?AnalysisInputMode $inputMode = null)
    {
        ProcessValue::positive($headGeneration);
        if ($currentDocumentVersionId !== null) {
            ProcessValue::positive($currentDocumentVersionId);
        }
        if ($inputRevision !== null) {
            ProcessValue::positive($inputRevision);
        }
    }
}

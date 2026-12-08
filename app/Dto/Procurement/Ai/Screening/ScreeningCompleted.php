<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class ScreeningCompleted implements ValidatedStageResult
{
    public function __construct(
        public ProcessUuid $runId,
        public WorkId $sourceWorkId,
        public ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult $result,
        public bool $deterministicNative = false,
        public bool $hybridExcel = false,
    ) {}

    public function stage(): StageCode
    {
        return StageCode::Screening;
    }
}

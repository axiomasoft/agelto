<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Prepare;

use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class RestoredArchiveMember implements ValidatedStageResult
{
    public function __construct(public int $parentVersionId)
    {
        if ($parentVersionId < 1) {
            throw new \InvalidArgumentException('Invalid archive version.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }
}

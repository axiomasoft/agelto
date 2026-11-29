<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class AttachedDocumentUpload implements StageCheckpoint
{
    public function __construct(public ProcessUuid $fileId, public ContentHash $sourceHash) {}

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }
}

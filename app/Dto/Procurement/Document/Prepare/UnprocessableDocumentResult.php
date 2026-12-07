<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Prepare;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Core\StageCode;

final readonly class UnprocessableDocumentResult implements ValidatedStageResult
{
    public function __construct(
        public DocumentHead $head,
        public UnprocessableReason $reason,
        public string $detail,
    ) {
        if ($head->versionId === null) {
            throw new \InvalidArgumentException('Unprocessable document result requires a document version.');
        }
    }

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }
}

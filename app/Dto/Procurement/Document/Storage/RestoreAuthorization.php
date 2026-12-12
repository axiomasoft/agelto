<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Storage;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;

final readonly class RestoreAuthorization
{
    public function __construct(public ProcessUuid $workId, public int $generation, public BlobReference $blob, public ?string $archiveMemberPath = null) {}
}

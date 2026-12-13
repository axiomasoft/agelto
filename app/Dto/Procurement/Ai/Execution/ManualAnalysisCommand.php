<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;

/** Проверенные параметры очереди ручного анализа, включая версию для восстановления. */
final readonly class ManualAnalysisCommand
{
    public function __construct(
        public ProcessUuid $requestId,
        public ProcessUuid $commandId,
        public int $actorId,
        public int $documentId,
        public PinnedLlmContext $context,
        public bool $forceFresh,
        public ?int $restoreVersionId,
        public ?ProcessUuid $previousRunId,
    ) {}
}

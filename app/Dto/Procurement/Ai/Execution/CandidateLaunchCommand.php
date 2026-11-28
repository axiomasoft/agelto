<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Enums\Procurement\Ai\AnalysisInputMode;

final readonly class CandidateLaunchCommand
{
    public function __construct(
        public string $commandId,
        public int $documentVersionId,
        public ?string $basisRunId,
        public AnalysisInputMode $inputMode,
        /** Локальный профиль из config/llm.php ИЛИ UUID записи llm_execution_targets. */
        public string $targetRef,
        public ?string $reasoningEffort = null,
        public ?int $actorId = null,
    ) {}
}

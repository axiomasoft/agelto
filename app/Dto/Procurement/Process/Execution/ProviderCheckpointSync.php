<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Execution;

use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\ProcessValue;

/**
 * Авторитетный результат DB-мутации provider recovery plan: актуальные checkpoint_seq и envelope.
 */
final readonly class ProviderCheckpointSync
{
    public function __construct(
        public int $checkpointSeq,
        public ?WorkCheckpointEnvelope $checkpoint,
    ) {
        ProcessValue::nonNegative($checkpointSeq);
    }
}

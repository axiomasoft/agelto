<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\Duration;
use Proxyma\Contracts\Admission\WorkBudget;
use Proxyma\Domain\Execution\Duration as NetworkDuration;

/** Перед проверкой бюджета Proxyma обновляем аренду и проверяем срез работы. */
final readonly class CallerWorkBudget implements WorkBudget
{
    public function __construct(private ExecutionContext|OutboundExecutionContext $context) {}

    public function canStart(NetworkDuration $required): bool
    {
        $this->context->tick();

        return $this->context->canStart(new Duration($required->milliseconds));
    }
}

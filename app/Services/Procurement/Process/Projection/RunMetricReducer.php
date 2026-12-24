<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Projection\MetricDelta;
use App\Dto\Procurement\Process\Projection\ProjectedEvent;
use App\Enums\Procurement\Process\Projection\MetricKey;
use App\Enums\Procurement\Process\Projection\ProjectorKey;
use App\Enums\Procurement\Process\Projection\TransitionEntityKind;
use App\Services\Procurement\Process\Contracts\ProjectionReducer;

/**
 * Счётчик run lifecycle transitions (создание run, closure/cancel discovery). Прогресс и итоговое
 * состояние run здесь НЕ копятся: это current gauge, его читает RunProjector из authoritative
 * rows, поэтому старое или переставленное событие не может вернуть статус назад.
 */
final class RunMetricReducer implements ProjectionReducer
{
    public function key(): string
    {
        return ProjectorKey::RunTransitions->value;
    }

    public function version(): int
    {
        return 1;
    }

    public function entityKinds(): array
    {
        return [TransitionEntityKind::Run->value];
    }

    public function metrics(): array
    {
        return [MetricKey::RunTransitionTotal->value];
    }

    public function reduce(ProjectedEvent $event): array
    {
        return [new MetricDelta(MetricKey::RunTransitionTotal->value, MetricCatalog::dimensionKey(MetricKey::RunTransitionTotal->value, ['state' => $event->newState]))];
    }
}

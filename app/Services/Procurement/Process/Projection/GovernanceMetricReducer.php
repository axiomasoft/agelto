<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Projection\MetricDelta;
use App\Dto\Procurement\Process\Projection\ProjectedEvent;
use App\Enums\Procurement\Process\Projection\MetricKey;
use App\Enums\Procurement\Process\Projection\ProjectorKey;
use App\Enums\Procurement\Process\Projection\TransitionEntityKind;
use App\Exceptions\Procurement\Process\ProjectionSchemaError;
use App\Services\Procurement\Process\Contracts\ProjectionReducer;

/** Счётчики operator control mutations и incident lifecycle; incident kind/scope — не dimension. */
final class GovernanceMetricReducer implements ProjectionReducer
{
    public function key(): string
    {
        return ProjectorKey::GovernanceTransitions->value;
    }

    public function version(): int
    {
        return 1;
    }

    public function entityKinds(): array
    {
        return [TransitionEntityKind::Control->value, TransitionEntityKind::Incident->value];
    }

    public function metrics(): array
    {
        return [MetricKey::ControlTransitionTotal->value, MetricKey::IncidentTransitionTotal->value];
    }

    public function reduce(ProjectedEvent $event): array
    {
        return match ($event->entityKind) {
            TransitionEntityKind::Control->value => [new MetricDelta(MetricKey::ControlTransitionTotal->value, MetricCatalog::dimensionKey(MetricKey::ControlTransitionTotal->value, ['mode' => $event->newState]))],
            TransitionEntityKind::Incident->value => [new MetricDelta(MetricKey::IncidentTransitionTotal->value, MetricCatalog::dimensionKey(MetricKey::IncidentTransitionTotal->value, ['state' => $event->newState]))],
            default => throw new ProjectionSchemaError('entity_kind_unsupported'),
        };
    }
}

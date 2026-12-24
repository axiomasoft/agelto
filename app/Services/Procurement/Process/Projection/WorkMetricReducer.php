<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Projection\MetricDelta;
use App\Dto\Procurement\Process\Projection\ProjectedEvent;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Projection\MetricKey;
use App\Enums\Procurement\Process\Projection\ProjectorKey;
use App\Enums\Procurement\Process\Projection\TransitionEntityKind;
use App\Exceptions\Procurement\Process\ProjectionSchemaError;
use App\Services\Procurement\Process\Contracts\ProjectionReducer;

/**
 * Счётчики accepted work transitions по времени самого перехода: stage/state считаются в момент
 * события и не пересчитываются от текущего состояния work (prepare t0 остаётся в t0, даже если
 * extraction позже изменил документ). stage_deferred_total — ровно по deferred transition, а не
 * по capacity polling или повторной доставке: дубликат события отсекает receipt.
 */
final class WorkMetricReducer implements ProjectionReducer
{
    public function key(): string
    {
        return ProjectorKey::WorkTransitions->value;
    }

    public function version(): int
    {
        return 1;
    }

    /** @return list<string> */
    public function entityKinds(): array
    {
        return [TransitionEntityKind::Work->value];
    }

    /** @return list<string> */
    public function metrics(): array
    {
        return [MetricKey::WorkTransitionTotal->value, MetricKey::StageDeferredTotal->value];
    }

    /** @return list<MetricDelta> */
    public function reduce(ProjectedEvent $event): array
    {
        if ($event->previousState === WorkState::Admitted->value
            && $event->newState === WorkState::Admitted->value
            && $event->reasonCode === DeferralReason::CapacityWait->value) {
            return [];
        }
        $source = $event->workSource();
        if ($source === null) {
            // Source work удалён либо событие не work: нельзя восстановить измерения, не придумывая их.
            throw new ProjectionSchemaError('work_source_missing');
        }
        $platform = MetricCatalog::platformOf($source['cohort']);
        $deltas = [new MetricDelta(MetricKey::WorkTransitionTotal->value, MetricCatalog::dimensionKey(MetricKey::WorkTransitionTotal->value, [
            'platform' => $platform, 'stage' => $source['stage'], 'state' => $event->newState,
        ]))];
        if ($event->newState === WorkState::Deferred->value) {
            $deltas[] = new MetricDelta(MetricKey::StageDeferredTotal->value, MetricCatalog::dimensionKey(MetricKey::StageDeferredTotal->value, [
                'platform' => $platform, 'stage' => $source['stage'], 'reason' => $event->reasonCode ?? '',
            ]));
        }

        return $deltas;
    }
}

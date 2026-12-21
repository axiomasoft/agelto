<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Projection\MetricTotalRow;
use App\Enums\Procurement\Process\Projection\ProjectionMode;
use App\Exceptions\Procurement\Process\ProjectionSchemaError;
use App\Repositories\Procurement\Process\Projection\ProjectionCheckpointRepository;
use App\Repositories\Procurement\Process\Projection\ProjectionRepository;

/**
 * Снятие неизменяемых checkpoint-снимков проекций по закрытым окнам `(-inf, covered_until)`
 * (ADR 0012). Весь SQL выполняется строго через `ProjectionRepository` и
 * `ProjectionCheckpointRepository`; работа идёт в одном REPEATABLE READ снимке под
 * `FOR UPDATE` строки `prc_process_projection_states`.
 */
final readonly class ProjectionCheckpointer
{
    public const int DEFAULT_SAFETY_MARGIN_SECONDS = 300;

    public function __construct(
        private ProjectionRegistry $registry,
        private ProjectionRepository $projections,
        private ProjectionCheckpointRepository $checkpoints,
        private ProjectionPolicy $policy,
    ) {}

    /**
     * Фиксирует checkpoint проектора для закрытого окна `(-inf, covered_until)`.
     * Повторный вызов с тем же или более ранним `covered_until` идемпотентен (`status='noop'`).
     *
     * @return array{
     *     status: 'created'|'noop'|'refused',
     *     reason: ?string,
     *     checkpoint: ?array{
     *         projector_key: string,
     *         checkpoint_generation: int,
     *         covered_until: string,
     *         totals: list<MetricTotalRow>,
     *         event_count: int,
     *         digest: string,
     *         created_at: string,
     *     },
     * }
     */
    public function takeCheckpoint(
        string $projectorKey,
        int $safetyMargin = self::DEFAULT_SAFETY_MARGIN_SECONDS,
        ?string $coveredUntil = null,
    ): array {
        $reducer = $this->registry->get($projectorKey);
        if ($safetyMargin < 1) {
            return self::refused('invalid_safety_margin');
        }

        $catalogHash = $this->registry->catalogHash($reducer);
        $this->projections->seed($projectorKey, $catalogHash);

        return $this->checkpoints->inRepeatableReadTransaction(function () use ($projectorKey, $reducer, $catalogHash, $safetyMargin, $coveredUntil): array {
            $state = $this->projections->stateForUpdate($projectorKey)
                ?? throw new \LogicException('Projection state vanished after seeding: '.$projectorKey);

            if ($state->mode !== ProjectionMode::Active) {
                return self::refused('maintenance');
            }
            $latest = $this->checkpoints->latestCheckpoint($projectorKey);
            if (! $state->historyComplete && $latest === null) {
                return self::refused('history_unavailable');
            }
            if ($state->catalogHash->hex !== $catalogHash->hex) {
                return self::refused('catalog_mismatch');
            }

            $targetCoveredUntil = $coveredUntil ?? $this->checkpoints->defaultCoveredUntil($safetyMargin);
            if (! $this->checkpoints->isWithinSafetyMargin($targetCoveredUntil, $safetyMargin)) {
                return self::refused('safety_margin_not_met');
            }

            if ($latest !== null && $this->checkpoints->compareTimestamps($targetCoveredUntil, $latest['covered_until']) <= 0) {
                return [
                    'status' => 'noop',
                    'reason' => 'already_covered',
                    'checkpoint' => $latest,
                ];
            }

            $kinds = $reducer->entityKinds();
            $closure = $this->checkpoints->windowClosureStatus(
                $projectorKey,
                $kinds,
                $targetCoveredUntil,
                $latest !== null ? $latest['covered_until'] : null,
            );
            if (! $closure['closed']) {
                return self::refused($closure['pending_outbox'] ? 'pending_outbox' : 'unapplied_transitions');
            }

            /** @var array<string, int> $sums */
            $sums = [];
            $eventCount = 0;
            $digestBytes = ProjectionCheckpointRepository::initialDigestBytes();
            $from = null;
            if ($latest !== null) {
                foreach ($latest['totals'] as $row) {
                    $sums[$row->metricKey."\0".$row->dimensionKey] = $row->value;
                }
                $eventCount = $latest['event_count'];
                $digestBytes = ProjectionCheckpointRepository::digestBytesFromHex($latest['digest']);
                $from = $latest['covered_until'];
            }

            $after = null;
            do {
                try {
                    $page = $this->projections->eventPageWindow($kinds, $from, $targetCoveredUntil, $after, $this->policy->rebuildPage);
                } catch (\InvalidArgumentException) {
                    return self::refused('unsupported_fact');
                }
                foreach ($page as $event) {
                    if ($event->schemaVersion !== 1) {
                        return self::refused('unsupported_fact');
                    }
                    try {
                        $deltas = $reducer->reduce($event);
                    } catch (ProjectionSchemaError) {
                        return self::refused('unsupported_fact');
                    }
                    foreach ($deltas as $delta) {
                        $slot = $delta->metricKey."\0".$delta->dimensionKey;
                        $sums[$slot] = ($sums[$slot] ?? 0) + $delta->amount;
                    }
                    $digestBytes = ProjectionCheckpointRepository::addEventToDigest($digestBytes, $event->eventId->value);
                    $eventCount++;
                    $after = $event->eventId;
                }
            } while (count($page) === $this->policy->rebuildPage);

            ksort($sums, SORT_STRING);
            $totals = [];
            foreach ($sums as $slot => $value) {
                $slotParts = explode("\0", (string) $slot, 2);
                $metric = $slotParts[0];
                $dimension = $slotParts[1] ?? throw new \LogicException('Malformed metric slot key.');
                $totals[] = new MetricTotalRow($metric, $dimension, $value);
            }

            $nextGeneration = ($latest['checkpoint_generation'] ?? 0) + 1;
            $stored = $this->checkpoints->storeCheckpoint(
                projectorKey: $projectorKey,
                checkpointGeneration: $nextGeneration,
                coveredUntil: $targetCoveredUntil,
                totals: $totals,
                eventCount: $eventCount,
                digest: ProjectionCheckpointRepository::digestHex($digestBytes),
            );

            return [
                'status' => 'created',
                'reason' => null,
                'checkpoint' => $stored,
            ];
        });
    }

    /**
     * @return array{
     *     status: 'refused',
     *     reason: string,
     *     checkpoint: null,
     * }
     */
    private static function refused(string $reason): array
    {
        return [
            'status' => 'refused',
            'reason' => $reason,
            'checkpoint' => null,
        ];
    }
}

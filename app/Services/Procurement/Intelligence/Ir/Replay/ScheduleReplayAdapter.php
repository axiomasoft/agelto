<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

use App\Repositories\Procurement\Intelligence\Regions\ScheduleResults;
use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Regions\ScheduleIntervals;

/** Explicit CLI scope only. Existing all-scope diagnostics remain read-only. */
final readonly class ScheduleReplayAdapter implements IrReplayAdapter
{
    public function scope(): string
    {
        return 'schedule';
    }

    public function supports(DocumentIrEnvelope $envelope, IrReplayCandidate $candidate): bool
    {
        return $envelope->sourceExt === 'xlsx' && $candidate->procurementId !== null;
    }

    public function replay(DocumentIrEnvelope $envelope, IrReplayCandidate $candidate, bool $dryRun): IrReplayOutcome
    {
        $current = app(CurrentDocumentIr::class)->read($candidate->versionId, $candidate->contentSha256);
        if (! config()->boolean('intel.ir.schedule_replay') || $current === null
            || $current->toCanonicalJson() !== $envelope->toCanonicalJson()) {
            return IrReplayOutcome::skipped('unverified_schedule');
        }
        $tables = ScheduleIntervals::parse($current);
        if ($tables === []) {
            return IrReplayOutcome::skipped('no_validated_intervals');
        }
        if (! $dryRun) {
            ScheduleResults::publish($candidate, hash('sha256', $current->toCanonicalJson()), $tables);
        }

        return IrReplayOutcome::processed(['tables' => count($tables), 'dry_run' => $dryRun]);
    }
}

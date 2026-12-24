<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Support\LedgerRow;

final class QuarantineReadRepository
{
    /** @return list<LedgerRow> */
    public function groups(): array
    {
        return LedgerRow::all("SELECT stage, quarantine_tier, last_error_code, count(*) AS total
            FROM prc_process_work WHERE state IN ('".WorkState::Blocked->value."', '".WorkState::FailedItem->value."') AND quarantine_tier IS NOT NULL
            GROUP BY stage, quarantine_tier, last_error_code ORDER BY total DESC, stage, quarantine_tier, last_error_code");
    }

    /** @return list<LedgerRow> */
    public function items(?string $code, int $limit): array
    {
        $workFailedItem = WorkState::FailedItem->value;
        $workBlocked = WorkState::Blocked->value;

        return LedgerRow::all("SELECT w.id, w.stage, w.state, w.transition_seq, w.quarantined_at, w.quarantine_tier,
                a.error_summary, a.peak_memory_bytes, a.failure_context::text AS context
            FROM prc_process_work w JOIN prc_process_attempts a ON a.id=w.last_failure_attempt_id
            WHERE w.state IN ('{$workBlocked}', '{$workFailedItem}') AND w.quarantine_tier IS NOT NULL AND (?::text IS NULL OR w.last_error_code=?)
            ORDER BY w.quarantined_at, w.id LIMIT ?", [$code, $code, $limit]);
    }
}

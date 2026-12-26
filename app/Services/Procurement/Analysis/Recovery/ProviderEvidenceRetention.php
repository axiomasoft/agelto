<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analysis\Recovery;

use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;
use Illuminate\Support\Facades\DB;

/** One lifetime for the async operation, its receipt (including put-before-ref) and storage keys. */
final class ProviderEvidenceRetention
{
    /** A missing local link is not proof of completion. */
    public static function canRelease(string $physical): bool
    {

        return LedgerRow::one(<<<'SQL'
            SELECT 1 FROM llm_provider_calls c
            JOIN llm_provider_requests q ON q.logical_request_id=c.logical_request_id
            JOIN llm_budget_reservations b ON b.operation_id=c.physical_call_id AND b.id=c.reservation_id
            JOIN prc_analysis_llm_requests m ON m.physical_call_id=c.physical_call_id AND m.logical_request_id=q.logical_request_id
            JOIN prc_process_work w ON w.id=m.work_id
            WHERE c.physical_call_id=? AND NOT m.recovery_active AND b.state IN ('settled','released')
                AND (w.checkpoint->'provider_recovery_plan'->>'physical_call_id') IS DISTINCT FROM c.physical_call_id::text
                AND q.state IN ('completed','failed_known')
                AND NOT EXISTS (SELECT FROM prc_work_runtime_states s WHERE s.work_id=m.work_id
                    AND s.namespace='provider_recovery' AND s.state_key=c.physical_call_id::text
                    AND s.payload->>'mode' IN ('active','cold','lost'))
                AND (c.receipt_state='not_sent' OR (c.receipt_state='verified' AND c.outcome<>'unknown'))
                AND NOT EXISTS (SELECT FROM llm_async_operations a WHERE a.physical_call_id=c.physical_call_id
                    AND coalesce(a.remote_status,'') NOT IN ('completed','failed','validation_failed','cancelled'))
                AND NOT EXISTS (SELECT FROM prc_direct_batch_items i WHERE i.physical_call_id=c.physical_call_id
                    AND (i.financial_state IN ('queued','claimed','unknown_unresolved') OR i.consumer_state IN ('waiting','woken')))
            SQL, [$physical]) !== null;
    }

    /** Recheck after taking the work and physical-call locks, before handing keys to GC. */
    public static function canReleaseLocked(string $physical): bool
    {
        CallerTransaction::require('Provider evidence retention');
        if (LedgerRow::one('SELECT w.id FROM prc_analysis_llm_requests m JOIN prc_process_work w ON w.id=m.work_id
            WHERE m.physical_call_id=? FOR UPDATE OF w', [$physical]) === null) {
            return false;
        }
        LedgerRow::one('SELECT physical_call_id FROM llm_provider_calls WHERE physical_call_id=? FOR UPDATE', [$physical]);

        LedgerRow::one('SELECT physical_call_id FROM llm_async_operations WHERE physical_call_id=? FOR UPDATE', [$physical]);
        LedgerRow::one('SELECT physical_call_id FROM prc_direct_batch_items WHERE physical_call_id=? FOR UPDATE', [$physical]);

        return self::canRelease($physical);
    }

    /** Receipt uploads have a unique immutable key even before a verified digest is attached. */
    public static function canReleaseReceipt(string $disk, string $key, bool $locked = false): bool
    {
        $row = LedgerRow::one('SELECT physical_call_id FROM llm_provider_calls
            WHERE receipt_disk=? AND receipt_upload_key=?', [$disk, $key]);
        if ($row === null) {
            return false;
        }
        $physical = $row->string('physical_call_id');

        return $locked ? self::canReleaseLocked($physical) : self::canRelease($physical);
    }

    public static function protectLocked(string $physical): void
    {
        CallerTransaction::require('Provider recovery retention');
        DB::update('UPDATE llm_call_scopes SET expires_at=NULL WHERE physical_call_id=? AND expires_at IS NOT NULL', [$physical]);
    }

    public static function resumeExpiryLocked(string $physical): void
    {
        CallerTransaction::require('Provider evidence release');
        // Most calls have no ephemeral state. Do not take additional locks for them.
        if (LedgerRow::one('SELECT 1 FROM llm_call_scopes WHERE physical_call_id=? AND provider_state IS NOT NULL AND expires_at IS NULL', [$physical]) !== null
            && self::canReleaseLocked($physical)) {
            DB::update('UPDATE llm_call_scopes SET expires_at=clock_timestamp()+make_interval(days=>?)
                WHERE physical_call_id=? AND provider_state IS NOT NULL AND expires_at IS NULL',
                [CallScopeRepository::DEFAULT_TTL_DAYS, $physical]);
        }
    }
}

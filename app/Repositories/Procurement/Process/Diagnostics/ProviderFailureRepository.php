<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use ControLlm\Application\Execution\ProviderFailureFacts;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use Illuminate\Support\Facades\DB;

final class ProviderFailureRepository
{
    /** Не копируем message, prompt, headers или тело ответа в журнал процесса. */
    public static function record(ProviderTransportOutcome $outcome): void
    {
        $facts = ProviderFailureFacts::facts($outcome);
        if ($facts === []) {
            return;
        }

        DB::update(<<<'SQL'
            WITH failed AS (
                SELECT owner_attempt_id, physical_call_id, http_status, finish_reason, failure_code, timeout_phase
                FROM llm_provider_calls WHERE physical_call_id = ?
            )
            UPDATE prc_process_attempts a SET failure_context_schema_version = 1,
                failure_context = coalesce(a.failure_context, '{}'::jsonb) ||
                    jsonb_build_object('provider', jsonb_strip_nulls(to_jsonb(failed) - 'owner_attempt_id' || ?::jsonb))
            FROM failed WHERE a.id = failed.owner_attempt_id
            SQL, [$outcome->physicalCallId,
            json_encode($facts, JSON_THROW_ON_ERROR)]);
    }
}

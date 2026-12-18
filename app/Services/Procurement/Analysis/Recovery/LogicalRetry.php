<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analysis\Recovery;

use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Errors\OperationDenied;

/** Bind approval to the original logical key, including task purpose, target and semantic ordinal. */
final class LogicalRetry
{
    private const string APPROVAL = <<<'SQL'
        FROM prc_work_runtime_states s
        JOIN prc_analysis_llm_requests m ON m.work_id=s.work_id AND m.physical_call_id::text=s.state_key
        JOIN llm_provider_requests q ON q.logical_request_id=m.logical_request_id
        WHERE s.work_id=? AND s.namespace='provider_recovery' AND s.payload->>'mode'='lost'
            AND NOT m.recovery_active AND q.state='abandoned_unknown'
            AND s.payload->>'retry_intent' IS NOT NULL
            AND EXISTS (SELECT FROM llm_financial_actions f WHERE f.physical_call_id=m.physical_call_id
                AND f.action='abandon_unknown' AND f.actor='user:' || (s.payload->>'actor')
                AND f.reason=s.payload->>'reason')
        SQL;

    public static function forRequest(WorkId $work, RequestIdentity $source): RequestIdentity
    {
        $seen = [];
        do {
            $row = LedgerRow::one("SELECT s.payload->>'retry_intent' AS intent ".self::APPROVAL." AND q.logical_key=decode(?,'hex')",
                [$work->value->value, $source->logicalKey]);
            if ($row === null) {
                return $source;
            }
            $seen[$source->logicalKey] = true;
            $source = self::withIntent($source, $row->string('intent'));
        } while (! isset($seen[$source->logicalKey]));

        throw new OperationDenied('logical_retry_cycle');
    }

    /** Recheck under the work lock before allocating a fresh physical call and reservation. */
    public static function approved(WorkId $work, RequestIdentity $request): bool
    {
        $row = LedgerRow::one("SELECT q.replay_intent_id, encode(q.logical_key,'hex') AS original ".self::APPROVAL." AND s.payload->>'retry_intent'=?",
            [$work->value->value, $request->replayIntentId]);

        return $row !== null && self::withIntent($request, $row->string('replay_intent_id'))->logicalKey === $row->string('original');
    }

    public static function withIntent(RequestIdentity $source, string $intent): RequestIdentity
    {
        if ($source->replayIntentId === $intent) {
            throw new OperationDenied('physical_replay_forbidden');
        }

        return new RequestIdentity($source->recipeHash, $source->inputHash, $source->purpose,
            $source->semanticReaskOrdinal, $intent, $source->taskPurpose, $source->targetIdentity);
    }
}

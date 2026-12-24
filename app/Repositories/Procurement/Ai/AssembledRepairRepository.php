<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Provider\ProviderCallOutcome;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Enums\ReceiptOutcome;

/** A run has one immutable proposal. Only the guarded finalizer can create its successor. */
final readonly class AssembledRepairRepository
{
    private const string PLAN = 'assembled_repair_v1';

    public function __construct(private PipelineRunStateRepository $states = new PipelineRunStateRepository) {}

    public function fragment(PublicationInput $input, string $fragment): DocumentExtractionInput|ExtractionWindowInput|null
    {
        $row = LedgerRow::one(
            "SELECT w.input_payload::text AS payload FROM prc_process_work w
             LEFT JOIN prc_analysis_windows aw ON aw.id=w.analysis_window_id
             WHERE w.stage='".StageCode::Extraction->value."' AND w.state='".WorkState::Succeeded->value."' AND w.input_payload->>'repair_key' IS NULL
             AND ((w.analysis_run_id=? AND 'slice:' || (w.input_payload->>'slice_index') = ?)
               OR (aw.run_id=? AND 'window:' || aw.id::text = ?))
             ORDER BY w.id LIMIT 1",
            [$input->analysisRunId->value, $fragment, $input->analysisRunId->value, $fragment],
        );
        if ($row === null) {
            return null;
        }
        $work = (new ProcessPayloadCodec)->decodeInput(new VersionedPayload($row->string('payload'), 1));

        return ($work instanceof DocumentExtractionInput || $work instanceof ExtractionWindowInput)
            && $work->recipeHash == $input->recipeHash && $work->analysisRunId == $input->analysisRunId ? $work : null;
    }

    /** @param array<string,mixed> $payload */
    public static function proposal(PublicationCompleted $result, string $fragment, int $ordinal, array $payload): string
    {
        return CanonicalJson::encode([
            'version' => 1, 'verifier' => EstimateArithmeticVerifier::VERSION,
            'run' => $result->runId->value, 'recipe' => $result->recipeHash->hex,
            'digest' => $result->digest->hex, 'generation' => $result->generation,
            'ordinal' => $ordinal, 'fragment' => $fragment, 'payload' => $payload,
        ]);
    }

    public function scheduleLocked(PublicationInput $input, PublicationCompleted $result): DocumentExtractionInput|ExtractionWindowInput
    {
        CallerTransaction::require('Assembled repair scheduling');
        $json = $result->repairPlan ?? throw new PublicationBlocked(BlockedReason::ChunkConflict);
        $plan = CanonicalJson::decodeAssocObject($json);
        $fragment = $plan['fragment'] ?? null;
        $payload = $plan['payload'] ?? null;
        if ($input->repairKey !== null || ! is_string($fragment) || ! is_int($plan['ordinal'] ?? null)
            || ! is_array($payload) || array_filter(array_keys($payload), is_int(...)) !== [] || ($payload['attempt'] ?? null) !== 1 || ! is_array($payload['targets'] ?? null)
            || $payload['targets'] === []) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $targetPayload = CanonicalJson::decodeAssocObject(CanonicalJson::encode($payload));
        if (self::proposal($result, $fragment, $plan['ordinal'], $targetPayload) !== $json) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $original = $this->fragment($input, $fragment) ?? throw new PublicationBlocked(BlockedReason::ChunkConflict);
        $key = ContentHash::of($json);
        if (! $this->states->insertRunStateIfAbsent($input->analysisRunId->value, self::PLAN, $json, ttlDays: null)
            && $this->key($input) != $key) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $codec = new ProcessPayloadCodec;
        $fields = CanonicalJson::decodeAssocObject($codec->encodeInput($original)->json ?? '');
        $next = $codec->decodeInput(new VersionedPayload(CanonicalJson::encode([...$fields, 'repair_key' => $key->hex]), 1));

        return $next instanceof DocumentExtractionInput || $next instanceof ExtractionWindowInput
            ? $next : throw new PublicationBlocked(BlockedReason::ChunkConflict);
    }

    public function assertUnsent(DocumentExtractionInput|ExtractionWindowInput $input): void
    {
        $this->payload($input);
        $nonbillableCacheMiss = ReceiptOutcome::NonbillableCacheMiss->value;
        $nonbillableRetry = ReceiptOutcome::NonbillableRetry->value;
        $callNotSent = ProviderCallOutcome::NOT_SENT;
        $receiptOutcomeUnknown = ReceiptOutcome::Unknown->value;
        if (LedgerRow::one(
            "SELECT 1 FROM prc_process_work w
             JOIN prc_analysis_llm_requests l ON l.work_id=w.id
             LEFT JOIN llm_provider_calls c ON c.physical_call_id=l.physical_call_id
             WHERE l.analysis_run_id=? AND w.input_payload->>'repair_key'=?
               AND (COALESCE(c.outcome, '{$receiptOutcomeUnknown}') NOT IN ('{$callNotSent}', '{$nonbillableRetry}', '{$nonbillableCacheMiss}')
                    OR COALESCE(c.cost_actual, 0) > 0)
             LIMIT 1",
            [$input->analysisRunId->value, $input->repairKey?->hex],
        ) !== null) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
    }

    public function ready(PublicationInput $input): bool
    {
        if ($this->key($input) != $input->repairKey) {
            return false;
        }
        if ($input->repairKey === null) {
            return true;
        }

        return LedgerRow::one(
            "SELECT 1 FROM prc_process_work w LEFT JOIN prc_analysis_windows aw ON aw.id=w.analysis_window_id
             WHERE w.stage='".StageCode::Extraction->value."' AND w.state='".WorkState::Succeeded->value."' AND COALESCE(w.analysis_run_id,aw.run_id)=?
               AND w.input_payload->>'repair_key'=?",
            [$input->analysisRunId->value, $input->repairKey->hex],
        ) !== null;
    }

    public function key(PublicationInput $input): ?ContentHash
    {
        $json = $this->states->getRunState($input->analysisRunId->value, self::PLAN);

        return $json === null ? null : ContentHash::of(CanonicalJson::encode(CanonicalJson::decodeAssocObject($json)));
    }

    /** @return array<string,mixed> */
    public function payload(DocumentExtractionInput|ExtractionWindowInput $input): array
    {
        $row = LedgerRow::one(
            "SELECT s.payload::text AS payload FROM prc_analysis_run_states s
             JOIN prc_analysis_runs r ON r.id=s.analysis_run_id
             WHERE s.analysis_run_id=? AND s.namespace=? AND s.state_key='' AND s.locked
               AND r.publication_status='".PublicationStatus::Unpublished->value."' AND r.recipe_hash=decode(?, 'hex')",
            [$input->analysisRunId->value, self::PLAN, $input->recipeHash->hex],
        ) ?? throw new PublicationBlocked(BlockedReason::ChunkConflict);
        $plan = CanonicalJson::decodeAssocObject($row->string('payload'));
        if ($input->repairKey?->hex !== CanonicalJson::hash($plan) || ! is_string($plan['fragment'] ?? null)
            || ! is_int($plan['generation'] ?? null) || ! is_array($plan['payload'] ?? null)) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $base = $this->fragment(new PublicationInput($input->analysisRunId, $input->recipeHash, $plan['generation']), $plan['fragment']);
        $codec = new ProcessPayloadCodec;
        $fields = CanonicalJson::decodeAssocObject($codec->encodeInput($input)->json ?? '');
        unset($fields['repair_key']);
        if ($base === null || CanonicalJson::encode($fields) !== CanonicalJson::encode(CanonicalJson::decodeAssocObject($codec->encodeInput($base)->json ?? ''))) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        return CanonicalJson::decodeAssocObject(CanonicalJson::encode($plan['payload']));
    }
}

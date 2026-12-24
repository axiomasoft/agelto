<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Requests;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\Execution\RuntimeNamespace;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use ControLlm\Application\Schema\CanonicalJson;

final readonly class AnalysisRunDecisionRepository
{
    private const string HYBRID_EXCEL_RESULT_GROUP = RuntimeNamespace::HybridExcelResult->value;

    private const string HYBRID_EXCEL_ESCALATION_GROUP = RuntimeNamespace::HybridExcelEscalation->value;

    private const string SECOND_OPINION_AUTH_GROUP = RuntimeNamespace::LlmRunSecondOpinion->value;

    public function __construct(
        private PipelineRunStateRepository $runStates,
    ) {}

    /**
     * Атомарный предохранитель: не более одного второго мнения на стадию в рамках прогона.
     */
    public function authorizeSecondOpinion(ProcessUuid $runId, string $stage, string $authKey): bool
    {
        $payload = json_encode(['auth_key' => $authKey], JSON_THROW_ON_ERROR);
        $inserted = $this->runStates->insertRunStateIfAbsent(
            runId: $runId->value,
            namespace: self::SECOND_OPINION_AUTH_GROUP,
            payloadJson: $payload,
            stateKey: $stage,
            locked: true,
        );
        if ($inserted) {
            return true;
        }

        $existing = $this->decodeStringKeyedJson($this->runStates->getRunState($runId->value, self::SECOND_OPINION_AUTH_GROUP, $stage));

        return ($existing['auth_key'] ?? null) === $authKey;
    }

    /**
     * Atomically commits the Track 2a hybrid result bound to its receipt & output hash
     * inside an active WorkFinalizer transaction so an expired worker can never overwrite
     * an already-accepted payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function storeHybridExcelResultLocked(ProcessUuid $runId, array $payload): void
    {
        CallerTransaction::require('Hybrid excel result commit');
        $existing = $this->hybridExcelResult($runId);
        if ($existing !== null) {
            $sameHash = ($existing['output_hash'] ?? null) === ($payload['output_hash'] ?? null);
            $sameCall = ($existing['physical_call_id'] ?? null) === ($payload['physical_call_id'] ?? null);
            if ($sameHash && $sameCall) {
                return;
            }
            throw new \LogicException('Hybrid excel result conflict: accepted payload cannot be overwritten.');
        }

        $now = now();
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $inserted = $this->runStates->insertRunStateIfAbsent(
            runId: $runId->value,
            namespace: self::HYBRID_EXCEL_RESULT_GROUP,
            payloadJson: $encoded,
            locked: true,
            at: $now,
        );
        if (! $inserted) {
            throw new \LogicException('Hybrid excel result conflict: concurrent commit already accepted.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hybridExcelResult(ProcessUuid $runId): ?array
    {
        return $this->decodeStringKeyedJson($this->runStates->getRunState($runId->value, self::HYBRID_EXCEL_RESULT_GROUP));
    }

    /**
     * @param  array<string, mixed>  $telemetry
     */
    public function storeHybridEscalationLocked(ProcessUuid $runId, array $telemetry): void
    {
        CallerTransaction::require('Hybrid excel escalation commit');
        if ($this->hybridExcelResult($runId) !== null) {
            throw new \LogicException('Hybrid escalation conflict: accepted hybrid result already exists.');
        }

        $existing = $this->hybridEscalation($runId);
        if ($existing !== null) {
            $existingCall = $existing['physical_call_id'] ?? null;
            $newCall = $telemetry['physical_call_id'] ?? null;
            if (isset($existing['local_rows'])) {
                if (CanonicalJson::hash($existing) !== CanonicalJson::hash($telemetry)) {
                    throw new \LogicException('Accepted local rows cannot be overwritten.');
                }

                return;
            }
            if ($existingCall !== null && $newCall !== null && $existingCall !== $newCall) {
                throw new \LogicException('Hybrid escalation conflict: escalation already committed for another call.');
            }
        }

        $this->runStates->putRunState($runId->value, self::HYBRID_EXCEL_ESCALATION_GROUP, json_encode($telemetry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), locked: true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function hybridEscalation(ProcessUuid $runId): ?array
    {
        return $this->decodeStringKeyedJson($this->runStates->getRunState($runId->value, self::HYBRID_EXCEL_ESCALATION_GROUP));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeStringKeyedJson(?string $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($decoded)) {
            return null;
        }

        return array_filter($decoded, is_string(...), ARRAY_FILTER_USE_KEY);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Extraction\DiscoveryCheckpoint;
use App\Dto\Procurement\Ai\Screening\ScreeningCompleted;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;
use ControLlm\Application\Schema\CanonicalJson;

final class ScreeningStageCodec implements StagePayloadCodec
{
    public function stage(): StageCode
    {
        return StageCode::Screening;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new ScreeningProgress;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if (! $checkpoint instanceof ScreeningProgress) {
            throw new \InvalidArgumentException('Unexpected screening progress.');
        }

        $payload = [
            'reask_ordinal' => $checkpoint->reaskOrdinal,
            'result' => $checkpoint->result?->toArray(),
            'blocked' => $checkpoint->blocked?->value,
            'discovery' => $checkpoint->discovery?->fields(),
        ];
        if ($checkpoint->deterministicNative) {
            $payload['deterministic_native'] = true;
        }
        if ($checkpoint->columnMapperReaskOrdinal > 0) {
            $payload['column_mapper_reask_ordinal'] = $checkpoint->columnMapperReaskOrdinal;
        }
        if ($checkpoint->hybridExcelCompleted) {
            $payload['hybrid_excel_completed'] = true;
        }
        if ($checkpoint->hybridExcelEscalated) {
            $payload['hybrid_excel_escalated'] = true;
        }
        if ($checkpoint->hybridEscalationReason !== null) {
            $payload['hybrid_escalation_reason'] = $checkpoint->hybridEscalationReason;
        }
        if ($checkpoint->hybridOutputHash !== null) {
            $payload['hybrid_output_hash'] = $checkpoint->hybridOutputHash;
        }
        if ($checkpoint->geminiContinuation !== null) {
            $payload['gemini_continuation'] = $checkpoint->geminiContinuation;
        }
        if ($checkpoint->secondOpinionAttempted) {
            $payload['second_opinion_attempted'] = true;
        }
        if ($checkpoint->secondOpinionAvailable !== null) {
            $payload['second_opinion_available'] = $checkpoint->secondOpinionAvailable;
        }
        if ($checkpoint->secondOpinionSummary !== null) {
            $payload['second_opinion_summary'] = $checkpoint->secondOpinionSummary;
        }
        if ($checkpoint->escalationBranchReason !== null) {
            $payload['escalation_branch_reason'] = $checkpoint->escalationBranchReason;
        }

        return new VersionedPayload(CanonicalJson::encode($payload), 2);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $r = $this->reader($payload);
        $optionalV2Keys = [
            'deterministic_native',
            'column_mapper_reask_ordinal',
            'hybrid_excel_completed',
            'hybrid_excel_escalated',
            'hybrid_escalation_reason',
            'hybrid_output_hash',
            'gemini_continuation',
            'second_opinion_attempted',
            'second_opinion_available',
            'second_opinion_summary',
            'escalation_branch_reason',
        ];
        $presentOptional = array_values(array_filter(
            $optionalV2Keys,
            static fn (string $k): bool => property_exists($r->object, $k),
        ));
        $allowed = $payload->schemaVersion === 1
            ? ['reask_ordinal', 'result', 'blocked']
            : ['reask_ordinal', 'result', 'blocked', 'discovery', ...$presentOptional];
        $r->keys($allowed);
        $blocked = $r->isNull('blocked') ? null : $r->string('blocked');
        $deterministicNative = property_exists($r->object, 'deterministic_native') && $r->object->deterministic_native === true;
        $columnMapperReask = property_exists($r->object, 'column_mapper_reask_ordinal') ? $r->integer('column_mapper_reask_ordinal') : 0;
        $hybridCompleted = property_exists($r->object, 'hybrid_excel_completed') && $r->object->hybrid_excel_completed === true;
        $hybridEscalated = property_exists($r->object, 'hybrid_excel_escalated') && $r->object->hybrid_excel_escalated === true;
        $hybridReason = property_exists($r->object, 'hybrid_escalation_reason') && ! $r->isNull('hybrid_escalation_reason')
            ? $r->string('hybrid_escalation_reason')
            : null;
        $hybridOutputHash = property_exists($r->object, 'hybrid_output_hash') && ! $r->isNull('hybrid_output_hash')
            ? $r->string('hybrid_output_hash')
            : null;
        $continuation = property_exists($r->object, 'gemini_continuation')
            ? $this->decodeGeminiContinuation($r->object->gemini_continuation)
            : null;
        $secondOpinionAttempted = property_exists($r->object, 'second_opinion_attempted') && $r->object->second_opinion_attempted === true;
        $secondOpinionAvailable = property_exists($r->object, 'second_opinion_available') && is_bool($r->object->second_opinion_available)
            ? $r->object->second_opinion_available
            : null;
        $secondOpinionSummary = property_exists($r->object, 'second_opinion_summary') && $r->object->second_opinion_summary instanceof \stdClass
            ? CanonicalJson::decodeAssocObject(CanonicalJson::encode($r->object('second_opinion_summary')->object))
            : null;
        $escalationBranchReason = property_exists($r->object, 'escalation_branch_reason') && ! $r->isNull('escalation_branch_reason')
            ? $r->string('escalation_branch_reason')
            : null;

        return new ScreeningProgress(
            reaskOrdinal: $r->integer('reask_ordinal'),
            result: $r->object->result === null ? null : (new ScreeningContract)->restore(CanonicalJson::encode($r->object('result')->object)),
            blocked: $blocked === null ? null : BlockedReason::from($blocked),
            discovery: $payload->schemaVersion === 1 || $r->isNull('discovery') ? null : DiscoveryCheckpoint::restore(CanonicalJson::encode($r->object('discovery')->object)),
            deterministicNative: $deterministicNative,
            columnMapperReaskOrdinal: $columnMapperReask,
            hybridExcelCompleted: $hybridCompleted,
            hybridExcelEscalated: $hybridEscalated,
            hybridEscalationReason: $hybridReason,
            hybridOutputHash: $hybridOutputHash,
            geminiContinuation: $continuation,
            secondOpinionAttempted: $secondOpinionAttempted,
            secondOpinionAvailable: $secondOpinionAvailable,
            secondOpinionSummary: $secondOpinionSummary,
            escalationBranchReason: $escalationBranchReason,
        );
    }

    /** @return array{account: string, catalog_account_id?: ?string, model: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, scope: string, used_tokens?: ?int} */
    private function decodeGeminiContinuation(mixed $raw): array
    {
        if (! $raw instanceof \stdClass
            || ! is_string($raw->account ?? null) || ! is_string($raw->model ?? null)
            || (property_exists($raw, 'predecessor_id') && $raw->predecessor_id !== null && ! is_string($raw->predecessor_id))
            || (property_exists($raw, 'catalog_account_id') && $raw->catalog_account_id !== null && ! is_string($raw->catalog_account_id))
            || (property_exists($raw, 'used_tokens') && $raw->used_tokens !== null && ! is_int($raw->used_tokens))
            || ! is_string($raw->interaction_id ?? null) || $raw->interaction_id === ''
            || ! is_bool($raw->document_bearing ?? null) || ! is_string($raw->scope ?? null)) {
            throw new \InvalidArgumentException('Invalid screening gemini_continuation checkpoint.');
        }

        $predecessorId = property_exists($raw, 'predecessor_id') && is_string($raw->predecessor_id)
            ? $raw->predecessor_id
            : null;

        $decoded = [
            'account' => $raw->account,
            'model' => $raw->model,
            'predecessor_id' => $predecessorId,
            'interaction_id' => $raw->interaction_id,
            'document_bearing' => $raw->document_bearing,
            'scope' => $raw->scope,
        ];
        if (property_exists($raw, 'catalog_account_id')) {
            $decoded['catalog_account_id'] = is_string($raw->catalog_account_id) ? $raw->catalog_account_id : null;
        }
        if (property_exists($raw, 'used_tokens')) {
            $decoded['used_tokens'] = is_int($raw->used_tokens) ? $raw->used_tokens : null;
        }

        return $decoded;
    }

    public function encodeResult(ValidatedStageResult $result): VersionedPayload
    {
        if (! $result instanceof ScreeningCompleted) {
            throw new \InvalidArgumentException('Unexpected screening result.');
        }

        $payload = [
            'run_id' => $result->runId->value,
            'work_id' => $result->sourceWorkId->value->value,
            'result' => $result->result->toArray(),
        ];
        if ($result->deterministicNative) {
            $payload['deterministic_native'] = true;
        }
        if ($result->hybridExcel) {
            $payload['hybrid_excel'] = true;
        }

        return new VersionedPayload(CanonicalJson::encode($payload), 1);
    }

    public function decodeResult(VersionedPayload $payload): ValidatedStageResult
    {
        if ($payload->schemaVersion !== 1) {
            throw new \InvalidArgumentException('Unsupported screening result codec.');
        }
        $r = $this->reader($payload);
        $allowed = [
            'run_id',
            'work_id',
            'result',
            ...(property_exists($r->object, 'deterministic_native') ? ['deterministic_native'] : []),
            ...(property_exists($r->object, 'hybrid_excel') ? ['hybrid_excel'] : []),
        ];
        $r->keys($allowed);
        $deterministicNative = property_exists($r->object, 'deterministic_native') && $r->object->deterministic_native === true;
        $hybridExcel = property_exists($r->object, 'hybrid_excel') && $r->object->hybrid_excel === true;

        return new ScreeningCompleted(
            runId: new ProcessUuid($r->string('run_id')),
            sourceWorkId: new WorkId(new ProcessUuid($r->string('work_id'))),
            result: (new ScreeningContract)->restore(CanonicalJson::encode($r->object('result')->object)),
            deterministicNative: $deterministicNative,
            hybridExcel: $hybridExcel,
        );
    }

    private function reader(VersionedPayload $payload): PayloadReader
    {
        if (! in_array($payload->schemaVersion, [1, 2], true) || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported screening codec.');
        }

        return PayloadReader::json($payload->json);
    }
}

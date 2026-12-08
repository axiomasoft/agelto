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
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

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
        );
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

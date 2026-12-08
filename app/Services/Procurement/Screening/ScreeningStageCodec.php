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

        return new VersionedPayload(CanonicalJson::encode($payload), 2);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $r = $this->reader($payload);
        $allowed = $payload->schemaVersion === 1
            ? ['reask_ordinal', 'result', 'blocked']
            : ['reask_ordinal', 'result', 'blocked', 'discovery', ...(property_exists($r->object, 'deterministic_native') ? ['deterministic_native'] : [])];
        $r->keys($allowed);
        $blocked = $r->isNull('blocked') ? null : $r->string('blocked');
        $deterministicNative = property_exists($r->object, 'deterministic_native') && $r->object->deterministic_native === true;

        return new ScreeningProgress($r->integer('reask_ordinal'), $r->object->result === null ? null :
            (new ScreeningContract)->restore(CanonicalJson::encode($r->object('result')->object)),
            $blocked === null ? null : BlockedReason::from($blocked), discovery: $payload->schemaVersion === 1 || $r->isNull('discovery') ? null : DiscoveryCheckpoint::restore(CanonicalJson::encode($r->object('discovery')->object)), deterministicNative: $deterministicNative);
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

        return new VersionedPayload(CanonicalJson::encode($payload), 1);
    }

    public function decodeResult(VersionedPayload $payload): ValidatedStageResult
    {
        if ($payload->schemaVersion !== 1) {
            throw new \InvalidArgumentException('Unsupported screening result codec.');
        }
        $r = $this->reader($payload);
        $allowed = ['run_id', 'work_id', 'result', ...(property_exists($r->object, 'deterministic_native') ? ['deterministic_native'] : [])];
        $r->keys($allowed);
        $deterministicNative = property_exists($r->object, 'deterministic_native') && $r->object->deterministic_native === true;

        return new ScreeningCompleted(new ProcessUuid($r->string('run_id')), new WorkId(new ProcessUuid($r->string('work_id'))),
            (new ScreeningContract)->restore(CanonicalJson::encode($r->object('result')->object)), $deterministicNative);
    }

    private function reader(VersionedPayload $payload): PayloadReader
    {
        if (! in_array($payload->schemaVersion, [1, 2], true) || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported screening codec.');
        }

        return PayloadReader::json($payload->json);
    }
}

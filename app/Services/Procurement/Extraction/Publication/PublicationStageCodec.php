<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Execution\PublicationProgress;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;
use ControLlm\Application\Schema\CanonicalJson;

final class PublicationStageCodec implements StagePayloadCodec
{
    public function stage(): StageCode
    {
        return StageCode::Publication;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new PublicationProgress;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if (! $checkpoint instanceof PublicationProgress) {
            throw new \InvalidArgumentException('Unexpected publication progress.');
        }

        return new VersionedPayload('{}', 1);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $this->reader($payload)->keys([]);

        return new PublicationProgress;
    }

    public function encodeResult(ValidatedStageResult $result): VersionedPayload
    {
        if (! $result instanceof PublicationCompleted) {
            throw new \InvalidArgumentException('Unexpected publication result.');
        }

        return new VersionedPayload(CanonicalJson::encode(['run_id' => $result->runId->value, 'recipe_hash' => $result->recipeHash->hex,
            'generation' => $result->generation, 'digest' => $result->digest->hex,
            ...($result->repairPlan !== null ? ['repair_plan' => $result->repairPlan] : []),
        ]), $result->repairPlan === null ? 1 : 2);
    }

    public function decodeResult(VersionedPayload $payload): ValidatedStageResult
    {
        $hasPlan = $payload->schemaVersion === 2 && $payload->json !== null;
        $r = $hasPlan ? PayloadReader::json($payload->json) : $this->reader($payload);
        $r->keys(['run_id', 'recipe_hash', 'generation', 'digest', ...($hasPlan ? ['repair_plan'] : [])]);

        return new PublicationCompleted(new ProcessUuid($r->string('run_id')), new ContentHash($r->string('recipe_hash')),
            $r->integer('generation'), new ContentHash($r->string('digest')), $hasPlan ? $r->string('repair_plan') : null);
    }

    private function reader(VersionedPayload $payload): PayloadReader
    {
        if ($payload->schemaVersion !== 1 || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported publication codec.');
        }

        return PayloadReader::json($payload->json);
    }
}

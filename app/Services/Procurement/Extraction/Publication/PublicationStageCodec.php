<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Dto\Procurement\Ai\Execution\PublicationProgress;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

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

    private function reader(VersionedPayload $payload): PayloadReader
    {
        if ($payload->schemaVersion !== 1 || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported publication codec.');
        }

        return PayloadReader::json($payload->json);
    }
}

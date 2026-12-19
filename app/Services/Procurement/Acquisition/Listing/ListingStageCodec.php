<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Listing;

use App\Dto\Procurement\Acquisition\Listing\ListingCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

final readonly class ListingStageCodec implements StagePayloadCodec
{
    public function stage(): StageCode
    {
        return StageCode::Listing;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new ListingCheckpoint;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if (! $checkpoint instanceof ListingCheckpoint) {
            throw new \InvalidArgumentException('Listing checkpoint required.');
        }

        return new VersionedPayload('{}', 1);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $this->reader($payload)->keys([]);

        return new ListingCheckpoint;
    }

    private function reader(VersionedPayload $payload): PayloadReader
    {
        if ($payload->schemaVersion !== 1 || $payload->json === null) {
            throw new \InvalidArgumentException('Unsupported listing schema.');
        }

        return PayloadReader::json($payload->json);
    }
}

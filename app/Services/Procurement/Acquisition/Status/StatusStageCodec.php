<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Status;

use App\Dto\Procurement\Acquisition\Control\StatusProgress;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Acquisition\Detail\DetailValueCodec;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

final readonly class StatusStageCodec implements StagePayloadCodec
{
    public function __construct(private DetailValueCodec $values) {}

    public function stage(): StageCode
    {
        return StageCode::StatusRefresh;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new StatusProgress;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if (! $checkpoint instanceof StatusProgress) {
            throw new \InvalidArgumentException('Status progress required.');
        }

        return new VersionedPayload($this->values->encode($checkpoint), 1);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $value = $this->values->decode($payload->requireV1('Unsupported status schema.'));
        if (! $value instanceof StatusProgress) {
            throw new \InvalidArgumentException('Status progress required.');
        }

        return $value;
    }
}

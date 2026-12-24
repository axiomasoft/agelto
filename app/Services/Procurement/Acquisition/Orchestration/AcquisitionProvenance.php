<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Orchestration;

use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\StatusRefreshInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Crawler\AcquisitionReadRepository;

final class AcquisitionProvenance
{
    /** Retry work keeps the acquisition origin; all observing runs remain linked through run_work. */
    public static function runFor(WorkInput $input): ?ProcessUuid
    {
        $id = AcquisitionReadRepository::originId((new WorkIdentity($input))->key()->hex);
        if ($id === null && ($input instanceof DetailInput || $input instanceof StatusRefreshInput)) {
            $stage = $input instanceof DetailInput ? StageCode::Detail->value : StageCode::StatusRefresh->value;
            $id = AcquisitionReadRepository::latestOriginId($input->procurementId, $stage);
        }

        return $id === null ? null : new ProcessUuid($id);
    }
}

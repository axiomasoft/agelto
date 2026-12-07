<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Repositories\Procurement\Network\NetworkEligibilityRepository;
use App\Repositories\Procurement\Process\Authority\ControlRepository;

/** Advisory dispatch projection. Only the locked network send gate authorizes an effect. */
final readonly class AcquisitionEligibility
{
    public function __construct(private ControlRepository $controls, private NetworkEligibilityRepository $network) {}

    /** @return list<int> */
    public function excludedPlatforms(StageCode $stage): array
    {
        $excluded = [];
        foreach ($this->network->platforms() as $platformId => $code) {
            $requiredKeys = ['system', 'acquisition', 'acquisition:platform:'.$code];
            $numericKey = 'acquisition:platform:'.$platformId;
            $modes = $this->controls->modes([...$requiredKeys, $numericKey]);
            $requiredMissing = false;
            foreach ($requiredKeys as $requiredKey) {
                if (! array_key_exists($requiredKey, $modes)) {
                    $requiredMissing = true;
                    break;
                }
            }
            if ($requiredMissing
                || in_array(ControlMode::Paused, $modes, true)
                || ! $this->network->hasAvailableTarget($platformId, $stage)) {
                $excluded[] = $platformId;
            }
        }

        return $excluded;
    }
}

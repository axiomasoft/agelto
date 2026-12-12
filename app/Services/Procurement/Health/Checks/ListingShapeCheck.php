<?php

declare(strict_types=1);

namespace App\Services\Procurement\Health\Checks;

use App\Dto\Procurement\Health\CheckResult;
use App\Dto\Procurement\Health\HealthBaseline;
use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Models\Procurement\Platform\Platform;
use App\Repositories\Procurement\Health\PlatformHealthReadRepository;
use App\Services\Procurement\Health\HealthCheckResultFactory;
use App\Services\Procurement\Health\PassiveHealthCheck;
use Carbon\CarbonInterface;

final readonly class ListingShapeCheck implements PassiveHealthCheck
{
    public function __construct(private HealthCheckResultFactory $results,
        private PlatformHealthReadRepository $checks = new PlatformHealthReadRepository,
    ) {}

    public function kind(): PlatformCheckKind
    {
        return PlatformCheckKind::ListingShape;
    }

    public function run(Platform $platform, HealthBaseline $baseline, CarbonInterface $from, CarbonInterface $to): CheckResult
    {
        $code = $platform->getAttribute('code');
        if (! is_string($code)) {
            throw new \LogicException('Missing platform code.');
        }
        $row = $this->checks->listingChecks($code, $from, $to);
        $sample = $row->int('sample');
        $bad = $row->int('bad');
        $share = $sample === 0 ? 0.0 : $bad / $sample;

        return $this->results->make($this->kind(), $baseline,
            ['sample' => $sample, 'contract_failures' => $bad, 'contract_failure_share' => $share,
                'incomplete_assessments' => $row->int('incomplete'), 'source' => 'adapter_validation'], $sample, [$share]);
    }
}

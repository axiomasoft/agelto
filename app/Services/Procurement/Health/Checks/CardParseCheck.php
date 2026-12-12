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

final readonly class CardParseCheck implements PassiveHealthCheck
{
    public function __construct(private HealthCheckResultFactory $results,
        private PlatformHealthReadRepository $checks = new PlatformHealthReadRepository,
    ) {}

    public function kind(): PlatformCheckKind
    {
        return PlatformCheckKind::CardParse;
    }

    public function run(Platform $platform, HealthBaseline $baseline, CarbonInterface $from, CarbonInterface $to): CheckResult
    {
        $code = $platform->getAttribute('code');
        if (! is_string($code)) {
            throw new \LogicException('Missing platform code.');
        }
        // One latest non-stale assessment per immutable input. A complete parser contract,
        // including declared optional sections, is assessed by the registered adapter.
        $row = $this->checks->cardChecks($code, $from, $to);
        $sample = $row->int('sample');
        $bad = $row->int('bad');
        $share = $sample === 0 ? 0 : $bad / $sample;

        return $this->results->make(
            kind: $this->kind(),
            baseline: $baseline,
            measured: ['sample' => $sample, 'bad' => $bad, 'share' => $share],
            sampleSize: $sample,
            badShares: [$share],
        );
    }
}

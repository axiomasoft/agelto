<?php

declare(strict_types=1);

namespace App\Dto\Platforms\Eis;

/** Platform metadata; never a canonical lookup key. */
final readonly class EisDetailExtension
{
    /**
     * @param  array<array-key, mixed>|null  $advantages
     * @param  array<array-key, mixed>|null  $nationalRegime
     * @param  array<array-key, mixed>|null  $participantRequirements
     * @param  array<array-key, mixed>|null  $printFormUrls
     */
    public function __construct(
        public ?int $ikzYear = null,
        public ?string $ikzCustomerCode = null,
        public ?string $ikzPlanNumber = null,
        public ?string $ikzPlangraphNumber = null,
        public ?string $ikzOkpdClass = null,
        public ?string $ikzOkpdSubclass = null,
        public ?string $ikzOkpdGroup = null,
        public ?string $ikzKvr = null,
        public ?string $etpName = null,
        public ?string $etpUrl = null,
        public ?string $contactPersonName = null,
        public ?string $contactPersonEmail = null,
        public ?string $ikz = null,
        public ?string $etpNumber = null,
        public ?string $registryGuid = null,
        public bool $hasCommonInfo = false,
        public ?string $planGraphPosition = null,
        public ?string $planGraphUrl = null,
        public ?bool $bidSecurityRequired = null,
        public ?string $bidSecurityPercent = null,
        public ?string $bidSecurityAmount = null,
        public ?bool $performanceSecurityRequired = null,
        public ?string $performanceSecurityPercent = null,
        public ?string $performanceSecurityAmount = null,
        public ?bool $isSmpOnly = null,
        public ?bool $antiDumpingApplied = null,
        public ?bool $treasurySupport = null,
        public ?array $advantages = null,
        public ?array $nationalRegime = null,
        public ?array $participantRequirements = null,
        public ?string $executionStartsAt = null,
        public ?string $executionEndsAt = null,
        public ?array $printFormUrls = null,
    ) {}
}

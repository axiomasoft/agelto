<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Enums\Procurement\Network\RequestProfileCode;
use App\Enums\Procurement\Network\ResponseKind;
use App\Services\Procurement\Network\UrlPolicy;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;

/** Operational binding cannot change the pinned semantic provider/account/API/model identity. */
final readonly class AnalysisProviderConnection
{
    public UrlPolicy $urlPolicy;

    public function __construct(public PinnedLlmContext $context, public string $origin, public PricingSnapshot $pricing,
        public string $periodId, public RequestProfile $profile, #[\SensitiveParameter] private string $apiKey, ?UrlPolicy $urlPolicy = null)
    {
        $this->urlPolicy = $urlPolicy ?? new UrlPolicy([CanonicalOrigin::fromUrl($origin)]);
    }

    public function credential(): string
    {
        return $this->apiKey;
    }

    public static function requestProfile(int $lowSpeedSeconds = 180, int $timeoutSeconds = 240): RequestProfile
    {
        return new RequestProfile(RequestProfileCode::ProviderAnalysis->value, 5, $lowSpeedSeconds, $timeoutSeconds, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'context' => $this->context,
            'origin' => $this->origin,
            'periodId' => $this->periodId,
            'apiKey' => '[redacted]',
        ];
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new \LogicException('AnalysisProviderConnection cannot be serialized.');
    }
}

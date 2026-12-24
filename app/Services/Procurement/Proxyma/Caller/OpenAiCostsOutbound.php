<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundCallerCode;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\RequestProfileCode;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Support\Database\TransactionGuard;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use SensitiveParameter;

/**
 * Routes OpenAI Organization Admin Costs API requests through Proxyma CallerOutbound.
 */
final readonly class OpenAiCostsOutbound implements OpenAiCostsTransport
{
    public function __construct(
        private CallerOutbound $outbound,
        private OutboundOperationRepository $operations,
        private ProcessTransaction $transactions,
        private ProfileResolver $profiles,
        private SourceCatalogRepository $targets,
        private ?UrlPolicy $urls = null,
    ) {}

    public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
    {
        TransactionGuard::forbidActive('OpenAI Costs HTTP');
        if ($timeoutSeconds < 1) {
            throw new \InvalidArgumentException('OpenAI Costs API timeout must be positive.');
        }

        $canonicalOrigin = CanonicalOrigin::fromUrl($origin);
        $target = $this->targets->targetForCall(null, ProviderKey::OPENAI, SourceCapability::Provider->value, $canonicalOrigin->value())
            ?? throw new \RuntimeException('OpenAI Costs API target is not configured in prc_source_targets.');

        $profile = $this->resolveProfile($target->string('endpoint_policy'));
        $effectiveTimeoutSeconds = min($profile->totalSeconds, $timeoutSeconds);

        $safeUrl = new SafeUrl($url);
        if (! $safeUrl->origin->equals($canonicalOrigin)) {
            throw new \InvalidArgumentException('OpenAI Costs API URL origin does not match the pinned origin.');
        }
        $plan = new OutboundRequestPlan(
            ProcessUuid::random(),
            new ProcessUuid($target->string('id')),
            'GET',
            $safeUrl,
            $profile,
            TrafficClass::Diagnostic,
            IdempotencyClass::ReadOnly,
            sendLimit: 1,
            timeoutSeconds: $effectiveTimeoutSeconds,
        );

        $routes = $this->profiles->profile(provider: true);
        $probe = CallerSendFacts::needsProbe($routes, $plan->targetId->value);
        $token = ProcessUuid::random();
        $deadline = min(420, $effectiveTimeoutSeconds + 35);

        $handle = $this->transactions->run(fn () => $this->operations->open(
            ProcessUuid::random(),
            $token,
            $probe ? OutboundOperationKind::Probe : OutboundOperationKind::Diagnostic,
            null,
            OutboundCallerCode::LlmOpenAiCosts->value,
            ContentHash::of(json_encode($profile->toArray(), JSON_THROW_ON_ERROR)),
            [ScopeKind::System->value, ControlScopeKey::provider(ProviderKey::OPENAI)->value],
            $deadline,
            $deadline,
            probeToken: $probe ? $token : null,
            providerKey: new ProviderKey(ProviderKey::OPENAI),
        ));

        try {
            $context = new OutboundExecutionContext(
                $handle,
                fn ($lease) => $this->transactions->run(fn () => $this->operations->renew($lease, $deadline)),
                null,
                $deadline,
                15,
            );
            $payload = new HttpRequestPayload([
                'Authorization' => 'Bearer '.$adminKey,
                'Accept' => 'application/json',
            ]);
            $result = $this->outbound->execute(
                $plan,
                $context,
                new CallerGate($routes),
                $this->urls ?? new UrlPolicy([$canonicalOrigin]),
                new TransferBudget($profile->maxEntityBytes, $profile->maxEntityBytes),
                $payload,
            );
        } finally {
            try {
                $this->transactions->run(fn () => $this->operations->close($handle));
            } catch (\Throwable $failure) {
                report($failure);
            }
        }

        if ($result instanceof TransportSucceeded && $result->response->body instanceof DecodedTextBody) {
            return ['status' => $result->response->status, 'body' => $result->response->body->utf8];
        }
        if (($result instanceof TransportDeferred || $result instanceof TransportBlocked) && $result->finalResponse !== null) {
            return ['status' => $result->finalResponse->status, 'body' => $result->finalResponse->body->utf8];
        }

        $reason = ($result instanceof TransportBlocked || $result instanceof TransportDeferred) ? $result->reason->value : $result::class;

        throw new \RuntimeException("OpenAI Costs API outbound request failed ({$reason}).");
    }

    private function resolveProfile(string $endpointPolicy): RequestProfile
    {
        $definition = json_decode($endpointPolicy, true, flags: JSON_THROW_ON_ERROR);
        $profiles = is_array($definition) ? ($definition['profiles'] ?? null) : null;
        if (! is_array($profiles)) {
            throw new \RuntimeException('OpenAI Costs API target has no registered request profiles.');
        }

        $fallback = null;
        foreach ($profiles as $encoded) {
            if (! is_array($encoded)) {
                continue;
            }
            $candidate = RequestProfile::fromArray($encoded);
            if ($candidate->code === 'openai.costs') {
                return $candidate;
            }
            if ($candidate->code === RequestProfileCode::ProviderResponse->value || ($candidate->code !== OutboundCallerCode::NetworkProbe->value && $fallback === null)) {
                $fallback = $candidate;
            }
        }

        return $fallback ?? throw new \RuntimeException('OpenAI Costs API target has no suitable non-probe request profile.');
    }
}

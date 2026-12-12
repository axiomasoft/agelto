<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Repositories\Procurement\Proxy\CallerOwnershipRepository;
use App\Services\Procurement\Proxyma\Catalog\BindingAdapter;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;

/** Тот же trusted subject resolver и panel/slot, что у embedded forms. */
final readonly class CallerPolicyContext
{
    public function __construct(public SubjectChain $subjects, public string $panel, public string $slot) {}

    public static function resolve(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context): self
    {
        $source = CallerOwnershipRepository::policySource($plan->targetId->value)
            ?? throw new AdmissionRejected('target_missing');
        [$panel, $slot] = match ($source->string('capability')) {
            'listing' => ['agelto.acquisition', 'listing'],
            'diagnostic' => ['agelto.acquisition', 'diagnostic'],
            'detail' => ['agelto.acquisition', $plan->trafficClass->value === 'status_refresh' ? 'status_refresh' : 'detail'],
            'download' => ['agelto.document', 'download'],
            'reference_sync' => ['agelto.reference', 'reference'],
            'notification' => ['agelto.notification', 'notification'],
            'provider' => ['agelto.provider', 'llm'],
            default => throw new AdmissionRejected('target_capability_unknown'),
        };
        $tenant = TenantKey::system();
        $platform = $source->nullableInt('platform_id');
        $provider = $source->nullableString('provider_key');
        $leaf = $platform === null ? new SubjectRef($tenant, 'system', 'network') : new SubjectRef($tenant, 'platform', (string) $platform);
        if ($provider !== null && $panel === 'agelto.provider') {
            $leaf = new SubjectRef($tenant, 'provider', $provider);
        }
        $lease = $context->lease();
        if ($slot === 'diagnostic' && $lease instanceof OutboundOperationHandle
            && CallerOwnershipRepository::readiness($lease->id->value)) {
            $slot = 'direct_health';
        }
        $workId = $lease instanceof ExecutionLease ? $lease->workId->value->value
            : CallerOwnershipRepository::operationWork($lease->id->value);
        if ($workId !== null && $platform !== null) {
            $owner = CallerOwnershipRepository::workOwner($workId);
            if ($owner?->nullableInt('profile_id') !== null) {
                $leaf = new SubjectRef($tenant, 'crawler', (string) $owner->int('profile_id'));
            } elseif ($owner?->nullableInt('procurement_id') !== null) {
                $leaf = new SubjectRef($tenant, 'procurement', (string) $owner->int('procurement_id'));
            }
        }
        $chain = app(BindingAdapter::class)->resolve($leaf) ?? throw new AdmissionRejected('owner_lost');
        if ($platform !== null && ! array_any($chain->ordered, static fn (SubjectRef $ref): bool => $ref->type === 'platform' && $ref->id === (string) $platform)) {
            throw new AdmissionRejected('owner_lost');
        }

        return new self($chain, $panel, $slot);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Proxy\AdmissionReason;
use App\Enums\Procurement\Proxy\ProxyPanel;
use App\Enums\Procurement\Proxy\ProxySlot;
use App\Enums\Procurement\Proxy\ProxySubjectType;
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
            ?? throw new AdmissionRejected(AdmissionReason::TargetMissing->value);
        [$panel, $slot] = match (SourceCapability::tryFrom($source->string('capability'))) {
            SourceCapability::Listing => [ProxyPanel::Acquisition, ProxySlot::Listing],
            SourceCapability::Diagnostic => [ProxyPanel::Acquisition, ProxySlot::Diagnostic],
            SourceCapability::Detail => [ProxyPanel::Acquisition, $plan->trafficClass === TrafficClass::StatusRefresh ? ProxySlot::StatusRefresh : ProxySlot::Detail],
            SourceCapability::Download => [ProxyPanel::Document, ProxySlot::Download],
            SourceCapability::ReferenceSync => [ProxyPanel::Reference, ProxySlot::Reference],
            SourceCapability::Notification => [ProxyPanel::Notification, ProxySlot::Notification],
            SourceCapability::Provider => [ProxyPanel::Provider, ProxySlot::Llm],
            default => throw new AdmissionRejected(AdmissionReason::TargetCapabilityUnknown->value),
        };
        $tenant = TenantKey::system();
        $platform = $source->nullableInt('platform_id');
        $provider = $source->nullableString('provider_key');
        $leaf = $platform === null ? new SubjectRef($tenant, ProxySubjectType::System->value, 'network') : new SubjectRef($tenant, ProxySubjectType::Platform->value, (string) $platform);
        if ($provider !== null && $panel === ProxyPanel::Provider) {
            $leaf = new SubjectRef($tenant, ProxySubjectType::Provider->value, $provider);
        }
        $lease = $context->lease();
        if ($slot === ProxySlot::Diagnostic && $lease instanceof OutboundOperationHandle
            && CallerOwnershipRepository::readiness($lease->id->value)) {
            $slot = ProxySlot::DirectHealth;
        }
        $workId = $lease instanceof ExecutionLease ? $lease->workId->value->value
            : CallerOwnershipRepository::operationWork($lease->id->value);
        if ($workId !== null && $platform !== null) {
            $owner = CallerOwnershipRepository::workOwner($workId);
            if ($owner?->nullableInt('profile_id') !== null) {
                $leaf = new SubjectRef($tenant, ProxySubjectType::Crawler->value, (string) $owner->int('profile_id'));
            } elseif ($owner?->nullableInt('procurement_id') !== null) {
                $leaf = new SubjectRef($tenant, ProxySubjectType::Procurement->value, (string) $owner->int('procurement_id'));
            }
        }
        $chain = app(BindingAdapter::class)->resolve($leaf) ?? throw new AdmissionRejected(AdmissionReason::OwnerLost->value);
        if ($platform !== null && ! array_any($chain->ordered, static fn (SubjectRef $ref): bool => $ref->type === ProxySubjectType::Platform->value && $ref->id === (string) $platform)) {
            throw new AdmissionRejected(AdmissionReason::OwnerLost->value);
        }

        return new self($chain, $panel->value, $slot->value);
    }
}

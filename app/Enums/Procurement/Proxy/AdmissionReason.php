<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Proxy;

enum AdmissionReason: string
{
    case AlreadyClaimed = 'already_claimed';
    case PermitAlreadyClaimed = 'permit_already_claimed';
    case ProviderRouteUnavailable = 'provider_route_unavailable';
    case NoRoute = 'no_route';
    case HealthUnavailable = 'health_unavailable';
    case RouteHealthUnavailable = 'route_health_unavailable';
    case TargetHealthUnavailable = 'target_health_unavailable';
    case OwnerPaused = 'owner_paused';
    case HandlerHold = 'handler_hold';
    case ConfigurationHold = 'configuration_hold';
    case PolicyReview = 'policy_review';
    case UrlPolicyDenied = 'url_policy_denied';
    case CrossTenantDenied = 'cross_tenant_denied';
    case SharedGrantChanged = 'shared_grant_changed';
    case SharedGrantMissingOrRetired = 'shared_grant_missing_or_retired';
    case DirectNotAllowed = 'direct_not_allowed';
    case DirectProfileRequired = 'direct_profile_required';
    case CapacityUnavailable = 'capacity_unavailable';
    case TargetCooldown = 'target_cooldown';
    case SendBudgetUnavailable = 'send_budget_unavailable';
    case QuotaExhausted = 'quota_exhausted';
    case QuotaWindowExhausted = 'quota_window_exhausted';
    case OperationDeadline = 'operation_deadline';
    case OperationDeadlineOutOfBounds = 'operation_deadline_out_of_bounds';
    case SliceExhausted = 'slice_exhausted';
    case WorkBudgetExhausted = 'work_budget_exhausted';
    case ReservationCostOrWorkConflict = 'reservation_cost_or_work_conflict';
    case ReservationDeadline = 'reservation_deadline';
    case ClaimDeadline = 'claim_deadline';
    case FinalSendCasDenied = 'final_send_cas_denied';
    case DemandTerminal = 'demand_terminal';
    case PolicyRevisionChanged = 'policy_revision_changed';
    case PolicyOrBindingChanged = 'policy_or_binding_changed';
    case PolicySnapshotStale = 'policy_snapshot_stale';
    case ClaimEvidenceChanged = 'claim_evidence_changed';
    case ProfileMembershipChanged = 'profile_membership_changed';
    case RouteRevisionChanged = 'route_revision_changed';
    case TargetRevisionChanged = 'target_revision_changed';
    case EndpointRevisionChanged = 'endpoint_revision_changed';
    case RouteScopeSnapshotChanged = 'route_scope_snapshot_changed';
    case ConflictSetChanged = 'conflict_set_changed';
    case OwnerLost = 'owner_lost';
    case OwnerDeadline = 'owner_deadline';
    case OwnerSnapshotStale = 'owner_snapshot_stale';
    case OperationOwnerLost = 'operation_owner_lost';
    case OperationNotActive = 'operation_not_active';
    case ProbeOwnershipLost = 'probe_ownership_lost';
    case CredentialHold = 'credential_hold';
    case TargetRetired = 'target_retired';
    case TargetMissing = 'target_missing';
    case TargetCapabilityUnknown = 'target_capability_unknown';
    case ProbeExpiredBackoff = 'probe_expired_backoff';
    case ProbeNotDue = 'probe_not_due';
    case ProbeAlreadyOwned = 'probe_already_owned';
    case ProbeRouteMissing = 'probe_route_missing';
    case ProviderOwnerRequired = 'provider_owner_required';
    case ProfileMissing = 'profile_missing';
    case ProviderTargetMismatch = 'provider_target_mismatch';
    case ProviderProfileMissing = 'provider_profile_missing';
    case ProviderProxyMissing = 'provider_proxy_missing';
    case ProviderProxyCredentialMissing = 'provider_proxy_credential_missing';
    case NetworkWaitExhausted = 'network_wait_exhausted';
    case FullTimeoutDoesNotFit = 'full_timeout_does_not_fit';
}

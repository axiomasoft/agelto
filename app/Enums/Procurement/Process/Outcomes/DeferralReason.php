<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

enum DeferralReason: string
{
    case ProxyWait = 'proxy_wait';
    case NoRoute = 'no_route';
    case TargetCooldown = 'target_cooldown';
    case RateLimit = 'rate_limit';
    case CapacityWait = 'capacity_wait';
    case StatusRefreshBudget = 'status_refresh_budget';
    case AttemptsExhausted = 'attempts_exhausted';
    case DependencyUnavailable = 'dependency_unavailable';
    case ItemRetry = 'item_retry';
    case StorageUnavailable = 'storage_unavailable';
    case ConverterUnavailable = 'converter_unavailable';
    case ProviderUnavailable = 'provider_unavailable';
    case ProviderUploadUnavailable = 'provider_upload_unavailable';
    case ProviderBudget = 'provider_budget';
    case WaitingRemoteJob = 'waiting_remote_job';
    case WaitingReference = 'waiting_reference';
    case LeaseRecovery = 'lease_recovery';
    case SliceExhausted = 'slice_exhausted';
    case HandlerFault = 'handler_fault';
}

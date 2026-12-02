<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

use App\Exceptions\Procurement\Process\DependencyUnavailable;

/**
 * Named dependency that can be unavailable during process execution. WorkRunner
 * applies {@see deferral()} when a handler throws {@see DependencyUnavailable}:
 * a reason defers the work, null leaves it running for recovery. Unknown names
 * cannot be constructed.
 */
enum Dependency: string
{
    case Storage = 'storage';
    case StorageCapacity = 'storage_capacity';
    case Converter = 'converter';
    case Provider = 'provider';
    case Database = 'database';
    case AgentHub = 'agenthub';
    case ProcessAuthority = 'process_authority';
    case OutboundSpool = 'outbound_spool_unavailable';
    case RawArtifactStorage = 'raw_artifact_storage';

    public function deferral(): ?DeferralReason
    {
        return match ($this) {
            self::Storage, self::RawArtifactStorage, self::OutboundSpool => DeferralReason::StorageUnavailable,
            self::StorageCapacity => DeferralReason::CapacityWait,
            self::Converter => DeferralReason::ConverterUnavailable,
            self::Provider, self::AgentHub => DeferralReason::ProviderUnavailable,
            self::Database, self::ProcessAuthority => null,
        };
    }
}

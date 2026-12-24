<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class Admission
{
    public static function enabled(): bool
    {
        return config('discovery.enabled') === true && app()->environment('local', 'testing');
    }

    public function actor(): int
    {
        $this->check();
        $actor = filter_var(config('discovery.actor_id'), FILTER_VALIDATE_INT);
        if (! is_int($actor) || $actor < 1 ||
            ! User::query()->find($actor)?->hasPermission('document_discovery.run', panelId: 'admin')) {
            throw new DomainException('discovery_unauthorized');
        }

        return $actor;
    }

    public function check(): void
    {
        if (! self::enabled()) {
            throw new DomainException('discovery_disabled');
        }
        if (DB::table('prc_control_scopes')->whereIn('scope_key', [
            ScopeKind::System->value, ScopeKind::Documents->value, ControlScopeKey::stage(StageCode::Screening)->value, ControlScopeKey::stage(StageCode::Extraction)->value,
        ])->where('desired_mode', ControlMode::Enabled->value)->count() !== 4) {
            throw new DomainException('discovery_paused');
        }
    }

    // Called with the policy locked. The single active call index serializes reservations.
    public function storage(int $bytes): void
    {
        $used = DB::scalar("SELECT sum(pg_total_relation_size(oid))::bigint FROM pg_class
            WHERE relnamespace='discovery'::regnamespace AND relkind='r'");
        $quota = config('discovery.storage_bytes');
        if (! is_int($used) || ! is_int($quota) || $quota - $used < $bytes) {
            throw new DomainException('storage_quota_exceeded');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Llm\ProviderReceiptState;
use App\Enums\Llm\ProviderRequestState;
use App\Enums\Procurement\Network\CallerOwnerType;
use App\Enums\Procurement\Network\OutboundCallerCode;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Database\SchemaTables;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Execution\DemandState;
use Proxyma\Domain\Execution\OperationCorrelation;
use Proxyma\Domain\Execution\OwnerRef;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class CallerOwnershipRepository
{
    public function source(string $target): ?\stdClass
    {
        return DB::table('prc_source_targets')->where('id', $target)->whereNull('retired_at')->first();
    }

    /** @return list<mixed> */
    public function relatedTargets(\stdClass $source): array
    {
        $targets = DB::table((new TargetLink)->getTable().' as l')->join('prc_source_targets as s', 's.id', '=', 'l.source_target_id')
            ->where('l.tenant_key', TenantKey::SYSTEM)->where('s.platform_id', $source->platform_id)
            ->where('s.provider_key', $source->provider_key)->where('s.capability', $source->capability)->whereNull('s.retired_at')
            ->pluck('l.target_id')->all();

        return array_values($targets);
    }

    public function ownsReceipt(Uuid $physical, ExecutionLease $lease): bool
    {
        $tables = PackageSchema::tables();

        return DB::table($tables['operations'].' as o')->join($tables['attempts'].' as a', 'a.operation_id', '=', 'o.id')
            ->where('o.tenant_key', TenantKey::SYSTEM)->where('a.tenant_key', TenantKey::SYSTEM)
            ->where('o.id', $physical->value)->where('a.physical_attempt_id', $physical->value)
            ->where('o.owner_type', CallerOwnerType::ProcessAttempt->value)->where('o.owner_id', $lease->attemptId->value)
            ->where('o.owner_token', $lease->token->value)->where('o.owner_generation', $lease->generation)->exists();
    }

    /** Одна операция FiniteOutboundExecutor соответствует одной физической попытке. */
    public function unclaimedDemand(OperationCorrelation $operation): ?Uuid
    {
        $tables = PackageSchema::tables();
        $owner = $operation->owner;
        $id = DB::table($tables['demands'].' as d')
            ->join($tables['operations'].' as o', 'o.id', '=', 'd.operation_id')
            ->whereColumn('d.tenant_key', 'o.tenant_key')->where('o.tenant_key', $owner->tenantKey->value)
            ->where('o.owner_type', $owner->ownerType)->where('o.owner_id', $owner->ownerId)
            ->where('o.owner_token', $owner->token())->where('o.owner_generation', $owner->generation)
            ->where('d.operation_id', $operation->operationId->value)
            ->where('d.physical_attempt_id', $operation->operationId->value)
            ->whereIn('d.state', [DemandState::Active->value, DemandState::Admitted->value])
            ->whereNotExists(static function (Builder $query) use ($tables): void {
                $query->selectRaw('1')->from($tables['permits'].' as p')->whereColumn('p.demand_id', 'd.id');
            })
            ->value('d.id');

        return is_string($id) ? new Uuid($id) : null;
    }

    /** @param list<string> $targets */
    public function ownsEndpoint(Uuid $endpoint, string $operation, OwnerRef $owner, array $targets): bool
    {
        $tables = PackageSchema::tables();

        return DB::table($tables['operations'].' as o')
            ->join($tables['route_profiles'].' as p', 'p.id', '=', 'o.profile_id')
            ->join($tables['route_profile_members'].' as m', 'm.profile_id', '=', 'p.id')
            ->join($tables['routes'].' as r', 'r.id', '=', 'm.route_id')
            ->where('o.id', $operation)->where('o.tenant_key', TenantKey::SYSTEM)
            ->whereColumn('p.tenant_key', 'o.tenant_key')->whereColumn('m.tenant_key', 'p.tenant_key')
            ->whereColumn('r.tenant_key', 'm.tenant_key')->whereColumn('m.route_owner_tenant_key', 'r.tenant_key')
            ->whereNull('p.retired_at')->whereNull('r.retired_at')->where('r.enabled', true)
            ->where('r.endpoint_id', $endpoint->value)->whereIn('o.target_id', $targets)
            ->where('o.status', 'active')->whereNull('o.revoked_at')->whereRaw('o.deadline > clock_timestamp()')
            ->where('o.owner_type', $owner->ownerType)->where('o.owner_id', $owner->ownerId)
            ->where('o.owner_generation', $owner->generation)->where('o.owner_token', $owner->token())->exists();
    }

    public function redirectTarget(\stdClass $source, string $origin): mixed
    {
        return DB::table((new TargetLink)->getTable().' as l')->join('prc_source_targets as s', 's.id', '=', 'l.source_target_id')
            ->where('l.tenant_key', TenantKey::SYSTEM)->where('s.platform_id', $source->platform_id)->where('s.provider_key', $source->provider_key)
            ->where('s.capability', $source->capability)->where('s.canonical_origin', $origin)->whereNull('s.retired_at')
            ->orderBy('s.id')->value('l.target_id');
    }

    public function isCaller(string $operationId, string $caller): bool
    {
        return DB::table('prc_outbound_operations')->where('id', $operationId)->where('caller_code', $caller)->exists();
    }

    public function isSending(string $physicalId): bool
    {
        return DB::table(SchemaTables::table('provider_calls').' as c')
            ->join(SchemaTables::table('provider_requests').' as q', 'q.logical_request_id', '=', 'c.logical_request_id')
            ->where('c.physical_call_id', $physicalId)
            ->whereNotNull('c.send_claimed_at')
            ->where('c.receipt_state', ProviderReceiptState::Pending->value)
            ->where('q.state', ProviderRequestState::Sending->value)
            ->exists();
    }

    public function parentAttempt(string $operationId): mixed
    {
        return DB::table('prc_outbound_operations')->where('id', $operationId)->value('parent_attempt_id');
    }

    public function activeWork(ExecutionLease $lease): bool
    {
        return DB::table('prc_process_work')
            ->where('id', $lease->workId->value->value)
            ->where('state', 'running')
            ->where('generation', $lease->generation)
            ->where('owner_token', $lease->token->value)
            ->whereRaw('lease_until > clock_timestamp()')
            ->exists();
    }

    public function activeSource(string $sourceId): ?LedgerRow
    {
        return LedgerRow::one('SELECT * FROM prc_source_targets WHERE id=? AND retired_at IS NULL', [$sourceId]);
    }

    public function telegramSource(string $origin): \stdClass
    {
        return DB::table('prc_source_targets')->where('provider_key', ProviderKey::TELEGRAM)->where('capability', 'notification')
            ->where('canonical_origin', $origin)->whereNull('retired_at')->sole();
    }

    public static function policySource(string $sourceId): ?LedgerRow
    {
        return LedgerRow::one('SELECT platform_id, provider_key, capability FROM prc_source_targets WHERE id=? AND retired_at IS NULL', [$sourceId]);
    }

    public static function readiness(string $operationId): bool
    {
        return LedgerRow::one("SELECT id FROM prc_outbound_operations WHERE id=? AND caller_code='".OutboundCallerCode::PlatformReadiness->value."'", [$operationId]) !== null;
    }

    public static function operationWork(string $operationId): ?string
    {
        return LedgerRow::one('SELECT a.work_id FROM prc_outbound_operations o JOIN prc_process_attempts a ON a.id=o.parent_attempt_id WHERE o.id=?', [$operationId])?->string('work_id');
    }

    public static function workOwner(string $workId): ?LedgerRow
    {
        return LedgerRow::one('SELECT r.profile_id, COALESCE(w.procurement_id,d.procurement_id) AS procurement_id
            FROM prc_process_work w LEFT JOIN prc_crawl_blocks b ON b.id=w.crawl_block_id
            LEFT JOIN prc_crawl_runs c ON c.id=b.crawl_run_id
            LEFT JOIN prc_process_runs r ON r.id=COALESCE(w.origin_run_id,c.process_run_id)
            LEFT JOIN prc_documents d ON d.id=w.document_id WHERE w.id=?', [$workId]);
    }
}

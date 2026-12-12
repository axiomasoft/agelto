<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class AuthoritySnapshotRepository
{
    public function attachment(string $id): ?LedgerRow
    {
        return LedgerRow::one('SELECT adapter_health_id, adapter_health_epoch FROM prc_process_attempts WHERE id=?', [$id]);
    }

    public function operation(string $id): ?LedgerRow
    {
        return LedgerRow::one("SELECT parent_attempt_id, adapter_health_id, adapter_health_epoch, encode(policy_hash, 'hex') AS policy_hash_hex
            FROM prc_outbound_operations WHERE id=?", [$id]);
    }

    public function policy(string $id): ?LedgerRow
    {
        return LedgerRow::one("SELECT parent_attempt_id, encode(policy_hash, 'hex') AS policy_hash_hex
            FROM prc_outbound_operations WHERE id=?", [$id]);
    }

    /** @return list<LedgerRow> */
    public function controls(string $operationId): array
    {
        return LedgerRow::all('SELECT c.scope_key, c.control_version FROM prc_outbound_operation_controls oc
            JOIN prc_control_scopes c ON c.id=oc.control_scope_id WHERE oc.operation_id=?', [$operationId]);
    }

    /** @return list<LedgerRow> */
    public function controlKeys(string $operationId): array
    {
        return LedgerRow::all('SELECT c.scope_key FROM prc_outbound_operation_controls oc
            JOIN prc_control_scopes c ON c.id=oc.control_scope_id WHERE oc.operation_id=?', [$operationId]);
    }

    public function clock(): string
    {
        return LedgerRow::one('SELECT clock_timestamp()::text AS now')?->string('now') ?? throw new \LogicException('Missing DB clock.');
    }

    public function controlVersion(string $key): ?int
    {
        return LedgerRow::one('SELECT control_version FROM prc_control_scopes WHERE scope_key=?', [$key])?->int('control_version');
    }
}

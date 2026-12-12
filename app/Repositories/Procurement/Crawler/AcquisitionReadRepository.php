<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final readonly class AcquisitionReadRepository
{
    public function originForWork(string $workId): ?LedgerRow
    {
        return LedgerRow::one('SELECT p.code, p.id AS platform_id, r.configuration_snapshot, r.configuration_schema_version
            FROM prc_process_work w JOIN prc_platforms p ON p.id=w.platform_id
            JOIN prc_process_runs r ON r.id=w.origin_run_id WHERE w.id=?', [$workId]);
    }

    public function registryCode(int $procurementId): ?string
    {
        return LedgerRow::one('SELECT r.code FROM prc_procurements p JOIN prc_registries r ON r.id=p.registry_id WHERE p.id=?', [$procurementId])?->string('code');
    }

    public function registry(int $registryId): ?object
    {
        return DB::table('prc_registries as r')->join('prc_platforms as p', 'p.id', '=', 'r.platform_id')
            ->where('r.id', $registryId)->first(['r.platform_id', 'r.code', 'p.code as platform_code']);
    }

    public static function originId(string $workKey): ?string
    {
        return LedgerRow::one("SELECT origin_run_id FROM prc_process_work WHERE work_key=decode(?,'hex')",
            [$workKey])?->nullableString('origin_run_id');
    }

    public static function latestOriginId(int $procurementId, string $stage): ?string
    {
        return LedgerRow::one(
            'SELECT origin_run_id FROM prc_process_work WHERE procurement_id=? AND stage=? AND origin_run_id IS NOT NULL ORDER BY created_at DESC, id DESC LIMIT 1',
            [$procurementId, $stage],
        )?->nullableString('origin_run_id');
    }
}

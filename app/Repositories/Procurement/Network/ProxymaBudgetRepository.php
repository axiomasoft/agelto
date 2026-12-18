<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Network;

use App\Support\Database\SqlRow;
use Illuminate\Support\Facades\DB;

final readonly class ProxymaBudgetRepository
{
    /** @return array<string, array{emission_interval_us: int, burst: int, max_inflight: int}> */
    public function allByScope(): array
    {
        $rows = DB::table('pxm_budgets')
            ->select(['scope_key', 'emission_interval_us', 'burst', 'max_inflight'])
            ->orderBy('scope_key')
            ->get();

        $byScope = [];
        foreach ($rows as $row) {
            $record = SqlRow::from($row);
            $byScope[$record->string('scope_key')] = $this->values($record);
        }

        return $byScope;
    }

    /** @return array{emission_interval_us: int, burst: int, max_inflight: int}|null */
    public function find(string $scopeKey): ?array
    {
        $row = DB::table('pxm_budgets')->where('scope_key', $scopeKey)->first();

        return $row === null ? null : $this->values(SqlRow::from($row));
    }

    public function update(string $scopeKey, int $emissionUs, int $burst, int $maxInflight): void
    {
        DB::table('pxm_budgets')
            ->where('scope_key', $scopeKey)
            ->update([
                'emission_interval_us' => $emissionUs,
                'burst' => $burst,
                'max_inflight' => $maxInflight,
                'updated_at' => now(),
            ]);
    }

    /** @return array{emission_interval_us: int, burst: int, max_inflight: int} */
    private function values(SqlRow $row): array
    {
        return [
            'emission_interval_us' => $row->int('emission_interval_us'),
            'burst' => $row->int('burst'),
            'max_inflight' => $row->int('max_inflight'),
        ];
    }
}

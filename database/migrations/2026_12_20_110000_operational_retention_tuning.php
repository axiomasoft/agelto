<?php

declare(strict_types=1);

use Database\Migrations\Support\ConcurrentIndexes;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/ConcurrentIndexes.php';

return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        return [
            'prc_admission_groups_retention_released_idx' => 'prc_admission_groups (released_at, id) WHERE released_at IS NOT NULL',
            'prc_storage_reservations_retention_terminal_idx' => "prc_storage_reservations (created_at, id) WHERE status NOT IN ('reserved', 'writing', 'staged', 'cleaning')",
            'bh_tasks_retention_terminal_idx' => "bh_tasks (status, updated_at, id) WHERE status IN ('consumed', 'failed')",
            'prc_detail_snapshots_retention_created_idx' => 'prc_detail_snapshots (created_at, id)',
        ];
    }

    public function up(): void
    {
        parent::up();
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '1s'");
            DB::statement('ALTER TABLE prc_admission_groups SET (fillfactor = 75, autovacuum_vacuum_scale_factor = 0.01)');
        });
    }

    public function down(): void
    {
        parent::down();
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '1s'");
            DB::statement('ALTER TABLE prc_admission_groups RESET (fillfactor, autovacuum_vacuum_scale_factor)');
        });
    }
};

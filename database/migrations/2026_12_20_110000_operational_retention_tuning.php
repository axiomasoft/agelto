<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");
        DB::statement('ALTER TABLE prc_admission_groups SET (fillfactor = 75, autovacuum_vacuum_scale_factor = 0.01)');
        DB::statement('CREATE INDEX prc_admission_groups_retention_released_idx ON prc_admission_groups (released_at, id) WHERE released_at IS NOT NULL');
        DB::statement("CREATE INDEX prc_storage_reservations_retention_terminal_idx ON prc_storage_reservations (created_at, id) WHERE status NOT IN ('reserved', 'writing', 'staged', 'cleaning')");
        DB::statement("CREATE INDEX bh_tasks_retention_terminal_idx ON bh_tasks (status, updated_at, id) WHERE status IN ('consumed', 'failed')");
        DB::statement('CREATE INDEX prc_detail_snapshots_retention_created_idx ON prc_detail_snapshots (created_at, id)');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '1s'");
        DB::statement('DROP INDEX IF EXISTS prc_detail_snapshots_retention_created_idx');
        DB::statement('DROP INDEX IF EXISTS bh_tasks_retention_terminal_idx');
        DB::statement('DROP INDEX IF EXISTS prc_storage_reservations_retention_terminal_idx');
        DB::statement('DROP INDEX IF EXISTS prc_admission_groups_retention_released_idx');
        DB::statement('ALTER TABLE prc_admission_groups RESET (fillfactor, autovacuum_vacuum_scale_factor)');
    }
};

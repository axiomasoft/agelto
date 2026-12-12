<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE prc_storage_reservations
            ADD COLUMN repair_restore_work_id uuid REFERENCES prc_process_work(id),
            ADD COLUMN repair_restore_generation bigint,
            ADD CONSTRAINT prc_storage_reservations_restore_owner CHECK (
                (repair_restore_work_id IS NULL AND repair_restore_generation IS NULL)
                OR (repair_restore_work_id IS NOT NULL AND repair_restore_generation IS NOT NULL
                    AND repair_restore_generation >= 0 AND status='writing' AND repair_deletion_generation IS NOT NULL)
            )");
    }

    public function down(): void
    {
        DB::statement('LOCK TABLE prc_storage_reservations IN ACCESS EXCLUSIVE MODE');
        if (DB::table('prc_storage_reservations')->whereNotNull('repair_restore_work_id')->exists()) {
            throw new LogicException('Cannot drop manual restore ownership during repair.');
        }
        DB::statement('ALTER TABLE prc_storage_reservations DROP CONSTRAINT prc_storage_reservations_restore_owner,
            DROP COLUMN repair_restore_work_id, DROP COLUMN repair_restore_generation');
    }
};

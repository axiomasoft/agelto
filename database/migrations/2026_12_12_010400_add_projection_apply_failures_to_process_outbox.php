<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        // Historical claim counts include maintenance deferrals and abandoned pages.
        DB::statement('ALTER TABLE prc_process_outbox
            ADD COLUMN apply_failures integer NOT NULL DEFAULT 0 CHECK (apply_failures >= 0)');
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('LOCK TABLE prc_process_outbox IN ACCESS EXCLUSIVE MODE');
        if (DB::table('prc_process_outbox')->where('apply_failures', '>', 0)->exists()) {
            throw new LogicException('Cannot discard recorded projection failures.');
        }
        DB::statement('ALTER TABLE prc_process_outbox DROP COLUMN apply_failures');
    }
};

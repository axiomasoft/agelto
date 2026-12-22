<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    private const array DEFAULTS = [
        'mode' => 'off',
        'interval_minutes' => 5,
        'infrastructure_interval_minutes' => 1,
        'confirm_samples' => 2,
        'recover_samples' => 2,
        'disk_warn_pct' => 85,
        'disk_critical_pct' => 90,
        'disk_clear_pct' => 82,
        'extraction_min_ready' => 10,
        'output_window_minutes' => 30,
    ];

    public function up(): void
    {
        // The settings have natural keys. No generated ID is needed, including on migrate --pretend.
        $now = now();
        $rows = [];
        foreach (self::DEFAULTS as $name => $value) {
            $rows[] = [
                'group' => 'ops_supervisor',
                'name' => $name,
                'payload' => json_encode($value, JSON_THROW_ON_ERROR),
                'locked' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('prc_settings')->insert($rows);
    }

    public function down(): void
    {
        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("ops_supervisor.{$name}");
        }
    }
};

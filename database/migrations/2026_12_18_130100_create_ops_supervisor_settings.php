<?php

declare(strict_types=1);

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
        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add("ops_supervisor.{$name}", $value);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("ops_supervisor.{$name}");
        }
    }
};

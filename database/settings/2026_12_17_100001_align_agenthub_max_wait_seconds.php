<?php

declare(strict_types=1);

use App\Settings\LlmRoutingSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/** Aligns AgentHub client wait deadline (1260s) above AgentHub server job_deadline_secs (1200s). */
return new class extends SettingsMigration
{
    private const int MIN_AGENTHUB_MAX_WAIT_SECONDS = 1260;

    public function up(): void
    {
        $this->migrator->update(
            LlmRoutingSettings::group().'.agenthub_max_wait_seconds',
            static fn (mixed $value): int => is_int($value)
                ? max($value, self::MIN_AGENTHUB_MAX_WAIT_SECONDS)
                : self::MIN_AGENTHUB_MAX_WAIT_SECONDS,
        );
    }

    public function down(): void {}
};

<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PipelineAlertRepository
{
    private const string ACTIVE_SETTINGS_GROUP = 'pipeline_alert_active';

    private const string PENDING_RESOLVED_SETTINGS_GROUP = 'pipeline_alert_pending_resolved';

    private bool $settingsTableConfirmed = false;

    public function settingsTableAvailable(): bool
    {
        if ($this->settingsTableConfirmed) {
            return true;
        }
        try {
            $available = Schema::hasTable('prc_settings');
            if ($available) {
                $this->settingsTableConfirmed = true;
            }

            return $available;
        } catch (\Throwable) {
            return false;
        }
    }

    private function settingName(string $key): string
    {
        return hash('sha256', $key);
    }

    public function markIncidentActiveDurably(string $key, string $title): void
    {
        if (! $this->settingsTableAvailable()) {
            return;
        }

        $name = $this->settingName($key);
        $now = now();
        $payload = json_encode([
            'key' => $key,
            'title' => $title,
            'activated_at' => $now->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        DB::table('prc_settings')
            ->where('group', self::PENDING_RESOLVED_SETTINGS_GROUP)
            ->where('name', $name)
            ->delete();

        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::ACTIVE_SETTINGS_GROUP, 'name' => $name],
            ['locked' => false, 'payload' => $payload, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    public function hasDurableActiveIncident(string $key): bool
    {
        if (! $this->settingsTableAvailable()) {
            return false;
        }

        return DB::table('prc_settings')
            ->where('group', self::ACTIVE_SETTINGS_GROUP)
            ->where('name', $this->settingName($key))
            ->exists();
    }

    public function hasPendingResolved(string $key): bool
    {
        if (! $this->settingsTableAvailable()) {
            return false;
        }

        return DB::table('prc_settings')
            ->where('group', self::PENDING_RESOLVED_SETTINGS_GROUP)
            ->where('name', $this->settingName($key))
            ->exists();
    }

    public function persistPendingResolved(string $key, string $title, string $details, bool $force): void
    {
        if (! $this->settingsTableAvailable()) {
            return;
        }

        $name = $this->settingName($key);
        $now = now();
        $payload = json_encode([
            'key' => $key,
            'title' => $title,
            'details' => $details,
            'force' => $force,
            'queued_at' => $now->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        DB::table('prc_settings')->updateOrInsert(
            ['group' => self::PENDING_RESOLVED_SETTINGS_GROUP, 'name' => $name],
            ['locked' => false, 'payload' => $payload, 'created_at' => $now, 'updated_at' => $now],
        );
    }

    public function clearDurableAlertState(string $key): void
    {
        if (! $this->settingsTableAvailable()) {
            return;
        }

        $name = $this->settingName($key);

        DB::table('prc_settings')
            ->whereIn('group', [self::ACTIVE_SETTINGS_GROUP, self::PENDING_RESOLVED_SETTINGS_GROUP])
            ->where('name', $name)
            ->delete();
    }

    /** @return Collection<int, \stdClass&object{name:string,payload:mixed}> */
    public function pending(): Collection
    {
        /** @var Collection<int, \stdClass&object{name:string,payload:mixed}> $rows */
        $rows = DB::table('prc_settings')
            ->where('group', self::PENDING_RESOLVED_SETTINGS_GROUP)
            ->orderBy('id')
            ->get(['name', 'payload']);

        return $rows;
    }

    public function discardInvalid(string $name): void
    {
        DB::table('prc_settings')
            ->where('group', self::PENDING_RESOLVED_SETTINGS_GROUP)
            ->where('name', $name)
            ->delete();
    }
}

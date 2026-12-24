<?php

declare(strict_types=1);

namespace Database\Seeders;

use BrowseHub\Infrastructure\Eloquent\ProfileBinding;
use BrowseHub\Infrastructure\Eloquent\Workstation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Идемпотентный сидер профилей BrowseHub (`bh_profile_bindings`) без токенов и секретов.
 *
 * Никогда не создаёт фиктивные `token_hash` для воркстанций (регистрация выполняется через
 * `browsehub:workstation register`), никогда не делает `truncate` и не удаляет чужие записи.
 */
final class BrowseHubProfilesSeeder extends Seeder
{
    public const string PROFILE_NAMESPACE = 'eis';

    public const string DEFAULT_WORKSTATION_NAME = 'ws-local';

    /**
     * Базовый список профилей воркстанции (без route_ref/секретов).
     *
     * @var list<array{profile_name: string, namespace: string, auto_managed: bool, metadata: array<string, mixed>}>
     */
    public const array PROFILES = [
        [
            'profile_name' => 'direct-local',
            'namespace' => self::PROFILE_NAMESPACE,
            'auto_managed' => false,
            'metadata' => [
                'driver_kind' => 'chromium_cdp',
                'allow_direct' => true,
            ],
        ],
        ['profile_name' => 'eis-1', 'namespace' => self::PROFILE_NAMESPACE, 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'eis-2', 'namespace' => self::PROFILE_NAMESPACE, 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'eis-3', 'namespace' => self::PROFILE_NAMESPACE, 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'eis-4', 'namespace' => self::PROFILE_NAMESPACE, 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'eis-5', 'namespace' => self::PROFILE_NAMESPACE, 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'vds-sprintbox', 'namespace' => 'default', 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'vds-sprintbox-2', 'namespace' => 'default', 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'vds-sprintbox-3', 'namespace' => 'default', 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'vds-sprintbox-4', 'namespace' => 'default', 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'vds-sprintbox-5', 'namespace' => 'default', 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'vds-sprintbox-6', 'namespace' => 'default', 'auto_managed' => false, 'metadata' => []],
        ['profile_name' => 'vds-vintera', 'namespace' => self::PROFILE_NAMESPACE, 'auto_managed' => false, 'metadata' => []],
    ];

    public function run(?string $workstationName = null): void
    {
        $targetName = $workstationName ?? self::DEFAULT_WORKSTATION_NAME;

        /** @var Workstation|null $workstation */
        $workstation = Workstation::query()->where('name', $targetName)->first();
        if ($workstation === null) {
            return;
        }

        DB::transaction(function () use ($workstation): void {
            foreach (self::PROFILES as $profile) {
                ProfileBinding::query()->firstOrCreate(
                    [
                        'workstation_id' => $workstation->id,
                        'profile_name' => $profile['profile_name'],
                    ],
                    [
                        'id' => (string) Str::uuid7(),
                        'namespace' => $profile['namespace'],
                        'route_ref' => null,
                        'metadata' => $profile['metadata'],
                        'auto_managed' => $profile['auto_managed'],
                        'binding_revision' => 1,
                        'apply_status' => 'pending_sync',
                    ],
                );
            }
        });
    }
}

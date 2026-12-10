<?php

declare(strict_types=1);

namespace App\Models\Procurement\Network;

use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Привязка браузерного профиля рабочего узла к маршруту Proxyma (или явному direct-режиму).
 * Все мутации выполняются через {@see DesktopWorkstationSyncService}.
 *
 * @property string $id
 * @property string $workstation_id
 * @property string $platform_code
 * @property string $profile_name
 * @property string|null $route_id
 * @property array<string, mixed>|null $metadata
 * @property bool $auto_managed
 * @property int $binding_revision
 * @property string|null $desired_generation
 * @property string|null $applied_generation
 * @property string $apply_status
 * @property string|null $apply_error
 * @property Carbon|null $applied_at
 * @property Carbon|null $last_seen_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read DesktopWorkstation $workstation
 */
final class DesktopProfileBinding extends Model
{
    protected $table = 'prc_desktop_profile_bindings';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'auto_managed' => 'bool',
            'binding_revision' => 'int',
            'applied_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DesktopWorkstation, $this> */
    public function workstation(): BelongsTo
    {
        return $this->belongsTo(DesktopWorkstation::class, 'workstation_id');
    }

    public function driverKind(): string
    {
        return DesktopWorkstationSyncService::metadataDriverKind($this->metadata);
    }

    public function desiredRunning(): ?bool
    {
        $metadata = $this->metadata;
        if (! is_array($metadata) || ! array_key_exists('desired_running', $metadata)) {
            return null;
        }

        return is_bool($metadata['desired_running']) ? $metadata['desired_running'] : null;
    }

    public function allowDirect(): bool
    {
        $metadata = $this->metadata;

        return is_array($metadata) && ($metadata['allow_direct'] ?? false) === true;
    }
}

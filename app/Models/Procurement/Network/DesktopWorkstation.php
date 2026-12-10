<?php

declare(strict_types=1);

namespace App\Models\Procurement\Network;

use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Зарегистрированный браузерный узел (`desktop-worker`), синхронизирующий привязки профилей к Proxyma.
 * Все мутации выполняются через {@see DesktopWorkstationSyncService}.
 *
 * @property string $id
 * @property string $name
 * @property string|null $route_profile_key
 * @property string $token_hash
 * @property bool $enabled
 * @property Carbon|null $last_seen_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read int|null $bindings_count
 * @property-read Collection<int, DesktopProfileBinding> $bindings
 */
final class DesktopWorkstation extends Model
{
    protected $table = 'prc_desktop_workstations';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'bool',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return HasMany<DesktopProfileBinding, $this> */
    public function bindings(): HasMany
    {
        return $this->hasMany(DesktopProfileBinding::class, 'workstation_id');
    }
}

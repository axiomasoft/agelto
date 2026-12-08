<?php

declare(strict_types=1);

namespace App\Models\Procurement\Platform;

use App\Support\Json\RawJsonArrayCast;
use Database\Factories\Procurement\Platform\RegistryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Реестр внутри площадки (у ЕИС — fz44/fz223).
 *
 * @property int $id
 * @property int $platform_id
 * @property string $uuid
 * @property string $code
 * @property string $name
 * @property array<string, mixed>|null $settings
 */
#[UseFactory(RegistryFactory::class)]
#[Fillable([
    'uuid',
    'platform_id',
    'code',
    'name',
    'settings',
])]
#[Table(name: 'prc_registries')]
final class Registry extends Model
{
    /** @use HasFactory<RegistryFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'settings' => RawJsonArrayCast::class,
        ];
    }

    public function originalIsEquivalent($key): bool
    {
        if ($key === 'settings') {
            return ($this->attributes['settings'] ?? null) === ($this->original['settings'] ?? null);
        }

        return parent::originalIsEquivalent($key);
    }

    protected static function booted(): void
    {
        self::creating(function (self $registry): void {
            $registry->uuid ??= (string) Str::uuid7();
        });
    }

    /** @return BelongsTo<Platform, $this> */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(related: Platform::class);
    }
}

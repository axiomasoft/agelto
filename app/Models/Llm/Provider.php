<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Carbon\CarbonImmutable;
use Database\Factories\Llm\ProviderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Конфигурация LLM-провайдера. Ключи API в БД не хранятся — только имя секрета (env/secrets).
 *
 * @property int $id
 * @property string $code
 * @property string $driver
 * @property string $transport_kind
 * @property string|null $base_url
 * @property Collection<string, mixed> $connection_config
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read EloquentCollection<int, LlmAccount> $accounts
 */
#[UseFactory(ProviderFactory::class)]
#[Fillable([
    'code',
    'driver',
    'transport_kind',
    'base_url',
    'connection_config',
    'is_active',
])]
#[Table(name: 'llm_providers')]
final class Provider extends Model
{
    /** @use HasFactory<ProviderFactory> */
    use HasFactory;

    /** @return HasMany<LlmAccount, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(LlmAccount::class, 'provider_id');
    }

    protected function casts(): array
    {
        return [
            'connection_config' => AsCollection::class,
            'is_active' => 'boolean',
        ];
    }
}

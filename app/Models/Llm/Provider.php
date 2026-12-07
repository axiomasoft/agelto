<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Database\Factories\Llm\ProviderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Конфигурация LLM-провайдера. Ключи API в БД не хранятся — только имя секрета (env/secrets).
 *
 * @property string $code
 * @property string $driver
 * @property string $transport_kind
 * @property string|null $base_url
 * @property Collection<string, mixed> $connection_config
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

    protected function casts(): array
    {
        return [
            'connection_config' => AsCollection::class,
            'is_active' => 'boolean',
        ];
    }
}

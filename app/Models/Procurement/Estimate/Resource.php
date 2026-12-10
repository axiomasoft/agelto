<?php

declare(strict_types=1);

namespace App\Models\Procurement\Estimate;

use App\Enums\Procurement\Estimate\ResourceType;
use Database\Factories\Procurement\Estimate\ResourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ресурс позиции сметы (трудозатраты/машины/материалы/накладные/прочее).
 *
 * @property ResourceType $resource_type
 * @property string|null $code
 * @property string $name
 * @property string|null $unit
 * @property string|null $quantity
 * @property string|null $price_base
 * @property string|null $price_curr
 * @property string|null $index_code
 * @property string|null $index_value
 * @property bool $is_deductible
 * @property string|null $transport_cost
 * @property string|null $zsr_cost
 * @property string|null $unit_base
 * @property string|null $unit_multiplier
 */
#[UseFactory(ResourceFactory::class)]
#[Fillable([
    'item_id',
    'resource_type',
    'code',
    'name',
    'unit',
    'unit_base',
    'unit_multiplier',
    'quantity',
    'price_base',
    'price_curr',
    'index_code',
    'index_value',
    'is_deductible',
    'transport_cost',
    'zsr_cost',
])]
#[Table(name: 'prc_estimate_resources')]
final class Resource extends Model
{
    /** @use HasFactory<ResourceFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'resource_type' => ResourceType::class,
            'unit_multiplier' => 'decimal:6',
            'quantity' => 'decimal:6',
            'price_base' => 'decimal:2',
            'price_curr' => 'decimal:2',
            'index_value' => 'decimal:6',
            'is_deductible' => 'boolean',
            'transport_cost' => 'decimal:4',
            'zsr_cost' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(related: Item::class);
    }
}

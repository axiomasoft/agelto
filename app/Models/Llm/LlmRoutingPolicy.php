<?php

declare(strict_types=1);

namespace App\Models\Llm;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Политика маршрутизации LLM: связывает (document_type, purpose, complexity_tier, priority) с моделью и режимом вызова.
 *
 * @property int $id
 * @property string $document_type
 * @property string $purpose
 * @property string $complexity_tier
 * @property int $priority
 * @property int $model_id
 * @property string|null $preferred_execution_via
 * @property string|null $pinned_account_id
 * @property string $input_mode
 * @property string $service_tier
 * @property string|null $effort
 * @property int|null $max_output_tokens
 * @property int|null $max_cost_usd_micros
 * @property int|null $min_pages
 * @property int|null $max_pages
 * @property bool $requires_raw_pdf_vision
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read LlmModel $model
 * @property-read LlmAccount|null $pinnedAccount
 */
#[Fillable([
    'document_type',
    'purpose',
    'complexity_tier',
    'priority',
    'model_id',
    'preferred_execution_via',
    'pinned_account_id',
    'input_mode',
    'service_tier',
    'effort',
    'max_output_tokens',
    'max_cost_usd_micros',
    'min_pages',
    'max_pages',
    'requires_raw_pdf_vision',
    'is_active',
])]
#[Table(name: 'llm_routing_policies')]
final class LlmRoutingPolicy extends Model
{
    /** @return BelongsTo<LlmModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(LlmModel::class, 'model_id');
    }

    /** @return BelongsTo<LlmAccount, $this> */
    public function pinnedAccount(): BelongsTo
    {
        return $this->belongsTo(LlmAccount::class, 'pinned_account_id');
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'model_id' => 'integer',
            'max_output_tokens' => 'integer',
            'max_cost_usd_micros' => 'integer',
            'min_pages' => 'integer',
            'max_pages' => 'integer',
            'requires_raw_pdf_vision' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}

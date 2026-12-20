<?php

declare(strict_types=1);

namespace App\Models\Procurement\Ai;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Models\Procurement\Document\DocumentVersion;
use App\Support\Files\Sha256Cast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Immutable canonical recipe/run read model. Execution and spend are derived by AnalysisRunReadRepository.
 *
 * @property bool $is_primary
 * @property string $input_mode
 * @property string $run_role
 * @property-read array<string, mixed> $recipe_json
 * @property-read AnalysisRecipeRecord|null $recipe
 * @property string $id
 * @property int $document_version_id
 * @property int $representation_id
 * @property string $recipe_hash
 * @property string $representation_hash
 * @property int $generation
 * @property int $expected_analysis_generation
 * @property string $requested_reason
 * @property string $publication_status
 * @property string|null $screening_disposition
 * @property WorkState $execution_state
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int|null $prompt_tokens
 * @property int|null $completion_tokens
 * @property int|null $cached_tokens
 * @property int|null $total_tokens
 * @property int|null $cost_micros
 * @property string|null $cost_currency
 * @property int|null $reserved_micros
 * @property int $calls
 * @property int $unknown_calls
 */
#[Table(name: 'prc_analysis_runs', keyType: 'string', incrementing: false, timestamps: false)]
final class AnalysisRun extends Model
{
    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'recipe_hash' => Sha256Cast::class, 'representation_hash' => Sha256Cast::class,
            'generation' => 'integer', 'expected_analysis_generation' => 'integer',
            'execution_state' => WorkState::class, 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'prompt_tokens' => 'integer', 'completion_tokens' => 'integer', 'cached_tokens' => 'integer', 'total_tokens' => 'integer',
            'cost_micros' => 'integer', 'reserved_micros' => 'integer', 'calls' => 'integer', 'unknown_calls' => 'integer'];
    }

    /** @return BelongsTo<AnalysisRecipeRecord, AnalysisRun> */
    public function recipe(): BelongsTo
    {
        $instance = $this->newRelatedInstance(AnalysisRecipeRecord::class);

        return new /** @extends BelongsTo<AnalysisRecipeRecord, AnalysisRun> */ class($instance->newQuery(), $this, 'recipe_hash', 'recipe_hash', 'recipe') extends BelongsTo
        {
            public function addConstraints(): void
            {
                if (self::$constraints) {
                    $key = $this->getQualifiedOwnerKeyName();
                    $value = $this->getForeignKeyFrom($this->child);

                    $this->query->where($key, '=', self::toByteaHex($value));
                }
            }

            /** @param array<int, AnalysisRun> $models */
            public function addEagerConstraints(array $models): void
            {
                $key = $this->getQualifiedOwnerKeyName();
                $whereIn = $this->whereInMethod($this->related, $this->ownerKey);
                $keys = array_map(self::toByteaHex(...), $this->getEagerModelKeys($models));

                $this->whereInEager($whereIn, $key, $keys);
            }

            private static function toByteaHex(mixed $value): mixed
            {
                if (is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1) {
                    return '\\x'.$value;
                }

                return $value;
            }
        };
    }

    /** @return Attribute<array<string, mixed>, never> */
    protected function recipeJson(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): array => $this->resolveRecipeJsonFrom($value),
        );
    }

    /**
     * Reads canonical recipe JSON from eager-loaded `recipe()` dictionary relation first,
     * falling back to dictionary PK lookup or legacy `prc_analysis_runs.recipe_json` until M1.7.
     *
     * @return array<string, mixed>
     */
    public function resolvedRecipeJson(): array
    {
        return $this->resolveRecipeJsonFrom($this->attributes['recipe_json'] ?? null);
    }

    /** @return array<string, mixed> */
    private function resolveRecipeJsonFrom(mixed $legacyAttribute): array
    {
        if ($this->relationLoaded('recipe')) {
            $recipe = $this->getRelation('recipe');
            if ($recipe instanceof AnalysisRecipeRecord) {
                return $recipe->recipe_json;
            }
        } elseif (array_key_exists('recipe_hash', $this->attributes) && $this->attributes['recipe_hash'] !== null) {
            $loaded = $this->recipe()->first();
            $this->setRelation('recipe', $loaded);
            if ($loaded instanceof AnalysisRecipeRecord) {
                return $loaded->recipe_json;
            }
        }

        return self::decodeLegacyRecipeJson($legacyAttribute);
    }

    /** @return array<string, mixed> */
    private static function decodeLegacyRecipeJson(mixed $raw): array
    {
        $decoded = match (true) {
            is_array($raw) => $raw,
            is_string($raw) && $raw !== '' => json_decode($raw, true),
            default => null,
        };
        if (! is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $key => $item) {
            if (is_string($key)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /** @return BelongsTo<DocumentVersion, $this> */
    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class);
    }

    /** @return HasMany<Analysis, $this> */
    public function analyses(): HasMany
    {
        return $this->hasMany(Analysis::class);
    }

    protected static function booted(): void
    {
        self::saving(static function (): never {
            throw new \LogicException('Canonical analysis writes require the durable workflow owner.');
        });
        self::deleting(static function (): never {
            throw new \LogicException('Canonical analysis retention requires its provenance owner.');
        });
    }
}

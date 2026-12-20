<?php

declare(strict_types=1);

namespace App\Models\Procurement\Ai;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Support\Files\Sha256Cast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Immutable dictionary record for canonical analysis recipes keyed by SHA-256 recipe_hash.
 *
 * @property string $recipe_hash
 * @property array<string, mixed> $recipe_json
 * @property CarbonImmutable $created_at
 */
#[Table(name: 'prc_analysis_recipes', key: 'recipe_hash', keyType: 'string', incrementing: false, timestamps: false)]
final class AnalysisRecipeRecord extends Model
{
    protected function casts(): array
    {
        return [
            'recipe_hash' => Sha256Cast::class,
            'recipe_json' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @param Builder<self> $query */
    public function scopeForHash(Builder $query, ContentHash $hash): void
    {
        $query->where('recipe_hash', '\\x'.$hash->hex);
    }

    protected static function booted(): void
    {
        self::saving(static function (): never {
            throw new \LogicException('Analysis recipe dictionary writes require AnalysisRecipeRepository.');
        });
        self::deleting(static function (): never {
            throw new \LogicException('Analysis recipes are immutable and cannot be deleted.');
        });
    }
}

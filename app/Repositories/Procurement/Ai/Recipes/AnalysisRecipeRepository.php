<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Recipes;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

/** Immutable content-addressed dictionary of canonical analysis recipes (`prc_analysis_recipes`). */
final class AnalysisRecipeRepository
{
    public function ensureLocked(ContentHash $hash, string $json): void
    {
        CallerTransaction::require('Analysis recipe registration');

        $inserted = DB::affectingStatement(
            "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
             VALUES (decode(?, 'hex'), ?::jsonb, clock_timestamp())
             ON CONFLICT (recipe_hash) DO NOTHING",
            [$hash->hex, $json],
        );

        if ($inserted === 1) {
            return;
        }

        $matched = LedgerRow::one(
            "SELECT (recipe_json = ?::jsonb) AS same_json
             FROM prc_analysis_recipes
             WHERE recipe_hash = decode(?, 'hex')
             FOR KEY SHARE",
            [$json, $hash->hex],
        );

        if ($matched === null || ! $matched->bool('same_json')) {
            throw new \DomainException(sprintf(
                'Analysis recipe hash conflict for recipe_hash=%s.',
                $hash->hex,
            ));
        }
    }

    public function findJsonByHash(ContentHash $hash): ?string
    {
        return LedgerRow::one(
            "SELECT recipe_json::text AS recipe_json
             FROM prc_analysis_recipes
             WHERE recipe_hash = decode(?, 'hex')",
            [$hash->hex],
        )?->string('recipe_json');
    }
}

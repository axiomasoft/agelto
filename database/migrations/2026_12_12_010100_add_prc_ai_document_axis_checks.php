<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Снимок AiDocumentType и AnalysisStep. Области публичных llm_* остаются расширяемыми.
    private const TYPES = "'estimate', 'tech_spec', 'contract_draft', 'protocol', 'unknown'";

    private const TASKS = "'screening', 'extraction'";

    private const AXES = [
        'prc_ai_analyses' => ['document_type' => self::TYPES],
        'prc_ai_corrections' => ['document_type' => self::TYPES],
        'prc_ai_dataset_examples' => ['document_type' => self::TYPES, 'task' => self::TASKS],
        'prc_ai_eval_runs' => ['document_type' => self::TYPES.", 'any'", 'task' => self::TASKS],
        'prc_ai_fixtures' => ['document_type' => self::TYPES, 'owner_document_type' => self::TYPES],
    ];

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        foreach (self::AXES as $table => $columns) {
            $checks = [];
            foreach ($columns as $column => $values) {
                $checks[] = "ADD CONSTRAINT {$table}_{$column}_check CHECK ({$column} IN ({$values}))";
            }
            DB::statement("ALTER TABLE {$table} ".implode(', ', $checks));
        }
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        foreach (self::AXES as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_{$column}_check");
            }
        }
    }
};

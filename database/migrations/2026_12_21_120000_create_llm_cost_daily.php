<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Идемпотентная витрина дневных агрегатов стоимости и токенов LLM (`llm_cost_daily`).
 * Не изменяет и не партиционирует vendor-таблицу `llm_provider_calls` (M2.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE llm_cost_daily (
                day date NOT NULL,
                provider text NOT NULL CHECK (provider <> ''),
                model text NOT NULL CHECK (model <> ''),
                billing_mode text NOT NULL CHECK (billing_mode <> ''),
                calls_count bigint NOT NULL DEFAULT 0 CHECK (calls_count >= 0),
                input_tokens bigint NOT NULL DEFAULT 0 CHECK (input_tokens >= 0),
                output_tokens bigint NOT NULL DEFAULT 0 CHECK (output_tokens >= 0),
                cost_micros bigint NULL CHECK (cost_micros IS NULL OR cost_micros >= 0),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT llm_cost_daily_pkey PRIMARY KEY (day, provider, model, billing_mode),
                CONSTRAINT llm_cost_daily_subscription_cost_null_check
                    CHECK (billing_mode <> 'subscription_quota' OR cost_micros IS NULL)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS llm_cost_daily');
    }
};

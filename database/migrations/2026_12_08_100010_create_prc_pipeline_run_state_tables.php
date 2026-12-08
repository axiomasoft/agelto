<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Выносит состояние отдельных прогонов и рабочих элементов пайплайна из `prc_settings`
 * в специализированные таблицы с внешними ключами, индексами и сроком хранения (`expires_at`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prc_analysis_run_states', function (Blueprint $table): void {
            $table->id();
            $table->uuid('analysis_run_id');
            $table->text('namespace');
            $table->text('state_key')->default('');
            $table->boolean('locked')->default(false);
            $table->jsonb('payload');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('analysis_run_id')
                ->references('id')
                ->on('prc_analysis_runs')
                ->cascadeOnDelete();

            $table->unique(['analysis_run_id', 'namespace', 'state_key'], 'prc_analysis_run_states_unique');
            $table->index(['analysis_run_id', 'namespace'], 'prc_analysis_run_states_run_ns_idx');
        });

        DB::statement(
            'CREATE INDEX prc_analysis_run_states_expires_at_idx '
            .'ON prc_analysis_run_states (expires_at) WHERE expires_at IS NOT NULL',
        );

        Schema::create('prc_document_version_runtime_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_version_id')
                ->constrained('prc_document_versions')
                ->cascadeOnDelete();
            $table->text('namespace');
            $table->jsonb('payload');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['document_version_id', 'namespace'], 'prc_doc_ver_runtime_states_unique');
        });

        DB::statement(
            'CREATE INDEX prc_doc_ver_runtime_states_expires_at_idx '
            .'ON prc_document_version_runtime_states (expires_at) WHERE expires_at IS NOT NULL',
        );

        Schema::create('prc_work_runtime_states', function (Blueprint $table): void {
            $table->id();
            $table->uuid('work_id');
            $table->text('namespace');
            $table->text('state_key')->default('');
            $table->jsonb('payload');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('work_id')
                ->references('id')
                ->on('prc_process_work')
                ->cascadeOnDelete();

            $table->unique(['work_id', 'namespace', 'state_key'], 'prc_work_runtime_states_unique');
            $table->index(['work_id', 'namespace'], 'prc_work_runtime_states_work_ns_idx');
        });

        DB::statement(
            'CREATE INDEX prc_work_runtime_states_expires_at_idx '
            .'ON prc_work_runtime_states (expires_at) WHERE expires_at IS NOT NULL',
        );

        Schema::create('llm_provider_call_states', function (Blueprint $table): void {
            $table->uuid('physical_call_id')->primary();
            $table->bigInteger('document_version_id')->nullable();
            $table->jsonb('gemini_interaction')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->foreign('physical_call_id')
                ->references('physical_call_id')
                ->on('llm_provider_calls')
                ->cascadeOnDelete();
        });

        DB::statement(
            'CREATE INDEX llm_provider_call_states_doc_ver_idx '
            .'ON llm_provider_call_states (document_version_id) WHERE document_version_id IS NOT NULL',
        );
        DB::statement(
            'CREATE INDEX llm_provider_call_states_expires_at_idx '
            .'ON llm_provider_call_states (expires_at) WHERE expires_at IS NOT NULL',
        );

        $this->migrateLegacySettings();
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_provider_call_states');
        Schema::dropIfExists('prc_work_runtime_states');
        Schema::dropIfExists('prc_document_version_runtime_states');
        Schema::dropIfExists('prc_analysis_run_states');
    }

    private function migrateLegacySettings(): void
    {
        $runSingleKeyGroups = [
            'llm_run_extraction_context' => 'extraction_context',
            'llm_run_column_mapper_context' => 'column_mapper_context',
            'hybrid_excel_result' => 'hybrid_excel_result',
            'hybrid_excel_escalation' => 'hybrid_excel_escalation',
            'llm_run_repair_state' => 'repair_state',
            'native_estimate_stage' => 'native_stage',
            'cli_live_authorization' => 'cli_live_authorization',
        ];

        foreach ($runSingleKeyGroups as $legacyGroup => $namespace) {
            DB::statement(
                "INSERT INTO prc_analysis_run_states (analysis_run_id, namespace, state_key, locked, payload, expires_at, created_at, updated_at)
                 SELECT r.id, ?, '', s.locked, s.payload::jsonb, COALESCE(s.updated_at, clock_timestamp()) + interval '30 days',
                        COALESCE(s.created_at, clock_timestamp()), COALESCE(s.updated_at, clock_timestamp())
                 FROM prc_settings s
                 JOIN prc_analysis_runs r ON r.id::text = s.name
                 WHERE s.\"group\" = ?
                 ON CONFLICT (analysis_run_id, namespace, state_key) DO NOTHING",
                [$namespace, $legacyGroup],
            );
        }

        // attached_slice_results:<run_id>
        DB::statement(
            "INSERT INTO prc_analysis_run_states (analysis_run_id, namespace, state_key, locked, payload, expires_at, created_at, updated_at)
             SELECT r.id, 'attached_slice_result', s.name, s.locked, s.payload::jsonb,
                    COALESCE(s.updated_at, clock_timestamp()) + interval '30 days',
                    COALESCE(s.created_at, clock_timestamp()), COALESCE(s.updated_at, clock_timestamp())
             FROM prc_settings s
             JOIN prc_analysis_runs r ON r.id::text = substring(s.\"group\" from 24)
             WHERE s.\"group\" LIKE 'attached_slice_results:%'
             ON CONFLICT (analysis_run_id, namespace, state_key) DO NOTHING",
        );

        // llm_doc_routing_inputs / llm_doc_repair_state
        foreach ([
            'llm_doc_routing_inputs' => 'routing_inputs',
            'llm_doc_repair_state' => 'repair_state',
        ] as $legacyGroup => $namespace) {
            DB::statement(
                "INSERT INTO prc_document_version_runtime_states (document_version_id, namespace, payload, expires_at, created_at, updated_at)
                 SELECT v.id, ?, s.payload::jsonb, COALESCE(s.updated_at, clock_timestamp()) + interval '30 days',
                        COALESCE(s.created_at, clock_timestamp()), COALESCE(s.updated_at, clock_timestamp())
                 FROM prc_settings s
                 JOIN prc_document_versions v ON v.id::text = s.name
                 WHERE s.\"group\" = ?
                 ON CONFLICT (document_version_id, namespace) DO NOTHING",
                [$namespace, $legacyGroup],
            );
        }

        // llm_call_document_scope
        DB::statement(
            "INSERT INTO llm_provider_call_states (physical_call_id, document_version_id, expires_at, created_at, updated_at)
             SELECT c.physical_call_id, (s.payload::jsonb->>'document_version_id')::bigint,
                    COALESCE(s.updated_at, clock_timestamp()) + interval '30 days',
                    COALESCE(s.created_at, clock_timestamp()), COALESCE(s.updated_at, clock_timestamp())
             FROM prc_settings s
             JOIN llm_provider_calls c ON c.physical_call_id::text = s.name
             WHERE s.\"group\" = 'llm_call_document_scope'
             ON CONFLICT (physical_call_id) DO NOTHING",
        );

        // llm_call_gemini_interaction
        DB::statement(
            "INSERT INTO llm_provider_call_states (physical_call_id, gemini_interaction, expires_at, created_at, updated_at)
             SELECT c.physical_call_id, s.payload::jsonb,
                    COALESCE(s.updated_at, clock_timestamp()) + interval '30 days',
                    COALESCE(s.created_at, clock_timestamp()), COALESCE(s.updated_at, clock_timestamp())
             FROM prc_settings s
             JOIN llm_provider_calls c ON c.physical_call_id::text = s.name
             WHERE s.\"group\" = 'llm_call_gemini_interaction'
             ON CONFLICT (physical_call_id) DO UPDATE SET gemini_interaction = EXCLUDED.gemini_interaction",
        );

        DB::table('prc_settings')
            ->whereIn('group', [
                'llm_doc_routing_inputs',
                'llm_run_extraction_context',
                'llm_run_column_mapper_context',
                'llm_run_gemini_interaction',
                'llm_call_gemini_interaction',
                'llm_gemini_file_poll',
                'llm_work_failover',
                'hybrid_excel_result',
                'hybrid_excel_escalation',
                'llm_run_repair_state',
                'llm_doc_repair_state',
                'native_estimate_stage',
                'cli_live_authorization',
                'llm_call_document_scope',
            ])
            ->orWhere('group', 'like', 'attached_slice_results:%')
            ->delete();
    }
};

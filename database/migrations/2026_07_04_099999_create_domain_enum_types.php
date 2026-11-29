<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // These labels belong to the initial schema. Keep them stable across changes to PHP enums.
    private const array TYPES = [
        'llm_async_status' => ['uploading', 'submitting', 'queued', 'ingesting', 'running', 'validating', 'repairing', 'completed', 'failed', 'validation_failed', 'cancelled', 'unknown_outcome'],
        'llm_billing_mode' => ['subscription_quota', 'metered_api'],
        'llm_budget_reservations_state' => ['reserved', 'settled'],
        'llm_context_caches_creation_state' => ['creating', 'active', 'expired'],
        'llm_file_assets_state' => ['creating', 'PROCESSING', 'ACTIVE', 'FAILED', 'expired'],
        'llm_financial_actions_action' => ['policy_change', 'conservative_settlement', 'abandon_unknown', 'receipt_reconciliation'],
        'llm_provider_calls_outcome' => ['not_sent', 'success', 'known_nonbillable_cache_miss', 'known_retryable_nonbillable', 'billed_error', 'unknown'],
        'llm_provider_calls_receipt_state' => ['pending', 'verified', 'not_sent', 'unknown'],
        'llm_provider_calls_usage_status' => ['known', 'unknown'],
        'llm_provider_requests_purpose' => ['generate', 'cache_create', 'cache_refresh', 'cache_storage', 'file_upload', 'lookup'],
        'llm_provider_requests_state' => ['prepared', 'sending', 'completed', 'failed_known', 'unknown', 'abandoned_unknown'],
        'llm_remote_kind' => ['cli', 'api'],
        'llm_remote_provider' => ['agy', 'grok', 'codex', 'claude', 'gemini', 'openai', 'openai_compatible'],
        'llm_target_availability' => ['ready', 'cooldown', 'auth_expired', 'disabled', 'busy'],
        'prc_acquisition_kind' => ['fresh', 'archive', 'delta'],
        'prc_adapter_health_state' => ['healthy', 'suspect', 'held', 'validating'],
        'prc_admission_group_state' => ['admitted', 'running', 'released'],
        'prc_ai_analysis_step' => ['screening', 'extraction'],
        'prc_ai_document_scope' => ['estimate', 'tech_spec', 'contract_draft', 'protocol', 'unknown', 'any'],
        'prc_ai_document_type' => ['estimate', 'tech_spec', 'contract_draft', 'protocol', 'unknown'],
        'prc_ai_result_status' => ['succeeded', 'skipped'],
        'prc_analysis_runs_input_mode' => ['windowed_structured', 'attached_document_dialogue'],
        'prc_storage_reservations_phase' => ['download', 'prepare'],
        'prc_analysis_runs_publication_status' => ['unpublished', 'published'],
        'prc_analysis_runs_run_role' => ['default', 'candidate'],
        'prc_analysis_runs_screening_disposition' => ['extract', 'retain', 'review', 'ignore'],
        'prc_storage_reservations_status' => ['reserved', 'writing', 'staged', 'cleaning', 'cleaned', 'transferred'],
        'prc_circuit_state' => ['unknown', 'closed', 'open', 'half_open'],
        'prc_control_scopes_desired_mode' => ['enabled', 'paused'],
        'prc_control_scopes_scope_kind' => ['system', 'acquisition', 'documents', 'platform', 'provider', 'cohort', 'stage'],
        'prc_detail_completeness' => ['complete', 'complete_empty', 'partial', 'unavailable', 'not_applicable'],
        'prc_handler_hold_state' => ['healthy', 'held'],
        'prc_network_demands_purpose' => ['ordinary', 'probe', 'diagnostic'],
        'prc_network_demands_state' => ['queued', 'granted', 'cancelled', 'expired'],
        'prc_network_demands_traffic_class' => ['fresh_listing', 'status_refresh', 'detail', 'archive_listing', 'download', 'reference_sync', 'diagnostic', 'provider'],
        'prc_network_permits_state' => ['reserved', 'sent', 'released', 'expired'],
        'prc_network_routes_kind' => ['direct', 'proxy'],
        'prc_operation_intents_state' => ['pending', 'active', 'terminal'],
        'prc_outbound_operations_kind' => ['legacy_bridge', 'diagnostic', 'probe'],
        'prc_outbound_operations_state' => ['open', 'closed', 'expired'],
        'prc_parsing_rule_events_actor_type' => ['user', 'system', 'cli', 'seeder', 'auto_heal'],
        'prc_parsing_rule_events_event_type' => ['created', 'validated', 'validation_failed', 'activated', 'rolled_back', 'archived', 'drift_detected', 'candidate_proposed', 'candidate_verified'],
        'prc_parsing_rule_sets_auto_heal_mode' => ['disabled', 'propose', 'auto_promote_fallback'],
        'prc_parsing_rule_sets_stage' => ['listing', 'detail', 'status_refresh'],
        'prc_parsing_rule_versions_source' => ['seed', 'manual', 'import', 'auto_heal', 'rollback'],
        'prc_parsing_rule_versions_status' => ['draft', 'validated', 'active', 'superseded', 'rejected'],
        'prc_process_attempts_terminal_kind' => ['succeeded', 'partial', 'deferred', 'blocked', 'failed_item', 'interrupted', 'cancelled', 'superseded', 'lost_ownership'],
        'prc_process_daemon_heartbeats_daemon' => ['relay', 'reconcile', 'feed', 'project'],
        'prc_process_incidents_state' => ['open', 'acknowledged', 'resolved'],
        'prc_process_outbox_kind' => ['work_wake', 'feeder_wake', 'projection'],
        'prc_process_projection_states_mode' => ['active', 'maintenance'],
        'prc_process_run_work_accounting_role' => ['required', 'observes'],
        'prc_process_run_work_relation' => ['created', 'discovered', 'observes'],
        'prc_process_runs_discovery_outcome' => ['collecting', 'complete', 'incomplete'],
        'prc_process_runs_kind' => ['profile', 'schedule', 'manual', 'recovery', 'eval'],
        'prc_process_stage' => ['listing', 'detail', 'status_refresh', 'download', 'prepare', 'screening', 'extraction', 'publication'],
        'prc_process_transitions_actor_kind' => ['system', 'operator', 'worker', 'reconciler'],
        'prc_process_transitions_entity_kind' => ['work', 'run', 'control', 'incident'],
        'prc_process_work_state' => ['ready', 'admitted', 'running', 'deferred', 'blocked', 'succeeded', 'failed_item', 'cancelled', 'superseded'],
        'prc_proxyma_binding_slot' => ['listing', 'detail', 'status_refresh', 'download', 'reference', 'llm'],
        'prc_proxyma_cutover_phase' => ['prepared', 'draining', 'verified', 'switched', 'accepted'],
        'prc_proxyma_mapped_permit_state' => ['cancelled_before_send', 'expired_before_send', 'completed', 'unknown_after_authorization'],
        'prc_proxyma_network_authority' => ['legacy', 'proxyma'],
        'prc_proxyma_owner_type' => ['process_attempt', 'outbound_operation'],
        'prc_reservation_state' => ['admitted', 'running'],
        'prc_target_health_availability' => ['unknown', 'available', 'suspect', 'unavailable'],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $type => $labels) {
            $values = implode(', ', array_map(static fn (string $label): string => "'{$label}'", $labels));
            DB::statement("CREATE TYPE {$type} AS ENUM ({$values})");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TYPES) as $type) {
            DB::statement("DROP TYPE {$type}");
        }
    }
};

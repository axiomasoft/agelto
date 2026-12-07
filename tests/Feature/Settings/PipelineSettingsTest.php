<?php

declare(strict_types=1);

use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Policy\ProcessLaneSettingsSynchronizer;
use App\Services\Procurement\Process\Policy\ProcessSettingsReset;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\DocumentAcquisitionSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\LlmRoutingSettings;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

test('all 6 Spatie Settings classes load exact defaults from prc_settings after migrate:fresh', function (): void {
    $concurrency = app(PipelineConcurrencySettings::class);
    expect($concurrency->auto_download_enabled)->toBeTrue()
        ->and($concurrency->auto_analysis_enabled)->toBeTrue()
        ->and($concurrency->download_max_parallel)->toBe(4)
        ->and($concurrency->prepare_max_parallel)->toBe(3)
        ->and($concurrency->analysis_max_parallel_documents)->toBe(10)
        ->and($concurrency->publication_max_parallel)->toBe(2)
        ->and($concurrency->max_concurrent_windows_per_document)->toBe(2)
        ->and($concurrency->max_concurrent_candidates_per_document)->toBe(5)
        ->and($concurrency->feeder_batch_limit)->toBe(25);

    $routing = app(LlmRoutingSettings::class);
    expect($routing->triage_model_key)->toBe('gpt-6-luna')
        ->and($routing->triage_effort)->toBe('none')
        ->and($routing->prefer_subscription_quota_over_api)->toBeTrue()
        ->and($routing->allow_paid_api_fallback)->toBeTrue()
        ->and($routing->max_failover_hops)->toBe(3)
        ->and($routing->min_quota_5h_headroom)->toBe(0.06)
        ->and($routing->min_quota_7d_headroom)->toBe(0.04)
        ->and($routing->account_cooldown_default_seconds)->toBe(180)
        ->and($routing->agenthub_enabled)->toBeTrue()
        ->and($routing->agenthub_webhooks_enabled)->toBeTrue()
        ->and($routing->agenthub_poll_interval_seconds)->toBe(45)
        ->and($routing->agenthub_max_wait_seconds)->toBe(900)
        ->and($routing->agenthub_recovery_max_hours)->toBe(24)
        ->and($routing->openai_use_responses_api)->toBeTrue()
        ->and($routing->enable_openai_prompt_caching)->toBeTrue()
        ->and($routing->openai_prompt_cache_ttl)->toBe('30m')
        ->and($routing->openai_background_mode_tier)->toBe('standard')
        ->and($routing->openai_pdf_vision_detail)->toBe('high')
        ->and($routing->openai_max_prompt_tokens)->toBe(240000)
        ->and($routing->gemini_pdf_media_resolution)->toBe('MEDIA_RESOLUTION_HIGH')
        ->and($routing->gemini_whole_pdf_min_pages)->toBe(75)
        ->and($routing->enable_gemini_legacy_explicit_cache)->toBeFalse();

    $parsing = app(EstimateParsingSettings::class);
    expect($parsing->screening_preview_head_pages)->toBe(4)
        ->and($parsing->screening_preview_tail_pages)->toBe(2)
        ->and($parsing->screening_excel_preview_head_rows)->toBe(30)
        ->and($parsing->screening_excel_preview_tail_rows)->toBe(25)
        ->and($parsing->screening_confidence_low)->toBe(0.40)
        ->and($parsing->screening_confidence_high)->toBe(0.75)
        ->and($parsing->deterministic_native_enabled)->toBeTrue()
        ->and($parsing->hybrid_excel_mapper_enabled)->toBeTrue()
        ->and($parsing->enable_content_hash_reuse)->toBeTrue()
        ->and($parsing->enable_sibling_format_dedup)->toBeTrue()
        ->and($parsing->api_window_pages)->toBe(10)
        ->and($parsing->api_window_overlap_pages)->toBe(1)
        ->and($parsing->attached_dialogue_max_pages)->toBe(120)
        ->and($parsing->max_estimates_per_document)->toBe(20)
        ->and($parsing->pdf_vision_ocr_ratio_threshold)->toBe(0.50)
        ->and($parsing->default_vat_rate)->toBe(0.22)
        ->and($parsing->allowed_vat_rates)->toEqual([0.22, 0.20, 0.10, 0.07, 0.05, 0.0])
        ->and($parsing->usn_compensation_nr_share)->toBe('0.1712')
        ->and($parsing->usn_compensation_sp_share)->toBe('0.15')
        ->and($parsing->usn_input_vat_rate)->toBe('0.22')
        ->and($parsing->nr_sp_rate_rounding_mode)->toBe('auto')
        ->and($parsing->line_rounding_tolerance_rub)->toBe('0.02')
        ->and($parsing->line_rounding_tolerance_pct)->toBe(0.001)
        ->and($parsing->section_tolerance_pct)->toBe(0.0005)
        ->and($parsing->legacy_whole_ruble_mode)->toBeFalse()
        ->and($parsing->max_reasks_per_document)->toBe(2)
        ->and($parsing->reask_budget_cap_ratio)->toBe(0.35);

    $acquisition = app(DocumentAcquisitionSettings::class);
    expect($acquisition->eis_download_transport_mode)->toBe('http_then_browser_fallback')
        ->and($acquisition->eis_download_route_profile)->toBe('eis-download')
        ->and($acquisition->eis_http_failures_before_browser_fallback)->toBe(3)
        ->and($acquisition->eis_anubis_immediate_browser_fallback)->toBeTrue()
        ->and($acquisition->desktop_download_lease_seconds)->toBe(180)
        ->and($acquisition->download_max_mb)->toBe(256)
        ->and($acquisition->archive_max_depth)->toBe(3)
        ->and($acquisition->archive_max_files)->toBe(200)
        ->and($acquisition->archive_max_total_mb)->toBe(500)
        ->and($acquisition->archive_max_entry_mb)->toBe(100)
        ->and($acquisition->archive_max_ratio)->toBe(100)
        ->and($acquisition->archive_max_path_length)->toBe(240)
        ->and($acquisition->prepare_max_ocr_pages)->toBe(300)
        ->and($acquisition->prepare_ocr_languages)->toBe('rus+eng')
        ->and($acquisition->prepare_artifact_max_bytes)->toBe(8388608)
        ->and($acquisition->prepare_quality_threshold)->toBe(0.10)
        ->and($acquisition->skip_extensions)->toBe(['sig', 'p7s', 'dwg', 'dxf', 'exe', 'dll', 'lnk'])
        ->and($acquisition->skip_filename_patterns)->toBe(['desktop.ini', 'Thumbs.db', '.DS_Store', '__MACOSX/*']);

    $budget = app(BudgetAndLimitsSettings::class);
    expect($budget->global_daily_spend_cap_usd)->toBe('50.00')
        ->and($budget->max_cost_per_document_usd)->toBe('2.50')
        ->and($budget->unknown_exposure_cap_usd)->toBe('5.00')
        ->and($budget->low_balance_warn_usd)->toBe('20.00')
        ->and($budget->low_balance_critical_usd)->toBe('5.00')
        ->and($budget->gemini_prepay_auto_pause_on_402)->toBeTrue()
        ->and($budget->openai_data_residency_multiplier)->toBe('1.0')
        ->and($budget->usd_to_rub_rate)->toBe(90.0)
        ->and($budget->billing_reconcile_drift_warn_pct)->toBe(5.0)
        ->and($budget->receipt_retention_days)->toBe(90);

    $alerting = app(AlertingAndDiagnosticsSettings::class);
    expect($alerting->telegram_alerts_enabled)->toBeTrue()
        ->and($alerting->alert_antispam_minutes)->toBe(60)
        ->and($alerting->analysis_stuck_minutes)->toBe(30)
        ->and($alerting->checkpoint_stuck_minutes)->toBe(60)
        ->and($alerting->document_stuck_minutes)->toBe(60)
        ->and($alerting->backlog_threshold)->toBe(200)
        ->and($alerting->failure_rate_window_hours)->toBe(1)
        ->and($alerting->failure_rate_threshold_percent)->toBe(50.0)
        ->and($alerting->no_completions_minutes)->toBe(120)
        ->and($alerting->model_eol_warn_days)->toBe(30)
        ->and($alerting->ca_cert_expiry_warn_days)->toBe(60)
        ->and($alerting->ca_cert_expiry_critical_days)->toBe(14)
        ->and($alerting->quota_exhaustion_warn_percent)->toBe(85)
        ->and($alerting->unknown_spike_threshold)->toBe(20)
        ->and($alerting->unprocessable_spike_threshold)->toBe(5)
        ->and($alerting->estimate_mismatch_threshold)->toBe(5);
});

test('editing PipelineConcurrencySettings triggers SettingsSaved and updates prc_process_lanes in a transaction', function (): void {
    app(ProcessAuthoritySync::class)->ensureBaseline();

    $before = DB::table('prc_process_lanes')
        ->whereIn('lane_key', ['download', 'prepare', 'analysis', 'analysis.screening', 'analysis.extraction', 'publication', 'acquisition'])
        ->get()
        ->keyBy('lane_key');

    $settings = app(PipelineConcurrencySettings::class);
    $settings->download_max_parallel = 6;
    $settings->prepare_max_parallel = 5;
    $settings->analysis_max_parallel_documents = 14;
    $settings->publication_max_parallel = 3;
    $settings->save();

    $after = DB::table('prc_process_lanes')
        ->whereIn('lane_key', ['download', 'prepare', 'analysis', 'analysis.screening', 'analysis.extraction', 'publication', 'acquisition'])
        ->get()
        ->keyBy('lane_key');

    expect([$after['download']->max_running, $after['download']->max_outstanding, $after['download']->low_watermark, $after['download']->refill_max])
        ->toBe([6, 12, 6, 6])
        ->and($after['download']->policy_version)->toBe($before['download']->policy_version + 1)
        ->and([$after['prepare']->max_running, $after['prepare']->max_outstanding, $after['prepare']->low_watermark, $after['prepare']->refill_max])
        ->toBe([5, 10, 5, 5])
        ->and($after['prepare']->policy_version)->toBe($before['prepare']->policy_version + 1)
        ->and([$after['analysis']->max_running, $after['analysis']->max_outstanding, $after['analysis']->low_watermark, $after['analysis']->refill_max])
        ->toBe([14, 28, 14, 14])
        ->and([$after['analysis.screening']->max_running, $after['analysis.screening']->max_outstanding])
        ->toBe([14, 28])
        ->and([$after['analysis.extraction']->max_running, $after['analysis.extraction']->max_outstanding])
        ->toBe([14, 28])
        ->and([$after['publication']->max_running, $after['publication']->max_outstanding, $after['publication']->low_watermark, $after['publication']->refill_max])
        ->toBe([3, 6, 3, 3])
        ->and($after['acquisition']->max_running)->toBe($before['acquisition']->max_running)
        ->and($after['acquisition']->policy_version)->toBe($before['acquisition']->policy_version);

    ProcessSettingsReset::forgetAll();
    expect(app(PipelineConcurrencySettings::class)->analysis_max_parallel_documents)->toBe(14);

    // Verify Queue::looping callback registered in AppServiceProvider forgets cached container instances.
    $beforeLooping = app(PipelineConcurrencySettings::class);
    Event::dispatch(new Looping('redis', 'default'));
    $afterLooping = app(PipelineConcurrencySettings::class);
    expect($afterLooping)->not->toBe($beforeLooping)
        ->and($afterLooping->analysis_max_parallel_documents)->toBe(14);
});

test('validateAgainstHorizon rejects max_running >= maxProcesses', function (): void {
    $synchronizer = app(ProcessLaneSettingsSynchronizer::class);
    $settings = app(PipelineConcurrencySettings::class);

    $synchronizer->validateAgainstHorizon($settings);

    $downloadMax = (int) config('horizon.defaults.supervisor-process-download.maxProcesses');
    $settings->download_max_parallel = $downloadMax;

    expect(fn () => $synchronizer->validateAgainstHorizon($settings))
        ->toThrow(ValidationException::class);

    $settings->download_max_parallel = 4;
    $aiMax = (int) config('horizon.defaults.supervisor-process-ai.maxProcesses');
    $settings->analysis_max_parallel_documents = $aiMax;

    expect(fn () => $synchronizer->validateAgainstHorizon($settings))
        ->toThrow(ValidationException::class);
});

test('all 6 Settings rules() validate defaults and reject invalid values', function (): void {
    DB::table('llm_models')->insert([
        'model_key' => 'gpt-6-luna',
        'vendor' => 'openai',
        'display_name' => 'GPT-6 Luna',
        'complexity_tier' => 'low',
        'context_window_tokens' => 400000,
        'max_output_tokens' => 32768,
        'pricing' => json_encode(['input' => '0.25', 'output' => '2.00'], JSON_THROW_ON_ERROR),
    ]);

    $classes = [
        PipelineConcurrencySettings::class,
        LlmRoutingSettings::class,
        EstimateParsingSettings::class,
        DocumentAcquisitionSettings::class,
        BudgetAndLimitsSettings::class,
        AlertingAndDiagnosticsSettings::class,
    ];

    foreach ($classes as $class) {
        $instance = app($class);
        $validator = Validator::make($instance->toArray(), $class::rules());
        expect($validator->fails())->toBeFalse($class.': '.json_encode($validator->errors()->all()));
    }

    $badConcurrency = app(PipelineConcurrencySettings::class)->toArray();
    $badConcurrency['download_max_parallel'] = 0;
    expect(Validator::make($badConcurrency, PipelineConcurrencySettings::rules())->fails())->toBeTrue();

    $badRouting = app(LlmRoutingSettings::class)->toArray();
    $badRouting['triage_model_key'] = 'non-existent-model';
    $badRouting['triage_effort'] = 'xhigh';
    expect(Validator::make($badRouting, LlmRoutingSettings::rules())->fails())->toBeTrue();

    $badParsing = app(EstimateParsingSettings::class)->toArray();
    $badParsing['screening_confidence_high'] = 0.20;
    $badParsing['usn_input_vat_rate'] = '22%';
    expect(Validator::make($badParsing, EstimateParsingSettings::rules())->fails())->toBeTrue();

    $badAcquisition = app(DocumentAcquisitionSettings::class)->toArray();
    $badAcquisition['eis_download_transport_mode'] = 'ftp';
    expect(Validator::make($badAcquisition, DocumentAcquisitionSettings::rules())->fails())->toBeTrue();

    $badBudget = app(BudgetAndLimitsSettings::class)->toArray();
    $badBudget['openai_data_residency_multiplier'] = '1.5';
    $badBudget['global_daily_spend_cap_usd'] = '-10.00';
    expect(Validator::make($badBudget, BudgetAndLimitsSettings::rules())->fails())->toBeTrue();

    $badAlerting = app(AlertingAndDiagnosticsSettings::class)->toArray();
    $badAlerting['ca_cert_expiry_critical_days'] = 90;
    expect(Validator::make($badAlerting, AlertingAndDiagnosticsSettings::rules())->fails())->toBeTrue();
});

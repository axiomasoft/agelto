<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Process\Authority\InvariantRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\AutomaticDownloadPolicy;
use App\Services\Procurement\Process\Diagnostics\InvariantScan;
use App\Services\Procurement\Process\Diagnostics\RedisMemoryInspector;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Process\Policy\ProcessLaneSettingsSynchronizer;
use App\Services\Procurement\Process\Policy\ProcessSettingsReset;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\DocumentAcquisitionSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\LlmRoutingSettings;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Support\SettingsCacheFactory;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

test('all 6 Spatie Settings classes load exact defaults from prc_settings after migrate:fresh', function (): void {
    $concurrency = app(PipelineConcurrencySettings::class);
    expect(DB::table('prc_settings')->where('group', PipelineConcurrencySettings::group())
        ->where('name', 'auto_download_enabled')->exists())->toBeFalse()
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
        ->and($routing->agenthub_max_wait_seconds)->toBe(1260)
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
        ->and($parsing->pdf_vision_ocr_ratio_threshold)->toBe(0.50)
        ->and($parsing->default_vat_rate)->toBe(0.22)
        ->and($parsing->allowed_vat_rates)->toBe([0.22, 0.20, 0.10, 0.07, 0.05, 0.0])
        ->and($parsing->usn_compensation_nr_share)->toBe('0.1712')
        ->and($parsing->usn_compensation_sp_share)->toBe('0.15')
        ->and($parsing->usn_input_vat_rate)->toBe('0.22')
        ->and($parsing->nr_sp_rate_rounding_mode)->toBe('auto')
        ->and($parsing->line_rounding_tolerance_rub)->toBe('0.02')
        ->and($parsing->line_rounding_tolerance_pct)->toBe(0.001)
        ->and($parsing->section_tolerance_pct)->toBe(0.0005)
        ->and($parsing->legacy_whole_ruble_mode)->toBeFalse()
        ->and($parsing->max_reasks_per_document)->toBe(1)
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
        ->and($alerting->ca_cert_expiry_warn_days)->toBe(60)
        ->and($alerting->ca_cert_expiry_critical_days)->toBe(14)
        ->and($alerting->quota_exhaustion_warn_percent)->toBe(85);
});

test('legacy settings rows survive saving the supported fields and stay out of exports', function (): void {
    $parsing = app(EstimateParsingSettings::class);
    $parsing->api_window_pages = 3;
    $parsing->save();
    $alerting = app(AlertingAndDiagnosticsSettings::class);
    $alerting->save();

    foreach ([$parsing, $alerting] as $settings) {
        $stored = DB::table('prc_settings')->where('group', $settings::group())->pluck('payload', 'name')->all();
        $legacy = array_diff_key($stored, $settings->toArray());
        $expected = $settings instanceof EstimateParsingSettings
            ? ['api_window_overlap_pages' => 1, 'attached_dialogue_max_pages' => 120, 'max_estimates_per_document' => 20]
            : ['analysis_stuck_minutes' => 30, 'checkpoint_stuck_minutes' => 60, 'document_stuck_minutes' => 60,
                'backlog_threshold' => 200, 'failure_rate_window_hours' => 1, 'failure_rate_threshold_percent' => 50,
                'no_completions_minutes' => 120, 'model_eol_warn_days' => 30, 'unknown_spike_threshold' => 20,
                'unprocessable_spike_threshold' => 5, 'estimate_mismatch_threshold' => 5];
        expect($legacy)->toEqual($expected)
            ->and(array_intersect_key($settings::rules(), $legacy))->toBe([]);
    }
});

test('estimate window accepts only 3 to 8 pages on save', function (int $pages): void {
    $settings = app(EstimateParsingSettings::class);
    $settings->api_window_pages = $pages;
    if ($pages < 3 || $pages > 8) {
        expect(fn () => $settings->save())->toThrow(ValidationException::class);

        return;
    }
    $settings->save();
    expect((new EstimateParsingSettings)->api_window_pages)->toBe($pages);
})->with([2, 3, 8, 9, 10, 30]);

test('initial transfers obey both the lane and the cap while source demand adds the buffer', function (int $parallel, int $cap): void {
    app(ProcessAuthoritySync::class)->ensureBaseline();
    config()->set('documents.backpressure.initial_source_buffer', 3);
    app(PipelineConcurrencySettings::class)->fill([
        'download_max_parallel' => $parallel, 'feeder_batch_limit' => 11, 'analysis_max_parallel_documents' => 13,
    ])->save();

    $limit = app(AutomaticDownloadPolicy::class)->initialDemandLimit();
    expect($limit)->toBe($cap + 3)
        ->and(app(DocumentBackpressure::class)->snapshot($limit, shadow: true, report: true)->batchLimit)->toBe($cap);
})->with([[2, 2], [7, 4]]);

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

    // The historical migration seeds 10 pages, which is read as 8 and must be corrected before saving.
    app(EstimateParsingSettings::class)->api_window_pages = 8;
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

test('ensureBaseline reads saved PipelineConcurrencySettings on first boot and preserves operator limits and policy_version on re-run', function (): void {
    // (a) Saving concurrency settings BEFORE ensureBaseline() yields saved limits on first boot.
    $settings = app(PipelineConcurrencySettings::class);
    $settings->download_max_parallel = 7;
    $settings->prepare_max_parallel = 5;
    $settings->analysis_max_parallel_documents = 12;
    $settings->publication_max_parallel = 4;
    $settings->save();

    app(ProcessAuthoritySync::class)->ensureBaseline();

    $initial = DB::table('prc_process_lanes')
        ->whereIn('lane_key', ['download', 'prepare', 'analysis', 'analysis.screening', 'analysis.extraction', 'publication'])
        ->get()
        ->keyBy('lane_key');

    expect([$initial['download']->max_running, $initial['download']->max_outstanding, $initial['download']->low_watermark, $initial['download']->refill_max])
        ->toBe([7, 14, 7, 7])
        ->and([$initial['prepare']->max_running, $initial['prepare']->max_outstanding])
        ->toBe([5, 10])
        ->and([$initial['analysis']->max_running, $initial['analysis.screening']->max_running, $initial['analysis.extraction']->max_running])
        ->toBe([12, 12, 12])
        ->and([$initial['publication']->max_running, $initial['publication']->max_outstanding])
        ->toBe([4, 8]);

    // (b) Editing settings AFTER ensureBaseline(), then calling ensureBaseline() again preserves saved limits AND policy_version.
    ProcessSettingsReset::forgetAll();
    $updated = app(PipelineConcurrencySettings::class);
    $updated->download_max_parallel = 6;
    $updated->save();

    $beforeReconcile = DB::table('prc_process_lanes')->get()->keyBy('lane_key');
    expect($beforeReconcile['download']->policy_version)->toBe($initial['download']->policy_version + 1)
        ->and($beforeReconcile['prepare']->policy_version)->toBe($initial['prepare']->policy_version);

    app(ProcessAuthoritySync::class)->ensureBaseline();

    $afterReconcile = DB::table('prc_process_lanes')->get()->keyBy('lane_key');
    expect($afterReconcile['download']->max_running)->toBe(6)
        ->and($afterReconcile['download']->max_outstanding)->toBe(12)
        ->and($afterReconcile['download']->policy_version)->toBe($beforeReconcile['download']->policy_version)
        ->and($afterReconcile['prepare']->max_running)->toBe(5)
        ->and($afterReconcile['prepare']->policy_version)->toBe($beforeReconcile['prepare']->policy_version);
});

test('SavingSettings rejects invalid rules and Horizon ceiling violations before mutating prc_settings, lanes, or cache', function (): void {
    config()->set('settings.cache.enabled', true);
    config()->set('settings.cache.store', 'array');

    app(ProcessAuthoritySync::class)->ensureBaseline();

    // Seed settings cache with committed initial values.
    ProcessSettingsReset::forgetAll();
    $initialConcurrency = app(PipelineConcurrencySettings::class);
    expect($initialConcurrency->download_max_parallel)->toBe(4);
    app(SettingsCacheFactory::class)->build($initialConcurrency::repository())->put($initialConcurrency);

    // 1. Horizon ceiling violation (> maxProcesses - 1 = 9) via save()
    $initialConcurrency->download_max_parallel = (int) config('horizon.defaults.supervisor-process-download.maxProcesses');
    expect(fn () => $initialConcurrency->save())->toThrow(ValidationException::class);

    // 2. Rules validation failure (min:1 violated) via save()
    ProcessSettingsReset::forgetAll();
    $reloaded = app(PipelineConcurrencySettings::class);
    $reloaded->download_max_parallel = 0;
    expect(fn () => $reloaded->save())->toThrow(ValidationException::class);

    // Verify prc_settings, prc_process_lanes, and cache all retained original values.
    $rawPayload = DB::table('prc_settings')
        ->where('group', PipelineConcurrencySettings::group())
        ->where('name', 'download_max_parallel')
        ->value('payload');
    expect(json_decode((string) $rawPayload, true, 512, JSON_THROW_ON_ERROR))->toBe(4)
        ->and(DB::table('prc_process_lanes')->where('lane_key', 'download')->value('max_running'))->toBe(4);

    $cached = app(SettingsCacheFactory::class)->build($reloaded::repository())->get(PipelineConcurrencySettings::class);
    expect($cached)->not->toBeNull()
        ->and($cached?->download_max_parallel)->toBe(4);

    ProcessSettingsReset::forgetAll();
    expect(app(PipelineConcurrencySettings::class)->download_max_parallel)->toBe(4);
});

test('lane sync failure rolls back prc_settings and prc_process_lanes atomically and never pollutes settings cache', function (): void {
    config()->set('settings.cache.enabled', true);
    config()->set('settings.cache.store', 'array');

    app(ProcessAuthoritySync::class)->ensureBaseline();
    ProcessSettingsReset::forgetAll();
    $initial = app(PipelineConcurrencySettings::class);
    app(SettingsCacheFactory::class)->build($initial::repository())->put($initial);

    $beforeLaneVersion = DB::table('prc_process_lanes')->where('lane_key', 'download')->value('policy_version');
    $injected = false;

    DB::listen(static function (QueryExecuted $query) use (&$injected): void {
        if (! $injected && str_contains($query->sql, 'UPDATE prc_process_lanes')) {
            $injected = true;
            throw new RuntimeException('Simulated prc_process_lanes write failure');
        }
    });

    $initial->download_max_parallel = 6;
    expect(fn () => $initial->save())->toThrow(RuntimeException::class, 'Simulated prc_process_lanes write failure');
    expect($injected)->toBeTrue();

    $rawPayload = DB::table('prc_settings')
        ->where('group', PipelineConcurrencySettings::group())
        ->where('name', 'download_max_parallel')
        ->value('payload');
    $lane = DB::table('prc_process_lanes')->where('lane_key', 'download')->first();
    $cached = app(SettingsCacheFactory::class)->build($initial::repository())->get(PipelineConcurrencySettings::class);

    expect(json_decode((string) $rawPayload, true, 512, JSON_THROW_ON_ERROR))->toBe(4)
        ->and($lane?->max_running)->toBe(4)
        ->and($lane?->policy_version)->toBe($beforeLaneVersion)
        ->and($cached)->not->toBeNull()
        ->and($cached?->download_max_parallel)->toBe(4);

    ProcessSettingsReset::forgetAll();
    expect(app(PipelineConcurrencySettings::class)->download_max_parallel)->toBe(4);
});

test('lowering a busy lane below active running reservations is rejected atomically and InvariantScan never pauses the system', function (): void {
    FinalizeFixtures::authority([StageCode::Download]);
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'manual');

    for ($i = 0; $i < 4; $i++) {
        $document = Document::factory()->create();
        $intent = LedgerFixtures::uuid();
        app(WorkStoreRepository::class)->storeIntent(
            id: $intent,
            intentKey: LedgerFixtures::hash("busy-lane-intent-{$i}"),
            stage: StageCode::Download,
            subject: new SubjectKey(SubjectKind::Document, $document->id),
            semanticPolicyHash: LedgerFixtures::hash('semantic'),
            accessPolicyHash: LedgerFixtures::hash('access'),
            cycleSeq: 1,
            expectedHeadGeneration: 1,
            state: IntentState::Active,
        );
        $work = ExecutionFixtures::store(LedgerFixtures::downloadInput($document->id, $intent), 'manual', 100);
        FinalizeFixtures::running($work);
    }

    $downloadLaneId = DB::table('prc_process_lanes')->where('lane_key', 'download')->value('id');
    expect(DB::table('prc_process_reservations')->where('lane_id', $downloadLaneId)->where('state', 'running')->count())->toBe(4);

    $settings = app(PipelineConcurrencySettings::class);
    $settings->download_max_parallel = 2;

    expect(fn () => $settings->save())->toThrow(ValidationException::class);

    $rawPayload = DB::table('prc_settings')
        ->where('group', PipelineConcurrencySettings::group())
        ->where('name', 'download_max_parallel')
        ->value('payload');

    expect(json_decode((string) $rawPayload, true, 512, JSON_THROW_ON_ERROR))->toBe(4)
        ->and(DB::table('prc_process_lanes')->where('lane_key', 'download')->value('max_running'))->toBe(4)
        ->and(app(InvariantScan::class)->reconcile())->toBe(0)
        ->and(DB::table('prc_control_scopes')->where('scope_key', 'system')->value('desired_mode'))->toBe('enabled')
        ->and(DB::table('prc_process_incidents')->count())->toBe(0);
});

test('identical re-save and feeder_batch_limit-only edits preserve policy_version on all unchanged lanes', function (): void {
    app(ProcessAuthoritySync::class)->ensureBaseline();

    $initialVersions = DB::table('prc_process_lanes')->pluck('policy_version', 'lane_key')->all();

    // Identical re-save
    $settings = app(PipelineConcurrencySettings::class);
    $settings->save();
    expect(DB::table('prc_process_lanes')->pluck('policy_version', 'lane_key')->all())->toBe($initialVersions);

    // feeder_batch_limit-only edit
    $settings->feeder_batch_limit = 50;
    $settings->save();
    expect(DB::table('prc_process_lanes')->pluck('policy_version', 'lane_key')->all())->toBe($initialVersions);

    // Single-lane edit bumps only download
    $settings->download_max_parallel = 6;
    $settings->save();
    $afterDownloadEdit = DB::table('prc_process_lanes')->pluck('policy_version', 'lane_key')->all();
    expect($afterDownloadEdit['download'])->toBe($initialVersions['download'] + 1)
        ->and($afterDownloadEdit['prepare'])->toBe($initialVersions['prepare'])
        ->and($afterDownloadEdit['analysis'])->toBe($initialVersions['analysis'])
        ->and($afterDownloadEdit['analysis.screening'])->toBe($initialVersions['analysis.screening'])
        ->and($afterDownloadEdit['analysis.extraction'])->toBe($initialVersions['analysis.extraction'])
        ->and($afterDownloadEdit['publication'])->toBe($initialVersions['publication']);
});

test('EstimateParsingSettings normalizes allowed_vat_rates lists to floats and rejects invalid lists via save()', function (): void {
    $parsing = app(EstimateParsingSettings::class);
    $parsing->api_window_pages = 8;
    $parsing->allowed_vat_rates = ['vat' => 0.22];
    expect(fn () => $parsing->save())->toThrow(ValidationException::class);

    ProcessSettingsReset::forgetAll();
    $parsing = app(EstimateParsingSettings::class);
    $parsing->api_window_pages = 8;
    $parsing->allowed_vat_rates = ['not-a-number'];
    expect(fn () => $parsing->save())->toThrow(ValidationException::class);

    ProcessSettingsReset::forgetAll();
    $parsing = app(EstimateParsingSettings::class);
    $parsing->api_window_pages = 8;
    $parsing->allowed_vat_rates = ['0.22', 0.2, 0];
    $parsing->save();

    $rawPayload = DB::table('prc_settings')
        ->where('group', EstimateParsingSettings::group())
        ->where('name', 'allowed_vat_rates')
        ->value('payload');

    expect($parsing->allowed_vat_rates)->toBe([0.22, 0.2, 0.0])
        ->and(json_decode((string) $rawPayload, true, 512, JSON_THROW_ON_ERROR))->toBe([0.22, 0.2, 0]);

    ProcessSettingsReset::forgetAll();
    $reloaded = app(EstimateParsingSettings::class);
    expect($reloaded->allowed_vat_rates)->toBe([0.22, 0.2, 0.0]);
});

test('DocumentAcquisitionSettings allows empty skip extension and filename pattern lists via save()', function (): void {
    $acquisition = app(DocumentAcquisitionSettings::class);
    $acquisition->skip_extensions = [];
    $acquisition->skip_filename_patterns = [];
    $acquisition->save();

    ProcessSettingsReset::forgetAll();
    $reloaded = app(DocumentAcquisitionSettings::class);
    expect($reloaded->skip_extensions)->toBe([])
        ->and($reloaded->skip_filename_patterns)->toBe([]);
});

test('RedisMemoryInspector alerts when Redis memory exceeds 80 percent of maxmemory', function (): void {
    config()->set('queue.default', 'redis');
    config()->set('queue.connections.redis.connection', 'default');
    config()->set('cache.default', 'array');
    config()->set('settings.cache.enabled', false);
    config()->set('session.driver', 'array');

    $belowThreshold = Mockery::mock();
    $belowThreshold->shouldReceive('info')->with('memory')->once()->andReturn([
        'used_memory' => 800 * 1024 * 1024,
        'maxmemory' => 1000 * 1024 * 1024,
    ]);

    Redis::shouldReceive('connection')->with('default')->once()->andReturn($belowThreshold);
    expect(app(RedisMemoryInspector::class)->redisMemoryUsage())->toBe([]);

    $aboveThreshold = Mockery::mock();
    $aboveThreshold->shouldReceive('info')->with('memory')->once()->andReturn([
        'used_memory' => 850 * 1024 * 1024,
        'maxmemory' => 1000 * 1024 * 1024,
    ]);

    Redis::shouldReceive('connection')->with('default')->once()->andReturn($aboveThreshold);
    $findings = app(RedisMemoryInspector::class)->redisMemoryUsage();
    expect($findings)->toHaveKey('redis_memory_default')
        ->and($findings['redis_memory_default'])->toContain('85.0%');
});

test('ensureBaseline clamps max_outstanding to active reservations on populated pre-upgrade lane with zero invariant violations', function (): void {
    FinalizeFixtures::authority([StageCode::Download]);
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'manual');

    // Simulate pre-upgrade download lane (max_outstanding=20) with 9 active reservations while
    // migrated PipelineConcurrencySettings default (download_max_parallel=4) targets max_outstanding=8.
    DB::table('prc_process_lanes')->where('lane_key', 'download')->update([
        'max_outstanding' => 20,
        'max_running' => 4,
        'low_watermark' => 10,
        'refill_max' => 10,
    ]);

    for ($i = 0; $i < 9; $i++) {
        $document = Document::factory()->create();
        $intent = LedgerFixtures::uuid();
        app(WorkStoreRepository::class)->storeIntent(
            id: $intent,
            intentKey: LedgerFixtures::hash("preupgrade-busy-lane-{$i}"),
            stage: StageCode::Download,
            subject: new SubjectKey(SubjectKind::Document, $document->id),
            semanticPolicyHash: LedgerFixtures::hash('semantic'),
            accessPolicyHash: LedgerFixtures::hash('access'),
            cycleSeq: 1,
            expectedHeadGeneration: 1,
            state: IntentState::Active,
        );
        ExecutionFixtures::store(LedgerFixtures::downloadInput($document->id, $intent), 'manual', 100);
    }

    app(WorkFeeder::class)->tick('download');
    app(WorkFeeder::class)->tick('download');

    $downloadLaneId = DB::table('prc_process_lanes')->where('lane_key', 'download')->value('id');
    expect(DB::table('prc_process_reservations')->where('lane_id', $downloadLaneId)->count())->toBe(9);

    app(ProcessAuthoritySync::class)->ensureBaseline();

    $reconciled = DB::table('prc_process_lanes')->where('lane_key', 'download')->sole();
    $violations = app(ProcessTransaction::class)->run(
        static fn (): array => app(InvariantRepository::class)->readBatch(50),
    );

    expect($reconciled->max_outstanding)->toBe(9)
        ->and($reconciled->max_running)->toBe(4)
        ->and($reconciled->low_watermark)->toBe(4)
        ->and($reconciled->refill_max)->toBe(4)
        ->and($violations)->toBe([])
        ->and(app(InvariantScan::class)->reconcile())->toBe(0)
        ->and(DB::table('prc_control_scopes')->where('scope_key', 'system')->value('desired_mode'))->toBe('enabled')
        ->and(DB::table('prc_process_incidents')->count())->toBe(0);
});

test('ensureBaseline falls back cleanly to config defaults when prc_settings exists without pipeline_concurrency rows', function (): void {
    DB::table('prc_settings')->where('group', PipelineConcurrencySettings::group())->delete();
    ProcessSettingsReset::forgetAll();

    app(ProcessAuthoritySync::class)->ensureBaseline();

    $lanes = DB::table('prc_process_lanes')->get()->keyBy('lane_key');

    expect([$lanes['download']->max_outstanding, $lanes['download']->max_running, $lanes['download']->low_watermark, $lanes['download']->refill_max])
        ->toBe([20, 4, 10, 10])
        ->and([$lanes['prepare']->max_outstanding, $lanes['prepare']->max_running, $lanes['prepare']->low_watermark, $lanes['prepare']->refill_max])
        ->toBe([10, 2, 5, 5])
        ->and([$lanes['analysis']->max_outstanding, $lanes['analysis']->max_running])
        ->toBe([20, 10])
        ->and([$lanes['publication']->max_outstanding, $lanes['publication']->max_running])
        ->toBe([10, 2]);
});

test('ensureBaseline waits on shared PostgreSQL advisory lock during concurrent settings save and observes committed DB value bypassing cache', function (): void {
    try {
        ConcurrentTransactions::execute(<<<'PHP'
            \Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
            \Illuminate\Support\Facades\DB::table('prc_settings')
                ->where('group', \App\Settings\PipelineConcurrencySettings::group())
                ->where('name', 'download_max_parallel')
                ->update(['payload' => json_encode(4, JSON_THROW_ON_ERROR)]);
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            app(\Spatie\LaravelSettings\Support\SettingsCacheFactory::class)
                ->build(\App\Settings\PipelineConcurrencySettings::repository())
                ->clear();
            app(\App\Services\Procurement\Process\Policy\ProcessSettingsReset::class)::forgetAll();
            app(\App\Services\Procurement\Process\Execution\ProcessAuthoritySync::class)->ensureBaseline();
            // Seed Redis cache with stale 4 before the concurrent update to prove ensureBaseline bypasses cache.
            $cached = app(\App\Settings\PipelineConcurrencySettings::class);
            app(\Spatie\LaravelSettings\Support\SettingsCacheFactory::class)
                ->build(\App\Settings\PipelineConcurrencySettings::repository())
                ->put($cached);
            return ['seeded' => $cached->download_max_parallel];
        PHP);

        $saver = <<<'PHP'
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            return \Tests\Support\ProcessCore\FinalizeFixtures::holdUntilWaiter(static function (): array {
                $settings = app(\App\Settings\PipelineConcurrencySettings::class);
                $settings->download_max_parallel = 6;
                $settings->save();
                return [
                    'saved' => $settings->download_max_parallel,
                    'pid' => \Illuminate\Support\Facades\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
                ];
            });
        PHP;

        $reconciler = <<<'PHP'
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            $staleCached = app(\App\Settings\PipelineConcurrencySettings::class)->download_max_parallel;
            return \Tests\Support\ProcessCore\FinalizeFixtures::afterHolder(static function () use ($staleCached): array {
                app(\App\Services\Procurement\Process\Execution\ProcessAuthoritySync::class)->ensureBaseline();
                $lane = \Illuminate\Support\Facades\DB::table('prc_process_lanes')->where('lane_key', 'download')->sole();
                return [
                    'stale_cached_before' => $staleCached,
                    'max_running' => $lane->max_running,
                    'max_outstanding' => $lane->max_outstanding,
                    'pid' => \Illuminate\Support\Facades\DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
                ];
            });
        PHP;

        $results = ConcurrentTransactions::concurrently([
            'saver' => $saver,
            'reconciler' => $reconciler,
        ]);

        expect($results['saver']['pid'])->not->toBe($results['reconciler']['pid'])
            ->and($results['saver']['saved'])->toBe(6)
            ->and($results['reconciler']['stale_cached_before'])->toBe(4)
            ->and($results['reconciler']['max_running'])->toBe(6)
            ->and($results['reconciler']['max_outstanding'])->toBe(12);
    } finally {
        ConcurrentTransactions::execute(<<<'PHP'
            \Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
            \Illuminate\Support\Facades\DB::table('prc_settings')
                ->where('group', \App\Settings\PipelineConcurrencySettings::group())
                ->where('name', 'download_max_parallel')
                ->update(['payload' => json_encode(4, JSON_THROW_ON_ERROR)]);
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            app(\Spatie\LaravelSettings\Support\SettingsCacheFactory::class)
                ->build(\App\Settings\PipelineConcurrencySettings::repository())
                ->clear();
            return ['cleaned' => true];
        PHP);
    }
});

test('afterCommit settings cache ignores post-save object mutations inside an outer transaction', function (): void {
    try {
        $result = ConcurrentTransactions::execute(<<<'PHP'
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            $cache = app(\Spatie\LaravelSettings\Support\SettingsCacheFactory::class)
                ->build(\App\Settings\PipelineConcurrencySettings::repository());
            $cache->clear();
            \App\Services\Procurement\Process\Policy\ProcessSettingsReset::forgetAll();

            \Illuminate\Support\Facades\DB::transaction(static function (): void {
                $settings = app(\App\Settings\PipelineConcurrencySettings::class);
                $settings->download_max_parallel = 6;
                $settings->save();
                // Mutate without saving again before outer transaction commits.
                $settings->download_max_parallel = 7;
            });

            $cachedAfterCommit = $cache->get(\App\Settings\PipelineConcurrencySettings::class);
            \App\Services\Procurement\Process\Policy\ProcessSettingsReset::forgetAll();
            $fromCacheReload = app(\App\Settings\PipelineConcurrencySettings::class)->download_max_parallel;

            $cache->clear();
            \App\Services\Procurement\Process\Policy\ProcessSettingsReset::forgetAll();
            $fromDbReload = app(\App\Settings\PipelineConcurrencySettings::class)->download_max_parallel;

            return [
                'cached' => $cachedAfterCommit?->download_max_parallel,
                'from_cache_reload' => $fromCacheReload,
                'from_db_reload' => $fromDbReload,
            ];
        PHP);

        expect($result)->toBe([
            'cached' => 6,
            'from_cache_reload' => 6,
            'from_db_reload' => 6,
        ]);
    } finally {
        ConcurrentTransactions::execute(<<<'PHP'
            \Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
            \Illuminate\Support\Facades\DB::table('prc_settings')
                ->where('group', \App\Settings\PipelineConcurrencySettings::group())
                ->where('name', 'download_max_parallel')
                ->update(['payload' => json_encode(4, JSON_THROW_ON_ERROR)]);
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            app(\Spatie\LaravelSettings\Support\SettingsCacheFactory::class)
                ->build(\App\Settings\PipelineConcurrencySettings::repository())
                ->clear();
            return ['cleaned' => true];
        PHP);
    }
});

test('cold settings load inside an uncommitted transaction does not poison Redis cache on rollback', function (): void {
    try {
        $result = ConcurrentTransactions::execute(<<<'PHP'
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            $cache = app(\Spatie\LaravelSettings\Support\SettingsCacheFactory::class)
                ->build(\App\Settings\PipelineConcurrencySettings::repository());
            $cache->clear();
            \App\Services\Procurement\Process\Policy\ProcessSettingsReset::forgetAll();

            $cacheBeforeTx = $cache->get(\App\Settings\PipelineConcurrencySettings::class);

            \Illuminate\Support\Facades\DB::beginTransaction();
            \Illuminate\Support\Facades\DB::table('prc_settings')
                ->where('group', \App\Settings\PipelineConcurrencySettings::group())
                ->where('name', 'download_max_parallel')
                ->update(['payload' => json_encode(8, JSON_THROW_ON_ERROR)]);
            \App\Services\Procurement\Process\Policy\ProcessSettingsReset::forgetAll();
            $insideTxValue = app(\App\Settings\PipelineConcurrencySettings::class)->download_max_parallel;
            \Illuminate\Support\Facades\DB::rollBack();

            $cacheAfterRollback = $cache->get(\App\Settings\PipelineConcurrencySettings::class);
            \App\Services\Procurement\Process\Policy\ProcessSettingsReset::forgetAll();
            $afterRollbackValue = app(\App\Settings\PipelineConcurrencySettings::class)->download_max_parallel;
            $cacheAfterCleanLoad = $cache->get(\App\Settings\PipelineConcurrencySettings::class);

            return [
                'cache_before_tx' => $cacheBeforeTx,
                'inside_tx_value' => $insideTxValue,
                'cache_after_rollback' => $cacheAfterRollback,
                'after_rollback_value' => $afterRollbackValue,
                'cache_after_clean_load' => $cacheAfterCleanLoad?->download_max_parallel,
            ];
        PHP);

        expect($result)->toBe([
            'cache_before_tx' => null,
            'inside_tx_value' => 8,
            'cache_after_rollback' => null,
            'after_rollback_value' => 4,
            'cache_after_clean_load' => 4,
        ]);
    } finally {
        ConcurrentTransactions::execute(<<<'PHP'
            \Tests\Support\ProcessCore\ExecutionFixtures::truncateLedger();
            \Illuminate\Support\Facades\DB::table('prc_settings')
                ->where('group', \App\Settings\PipelineConcurrencySettings::group())
                ->where('name', 'download_max_parallel')
                ->update(['payload' => json_encode(4, JSON_THROW_ON_ERROR)]);
            config()->set('settings.cache.enabled', true);
            config()->set('settings.cache.store', 'redis');
            app(\Spatie\LaravelSettings\Support\SettingsCacheFactory::class)
                ->build(\App\Settings\PipelineConcurrencySettings::repository())
                ->clear();
            return ['cleaned' => true];
        PHP);
    }
});

test('max_reasks_per_document допускает только то, что реально исполняет ReaskPolicy (0–1)', function (): void {
    $rules = ['max_reasks_per_document' => EstimateParsingSettings::rules()['max_reasks_per_document']];

    expect(Validator::make(['max_reasks_per_document' => 1], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['max_reasks_per_document' => 0], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['max_reasks_per_document' => 2], $rules)->fails())->toBeTrue();
});

test('миграция настроек приводит сохранённое max_reasks_per_document к потолку', function (): void {
    DB::table('prc_settings')
        ->where('group', EstimateParsingSettings::group())
        ->where('name', 'max_reasks_per_document')
        ->update(['payload' => json_encode(5)]);

    $migration = require database_path('settings/2026_12_08_100007_clamp_max_reasks_per_document.php');
    $migration->up();

    app()->forgetInstance(EstimateParsingSettings::class);
    expect(app(EstimateParsingSettings::class)->max_reasks_per_document)->toBe(1);
});

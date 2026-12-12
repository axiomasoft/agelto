<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Enums\Procurement\Ai\FixtureClass;
use App\Enums\Procurement\Ai\GoldSource;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Analyzers\Estimate\Eval\LiveEvalPredictionGateway;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\SourceCatalogSync;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;

function cleanStandaloneLlmRunnerState(): void
{
    PermitFixtures::clean();
    $tables = array_unique([
        (new EvalResult)->getTable(),
        (new EvalRun)->getTable(),
        (new DatasetExample)->getTable(),
        (new Fixture)->getTable(),
        (new DocumentRepresentation)->getTable(),
        (new DocumentVersion)->getTable(),
        (new Document)->getTable(),
        'llm_async_operations',
        'llm_provider_requests',
        'llm_provider_calls',
        'llm_budget_reservations',
        'llm_budget_periods',
        'llm_budget_accounts',
        (new LlmRoutingPolicy)->getTable(),
        (new ExecutionTarget)->getTable(),
        (new LlmAccount)->getTable(),
        (new LlmModel)->getTable(),
        (new Provider)->getTable(),
    ]);
    DB::statement('TRUNCATE '.implode(', ', $tables).' CASCADE');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function runnerV2Passport(array $overrides = []): array
{
    return array_replace([
        'estimate_type' => 'local_estimate',
        'reference' => null,
        'target' => null,
        'form_variant' => null,
        'calc_method' => null,
        'tax_regime' => 'osno_vat_22',
        'vat_rate' => null,
        'input_vat_compensation_amount' => null,
        'base_year' => null,
        'price_level' => null,
        'regulatory_base' => 'ФСНБ-2022',
        'regulatory_amendments' => null,
        'frsn_date' => null,
        'index_letter' => null,
        'estimate_guid' => null,
        'object_name' => null,
        'address' => null,
        'software' => null,
        'document_number' => null,
        'document_date' => null,
        'period_start' => null,
        'period_end' => null,
        'contract_number' => null,
        'contract_date' => null,
        'labor_hours_workers' => null,
        'labor_hours_machinists' => null,
        'unit_scale_rub' => 1,
        'rows_expected' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function runnerV2Row(array $overrides = []): array
{
    return array_replace([
        'row_index' => 1,
        'row_type' => 'item',
        'source_position_number' => '1',
        'code' => 'ГЭСН-01',
        'name' => 'Монтаж трубопровода',
        'unit' => 'м',
        'quantity' => '10.00',
        'is_deductible' => false,
        'unit_price_base' => null,
        'unit_price_curr' => '100.00',
        'index_code' => null,
        'index_value' => null,
        'total_price_base' => null,
        'total_price_curr' => '1000.00',
        'work_type_name' => null,
        'vor_formula' => null,
        'vor_project_link' => null,
        'equipment_costs' => null,
        'modifiers' => [],
        'ks3_amounts' => null,
        'quality' => null,
        'source_location' => 'Смета 1!A5',
        'resources' => [[
            'resource_type' => 'material',
            'code' => 'ТЦ-01',
            'name' => 'Труба стальная',
            'unit' => 'м',
            'quantity' => '10.00',
            'is_deductible' => false,
            'price_base' => null,
            'price_curr' => '50.00',
            'index_code' => null,
            'index_value' => null,
            'transport_cost' => null,
            'zsr_cost' => null,
        ]],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function runnerV2Estimate(array $overrides = []): array
{
    return array_replace([
        'ordinal' => 1,
        'estimate_number' => '01-01-01',
        'currency' => 'RUB',
        'source_sheet_name' => 'Смета 1',
        'source_row_start' => null,
        'source_row_end' => null,
        'source_page_start' => null,
        'source_page_end' => null,
        'total_amount' => null,
        'passport' => runnerV2Passport(),
        'rows' => [runnerV2Row()],
        'totals' => [
            [
                'node_id' => 'grand_total',
                'parent_id' => null,
                'label' => 'Всего по смете',
                'kind' => 'grand_total',
                'rate' => null,
                'value' => '1220.00',
                'chapter_number' => null,
                'source_location' => 'Смета 1!F10',
            ],
            [
                'node_id' => 'vat',
                'parent_id' => 'grand_total',
                'label' => 'НДС 22%',
                'kind' => 'vat',
                'rate' => '22',
                'value' => '220.00',
                'chapter_number' => null,
                'source_location' => 'Смета 1!F9',
            ],
        ],
    ], $overrides);
}

function seedRunnerExample(string $code, string $textContent): DatasetExample
{
    $fixture = Fixture::factory()->create([
        'code' => $code,
        'source_format' => 'xlsx',
        'type_profile' => [
            'class' => FixtureClass::Estimate->value,
            'form' => 'KS2',
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => GoldSource::Deterministic->value,
        ],
    ]);

    $version = DocumentVersion::factory()->create([
        'filename' => "{$code}.xlsx",
        'content_hash' => hash('sha256', $code.':'.$textContent),
    ]);

    $path = "documents/eval/{$version->id}.txt";
    Storage::disk('s3')->put($path, $textContent);
    DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::Text,
        'storage_path' => $path,
        'disk' => 's3',
        'content_hash' => hash('sha256', $textContent),
        'size_bytes' => strlen($textContent),
        'mime' => 'text/plain',
    ]);

    return DatasetExample::factory()->create([
        'document_version_id' => $version->id,
        'fixture_id' => $fixture->id,
        'task' => 'extraction',
        'source' => GoldSource::Deterministic->value,
        'gold' => ['estimates' => [runnerV2Estimate()]],
    ]);
}

test('StandaloneLlmCallRunner + LiveEvalPredictionGateway: выбирает provider route profile, пишет UUIDv5 replay_intent_id, читает BinaryBodyArtifact и проводит RequestLedger capture', function (): void {
    $wire = new WireFixture;
    try {
        cleanStandaloneLlmRunnerState();
        Storage::fake('s3');
        $origin = CanonicalOrigin::fromUrl($wire->url('/')->reveal())->value();

        config(['llm.credentials.gemini_eval' => 'fixture-gemini-key']);

        $provider = Provider::query()->create([
            'code' => 'gemini',
            'driver' => 'gemini',
            'transport_kind' => 'direct_http',
            'base_url' => $origin,
            'is_active' => true,
            'connection_config' => [],
        ]);
        $model = LlmModel::query()->create([
            'model_key' => 'gemini-3-flash',
            'vendor' => 'gemini',
            'display_name' => 'Gemini 3 Flash',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium', 'high'],
            'default_effort' => 'low',
            'capabilities' => ['json_schema' => true, 'structured_output' => true],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 100_000,
                'output_per_1m' => 400_000,
            ],
            'is_active' => true,
            'sort_order' => 10,
        ]);
        $account = LlmAccount::query()->create([
            'provider_id' => $provider->id,
            'label' => 'gemini-eval-account',
            'budget_account_id' => 'llm_budget',
            'execution_via' => 'direct_api',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'credit_deposited_micros' => 50_000_000,
            'credential_key' => 'gemini_eval',
            'locally_enabled' => true,
            'is_available_remote' => true,
            'availability' => 'ready',
            'status' => 'active',
            'priority' => 10,
            'connection_config' => [],
        ]);
        ExecutionTarget::query()->create([
            'account_id' => $account->id,
            'model_id' => $model->id,
            'remote_model_id' => 'gemini-3-flash',
            'quota_group' => 'gemini_default',
            'allowed_efforts' => ['low', 'medium', 'high'],
            'capabilities_override' => ['json_schema' => true, 'structured_output' => true],
            'availability' => 'ready',
            'locally_enabled' => true,
            'is_available_remote' => true,
            'priority' => 10,
        ]);
        $policy = LlmRoutingPolicy::query()->create([
            'document_type' => 'estimate',
            'purpose' => TaskPurpose::AttachedFull->value,
            'complexity_tier' => 'any',
            'priority' => 10,
            'model_id' => $model->id,
            'input_mode' => 'text',
            'preferred_execution_via' => 'direct_api',
            'pinned_account_id' => $account->id,
            'is_active' => true,
        ]);

        $budget = app(FinancialReservationRepository::class);
        $budget->configureAccount('llm_budget', 'USD', 1, null, 'eval', 'runner integration test');
        $budget->openPeriod('llm_budget', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '50.00');

        $profile = new RequestProfile('provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('gemini'), [
            new SourceTargetDefinition('provider:gemini:eval', 'provider', CanonicalOrigin::fromUrl($origin), [$profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $targetId = (string) DB::table('prc_source_targets')->where('provider_key', 'gemini')->soleValue('id');
        ProxymaProviderFixtures::installTarget($targetId, $origin, 'gemini');
        app(AnalysisProviderConnections::class)->registerUrlPolicy($origin, $wire->policy());

        $example = seedRunnerExample('EST-RUN-DIRECT-001', 'Позиция 1. Монтаж трубопровода 10 м * 100 = 1000, НДС 22% = 220, Всего = 1220.');
        $evalRun = EvalRun::factory()->create([
            'document_type' => 'estimate',
            'task' => 'extraction',
            'ci_status' => 'running',
            'finished_at' => null,
        ]);

        $multiEstimatePayload = [
            'estimates' => [
                runnerV2Estimate([
                    'ordinal' => 1,
                    'estimate_number' => '01-01-01',
                    'passport' => runnerV2Passport(['tax_regime' => 'osno_vat_22', 'regulatory_base' => 'ФСНБ-2022']),
                ]),
                runnerV2Estimate([
                    'ordinal' => 2,
                    'estimate_number' => '01-01-02',
                    'passport' => runnerV2Passport(['tax_regime' => 'vat_exempt_no_compensation', 'regulatory_base' => 'ГЭСН-2020']),
                    'rows' => [runnerV2Row(['row_index' => 1, 'name' => 'Демонтаж', 'quantity' => '2.00', 'unit_price_curr' => '150.00', 'total_price_curr' => '300.00', 'resources' => []])],
                    'totals' => [[
                        'node_id' => 'grand_total',
                        'parent_id' => null,
                        'label' => 'Итого',
                        'kind' => 'grand_total',
                        'rate' => null,
                        'value' => '300.00',
                        'chapter_number' => null,
                        'source_location' => 'Смета 2!F5',
                    ]],
                ]),
            ],
        ];
        $wire->respond(
            '/v1/models/gemini-3-flash:generateContent',
            json_encode([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode($multiEstimatePayload, JSON_THROW_ON_ERROR)]]],
                    'finishReason' => 'STOP',
                ]],
                'modelVersion' => 'gemini-3-flash',
                'usageMetadata' => [
                    'promptTokenCount' => 250,
                    'candidatesTokenCount' => 180,
                    'totalTokenCount' => 430,
                ],
            ], JSON_THROW_ON_ERROR),
            200,
            ['Content-Type' => 'application/json'],
            'POST',
        );

        $resolved = app(SmartTargetResolver::class)->resolveForCandidatePolicy(new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::AttachedFull,
        ), $policy);
        $composed = new ComposedPrompt(
            systemPart: 'Извлеки смету строго по схеме.',
            rulesHash: hash('sha256', 'Извлеки смету строго по схеме.'),
            promptVersionSet: ['attached_full' => 1],
        );

        $predicted = app(LiveEvalPredictionGateway::class)->predictExtraction(
            $evalRun,
            $example,
            $resolved,
            $composed,
            'Позиция 1. Монтаж трубопровода 10 м * 100 = 1000, НДС 22% = 220, Всего = 1220.',
        );

        $expectedReplayUuid = Uuid::uuid5(Uuid::NAMESPACE_URL, "eval-run:{$evalRun->id}:example:{$example->id}")->toString();
        $requestRow = DB::table('llm_provider_requests')->sole();
        $callRow = DB::table('llm_provider_calls')->sole();
        $reservation = DB::table('llm_budget_reservations')->sole();
        $providerProfileId = DB::table('pxm_route_profiles')
            ->where('profile_key', app(OutboundPolicy::class)->providerRouteProfile)
            ->soleValue('id');
        $operationRow = DB::table('pxm_operations')->sole();

        expect(Str::isUuid($requestRow->replay_intent_id))->toBeTrue()
            ->and($requestRow->replay_intent_id)->toBe($expectedReplayUuid)
            ->and($requestRow->state)->toBe('completed')
            ->and($callRow->receipt_state)->toBe('verified')
            ->and($callRow->outcome)->toBe('success')
            ->and($reservation->state)->toBe('settled')
            ->and($operationRow->profile_id)->toBe($providerProfileId)
            ->and($predicted['estimates'])->toHaveCount(2)
            ->and($predicted['estimates'][0]['passport']['tax_regime'])->toBe('osno_vat_22')
            ->and($predicted['estimates'][0]['regulatory_base'])->toBe('ФСНБ-2022')
            ->and($predicted['estimates'][0]['totals']['footer'][0]['kind'])->toBe('grand_total')
            ->and($predicted['estimates'][0]['rows'][0]['resources'])->toHaveCount(1)
            ->and($predicted['estimates'][1]['passport']['tax_regime'])->toBe('vat_exempt_no_compensation');
    } finally {
        $wire->stop();
        cleanStandaloneLlmRunnerState();
    }
});

test('StandaloneLlmCallRunner: для AgentHub HTTP 202 ожидает завершения job и передает в RequestLedger capture только терминальный receipt 200', function (): void {
    $wire = new WireFixture;
    try {
        cleanStandaloneLlmRunnerState();
        Storage::fake('s3');
        AgentHubFixtures::install($wire);
        config(['llm.agenthub.connections.default.poll_interval_seconds' => 1]);
        $origin = $wire->url('/')->origin->value();
        app(AnalysisProviderConnections::class)->registerUrlPolicy($origin, $wire->policy());

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 5, null, 'fixture', 'AgentHub runner test');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

        $catalog = AgentHubFixtures::catalog();
        $catalog['targets'][0] = array_replace($catalog['targets'][0], [
            'kind' => 'api',
            'provider' => 'gemini',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'capabilities' => [
                'schema_mode' => 'native_inline',
                'normalized_files' => true,
                'supports_attachments' => true,
                'enforces_output_token_cap' => true,
            ],
            'pricing' => [
                'currency' => 'USD',
                'input_per_million_usd' => '1.00',
                'output_per_million_usd' => '8.00',
                'cached_input_per_million_usd' => '0.20',
                'max_cost_usd' => '1.250000',
            ],
        ]);
        AgentHubFixtures::json($wire, '/v1/catalog', $catalog);
        app(AgentHubCatalogSynchronizer::class)->sync();
        $target = ExecutionTarget::query()->with(['account.provider', 'model'])->sole();

        $policy = LlmRoutingPolicy::query()->create([
            'document_type' => 'estimate',
            'purpose' => TaskPurpose::AttachedFull->value,
            'complexity_tier' => 'any',
            'priority' => 10,
            'model_id' => $target->model_id,
            'input_mode' => 'text',
            'is_active' => true,
        ]);

        $resolved = app(SmartTargetResolver::class)->resolveForCandidatePolicy(new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::AttachedFull,
        ), $policy);

        $example = seedRunnerExample('EST-RUN-HUB-001', 'Позиция 1. Монтаж 10 * 100 = 1000, НДС 220, Всего 1220.');
        $evalRun = EvalRun::factory()->create([
            'document_type' => 'estimate',
            'task' => 'extraction',
            'ci_status' => 'running',
            'finished_at' => null,
        ]);

        $rawOutput = json_encode(['estimates' => [runnerV2Estimate()]], JSON_THROW_ON_ERROR);
        $wire->respond(
            '/v1/jobs',
            json_encode(['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR),
            202,
            ['Content-Type' => 'application/json'],
            'POST',
            recordBody: true,
        );
        AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/result', [
            'job_id' => AgentHubFixtures::JOB,
            'status' => 'COMPLETED',
            'raw_output' => $rawOutput,
        ]);

        $receiptConfigured = false;
        DB::listen(static function ($query) use ($wire, $rawOutput, $resolved, &$receiptConfigured): void {
            if ($receiptConfigured || ! str_contains(strtolower($query->sql), 'insert into llm_async_operations')) {
                return;
            }
            $req = DB::table('llm_async_operations')
                ->selectRaw("physical_call_id, encode(request_sha256, 'hex') as request_hash")
                ->latest('created_at')
                ->first();
            if ($req === null) {
                return;
            }
            $receiptConfigured = true;
            AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB, [
                'job_id' => AgentHubFixtures::JOB,
                'status' => 'COMPLETED',
                'request_sha256' => $req->request_hash,
            ]);
            AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt', [
                'schema_version' => '1.0',
                'job_id' => AgentHubFixtures::JOB,
                'status' => 'COMPLETED',
                'request_sha256' => $req->request_hash,
                'idempotency_key' => $req->physical_call_id,
                'result_sha256' => hash('sha256', $rawOutput),
                'actual_account_id' => AgentHubFixtures::ACCOUNT,
                'provider' => 'gemini',
                'requested_model' => 'fixture-model',
                'requested_effort' => $resolved->pinnedContext->thinking['effort'] ?? 'high',
                'cost_confirmed' => true,
                'total_cost_usd' => '0.001000',
                'billing_mode' => 'metered_api',
                'attempts' => [[
                    'attempt_id' => '22222222-2222-4222-8222-222222222222',
                    'account_id' => AgentHubFixtures::ACCOUNT,
                    'cost_usd' => '0.001000',
                    'status' => 'COMPLETED',
                ]],
            ]);
        });

        $composed = new ComposedPrompt(
            systemPart: 'Извлеки смету.',
            rulesHash: hash('sha256', 'Извлеки смету.'),
            promptVersionSet: ['attached_full' => 1],
        );
        $predicted = app(LiveEvalPredictionGateway::class)->predictExtraction(
            $evalRun,
            $example,
            $resolved,
            $composed,
            'Позиция 1. Монтаж 10 * 100 = 1000, НДС 220, Всего 1220.',
        );

        $expectedReplayUuid = Uuid::uuid5(Uuid::NAMESPACE_URL, "eval-run:{$evalRun->id}:example:{$example->id}")->toString();
        $requestRow = DB::table('llm_provider_requests')->sole();
        $callRow = DB::table('llm_provider_calls')->sole();
        $asyncRow = DB::table('llm_async_operations')->sole();
        $reservation = DB::table('llm_budget_reservations')->sole();
        $receipts = $wire->receipts();
        $paths = array_column($receipts, 'path');
        $jobPost = collect($receipts)->firstWhere('path', '/v1/jobs');
        $jobPostBody = json_decode(base64_decode((string) ($jobPost['body_base64'] ?? ''), true) ?: '', associative: true, flags: JSON_THROW_ON_ERROR);

        expect($receiptConfigured)->toBeTrue()
            ->and($paths)->toContain('/v1/jobs')
            ->and($paths)->toContain('/v1/jobs/'.AgentHubFixtures::JOB.'/receipt')
            ->and($paths)->toContain('/v1/jobs/'.AgentHubFixtures::JOB.'/result')
            ->and($jobPostBody['max_cost_usd'] ?? null)->toBe('1.250000')
            ->and((string) $reservation->upper_bound)->toStartWith('1.250000')
            ->and((string) $reservation->settled_amount)->toStartWith('0.001000')
            ->and($predicted['cost_micros'])->toBe(1000)
            ->and($requestRow->replay_intent_id)->toBe($expectedReplayUuid)
            ->and($requestRow->state)->toBe('completed')
            ->and($callRow->receipt_state)->toBe('verified')
            ->and($callRow->outcome)->toBe('success')
            ->and($asyncRow->remote_status)->toBe('completed')
            ->and($reservation->state)->toBe('settled')
            ->and($predicted['estimates'][0]['passport']['tax_regime'])->toBe('osno_vat_22');
    } finally {
        $wire->stop();
        cleanStandaloneLlmRunnerState();
    }
});

test('StandaloneLlmCallRunner: возобновляет завершённый receipt и pending AgentHub 202 без повторной платной отправки', function (): void {
    $wire = new WireFixture;
    try {
        cleanStandaloneLlmRunnerState();
        Storage::fake('s3');
        $origin = CanonicalOrigin::fromUrl($wire->url('/')->reveal())->value();

        config(['llm.credentials.gemini_eval' => 'fixture-gemini-key']);

        $provider = Provider::query()->create([
            'code' => 'gemini',
            'driver' => 'gemini',
            'transport_kind' => 'direct_http',
            'base_url' => $origin,
            'is_active' => true,
            'connection_config' => [],
        ]);
        $model = LlmModel::query()->create([
            'model_key' => 'gemini-3-flash',
            'vendor' => 'gemini',
            'display_name' => 'Gemini 3 Flash',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low'],
            'default_effort' => 'low',
            'capabilities' => ['json_schema' => true, 'structured_output' => true],
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 100_000, 'output_per_1m' => 400_000],
            'is_active' => true,
            'sort_order' => 10,
        ]);
        $account = LlmAccount::query()->create([
            'provider_id' => $provider->id,
            'label' => 'gemini-resume-account',
            'budget_account_id' => 'llm_budget',
            'execution_via' => 'direct_api',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'credit_deposited_micros' => 50_000_000,
            'credential_key' => 'gemini_eval',
            'locally_enabled' => true,
            'is_available_remote' => true,
            'availability' => 'ready',
            'status' => 'active',
            'priority' => 10,
            'connection_config' => [],
        ]);
        ExecutionTarget::query()->create([
            'account_id' => $account->id,
            'model_id' => $model->id,
            'remote_model_id' => 'gemini-3-flash',
            'quota_group' => 'gemini_default',
            'allowed_efforts' => ['low'],
            'capabilities_override' => ['json_schema' => true, 'structured_output' => true],
            'availability' => 'ready',
            'locally_enabled' => true,
            'is_available_remote' => true,
            'priority' => 10,
        ]);
        $policy = LlmRoutingPolicy::query()->create([
            'document_type' => 'estimate',
            'purpose' => TaskPurpose::AttachedFull->value,
            'complexity_tier' => 'any',
            'priority' => 10,
            'model_id' => $model->id,
            'input_mode' => 'windowed_structured',
            'preferred_execution_via' => 'direct_api',
            'pinned_account_id' => $account->id,
            'is_active' => true,
        ]);

        $budget = app(FinancialReservationRepository::class);
        $budget->configureAccount('llm_budget', 'USD', 1, null, 'eval', 'resume test');
        $budget->openPeriod('llm_budget', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '50.00');

        $profile = new RequestProfile('provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('gemini'), [
            new SourceTargetDefinition('provider:gemini:eval', 'provider', CanonicalOrigin::fromUrl($origin), [$profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $targetId = (string) DB::table('prc_source_targets')->where('provider_key', 'gemini')->soleValue('id');
        ProxymaProviderFixtures::installTarget($targetId, $origin, 'gemini');
        app(AnalysisProviderConnections::class)->registerUrlPolicy($origin, $wire->policy());

        $example = seedRunnerExample('EST-RUN-RESUME-001', 'Позиция 1. Монтаж трубопровода 10 * 100 = 1000, Всего 1220.');
        $evalRun = EvalRun::factory()->create(['document_type' => 'estimate', 'task' => 'extraction', 'ci_status' => 'running', 'finished_at' => null]);

        $wire->respond(
            '/v1/models/gemini-3-flash:generateContent',
            json_encode([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode(['estimates' => [runnerV2Estimate()]], JSON_THROW_ON_ERROR)]]],
                    'finishReason' => 'STOP',
                ]],
                'modelVersion' => 'gemini-3-flash',
                'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 60, 'totalTokenCount' => 180],
            ], JSON_THROW_ON_ERROR),
            200,
            ['Content-Type' => 'application/json'],
            'POST',
        );

        $resolved = app(SmartTargetResolver::class)->resolveForCandidatePolicy(new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::AttachedFull,
        ), $policy);
        $composed = new ComposedPrompt('Извлеки смету.', hash('sha256', 'Извлеки смету.'), ['attached_full' => 1]);

        $gateway = app(LiveEvalPredictionGateway::class);
        $first = $gateway->predictExtraction($evalRun, $example, $resolved, $composed, 'Текст сметы');
        expect(count($wire->receipts()))->toBe(1);

        // Имитируем ретрай после падения между capture receipt и записью EvalResult:
        // повторный вызов декодирует сохранённый VerifiedReceipt и НЕ делает ни одного HTTP-запроса!
        $second = $gateway->predictExtraction($evalRun, $example, $resolved, $composed, 'Текст сметы');
        expect(count($wire->receipts()))->toBe(1)
            ->and(DB::table('llm_provider_calls')->count())->toBe(1)
            ->and(DB::table('llm_budget_reservations')->count())->toBe(1)
            ->and($second['estimates'])->toBe($first['estimates'])
            ->and($second['cost_micros'])->toBe($first['cost_micros']);
    } finally {
        $wire->stop();
        cleanStandaloneLlmRunnerState();
    }
});

test('StandaloneLlmCallRunner: возобновляет прерванную pending AgentHub 202 операцию без дубля POST /v1/jobs', function (): void {
    $wire = new WireFixture;
    try {
        cleanStandaloneLlmRunnerState();
        Storage::fake('s3');
        AgentHubFixtures::install($wire);
        config(['llm.agenthub.connections.default.poll_interval_seconds' => 1]);
        $origin = $wire->url('/')->origin->value();
        app(AnalysisProviderConnections::class)->registerUrlPolicy($origin, $wire->policy());

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 5, null, 'fixture', 'AgentHub pending resume test');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

        $catalog = AgentHubFixtures::catalog();
        $catalog['targets'][0] = array_replace($catalog['targets'][0], [
            'kind' => 'api',
            'provider' => 'gemini',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
            'pricing' => [
                'currency' => 'USD',
                'input_per_million_usd' => '1.00',
                'output_per_million_usd' => '8.00',
                'cached_input_per_million_usd' => '0.20',
                'max_cost_usd' => '1.250000',
            ],
        ]);
        AgentHubFixtures::json($wire, '/v1/catalog', $catalog);
        app(AgentHubCatalogSynchronizer::class)->sync();
        $target = ExecutionTarget::query()->with(['account.provider', 'model'])->sole();

        $policy = LlmRoutingPolicy::query()->create([
            'document_type' => 'estimate',
            'purpose' => TaskPurpose::AttachedFull->value,
            'complexity_tier' => 'any',
            'priority' => 10,
            'model_id' => $target->model_id,
            'input_mode' => 'windowed_structured',
            'is_active' => true,
        ]);
        $resolved = app(SmartTargetResolver::class)->resolveForCandidatePolicy(new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::AttachedFull,
        ), $policy);

        $example = seedRunnerExample('EST-RUN-HUB-PENDING', 'Позиция 1. Монтаж 10 * 100 = 1000, НДС 220, Всего 1220.');
        $evalRun = EvalRun::factory()->create(['document_type' => 'estimate', 'task' => 'extraction', 'ci_status' => 'running', 'finished_at' => null]);

        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        // Первый запуск падает на 500 при GET /receipt (до capture), оставляя pending операцию в БД.
        $wire->respond('/v1/jobs/'.AgentHubFixtures::JOB.'/receipt', 'upstream error', 500, ['Content-Type' => 'text/plain'], 'GET');

        $rawOutput = json_encode(['estimates' => [runnerV2Estimate()]], JSON_THROW_ON_ERROR);
        DB::listen(static function ($query) use ($wire): void {
            if (! str_contains(strtolower($query->sql), 'insert into llm_async_operations')) {
                return;
            }
            $req = DB::table('llm_async_operations')
                ->selectRaw("physical_call_id, encode(request_sha256, 'hex') as request_hash")
                ->latest('created_at')
                ->first();
            if ($req === null) {
                return;
            }
            AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB, [
                'job_id' => AgentHubFixtures::JOB,
                'status' => 'COMPLETED',
                'request_sha256' => $req->request_hash,
            ]);
        });

        $composed = new ComposedPrompt('Извлеки смету.', hash('sha256', 'Извлеки смету.'), ['attached_full' => 1]);
        $gateway = app(LiveEvalPredictionGateway::class);

        expect(fn () => $gateway->predictExtraction($evalRun, $example, $resolved, $composed, 'Текст сметы'))
            ->toThrow(OperationDenied::class, 'provider_result_unknown');

        // Теперь настраиваем /receipt и /result для успешного завершения и повторяем запрос:
        $req = DB::table('llm_async_operations')
            ->selectRaw("physical_call_id, encode(request_sha256, 'hex') as request_hash")
            ->sole();
        $wire->respond(
            '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt',
            json_encode([
                'schema_version' => '1.0',
                'job_id' => AgentHubFixtures::JOB,
                'status' => 'COMPLETED',
                'request_sha256' => $req->request_hash,
                'idempotency_key' => $req->physical_call_id,
                'result_sha256' => hash('sha256', $rawOutput),
                'actual_account_id' => AgentHubFixtures::ACCOUNT,
                'provider' => 'gemini',
                'requested_model' => 'fixture-model',
                'requested_effort' => $resolved->pinnedContext->thinking['effort'] ?? 'high',
                'cost_confirmed' => true,
                'total_cost_usd' => '0.001500',
                'billing_mode' => 'metered_api',
                'attempts' => [[
                    'attempt_id' => '55555555-5555-4555-8555-555555555555',
                    'account_id' => AgentHubFixtures::ACCOUNT,
                    'cost_usd' => '0.001500',
                    'status' => 'COMPLETED',
                ]],
            ], JSON_THROW_ON_ERROR),
            200,
            ['Content-Type' => 'application/json'],
            'GET',
            replace: true,
        );
        AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/result', ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED', 'raw_output' => $rawOutput]);

        $resumed = $gateway->predictExtraction($evalRun, $example, $resolved, $composed, 'Текст сметы');
        $jobPosts = array_values(array_filter($wire->receipts(), static fn (array $r): bool => $r['path'] === '/v1/jobs'));

        expect($jobPosts)->toHaveCount(1)
            ->and(DB::table('llm_provider_calls')->count())->toBe(1)
            ->and($resumed['cost_micros'])->toBe(1500);
    } finally {
        $wire->stop();
        cleanStandaloneLlmRunnerState();
    }
});

test('LiveEvalPredictionGateway: attached_document_dialogue загружает файл, шлёт attachment + canonical user instruction и отклоняет неподдерживаемые input_mode', function (): void {
    $wire = new WireFixture;
    try {
        cleanStandaloneLlmRunnerState();
        Storage::fake('s3');
        AgentHubFixtures::install($wire);
        config(['llm.agenthub.connections.default.poll_interval_seconds' => 1]);
        $origin = $wire->url('/')->origin->value();
        app(AnalysisProviderConnections::class)->registerUrlPolicy($origin, $wire->policy());

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 5, null, 'fixture', 'AgentHub attached dialogue test');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');

        $catalog = AgentHubFixtures::catalog();
        $catalog['targets'][0] = array_replace($catalog['targets'][0], [
            'kind' => 'api',
            'provider' => 'gemini',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'capabilities' => [
                'schema_mode' => 'native_inline',
                'normalized_files' => true,
                'supports_attachments' => true,
                'enforces_output_token_cap' => true,
            ],
            'pricing' => [
                'currency' => 'USD',
                'input_per_million_usd' => '1.00',
                'output_per_million_usd' => '8.00',
                'cached_input_per_million_usd' => '0.20',
                'max_cost_usd' => '1.250000',
            ],
        ]);
        AgentHubFixtures::json($wire, '/v1/catalog', $catalog);
        app(AgentHubCatalogSynchronizer::class)->sync();
        $target = ExecutionTarget::query()->with(['account.provider', 'model'])->sole();

        $attachedPolicy = LlmRoutingPolicy::query()->create([
            'document_type' => 'estimate',
            'purpose' => TaskPurpose::AttachedFull->value,
            'complexity_tier' => 'any',
            'priority' => 10,
            'model_id' => $target->model_id,
            'input_mode' => 'attached_document_dialogue',
            'is_active' => true,
        ]);
        $unsupportedPolicy = LlmRoutingPolicy::query()->create([
            'document_type' => 'estimate',
            'purpose' => TaskPurpose::AttachedFull->value,
            'complexity_tier' => 'any',
            'priority' => 20,
            'model_id' => $target->model_id,
            'input_mode' => 'whole_pdf_interactions',
            'is_active' => true,
        ]);

        $resolvedAttached = app(SmartTargetResolver::class)->resolveForCandidatePolicy(new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::AttachedFull,
        ), $attachedPolicy);
        $resolvedUnsupported = app(SmartTargetResolver::class)->resolveForCandidatePolicy(new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::AttachedFull,
        ), $unsupportedPolicy);

        $fixture = Fixture::factory()->create(['code' => 'EST-ATTACH-001', 'source_format' => 'pdf']);
        $pdfBytes = '%PDF-1.4 sample estimate binary';
        $version = DocumentVersion::factory()->create([
            'filename' => 'smeta.pdf',
            'extension' => 'pdf',
            'disk' => 's3',
            'storage_path' => 'documents/eval/smeta.pdf',
            'size_bytes' => strlen($pdfBytes),
            'content_hash' => hash('sha256', $pdfBytes),
        ]);
        Storage::disk('s3')->put('documents/eval/smeta.pdf', $pdfBytes);
        $example = DatasetExample::factory()->create([
            'document_version_id' => $version->id,
            'fixture_id' => $fixture->id,
            'task' => 'extraction',
            'source' => GoldSource::Deterministic->value,
            'gold' => ['estimates' => [runnerV2Estimate()]],
        ]);
        $evalRun = EvalRun::factory()->create(['document_type' => 'estimate', 'task' => 'extraction', 'ci_status' => 'running', 'finished_at' => null]);

        $uploadedFileId = '33333333-3333-4333-8333-333333333333';
        AgentHubFixtures::json($wire, '/v1/files', [
            'id' => $uploadedFileId,
            'filename' => 'document.pdf',
            'bytes' => strlen($pdfBytes),
            'sha256' => hash('sha256', $pdfBytes),
        ], 201, 'POST');

        $rawOutput = json_encode(['estimates' => [runnerV2Estimate()]], JSON_THROW_ON_ERROR);
        $wire->respond(
            '/v1/jobs',
            json_encode(['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR),
            202,
            ['Content-Type' => 'application/json'],
            'POST',
            recordBody: true,
        );
        AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/result', ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED', 'raw_output' => $rawOutput]);

        DB::listen(static function ($query) use ($wire, $rawOutput, $resolvedAttached): void {
            if (! str_contains(strtolower($query->sql), 'insert into llm_async_operations')) {
                return;
            }
            $req = DB::table('llm_async_operations')
                ->selectRaw("physical_call_id, encode(request_sha256, 'hex') as request_hash")
                ->latest('created_at')
                ->first();
            if ($req === null) {
                return;
            }
            AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB, ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED', 'request_sha256' => $req->request_hash]);
            AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt', [
                'schema_version' => '1.0',
                'job_id' => AgentHubFixtures::JOB,
                'status' => 'COMPLETED',
                'request_sha256' => $req->request_hash,
                'idempotency_key' => $req->physical_call_id,
                'result_sha256' => hash('sha256', $rawOutput),
                'actual_account_id' => AgentHubFixtures::ACCOUNT,
                'provider' => 'gemini',
                'requested_model' => 'fixture-model',
                'requested_effort' => $resolvedAttached->pinnedContext->thinking['effort'] ?? 'high',
                'cost_confirmed' => true,
                'total_cost_usd' => '0.002000',
                'billing_mode' => 'metered_api',
                'attempts' => [[
                    'attempt_id' => '44444444-4444-4444-8444-444444444444',
                    'account_id' => AgentHubFixtures::ACCOUNT,
                    'cost_usd' => '0.002000',
                    'status' => 'COMPLETED',
                ]],
            ]);
        });

        $canonicalUser = 'Разбери прикреплённую смету в /workspace и верни JSON.';
        $composed = new ComposedPrompt(
            systemPart: 'Системная инструкция attached_full.',
            rulesHash: hash('sha256', 'Системная инструкция attached_full.'),
            promptVersionSet: ['extraction:attached_full' => 1],
            attachedUserInstruction: $canonicalUser,
        );

        $gateway = app(LiveEvalPredictionGateway::class);
        $predicted = $gateway->predictExtraction($evalRun, $example, $resolvedAttached, $composed, 'ИГНОРИРУЕМЫЙ_ТЕКСТ');

        $receipts = $wire->receipts();
        $jobPost = collect($receipts)->firstWhere('path', '/v1/jobs');
        $jobBody = json_decode(base64_decode((string) ($jobPost['body_base64'] ?? ''), true) ?: '', associative: true, flags: JSON_THROW_ON_ERROR);
        $asyncRow = DB::table('llm_async_operations')->sole();

        expect(array_column($receipts, 'path'))->toContain('/v1/files')
            ->and($jobBody['attachments'] ?? null)->toBe([['file_id' => $uploadedFileId, 'role' => 'document']])
            ->and($jobBody['messages'][1]['content'] ?? null)->toBe($canonicalUser)
            ->and($jobBody['response_format']['json_schema']['name'] ?? null)->toBe('agelto_estimates_v1')
            ->and($asyncRow->remote_file_id)->toBe($uploadedFileId)
            ->and($predicted['cost_micros'])->toBe(2000);

        expect(fn () => $gateway->predictExtraction($evalRun, $example, $resolvedUnsupported, $composed, 'Текст'))
            ->toThrow(OperationDenied::class, 'eval_unsupported_input_mode:whole_pdf_interactions');
    } finally {
        $wire->stop();
        cleanStandaloneLlmRunnerState();
    }
});

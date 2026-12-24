<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentExtractionCompleted;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Enums\Procurement\Process\Core\AccountingRole;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\RunWorkRelation;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Resource;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Ai\VerificationContextBuilder;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\ControLlm\AgentHub\ExecutionTargetSnapshot;
use App\Services\Procurement\Extraction\Legacy\AttachedWorkRecovery;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\ReferenceBundle;
use App\Services\Procurement\Extraction\Orchestration\Repair\RepairBudget;
use App\Services\Procurement\Extraction\Orchestration\Repair\WindowRepairPlanner;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderRecoveryResolver;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubPolling;
use App\Services\Procurement\Extraction\Provider\PreparedReference;
use App\Services\Procurement\Extraction\Publication\EstimatePublisher;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Process\Daemons\FeederDaemon;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Opis\JsonSchema\CompliantValidator;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\PublicationRuntimeFixtures;
use Tests\Support\Procurement\ExtractionFixture;
use Tests\TestCase;
use Webmozart\Assert\Assert;

// Do not try to speed this file up: profiled at ~65 s, of which ~9 s is real HTTP to the local wire fixture,
// ~14 s is 117k DB queries of the real pipeline and ~10 s is baseline restore; no single hot spot is left.
pest()->group('analysis-execution', 'provider-and-worker-recovery', 'structured-extraction-contract');

/** @return list<string> */
function agentHubRequestPaths(WireFixture $wire): array
{
    return array_map(static fn (array $receipt): string => Assert::string($receipt['path'] ?? null), $wire->receipts());
}

/** @return array{AnalysisRunSnapshot, WorkId, ExecutionTarget} */
function launchAgentHubDialogue(WireFixture $wire, AnalysisRunSnapshot $basis, bool $metered = false, string $maxCostUsd = '1.250000'): array
{
    AgentHubFixtures::install($wire);
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'изолированный тест');
    $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', $metered ? '2.00' : '0');
    $catalog = AgentHubFixtures::catalog();
    if ($metered) {
        $catalog['targets'] = Assert::isArray($catalog['targets'] ?? null);
        $catalog['targets'][0] = array_replace(Assert::isArray($catalog['targets'][0] ?? null), [
            'kind' => 'api', 'provider' => 'gemini', 'billing_mode' => 'metered_api', 'billing_tier' => 'paid_standard',
            'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true, 'enforces_output_token_cap' => true],
            'pricing' => ['currency' => 'USD', 'input_per_million_usd' => '1.00', 'output_per_million_usd' => '8.00',
                'cached_input_per_million_usd' => '0.20', 'max_cost_usd' => $maxCostUsd],
        ]);
    }
    AgentHubFixtures::json($wire, '/v1/catalog', $catalog);
    app(AgentHubCatalogSynchronizer::class)->sync();
    $target = ExecutionTarget::query()->sole();
    $id = storedDialogueCandidate($basis, $target, 'low');
    $run = app(AnalysisRepository::class)->getRun($id);
    $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $id->value)->soleValue('id'))));

    return [$run, $work, $target];
}

function storedDialogueContext(ExecutionTarget $target, string $effort): PinnedLlmContext
{
    $snapshot = ExecutionTargetSnapshot::select($target, $effort, true);
    $hub = AgeltoAgentHubConnection::configured($snapshot->connectionId);

    return $snapshot->context($hub->account, $hub->origin, AnalysisInputMode::AttachedDocumentDialogue->value, AttachedEstimateContract::snapshot());
}

// Только фикстура исторического задания. Производственный запуск создаёт ExtractionWindowInput.
function storedDialogueCandidate(AnalysisRunSnapshot $basis, ExecutionTarget $target, string $effort): ProcessUuid
{
    $id = ProcessUuid::random();
    $original = $basis->recipe;
    $recipe = new AnalysisRecipe($original->preparationHash, AnalysisRecipe::LEGACY_ATTACHED_ANALYZER, $original->tasks,
        storedDialogueContext($target, $effort), $original->coverage, $original->currency, $original->locale, $original->screening, $original->arithmetic);
    $run = new AnalysisRunSnapshot($id, $basis->documentVersionId, $basis->representationId, $basis->representationHash, $recipe,
        1, $basis->expectedDocumentHeadGeneration, $basis->expectedAnalysisGeneration, 'legacy-candidate', source: $basis->source,
        runRole: AnalysisRunRole::Candidate, inputMode: AnalysisInputMode::AttachedDocumentDialogue, basisRunId: $basis->id);
    app(ProcessTransaction::class)->run(function () use ($id, $run): void {
        $documentId = DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('document_id');
        app(AnalysisRepository::class)->startCandidateLocked(Assert::positiveInteger($documentId), $run);
        $runs = app(RunStoreRepository::class);
        $runs->storeRun($id, RunKind::Manual, 'candidate:'.$id->value, null,
            new VersionedPayload('{"pipeline":"analysis"}', 1), null, ProcessUuid::random(), ProcessUuid::random());
        $works = app(WorkStoreRepository::class);
        $work = new WorkId(ProcessUuid::random());
        $works->storeWork(new StoreWorkData($work, new DocumentExtractionInput($id, $run->recipe->hash), $run->expectedAnalysisGeneration,
            null, 'manual', null, $id, 100, ProcessUuid::random(), ProcessUuid::random()));
        $works->linkRun($id, $work, RunWorkRelation::Created, AccountingRole::Required);
        $runs->completeCreatedRunLocked($id, ProcessUuid::random(), ProcessUuid::random());
    });

    return $id;
}

// Воспроизводим границу сбоя после сохранения старого переспроса и погашения первой квитанции.
function storedDialogueRetry(AnalysisRunSnapshot $run, ExecutionLease $lease, string $raw, string $jobId, ?string $secondAccount): ExecutionLease
{
    $context = app(ExecutionContextFactory::class)->open($lease);
    $hub = app(AgentHubAsyncGeneration::class);
    $receipt = $hub->resume($run, $context, $lease->inputHash)
        ?? throw new LogicException('Нет первичной квитанции для восстановления.');
    $upload = Assert::isInstanceOf($lease->checkpoint?->stageProgress, AttachedDocumentUpload::class);
    $requests = app(AnalysisRequestRepository::class);
    if ($secondAccount !== null) {
        $second = ExecutionTarget::query()->whereHas('account', fn ($query) => $query->where('remote_account_id', $secondAccount))->sole();
        expect($requests->authorizeSecondOpinion($run->id, 'extraction', $lease->workId->value->value))->toBeTrue();
        $requests->storeWorkEscalatedContext($lease->workId, 'extraction_second_opinion', storedDialogueContext($second, 'medium'));
    }
    $context->checkpoint(new AttachedDocumentUpload(
        $upload->fileId, $upload->sourceHash, reaskCount: 1, primaryCostUsd: $receipt->assessment->cost ?? '0.00000000',
        previousJobId: $jobId, pendingCanonicalJson: $raw,
        pendingRepairPayload: $secondAccount !== null ? ['issues' => []] : ['attempt' => 1, 'targets' => [
            ['estimate_ordinal' => 1, 'section_id' => 'Раздел 1', 'section_identity' => 'Раздел 1', 'anomalous_row_indexes' => [2]],
        ]], escalationMode: $secondAccount === null ? null : 'second_opinion',
    ));
    $hub->consumeSettledLinkage($context, $receipt);

    return $context->lease();
}

/** @return array{AnalysisRunSnapshot, WorkId, ExecutionLease} */
function agentHubDialogueWork(WireFixture $wire): array
{
    [, $lease, $input, $window] = PublicationRuntimeFixtures::ready();
    app(WorkFinalizer::class)->finish($lease, app(PublicationHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease)));
    [$run, $work] = launchAgentHubDialogue($wire, $window->run);

    return [$run, $work, FinalizeFixtures::running($work)];
}

function agentHubDialogueUpload(WireFixture $wire, AnalysisRunSnapshot $run): string
{
    $original = DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('filename');
    $ext = preg_replace('/[^a-zA-Z0-9]+/', '', pathinfo(Assert::string($original), PATHINFO_EXTENSION));
    $filename = $ext === '' ? 'document' : 'document.'.$ext;
    AgentHubFixtures::json($wire, '/v1/files', ['id' => AgentHubFixtures::FILE, 'bytes' => strlen('fixture source'), 'filename' => $filename], 201, 'POST');

    return $filename;
}

function agentHubDialogueExtract(AnalysisRunSnapshot $run, ExecutionLease $lease): StageOutcome
{
    return app(ExtractionHandler::class)->execute(new DocumentExtractionInput($run->id, $run->recipe->hash), app(ExecutionContextFactory::class)->open($lease));
}

/** @return array<string, mixed> */
function agentHubV2Passport(): array
{
    return [
        'estimate_type' => 'local_estimate',
        'reference' => null,
        'target' => null,
        'form_variant' => null,
        'calc_method' => null,
        'tax_regime' => null,
        'vat_rate' => null,
        'input_vat_compensation_amount' => null,
        'base_year' => null,
        'price_level' => null,
        'regulatory_base' => null,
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
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function agentHubV2Row(array $overrides): array
{
    return [
        'row_index' => 1,
        'row_type' => 'item',
        'source_position_number' => null,
        'code' => null,
        'name' => 'Монтаж',
        'unit' => null,
        'quantity' => null,
        'is_deductible' => false,
        'unit_price_base' => null,
        'unit_price_curr' => null,
        'index_code' => null,
        'index_value' => null,
        'total_price_base' => null,
        'total_price_curr' => null,
        'work_type_name' => null,
        'vor_formula' => null,
        'vor_project_link' => null,
        'equipment_costs' => null,
        'modifiers' => [],
        'ks3_amounts' => null,
        'quality' => null,
        'source_location' => 'A1',
        'resources' => [],
        ...$overrides,
    ];
}

/**
 * @param  array{rows?: list<array<string, mixed>>, ...<string, mixed>}  $overrides
 * @return array{rows: list<array<string, mixed>>, ...}
 */
function agentHubV2Estimate(array $overrides = []): array
{
    return [
        'ordinal' => 1,
        'estimate_number' => null,
        'currency' => 'RUB',
        'source_sheet_name' => null,
        'source_row_start' => null,
        'source_row_end' => null,
        'source_page_start' => null,
        'source_page_end' => null,
        'total_amount' => null,
        'passport' => agentHubV2Passport(),
        'rows' => [agentHubV2Row([])],
        'totals' => [],
        ...$overrides,
    ];
}

/** @return array{usage: array<string, int|list<string>>, attempts: array{array{usage: array<string, int|list<string>>, ...}}, total_cost_usd: string, ...} */
function agentHubDialogueReceipt(string $physical, string $requestHash, string $raw): array
{
    return [
        'schema_version' => '1.0', 'job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED', 'request_sha256' => $requestHash,
        'idempotency_key' => $physical, 'result_sha256' => hash('sha256', $raw),
        'actual_account_id' => AgentHubFixtures::ACCOUNT, 'provider' => 'agy', 'requested_model' => 'fixture-model',
        'requested_effort' => 'low', 'cost_confirmed' => true, 'total_cost_usd' => '0.000000', 'billing_mode' => 'subscription_quota',
        'usage' => AgentHubFixtures::documentUsage(),
        'resolved_route' => 'fixture', 'reported_model' => 'fixture-model',
        'created_at' => '2026-11-28T14:30:00Z', 'finished_at' => '2026-11-28T14:30:20Z',
        'attempts' => [[
            'attempt_id' => ProcessUuid::random()->value, 'account_id' => AgentHubFixtures::ACCOUNT, 'cost_usd' => '0.000000',
            'attempt_number' => 1, 'call_index' => 0, 'is_repair' => false, 'status' => 'SUCCEEDED',
            'usage' => AgentHubFixtures::documentUsage(),
        ]],
    ];
}

test('разбор вложения восстанавливает потерянный ответ постановки и использует локальную квитанцию после истечения результата', function (string $case): void {
    $metered = $case === 'metered';
    $valid = $case === 'valid' || $metered;
    $expectedSpent = $metered ? '0.55000000' : '0.00000000';
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));
        $basis = $window->run;
        $before = DB::table('prc_document_versions')->where('id', $basis->documentVersionId)->sole();
        $review = DB::table('prc_ai_analyses')->where('analysis_run_id', $basis->id->value)->sole();
        [$run, $work, $target] = launchAgentHubDialogue($wire, $basis, $metered);
        $id = $run->id;
        $extract = static fn (ExecutionLease $lease) => agentHubDialogueExtract($run, $lease);
        $lease = FinalizeFixtures::running($work);
        $reservationCount = DB::table('llm_budget_reservations')->count();
        $filename = agentHubDialogueUpload($wire, $run);
        if ($valid) {
            $wire->respond('/v1/jobs', '', 202, method: 'POST', drop: true, recordBody: true);
        } else {
            $wire->respond('/v1/jobs', json_encode(['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR),
                202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        }
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $outcome = $extract($lease);
        expect(Assert::isInstanceOf($outcome, StageDeferred::class)->reason->value)->toBe('waiting_remote_job');
        $operation = DB::table('llm_async_operations')->sole();
        Assert::string($operation->physical_call_id);
        $physical = $operation->physical_call_id;
        $job = AgentHubFixtures::JOB;
        $submit = collect($wire->receipts())->firstWhere('path', '/v1/jobs');
        expect(array_change_key_case(Assert::isArray($submit['headers'] ?? null))['idempotency-key'] ?? null)->toBe($physical)
            ->and(DB::table('llm_provider_calls')->where('physical_call_id', $physical)->soleValue('receipt_state'))->toBe('pending')
            ->and($operation->remote_job_id)->toBe($valid ? null : $job)
            ->and(DB::table('llm_budget_reservations')->count())->toBe($reservationCount + 1);

        $body = ExtractionFixture::requestBody($submit);
        $schema = CanonicalJson::decodeObject(Assert::string(file_get_contents(base_path('tests/Fixtures/Llm/agenthub_job_request.v1.schema.json'))));
        $validator = new CompliantValidator;
        expect($validator->validate($body, $schema)->isValid())->toBeTrue();
        expect(ExtractionFixture::field($body, 'target.account_id'))->toBe(AgentHubFixtures::ACCOUNT)
            ->and(ExtractionFixture::field($body, 'target.reasoning_effort'))->toBe('low')->and(ExtractionFixture::field($body, 'target.failover_policy'))->toBe('none')
            ->and(ExtractionFixture::field($body, 'attachments.0.file_id'))->toBe(AgentHubFixtures::FILE)
            ->and($body->allow_paid_fallback)->toBeFalse()
            ->and(ExtractionFixture::field($body, 'messages.0.role'))->toBe('system')
            ->and(ExtractionFixture::field($body, 'messages.0.content'))->toBe(Assert::string($run->recipe->llm->options['attached_system'] ?? null))
            ->and(ExtractionFixture::field($body, 'messages.1.role'))->toBe('user')
            ->and(ExtractionFixture::field($body, 'messages.1.content'))->toBe(Assert::string($run->recipe->llm->options['attached_user'] ?? null))
            ->and(ExtractionFixture::field($body, 'messages.1.content'))->toContain('/workspace');
        $period = DB::table('llm_budget_periods')->where('account_id', 'agenthub-fixture');
        if ($metered) {
            expect($body->max_cost_usd)->toBe('1.250000')
                ->and($period->soleValue('reserved'))->toBe('1.25000000')
                ->and($period->soleValue('spent'))->toBe('0.00000000');
        }
        $bodyHash = CanonicalJson::hash(['dialogue' => $body, 'inline_files' => null, 'max_tokens' => null]);
        $requestHash = CanonicalJson::hash(['attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => $bodyHash, 'history' => null]);
        $meta = ['job_id' => $job, 'status' => 'COMPLETED', 'request_sha256' => $requestHash];
        $lookup = '/v1/jobs/by-idempotency/'.$physical;
        AgentHubFixtures::json($wire, $lookup, $meta);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$job, $meta);
        $raw = $case !== 'json' ? json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => $case === 'grand' ? '999.00' : '200.00',
            'source_sheet_name' => 'Смета',
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел', 'source_location' => 'Смета!A1']),
                agentHubV2Row([
                    'row_index' => 2,
                    'row_type' => 'item',
                    'name' => 'Монтаж',
                    'source_location' => 'Смета!A2',
                    'quantity' => '2',
                    'unit' => '100 м2',
                    'unit_price_curr' => '100.00',
                    'total_price_curr' => $case === 'item' ? '999.00' : '200.00',
                    'resources' => [[
                        'resource_type' => 'equipment',
                        'code' => null,
                        'name' => 'Оборудование',
                        'unit' => '100 м2',
                        'quantity' => null,
                        'is_deductible' => false,
                        'price_base' => null,
                        'price_curr' => null,
                        'index_code' => null,
                        'index_value' => null,
                        'transport_cost' => null,
                        'zsr_cost' => null,
                    ]],
                ]),
            ],
            'totals' => [[
                'node_id' => 'total',
                'parent_id' => null,
                'label' => $case === 'subtotal' ? 'Итого по позициям' : 'Итого',
                'kind' => null,
                'rate' => null,
                'value' => $case === 'subtotal' ? '999.00' : '200.00',
                'chapter_number' => null,
                'source_location' => 'Смета!F3',
            ]],
        ])]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : '{"estimates":[';
        $output = $raw;
        if ($case !== 'json') {
            $parsed = CanonicalJson::encode(json_decode($raw, flags: JSON_THROW_ON_ERROR));
            expect(hash('sha256', $parsed))->not->toBe(hash('sha256', $raw));
            $output = json_decode($parsed, flags: JSON_THROW_ON_ERROR);
        }
        $receipt = agentHubDialogueReceipt($physical, $requestHash, $raw);
        if ($case === 'valid') {
            $receiptSchema = CanonicalJson::decodeObject(Assert::string(file_get_contents(base_path('tests/Fixtures/Llm/agenthub_terminal_receipt.v1.schema.json'))));
            expect($validator->validate(json_decode(json_encode($receipt, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR), $receiptSchema)->isValid())->toBeTrue();
        }
        if ($case === 'no_telemetry') {
            unset(
                $receipt['usage']['tool_calls_count'],
                $receipt['usage']['read_attachment_ids'],
                $receipt['attempts'][0]['usage']['tool_calls_count'],
                $receipt['attempts'][0]['usage']['read_attachment_ids'],
            );
        } elseif ($case === 'zero_tools') {
            $receipt['usage']['tool_calls_count'] = 0;
        } elseif ($case === 'wrong_document') {
            $receipt['usage']['read_attachment_ids'] = [ProcessUuid::random()->value];
        }
        if ($metered) {
            unset($receipt['usage']['tool_calls_count'], $receipt['usage']['read_attachment_ids'], $receipt['attempts'][0]['usage']);
            $receipt['provider'] = 'gemini';
            $receipt['billing_mode'] = 'metered_api';
            $receipt['total_cost_usd'] = $expectedSpent;
            $receipt['attempts'][0]['status'] = 'VALIDATION_FAILED';
            $receipt['attempts'][0]['cost_usd'] = '0.340000';
            $receipt['attempts'][] = ['attempt_id' => ProcessUuid::random()->value, 'account_id' => AgentHubFixtures::ACCOUNT,
                'status' => 'SUCCEEDED', 'cost_usd' => '0.210000'];
        }
        AgentHubFixtures::json($wire, '/v1/jobs/'.$job.'/receipt', $receipt);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$job.'/result', ['job_id' => $job, 'status' => 'COMPLETED',
            'raw_output' => $case === 'digest' ? $raw.' ' : $raw, 'output' => $output]);
        $wire->respond('/v1/jobs/'.$job.'/result', 'gone', 410);

        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        if ($valid) {
            app(AgentHubCatalogSynchronizer::class)->sync(catalogPayload: [
                'revision' => 2,
                'observed_at' => '2026-11-28T14:31:00Z',
                'targets' => [],
            ]);
            expect($target->fresh()?->is_available_remote)->toBeFalse();
            // A worker can disappear before persisting the delivery outcome.
            FinalizeFixtures::expire($work);
            expect($recovery->recoverExpiredRunning())->toBe(1);
            $lease = FinalizeFixtures::running($work);
            expect(Assert::isInstanceOf($lease->checkpoint?->providerRecoveryPlan, ProviderRecoveryPlan::class)->mode)->toBe(ProviderRecoveryMode::ResumeAsyncOperation);
        } else {
            $finish($lease, $outcome);
            $lease = FinalizeFixtures::rerun($work);
        }
        AgentHubFixtures::tickRemote($physical);
        $finish($lease, $extract($lease));
        $lease = FinalizeFixtures::rerun($work);
        DB::table('llm_async_operations')->where('physical_call_id', $physical)
            ->update(['deadline_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        AgentHubFixtures::tickRemote($physical);
        $outcome = $extract($lease);
        expect(DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('terminal_receipt_body'))->not->toBeNull();
        if ($case === 'digest') {
            // HTTP 200 /result с неверным хешем не записывает необратимый receipt(null), а откладывает повтор до 410 Gone.
            expect($outcome)->toBeInstanceOf(StageDeferred::class)
                ->and(DB::table('llm_provider_calls')->where('physical_call_id', $physical)->soleValue('receipt_state'))->toBe('pending');
            $finish($lease, $outcome);
            $lease = FinalizeFixtures::rerun($work);
            AgentHubFixtures::tickRemote($physical);
            $outcome = $extract($lease);
        }
        $call = DB::table('llm_provider_calls')->where('physical_call_id', $physical)->sole();
        expect($call->receipt_state)->toBe('verified')
            ->and(Storage::disk(Assert::string($call->receipt_disk))->exists(Assert::string($call->receipt_key)))->toBeTrue()
            ->and(DB::table('llm_budget_reservations')->count())->toBe($reservationCount + 1)
            ->and(DB::table('llm_budget_reservations')->where('id', $call->reservation_id)->soleValue('settled_amount'))->toBe($expectedSpent)
            ->and($period->soleValue('reserved'))->toBe('0.00000000')
            ->and($period->soleValue('spent'))->toBe($expectedSpent);

        if (in_array($case, ['json', 'digest', 'no_telemetry', 'zero_tools', 'wrong_document'], true)) {
            expect($finish($lease, $outcome)->state?->value)->toBe('blocked')
                ->and(array_count_values(agentHubRequestPaths($wire))['/v1/jobs'] ?? 0)->toBe(1)
                ->and(DB::table('prc_process_work')->where('analysis_run_id', $id->value)->where('stage', 'publication')->exists())->toBeFalse()
                ->and(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('reason_code'))->toBe('ai_response_invalid')
                ->and(DB::table('prc_analysis_llm_requests')->where('work_id', $work->value->value)->where('recovery_active', true)->count())->toBe(0)
                ->and(ExtractionFixture::field(CanonicalJson::decodeAssocObject(Assert::string(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('checkpoint'))), 'provider_recovery_plan'))->toBe(['variant' => 'none'])
                ->and(DB::table('prc_analysis_document_results')->where('analysis_run_id', $id->value)->exists())->toBeFalse()
                ->and(Estimate::query()->where('analysis_run_id', $id->value)->exists())->toBeFalse();

            return;
        }

        if (in_array($case, ['item', 'subtotal', 'grand'], true)) {
            expect($finish($lease, $outcome)->state?->value)->toBe('succeeded');
            $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $id->value)->where('stage', 'publication')->soleValue('id'))));
            $pubLease = FinalizeFixtures::running($publication);
            $published = $finish($pubLease, $publish(new PublicationInput($id, $run->recipe->hash, 1), $open($pubLease)));
            if ($case !== 'item') {
                // Подытог или общий итог 999 при сумме позиций 200 означает потерю стоимости.
                expect($published->state?->value)->toBe('blocked')
                    ->and(DB::table('prc_process_work')->where('id', $publication->value->value)->soleValue('reason_code'))->toBe('extraction_incomplete')
                    ->and(Estimate::query()->where('analysis_run_id', $id->value)->exists())->toBeFalse()
                    ->and(DB::table('prc_document_versions')->where('id', $basis->documentVersionId)->soleValue('published_analysis_run_id'))->toBe($before->published_analysis_run_id);

                return;
            }
            expect($published->state?->value)->toBe('succeeded');
            $flagged = Estimate::query()->where('analysis_run_id', $id->value)->sole();
            $flaggedNotes = CanonicalJson::decodeAssocObject((string) $flagged->validation_notes);
            expect($flagged->validation_status)->toBe('arithmetic_discrepancy_flagged')
                ->and($flaggedNotes['reask_reason'] ?? null)->toBe('discrepancy_ratio_exceeded')
                ->and($flaggedNotes['diagnostic_codes'] ?? [])->not->toBe([]);

            return;
        }

        AgentHubFixtures::tickRemote($physical);
        $exchange = app(AgentHubNetwork::class)->forExecution(AgeltoAgentHubConnection::configured('default'), $open($lease), $run);
        expect(app(AgeltoAgentHubClient::class)->getResult($exchange, $job)->status())->toBe(410);
        FinalizeFixtures::expire($work);
        expect($recovery->recoverExpiredRunning())->toBe(1);
        $lease = FinalizeFixtures::running($work);
        expect($finish($lease, $extract($lease))->state?->value)->toBe('succeeded');
        $paths = agentHubRequestPaths($wire);
        expect(array_count_values($paths)['/v1/jobs'] ?? 0)->toBe(1)
            ->and(array_count_values($paths)[$lookup] ?? 0)->toBe(1)
            ->and(array_count_values($paths)['/v1/jobs/'.$job.'/result'] ?? 0)->toBe(2);

        $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $id->value)->where('stage', 'publication')->soleValue('id'))));
        $lease = FinalizeFixtures::running($publication);
        expect($finish($lease, $publish(new PublicationInput($id, $run->recipe->hash, 1), $open($lease)))->state?->value)->toBe('succeeded');
        $document = DB::table('prc_analysis_document_results')->where('analysis_run_id', $id->value)
            ->selectRaw("remote_job_id, coverage_verified, encode(output_hash, 'hex') AS output_sha256")->sole();
        $estimate = Estimate::query()->where('analysis_run_id', $id->value)->sole();
        expect($document->remote_job_id)->toBe($job)->and($document->coverage_verified)->toBeFalse()
            ->and($document->output_sha256)->toBe(hash('sha256', $raw))
            ->and($estimate->getAttribute('rows_expected'))->toBeNull()->and($estimate->rows_extracted)->toBe(1)
            ->and($estimate->validation_status)->toBe('valid_unverified_coverage')
            ->and($estimate->getAttribute('analysis_provenance_schema_version'))->toBe(2);
        $item = DB::table('prc_estimate_items')->where('estimate_id', $estimate->id)->sole();
        $resource = Resource::query()->where('item_id', $item->id)->sole();
        expect(CanonicalJson::decodeAssocObject(Assert::string($item->analysis_provenance))['source_location'] ?? null)->toBe('Смета!A2')
            ->and([$item->unit_base, $item->unit_multiplier])->toBe(['м2', '100'])
            ->and($resource->resource_type)->toBe(ResourceType::Equipment)
            ->and([$resource->getAttribute('unit_base'), $resource->getAttribute('unit_multiplier')])->toBe(['м2', '100.000000']);
        $after = DB::table('prc_document_versions')->where('id', $basis->documentVersionId)->sole();
        expect([$after->published_analysis_run_id, $after->current_analysis_run_id, $after->analysis_generation])
            ->toBe([$before->published_analysis_run_id, $before->current_analysis_run_id, $before->analysis_generation])
            ->and(DB::table('prc_ai_analyses')->where('analysis_run_id', $basis->id->value)->sole())->toEqual($review)
            ->and(app(AnalysisRunReadRepository::class)->query()->whereKey($id->value)->sole()->publication_status)->toBe('published');
        app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(ProcessUuid::random()->value,
            $basis->documentVersionId, $id->value, 1));
        expect(Estimate::query()->primary()->whereKey($estimate->id)->exists())->toBeTrue();
    } finally {
        $wire->stop();
    }
})->with([
    'точные байты JSON с отступами при потере 202' => 'valid',
    'API-цель резервирует лимит задания и списывает сумму всех попыток' => 'metered',
    'нет телеметрии последнего запуска CLI' => 'no_telemetry',
    'CLI не вызывал инструменты' => 'zero_tools',
    'CLI прочитал другое вложение' => 'wrong_document',
    'повреждённый JSON' => 'json',
    'неверный хеш исходного результата' => 'digest',
    'неверная сумма позиции' => 'item',
    'неверный итог по позициям' => 'subtotal',
    'неверный общий итог' => 'grand',
]);

test('сверяет финансовую квитанцию принятого задания после закрытия работы', function (bool $cancelled): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        expect(agentHubDialogueExtract($run, $lease))->toBeInstanceOf(StageDeferred::class);
        $operation = DB::table('llm_async_operations')->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($operation->physical_call_id);
        Assert::string($operation->request_hash);
        $calls = DB::table('llm_provider_calls')->where('physical_call_id', $operation->physical_call_id);
        $reservation = DB::table('llm_budget_reservations')->where('id', $calls->soleValue('reservation_id'));
        $workRow = DB::table('prc_process_work')->where('id', $work->value->value);
        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        if ($cancelled) {
            expect(app(CancelWork::class)->execute($work, 'остановка оператором')->status->value)->toBe('applied');
        } else {
            DB::table('prc_documents')->where('current_version_id', $run->documentVersionId)->increment('head_generation');
            FinalizeFixtures::expire($work);
            expect($recovery->recoverExpiredRunning())->toBe(1);
        }
        $state = $cancelled ? 'cancelled' : 'superseded';
        $sequence = $workRow->soleValue('transition_seq');
        expect($workRow->soleValue('state'))->toBe($state)
            ->and($reservation->soleValue('state'))->toBe('reserved');
        $receiptPath = '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt';
        AgentHubFixtures::json($wire, $receiptPath, agentHubDialogueReceipt($operation->physical_call_id, $operation->request_hash, '{}'));
        DB::table('llm_async_operations')->update(['deadline_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
        AgentHubFixtures::tickRemote($operation->physical_call_id);

        expect($recovery->recoverBlockedProvider())->toBe(1)
            ->and($workRow->soleValue('state'))->toBe($state)
            ->and($workRow->soleValue('transition_seq'))->toBe($sequence)
            ->and($workRow->soleValue('checkpoint'))->toBeNull()
            ->and($reservation->soleValue('state'))->toBe('settled')
            ->and($reservation->soleValue('settled_amount'))->toBe('0.00000000')
            ->and($calls->soleValue('receipt_state'))->toBe('verified')
            ->and(DB::table('prc_analysis_document_results')->where('analysis_run_id', $run->id->value)->exists())->toBeFalse()
            ->and(Estimate::query()->where('analysis_run_id', $run->id->value)->exists())->toBeFalse()
            ->and($recovery->recoverBlockedProvider())->toBe(0)
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs', $receiptPath]);
    } finally {
        $wire->stop();
    }
})->with(['отмена после 202' => true, 'устаревание после 202' => false]);

test('два ответа 404 после потери 202 сохраняют резерв закрытой работы', function (bool $cancelled): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        $wire->respond('/v1/jobs', '', 202, method: 'POST', drop: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        expect(agentHubDialogueExtract($run, $lease))->toBeInstanceOf(StageDeferred::class);
        $physical = Assert::string(DB::table('llm_async_operations')->soleValue('physical_call_id'));
        $calls = DB::table('llm_provider_calls')->where('physical_call_id', $physical);
        $reservation = DB::table('llm_budget_reservations')->where('id', $calls->soleValue('reservation_id'));
        $workRow = DB::table('prc_process_work')->where('id', $work->value->value);
        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        if ($cancelled) {
            expect(app(CancelWork::class)->execute($work, 'остановка оператором')->status->value)->toBe('applied');
        } else {
            DB::table('prc_documents')->where('current_version_id', $run->documentVersionId)->increment('head_generation');
            FinalizeFixtures::expire($work);
            expect($recovery->recoverExpiredRunning())->toBe(1);
        }
        $state = $cancelled ? 'cancelled' : 'superseded';
        $lookup = '/v1/jobs/by-idempotency/'.$physical;
        AgentHubFixtures::json($wire, $lookup, ['detail' => 'not found'], 404);
        AgentHubFixtures::json($wire, $lookup, ['detail' => 'not found'], 404);
        AgentHubFixtures::tickRemote($physical);

        expect($recovery->recoverBlockedProvider())->toBe(0)
            ->and(DB::table('llm_async_operations')->soleValue('remote_job_id'))->toBeNull()
            ->and(DB::table('llm_async_operations')->soleValue('last_error_code'))->toBe('registration_pending')
            ->and($workRow->soleValue('state'))->toBe($state)
            ->and($workRow->soleValue('checkpoint'))->not->toBeNull()
            ->and($reservation->soleValue('state'))->toBe('reserved');

        AgentHubFixtures::tickRemote($physical);
        DB::table('prc_process_work')->where('id', $work->value->value)
            ->update(['updated_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        expect($recovery->recoverBlockedProvider())->toBe(0)
            ->and($workRow->soleValue('state'))->toBe($state)
            ->and($workRow->soleValue('checkpoint'))->not->toBeNull()
            ->and($reservation->soleValue('state'))->toBe('reserved')
            ->and($calls->soleValue('receipt_key'))->toBeNull()
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs', $lookup, $lookup]);
    } finally {
        $wire->stop();
    }
})->with(['отмена при потерянном 202' => true, 'устаревание при потерянном 202' => false]);

test('регистрация первого запроса после двух ответов 404 восстанавливает исходный вызов', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        $wire->respond('/v1/jobs', '', 202, method: 'POST', drop: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish = app(WorkFinalizer::class)->finish(...);
        $finish($lease, agentHubDialogueExtract($run, $lease));
        $operation = DB::table('llm_async_operations')->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($operation->physical_call_id);
        Assert::string($operation->request_hash);
        $physical = $operation->physical_call_id;
        $calls = DB::table('llm_provider_calls')->where('physical_call_id', $physical);
        $reservation = DB::table('llm_budget_reservations')->where('id', $calls->soleValue('reservation_id'));
        $lookup = '/v1/jobs/by-idempotency/'.$physical;
        AgentHubFixtures::json($wire, $lookup, ['detail' => 'not found'], 404);
        AgentHubFixtures::json($wire, $lookup, ['detail' => 'not found'], 404);
        for ($i = 0; $i < 3; $i++) {
            if ($i === 2) {
                AgentHubFixtures::json($wire, $lookup, ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED', 'request_sha256' => $operation->request_hash]);
            }
            $lease = FinalizeFixtures::rerun($work);
            AgentHubFixtures::tickRemote($physical);
            $outcome = agentHubDialogueExtract($run, $lease);
            expect($outcome)->toBeInstanceOf(StageDeferred::class)
                ->and(Assert::isInstanceOf($outcome, StageDeferred::class)->reason->value)->toBe('waiting_remote_job')
                ->and($reservation->soleValue('state'))->toBe('reserved')
                ->and($calls->soleValue('receipt_state'))->toBe('pending');
            $finish($lease, $outcome);
        }
        expect(DB::table('llm_async_operations')->soleValue('remote_job_id'))->toBe(AgentHubFixtures::JOB)
            ->and(DB::table('llm_async_operations')->soleValue('physical_call_id'))->toBe($physical)
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs', $lookup, $lookup, $lookup]);
    } finally {
        $wire->stop();
    }
});

test('AgentHub записывает один неизвестный исход без повтора отправки и пробуждения', function (string $case, string $reason): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        app(WorkFinalizer::class)->finish($lease, agentHubDialogueExtract($run, $lease));
        $execution = app(ExecutionContextFactory::class)->open(FinalizeFixtures::rerun($work));
        $operation = DB::table('llm_async_operations');
        $physical = $operation->soleValue('physical_call_id');
        $call = app(RequestRepository::class)->get($physical);
        $receipt = agentHubDialogueReceipt($physical, $operation->selectRaw("encode(request_sha256, 'hex') as hash")->sole()->hash, 'result');
        $operation->update([
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
            'poll_attempts' => 7,
            ...match ($case) {
                'poll' => ['idempotency_key' => ProcessUuid::random()->value],
                'timeout' => ['deadline_at' => DB::raw("clock_timestamp() - interval '1 second'"), 'last_error_code' => null],
                'receipt' => ['remote_status' => 'completed', 'terminal_receipt_body' => '{}'],
                'result' => [
                    'remote_status' => 'completed', 'terminal_receipt_body' => CanonicalJson::encode($receipt),
                    'deadline_at' => DB::raw("clock_timestamp() - interval '6 minutes'"), 'last_error_code' => 'result_unavailable',
                ],
            },
        ]);
        $states = app(PipelineRunStateRepository::class);
        $states->putCallInteraction($physical, '{"recovery_attempts":3}');
        $snapshot = static fn (): array => [
            DB::scalar('SELECT to_jsonb(c) FROM llm_provider_calls c WHERE physical_call_id = ?', [$physical]),
            DB::scalar('SELECT to_jsonb(op) FROM llm_async_operations op WHERE physical_call_id = ?', [$physical]),
            DB::scalar('SELECT to_jsonb(a) FROM prc_process_attempts a WHERE id = ?', [$execution->lease()->attemptId->value]),
            DB::table('prc_process_outbox')->count(),
            agentHubRequestPaths($wire),
        ];
        $before = $snapshot();
        $async = app(AgentHubAsyncGeneration::class);
        $hub = $async->connection($run);
        $sandbox = app(AnalysisAttemptJournal::class)->sandbox();
        $dir = $sandbox->absoluteDirectory($sandbox->findRelativePathOnDisk($run->id->value));
        $journal = $dir.'/journal.jsonl';
        $offset = count(file($journal));
        $context = ['physical_call_id' => $physical, 'unknown_reason' => $reason, 'remote_job_id' => AgentHubFixtures::JOB];
        if ($case === 'timeout') {
            $context += ['last_error_code' => null, 'poll_attempts' => 7];
        }
        Http::fake();
        Log::spy()->shouldReceive('warning')->once()->with('process.agenthub_unknown_classified', $context)
            ->andReturnUsing(static function () use ($states, $physical, $reason, $journal, $offset): void {
                expect(CanonicalJson::decodeAssocObject($states->getCallInteraction($physical)))
                    ->toMatchArray(['unknown_reason' => $reason, 'recovery_attempts' => 3])
                    ->and(file($journal))->toHaveCount($offset);
            });

        expect(fn () => app(AgentHubPolling::class)->poll($execution, $hub, $call, $run, 'rows', 2))
            ->toThrow(OperationDenied::class, 'provider_result_unknown');
        Http::assertSentCount(0);
        expect($snapshot())->toBe($before);
        $entries = array_slice(file($journal), $offset);
        expect($entries)->toHaveCount(1)
            ->and(CanonicalJson::decodeAssocObject($entries[0]))->toMatchArray([
                'outcome' => 'unknown', 'physical_call_id' => $physical, 'error_code' => $reason,
                'purpose' => 'rows', 'failover_hop' => 2,
            ]);
    } finally {
        $wire->stop();
    }
})->with([
    ['poll', 'identity_mismatch'],
    ['timeout', 'execution_timeout'],
    ['receipt', 'identity_mismatch'],
    ['result', 'result_unavailable'],
]);

test('по истечении срока ожидания задания ledger сохраняет резерв с неизвестным исходом', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish = app(WorkFinalizer::class)->finish(...);
        $finish($lease, agentHubDialogueExtract($run, $lease));
        DB::table('llm_async_operations')->update(['deadline_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        $physical = Assert::string(DB::table('llm_async_operations')->soleValue('physical_call_id'));
        $lease = FinalizeFixtures::rerun($work);
        $outcome = agentHubDialogueExtract($run, $lease);
        $call = app(RequestRepository::class)->get($physical);

        expect($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and(Assert::isInstanceOf($outcome, StageBlocked::class)->reason->value)->toBe('provider_result_unknown')
            ->and($finish($lease, $outcome)->state?->value)->toBe('blocked')
            ->and($call->requestState)->toBe('unknown')
            ->and($call->outcome)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $call->authorization->reservationId)->soleValue('state'))->toBe('reserved');
    } finally {
        $wire->stop();
    }
});

test('явный отказ постановки сохраняет ответ, закрывает исходный резерв и блокирует работу', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        $body = '{"error":{"code":"unsupported_parameter","message":"Target cannot fulfill the requested model, effort or capabilities"}}';
        $wire->respond('/v1/jobs', $body, 422, ['Content-Type' => 'application/json'], 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);

        $outcome = agentHubDialogueExtract($run, $lease);
        expect($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and(Assert::isInstanceOf($outcome, StageBlocked::class)->reason->value)->toBe('invalid_recipe_configuration')
            ->and(app(WorkFinalizer::class)->finish($lease, $outcome)->state?->value)->toBe('blocked');

        $operation = DB::table('llm_async_operations')->sole();
        Assert::string($operation->physical_call_id);
        $call = app(RequestRepository::class)->get($operation->physical_call_id);
        $receipt = app(ReceiptStore::class)->inspect($call) ?? throw new RuntimeException('Нет квитанции');
        $reservation = DB::table('llm_budget_reservations')->where('id', $call->authorization->reservationId);
        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        expect($operation->remote_job_id)->toBeNull()
            ->and($call->requestState)->toBe('failed_known')
            ->and($receipt)->not->toBeNull()
            ->and($call->receiptHash)->toBe($receipt->hash)
            ->and($receipt->status)->toBe(422)
            ->and($receipt->body)->toBe($body)
            ->and($reservation->soleValue('state'))->toBe('settled')
            ->and($reservation->soleValue('settled_amount'))->toBe('0.00000000')
            ->and(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('provider_recovery_due_at'))->toBeNull()
            ->and(DB::table('prc_analysis_llm_requests')->where('work_id', $work->value->value)->where('recovery_active', true)->count())->toBe(0)
            ->and(ExtractionFixture::field(CanonicalJson::decodeAssocObject(Assert::string(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('checkpoint'))), 'provider_recovery_plan'))->toBe(['variant' => 'none'])
            ->and($recovery->recoverBlockedProvider())->toBe(0)
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs']);
    } finally {
        $wire->stop();
    }
});

test('поздний COMPLETED закрывает исходный резерв и возобновляет работу только с проверенным результатом', function (bool $lostAck, bool $invalidDigest): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        if ($lostAck) {
            $wire->respond('/v1/jobs', '', 202, method: 'POST', drop: true);
        } else {
            AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'RUNNING'], 202, 'POST');
        }
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish = app(WorkFinalizer::class)->finish(...);
        $finish($lease, agentHubDialogueExtract($run, $lease));
        $operations = DB::table('llm_async_operations');
        $operation = $operations->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($operation->physical_call_id);
        Assert::string($operation->request_hash);
        $physical = $operation->physical_call_id;
        $operations->update(['deadline_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
        $lease = FinalizeFixtures::rerun($work);
        $outcome = agentHubDialogueExtract($run, $lease);
        expect($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and(Assert::isInstanceOf($outcome, StageBlocked::class)->reason->value)->toBe('provider_result_unknown')
            ->and($finish($lease, $outcome)->state?->value)->toBe('blocked');

        $calls = app(RequestRepository::class);
        $call = $calls->get($physical);
        $reservation = DB::table('llm_budget_reservations')->where('id', $call->authorization->reservationId);
        expect($call->receiptHash)->toBeNull()->and($reservation->soleValue('state'))->toBe('reserved');
        $workRow = DB::table('prc_process_work')->where('id', $work->value->value);
        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        $paths = ['/v1/catalog', '/v1/files', '/v1/jobs'];
        if ($lostAck) {
            $lookup = '/v1/jobs/by-idempotency/'.$physical;
            AgentHubFixtures::json($wire, $lookup, ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED', 'request_sha256' => $operation->request_hash]);
            $paths[] = $lookup;
            $workRow->update(['provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
            AgentHubFixtures::tickRemote($physical);
            expect($recovery->recoverBlockedProvider())->toBe(0)
                ->and($reservation->soleValue('state'))->toBe('reserved');
        }
        $receiptPath = '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt';
        $raw = json_encode(['estimates' => [agentHubV2Estimate()]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        AgentHubFixtures::json($wire, $receiptPath, agentHubDialogueReceipt($physical, $operation->request_hash, $raw));
        $resultPath = '/v1/jobs/'.AgentHubFixtures::JOB.'/result';
        AgentHubFixtures::json($wire, $resultPath, ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED',
            'raw_output' => $invalidDigest ? $raw.' ' : $raw, 'output' => json_decode($raw, flags: JSON_THROW_ON_ERROR)]);
        $workRow->update(['provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        AgentHubFixtures::tickRemote($physical);
        DB::table('prc_process_work')->where('id', $work->value->value)
            ->update(['updated_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        expect($recovery->recoverBlockedProvider())->toBe(0)
            ->and($reservation->soleValue('state'))->toBe('reserved')
            ->and($calls->get($physical)->receiptHash)->toBeNull()
            ->and(array_column($wire->receipts(), 'path'))->toBe([...$paths, $receiptPath]);

        $workRow->update(['provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        AgentHubFixtures::tickRemote($physical);
        if ($invalidDigest) {
            // До 410 неверный SHA-256 оставляет исход неизвестным и резерв открытым.
            expect($recovery->recoverBlockedProvider())->toBe(0)
                ->and(array_column($wire->receipts(), 'path'))->toBe([...$paths, $receiptPath, $resultPath])
                ->and($calls->get($physical)->receiptHash)->toBeNull()
                ->and($workRow->soleValue('state'))->toBe('blocked')
                ->and($workRow->soleValue('reason_code'))->toBe('provider_result_unknown')
                ->and($reservation->soleValue('state'))->toBe('reserved')
                ->and($reservation->soleValue('settled_amount'))->toBeNull()
                ->and(Estimate::query()->where('analysis_run_id', $run->id->value)->exists())->toBeFalse();
            $wire->respond($resultPath, 'gone', 410);
            // soleValue() left LIMIT 2 on this builder. PostgreSQL compiles a limited update via SELECT ctid.
            (clone $workRow)->update(['provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
            AgentHubFixtures::tickRemote($physical);
        }
        expect($recovery->recoverBlockedProvider())->toBe(1);
        $call = $calls->get($physical);
        $receipt = app(ReceiptStore::class)->inspect($call) ?? throw new RuntimeException('Нет квитанции');
        expect($receipt)->not->toBeNull()
            ->and($call->receiptHash)->toBe($receipt->hash)
            ->and($reservation->soleValue('state'))->toBe('settled')
            ->and($reservation->soleValue('settled_amount'))->toBe('0.00000000')
            ->and($workRow->soleValue('state'))->toBe($invalidDigest ? 'blocked' : 'ready')
            ->and($workRow->soleValue('reason_code'))->toBe($invalidDigest ? 'ai_response_invalid' : null)
            ->and($workRow->soleValue('provider_recovery_due_at'))->toBeNull()
            ->and($recovery->recoverBlockedProvider())->toBe(0)
            ->and(array_column($wire->receipts(), 'path'))->toBe($invalidDigest ? [...$paths, $receiptPath, $resultPath, $resultPath] : [...$paths, $receiptPath, $resultPath]);
        if ($invalidDigest) {
            expect(Estimate::query()->where('analysis_run_id', $run->id->value)->count())->toBe(0)
                ->and(DB::table('prc_analysis_llm_requests')->where('work_id', $work->value->value)->where('recovery_active', true)->count())->toBe(0)
                ->and(ExtractionFixture::field(CanonicalJson::decodeAssocObject(Assert::string($workRow->soleValue('checkpoint'))), 'provider_recovery_plan'))->toBe(['variant' => 'none']);

            return;
        }

        $lease = FinalizeFixtures::running($work);
        expect(Assert::isInstanceOf($lease->checkpoint?->providerRecoveryPlan, ProviderRecoveryPlan::class)->mode)->toBe(ProviderRecoveryMode::ResumeFromReceipt)
            ->and($finish($lease, agentHubDialogueExtract($run, $lease))->state?->value)->toBe('succeeded');
        $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)
            ->where('stage', 'publication')->soleValue('id'))));
        $lease = FinalizeFixtures::running($publication);
        $outcome = app(PublicationHandler::class)->execute(new PublicationInput($run->id, $run->recipe->hash, $run->generation),
            app(ExecutionContextFactory::class)->open($lease));
        expect($finish($lease, $outcome)->state?->value)->toBe('succeeded')
            ->and(Estimate::query()->where('analysis_run_id', $run->id->value)->count())->toBe(1)
            ->and(array_column($wire->receipts(), 'path'))->toBe([...$paths, $receiptPath, $resultPath]);
    } finally {
        $wire->stop();
    }
})->with([
    'известный идентификатор задания' => [false, false],
    'поиск по ключу идемпотентности после потери 202' => [true, false],
    'поздний результат с неверным хешем' => [false, true],
    'потеря 202 и поздний результат с неверным хешем' => [true, true],
]);

test('финансовое восстановление сохраняет сырой UNKNOWN_OUTCOME и удерживает резерв', function (bool $cancelled): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'RUNNING'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        expect(agentHubDialogueExtract($run, $lease))->toBeInstanceOf(StageDeferred::class);
        $operation = DB::table('llm_async_operations')->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($operation->physical_call_id);
        Assert::string($operation->request_hash);
        $physical = $operation->physical_call_id;
        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        $workRow = DB::table('prc_process_work')->where('id', $work->value->value);
        DB::table('llm_async_operations')->update(['deadline_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
        if ($cancelled) {
            expect(app(CancelWork::class)->execute($work, 'остановка оператором')->status->value)->toBe('applied');
        } else {
            FinalizeFixtures::expire($work);
            expect($recovery->recoverExpiredRunning())->toBe(1)
                ->and((clone $workRow)->soleValue('reason_code'))->toBe('provider_result_unknown');
            $workRow->update(['provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        }

        $receiptPath = '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt';
        $raw = json_encode([...agentHubDialogueReceipt($physical, $operation->request_hash, ''),
            'status' => 'UNKNOWN_OUTCOME', 'cost_confirmed' => false, 'result_sha256' => null], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $wire->respond($receiptPath, $raw, 200, ['Content-Type' => 'application/json']);
        AgentHubFixtures::tickRemote($physical);

        expect($recovery->recoverBlockedProvider())->toBe(0);
        $call = app(RequestRepository::class)->get($physical);
        $receipt = app(ReceiptStore::class)->inspect($call) ?? throw new RuntimeException('Нет квитанции');
        expect($receipt)->not->toBeNull()
            ->and(CanonicalJson::decodeAssocObject($receipt->body)['receipt'] ?? null)->toBe($raw)
            ->and($call->receiptHash)->toBe($receipt->hash)
            ->and($call->outcome)->toBe('unknown')
            ->and($call->requestState)->toBe('unknown')
            ->and(DB::table('llm_async_operations')->soleValue('remote_status'))->toBe('unknown_outcome')
            ->and(DB::table('llm_budget_reservations')->where('id', $call->authorization->reservationId)->soleValue('state'))->toBe('reserved')
            ->and($workRow->soleValue('state'))->toBe($cancelled ? 'cancelled' : 'blocked')
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs', $receiptPath]);
    } finally {
        $wire->stop();
    }
})->with(['истёкшая аренда' => false, 'отмена работы' => true]);

test('потеря lease после записи квитанции позволяет следующему владельцу провести settlement', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        app(WorkFinalizer::class)->finish($lease, agentHubDialogueExtract($run, $lease));
        $operation = DB::table('llm_async_operations')->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($operation->physical_call_id);
        Assert::string($operation->request_hash);
        $jobPath = '/v1/jobs/'.AgentHubFixtures::JOB;
        AgentHubFixtures::json($wire, $jobPath, ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED', 'request_sha256' => $operation->request_hash]);
        $lease = FinalizeFixtures::rerun($work);
        AgentHubFixtures::tickRemote($operation->physical_call_id);
        expect(agentHubDialogueExtract($run, $lease))->toBeInstanceOf(StageDeferred::class)
            ->and(DB::table('llm_async_operations')->soleValue('remote_status'))->toBe('completed');

        $call = app(RequestRepository::class)->get($operation->physical_call_id);
        $result = json_encode(['estimates' => [agentHubV2Estimate()]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $receipt = app(ReceiptStore::class)->put($call, 200, CanonicalJson::encode([
            'receipt' => CanonicalJson::encode(agentHubDialogueReceipt($operation->physical_call_id, $operation->request_hash, $result)),
            'result' => $result, 'failover_policy' => 'none',
        ]));
        FinalizeFixtures::expire($work);
        expect(fn () => app(AnalysisCallCoordinator::class)->acceptAgentHubReceipt($lease, $receipt))->toThrow(LeaseLost::class)
            ->and(app(RequestRepository::class)->get($operation->physical_call_id)->receiptHash)->toBeNull();

        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        expect($recovery->recoverExpiredRunning())->toBe(1);
        $lease = FinalizeFixtures::running($work);
        expect(app(WorkFinalizer::class)->finish($lease, agentHubDialogueExtract($run, $lease))->state?->value)->toBe('succeeded')
            ->and(app(RequestRepository::class)->get($operation->physical_call_id)->receiptHash)->toBe($receipt->hash)
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs', $jobPath]);
    } finally {
        $wire->stop();
    }
});

test('прямой capture ответа 202 оставляет квитанцию в ожидании', function (): void {
    $wire = new WireFixture;
    try {
        [$run, , $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        $ack = ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'];
        AgentHubFixtures::json($wire, '/v1/jobs', $ack, 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        expect(agentHubDialogueExtract($run, $lease))->toBeInstanceOf(StageDeferred::class);
        $physical = Assert::string(DB::table('llm_async_operations')->soleValue('physical_call_id'));
        $call = app(RequestRepository::class)->get($physical);

        expect(fn () => app(RequestLedger::class)->capture($call, 202, CanonicalJson::encode($ack)))
            ->toThrow(OperationDenied::class, 'async_ack_is_not_terminal_receipt')
            ->and(Storage::disk($call->receiptDisk)->exists($call->receiptUploadKey))->toBeFalse()
            ->and(DB::table('llm_provider_calls')->where('physical_call_id', $physical)->soleValue('receipt_state'))->toBe('pending');
    } finally {
        $wire->stop();
    }
});

test('после остановки между загрузкой файла и авторизацией вызова используется сохранённый файл', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $checks = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$checks): void {
            if (str_starts_with($sql, 'SELECT id FROM llm_budget_periods WHERE account_id=') && ++$checks === 2) {
                throw new RuntimeException('Воркер остановлен перед авторизацией.');
            }
        });
        expect(fn () => agentHubDialogueExtract($run, $lease))->toThrow(RuntimeException::class, 'Воркер остановлен перед авторизацией.')
            ->and(DB::table('llm_async_operations')->count())->toBe(0)
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files']);

        FinalizeFixtures::expire($work);
        $recovery = app(RecoveryReconciler::class);
        $recovery->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
        expect($recovery->recoverExpiredRunning())->toBe(1);
        $lease = FinalizeFixtures::running($work);
        $upload = Assert::isInstanceOf($lease->checkpoint?->stageProgress, AttachedDocumentUpload::class);
        expect($upload)->toBeInstanceOf(AttachedDocumentUpload::class)
            ->and($upload->fileId->value)->toBe(AgentHubFixtures::FILE)
            ->and($upload->sourceHash->hex)->toBe(hash('sha256', 'fixture source'));

        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        expect(agentHubDialogueExtract($run, $lease))->toBeInstanceOf(StageDeferred::class)
            ->and(DB::table('llm_async_operations')->soleValue('remote_file_id'))->toBe(AgentHubFixtures::FILE)
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs']);
    } finally {
        $wire->stop();
    }
});

test('загрузка вложения завершает постоянный отказ и ограничивает временные повторы', function (int $http, int $attempts, string $reason): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        $finish = app(WorkFinalizer::class)->finish(...);
        for ($i = 1; $i <= $attempts; $i++) {
            AgentHubFixtures::json($wire, '/v1/files', ['detail' => 'fixture rejection'], $http, 'POST');
            AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
            $outcome = agentHubDialogueExtract($run, $lease);
            if ($i < $attempts) {
                expect($outcome)->toBeInstanceOf(StageDeferred::class)->and(Assert::isInstanceOf($outcome, StageDeferred::class)->reason->value)->toBe('provider_upload_unavailable');
                $finish($lease, $outcome);
                $lease = FinalizeFixtures::rerun($work);
            } else {
                expect($outcome)->toBeInstanceOf(StageBlocked::class)->and(Assert::isInstanceOf($outcome, StageBlocked::class)->reason->value)->toBe($reason)
                    ->and($finish($lease, $outcome)->state?->value)->toBe('blocked');
            }
        }
        expect(DB::table('llm_async_operations')->count())->toBe(0)
            ->and(array_count_values(agentHubRequestPaths($wire))['/v1/files'] ?? 0)->toBe($attempts);
    } finally {
        $wire->stop();
    }
})->with([
    'нет прав на загрузку' => [403, 1, 'invalid_recipe_configuration'],
    'вложение превышает лимит' => [413, 1, 'document_quality'],
    'временный отказ' => [500, 3, 'policy_review'],
]);

test('ожидание маршрута не расходует попытки загрузки вложения', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        $profile = DB::table('pxm_route_profiles')->where('profile_key', config()->string('outbound.routing.provider_profile'))->soleValue('id');
        DB::table('pxm_route_profile_members')->where('profile_id', $profile)->delete();

        $finish = app(WorkFinalizer::class)->finish(...);
        for ($i = 0; $i < 4; $i++) {
            $started = new DateTimeImmutable;
            $outcome = agentHubDialogueExtract($run, $lease);
            expect($outcome)->toBeInstanceOf(StageDeferred::class)
                ->and(Assert::isInstanceOf($outcome, StageDeferred::class)->reason)->toBe(DeferralReason::NoRoute)
                ->and(Assert::isInstanceOf($outcome, StageDeferred::class)->retryAt->value >= $started)->toBeTrue()
                ->and($finish($lease, $outcome)->state?->value)->toBe('deferred');
            if ($i < 3) {
                $lease = FinalizeFixtures::rerun($work);
            }
        }

        expect(app(TransitionRepository::class)->countWorkDeferrals($work, DeferralReason::ProviderUploadUnavailable))->toBe(0)
            ->and(DB::table('llm_async_operations')->count())->toBe(0)
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog']);
    } finally {
        $wire->stop();
    }
});

test('проверка результата принимает точные байты и использует канонический объект как запасной формат', function (): void {
    $codec = new AgentHubWireCodec;
    $raw = "{\n  \"z\": 1, \"a\": 2\n}\n";
    $hash = hash('sha256', $raw);
    $envelope = ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED'];
    $object = ['z' => 1, 'a' => 2];
    $canonical = CanonicalJson::encode($object);
    $encode = static fn (array $fields): string => CanonicalJson::encode($envelope + $fields);

    expect($codec->verifiedResult($raw, AgentHubFixtures::JOB, $hash))->toBe($raw)
        ->and($codec->verifiedResult($encode(['raw_output' => $raw, 'output' => $object]), AgentHubFixtures::JOB, $hash))->toBe($raw)
        ->and($codec->verifiedResult($encode(['output' => $raw]), AgentHubFixtures::JOB, $hash))->toBe($raw)
        ->and($codec->verifiedResult($encode(['output' => $object]), AgentHubFixtures::JOB, hash('sha256', $canonical)))->toBe($canonical)
        ->and($codec->verifiedResult($encode(['raw_output' => $raw.' ', 'output' => $raw]), AgentHubFixtures::JOB, $hash))->toBeNull();
});

test('дробное представление номера страницы отклоняется в контракте вложенной сметы', function (string $field): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();
    $estimate = agentHubV2Estimate();
    $estimate[$field] = 1.0;
    $raw = json_encode(['estimates' => [$estimate]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
    expect(fn () => $contract->validate($raw, $schema))->toThrow(InvalidArgumentException::class, 'Некорректный диапазон страниц.');
})->with(['source_page_start', 'source_page_end']);

test('арифметика вложенной сметы использует допуск округления рецепта', function (): void {
    $contract = new AttachedEstimateContract;
    $schema = $contract::schema();
    $raw = CanonicalJson::encode(['estimates' => [agentHubV2Estimate([
        'rows' => [agentHubV2Row([
            'quantity' => '2',
            'unit_price_base' => '100.00',
            'total_price_base' => '200.01',
        ])],
    ])]]);

    expect($contract->validate($raw, $schema, new ExtractionArithmeticPolicy('0.01', '0.00'))['estimates'])->toHaveCount(1)
        ->and(fn () => $contract->validate($raw, $schema, new ExtractionArithmeticPolicy('0.00', '0.01')))
        ->toThrow(InvalidArgumentException::class, 'Сумма позиции не соответствует количеству и цене.');
});

test('полный путь callback -> wake -> receipt -> result завершает отложенную задачу без лишнего перепланирования', function (): void {
    $wire = new WireFixture;
    try {
        $secret = 'test-e2e-webhook-secret';
        config(['llm.credentials.agenthub_webhook_secret' => $secret]);

        [$run, $work, $lease] = agentHubDialogueWork($wire);
        $filename = agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);

        $finish = app(WorkFinalizer::class)->finish(...);
        $outcome = agentHubDialogueExtract($run, $lease);
        expect($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($outcome, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob);
        $finish($lease, $outcome);

        $operation = DB::table('llm_async_operations')->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($operation->physical_call_id);
        Assert::string($operation->request_hash);
        $physical = $operation->physical_call_id;
        $raw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '200.00',
            'source_sheet_name' => 'Смета',
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел', 'source_location' => 'Смета!A1']),
                agentHubV2Row([
                    'row_index' => 2,
                    'row_type' => 'item',
                    'name' => 'Монтаж',
                    'source_location' => 'Смета!A2',
                    'quantity' => '2',
                    'unit' => '100 м2',
                    'unit_price_curr' => '100.00',
                    'total_price_curr' => '200.00',
                    'resources' => [[
                        'resource_type' => 'equipment',
                        'code' => null,
                        'name' => 'Оборудование',
                        'unit' => '100 м2',
                        'quantity' => null,
                        'is_deductible' => false,
                        'price_base' => null,
                        'price_curr' => null,
                        'index_code' => null,
                        'index_value' => null,
                        'transport_cost' => null,
                        'zsr_cost' => null,
                    ]],
                ]),
            ],
            'totals' => [[
                'node_id' => 'total',
                'parent_id' => null,
                'label' => 'Итого',
                'kind' => null,
                'rate' => null,
                'value' => '200.00',
                'chapter_number' => null,
                'source_location' => 'Смета!F3',
            ]],
        ])]], JSON_THROW_ON_ERROR);
        $receiptPath = '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt';
        $resultPath = '/v1/jobs/'.AgentHubFixtures::JOB.'/result';
        AgentHubFixtures::json($wire, $receiptPath, agentHubDialogueReceipt($physical, $operation->request_hash, $raw));
        AgentHubFixtures::json($wire, $resultPath, ['job_id' => AgentHubFixtures::JOB, 'status' => 'COMPLETED', 'raw_output' => $raw]);

        // Опубликованный lane-wide wake в текущем 5s bucket не должен поглотить wake вебхука.
        DB::transaction(static function (): void {
            app(OutboxRepository::class)->enqueueFeederWake(ProcessUuid::random(), 'analysis');
        });
        DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->update(['published_at' => DB::raw('clock_timestamp()')]);

        $payload = json_encode([
            'event_id' => ProcessUuid::random()->value,
            'job_id' => AgentHubFixtures::JOB,
            'status' => 'COMPLETED',
        ], JSON_THROW_ON_ERROR);
        $ts = time();
        $sig = "t={$ts},v1=".hash_hmac('sha256', $ts.'.'.$payload, $secret);
        Assert::isInstanceOf($this, TestCase::class)->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
            'HTTP_X_AGENTHUB_SIGNATURE_256' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertStatus(200)->assertJson(['ok' => true, 'work_woken' => true]);

        expect(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('state'))->toBe('ready');

        // FeederDaemon допускает работу (admission fencing), и следующий прогон за один шаг забирает receipt + result.
        app(FeederDaemon::class)->tick();
        expect(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('state'))->toBe('admitted');

        $claimed = app(WorkStoreRepository::class)
            ->claim($work, ExecutionFixtures::delivery($work));
        Assert::isInstanceOf($claimed->lease, ExecutionLease::class);
        AgentHubFixtures::tickRemote($physical);

        $finalOutcome = agentHubDialogueExtract($run, $claimed->lease);
        expect($finish($claimed->lease, $finalOutcome)->state?->value)->toBe('succeeded')
            ->and(DB::table('llm_async_operations')->where('physical_call_id', $physical)->soleValue('terminal_receipt_body'))->not->toBeNull()
            ->and(array_column($wire->receipts(), 'path'))->toBe(['/v1/catalog', '/v1/files', '/v1/jobs', $receiptPath, $resultPath]);
    } finally {
        $wire->stop();
    }
});

test('при ошибке 503 чтения результата терминальной задачи WorkFinalizer и FeederDaemon уважают next_poll_at backoff', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);

        $finish = app(WorkFinalizer::class)->finish(...);
        $firstOutcome = agentHubDialogueExtract($run, $lease);
        expect($firstOutcome)->toBeInstanceOf(StageDeferred::class);
        $finish($lease, $firstOutcome);

        $operation = DB::table('llm_async_operations')->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($operation->physical_call_id);
        Assert::string($operation->request_hash);
        $physical = $operation->physical_call_id;
        $raw = json_encode(['estimates' => []], JSON_THROW_ON_ERROR);
        AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt', agentHubDialogueReceipt($physical, $operation->request_hash, $raw));
        AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/result', ['error' => 'temporarily unavailable'], 503);

        // Переводим операцию в терминальный статус completed с наступившим сроком опроса и имитируем 503 на /result.
        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($physical);
        $retryLease = FinalizeFixtures::rerun($work);

        $retryOutcome = agentHubDialogueExtract($run, $retryLease);
        expect($retryOutcome)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($retryOutcome, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob)
            ->and((bool) DB::scalar('SELECT next_poll_at > clock_timestamp() FROM llm_async_operations WHERE physical_call_id = ?', [$physical]))->toBeTrue();

        $finish($retryLease, $retryOutcome);

        $workRow = ExecutionFixtures::work($work);
        expect($workRow->state)->toBe('deferred')
            ->and($workRow->reason_code)->toBe('waiting_remote_job')
            ->and((bool) DB::scalar('SELECT due_at > clock_timestamp() FROM prc_process_work WHERE id = ?', [$work->value->value]))->toBeTrue();

        app(FeederDaemon::class)->tick();

        expect(ExecutionFixtures::work($work)->state)->toBe('deferred');
    } finally {
        $wire->stop();
    }
});

test('восстановление закреплённого extraction:repair завершает ремонт без нового переспроса', function (): void {
    $wire = new WireFixture;
    try {
        // Часть A: платный metered режим с primary=0.60 USD и repair upper bound=0.20 USD (<= 35% от 0.60 = 0.21):
        // допускается РОВНО 1 extraction:repair, после которого выжившее расхождение фиксируется как reask_exhausted!
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));

        [$run, $work] = launchAgentHubDialogue($wire, $window->run, metered: true, maxCostUsd: '0.200000');
        $lease = FinalizeFixtures::running($work);
        $filename = agentHubDialogueUpload($wire, $run);

        $brokenRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '900.00', 'total_price_curr' => '900.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $seenJobs = [
            '30000000-0000-4000-8000-000000000001',
            '30000000-0000-4000-8000-000000000002',
        ];
        foreach ($seenJobs as $queuedJobId) {
            $wire->respond('/v1/jobs', json_encode(['job_id' => $queuedJobId, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        }

        for ($attempt = 0; $attempt <= 1; $attempt++) {
            $jobId = $seenJobs[$attempt];
            if ($attempt === 0) {
                $deferOutcome = agentHubDialogueExtract($run, $lease);
                expect($deferOutcome)->toBeInstanceOf(StageDeferred::class);
                $finish($lease, $deferOutcome);
                $lease = FinalizeFixtures::rerun($work);
            }

            $op = DB::table('llm_async_operations')->where('remote_job_id', $jobId)->sole();
            Assert::string($op->physical_call_id);
            $physical = $op->physical_call_id;
            $submitReq = collect($wire->receipts())->where('path', '/v1/jobs')->last();
            $submittedBody = ExtractionFixture::requestBody($submitReq);
            if ($attempt > 0) {
                $repair = Prompt::query()->where('key', 'extraction:repair')->where('is_active', true)->sole();
                expect(ExtractionFixture::field($submittedBody, 'messages.0.content'))->toContain($repair->content)
                    ->and(ExtractionFixture::field($submittedBody, 'messages.1.content'))->toContain(
                        'РЕЖИМ ТОЧЕЧНОГО РЕМОНТА (extraction:repair)',
                        '"section_identity"',
                    );
            }
            $bodyHash = CanonicalJson::hash(['dialogue' => $submittedBody, 'inline_files' => null, 'max_tokens' => null]);
            $requestHash = CanonicalJson::hash(['attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]], 'body_sha256' => $bodyHash, 'history' => null]);

            $receipt = agentHubDialogueReceipt($physical, $requestHash, $brokenRaw);
            $receipt['job_id'] = $jobId;
            $receipt['provider'] = 'gemini';
            $receipt['billing_mode'] = 'metered_api';
            $receipt['total_cost_usd'] = $attempt === 0 ? '0.600000' : '0.100000';
            $receipt['attempts'][0]['status'] = 'SUCCEEDED';
            $receipt['attempts'][0]['cost_usd'] = $receipt['total_cost_usd'];
            AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId, ['job_id' => $jobId, 'status' => 'COMPLETED', 'request_sha256' => $requestHash]);
            AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/receipt', $receipt);
            AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/result', ['job_id' => $jobId, 'status' => 'COMPLETED', 'raw_output' => $brokenRaw, 'output' => json_decode($brokenRaw, true, flags: JSON_THROW_ON_ERROR)]);
            DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
                'remote_status' => 'completed',
                'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
            ]);
            AgentHubFixtures::tickRemote($physical);

            if ($attempt === 0) {
                $lease = storedDialogueRetry($run, $lease, $brokenRaw, $jobId, null);
            }
            $outcome = agentHubDialogueExtract($run, $lease);
            if ($attempt === 0) {
                expect($outcome)->toBeInstanceOf(StageDeferred::class);
                $finish($lease, $outcome);
                $lease = FinalizeFixtures::rerun($work);
            } else {
                expect($finish($lease, $outcome)->state?->value)->toBe('succeeded');
            }
        }

        // Ровно 2 вызова (1 primary + max 1 extraction:repair), НЕ больше!
        expect(DB::table('llm_async_operations')->count())->toBe(2);

        $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)->where('stage', 'publication')->soleValue('id'))));
        $pubLease = FinalizeFixtures::running($publication);
        expect($finish($pubLease, $publish(new PublicationInput($run->id, $run->recipe->hash, 1), $open($pubLease)))->state?->value)->toBe('succeeded');

        $estimate = Estimate::query()->where('analysis_run_id', $run->id->value)->sole();
        $notes = CanonicalJson::decodeAssocObject((string) $estimate->validation_notes);
        expect($estimate->validation_status)->toBe('arithmetic_discrepancy_flagged')
            ->and($notes['reask_attempts'] ?? null)->toBe(1)
            ->and($notes['reask_reason'] ?? null)->toBe('reask_exhausted');
    } finally {
        $wire->stop();
    }
});

test('ReaskPolicy в live AttachedWorkRecovery при 0/0 тарифе сразу фиксирует budget_pricing_unavailable без repair-запроса', function (): void {
    // Нулевой/нетарифицированный primary=0 и upperBound=0 НЕ одобряет ремонт -> 0 вызовов repair и reason=budget_pricing_unavailable!
    $wireZero = new WireFixture;
    try {
        [, $lease2, $input2, $window2] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($lease2, $publish($input2, $open($lease2)));

        [$runZero, $workZero] = launchAgentHubDialogue($wireZero, $window2->run, metered: false);
        $zeroLease = FinalizeFixtures::running($workZero);
        $zeroFilename = agentHubDialogueUpload($wireZero, $runZero);
        $zeroJob = '31000000-0000-4000-8000-000000000001';
        $wireZero->respond('/v1/jobs', json_encode(['job_id' => $zeroJob, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        $finish($zeroLease, agentHubDialogueExtract($runZero, $zeroLease));
        $zeroLease = FinalizeFixtures::rerun($workZero);

        $opZ = DB::table('llm_async_operations')->where('remote_job_id', $zeroJob)->sole();
        Assert::string($opZ->physical_call_id);
        $physZ = $opZ->physical_call_id;
        $submitZ = collect($wireZero->receipts())->where('path', '/v1/jobs')->sole();
        $bodyZ = ExtractionFixture::requestBody($submitZ);
        $reqHashZ = CanonicalJson::hash([
            'attachments' => [[$zeroFilename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $bodyZ, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $brokenZeroRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '900.00', 'total_price_curr' => '900.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $receiptZ = agentHubDialogueReceipt($physZ, $reqHashZ, $brokenZeroRaw);
        $receiptZ['job_id'] = $zeroJob;
        AgentHubFixtures::json($wireZero, '/v1/jobs/'.$zeroJob, ['job_id' => $zeroJob, 'status' => 'COMPLETED', 'request_sha256' => $reqHashZ]);
        AgentHubFixtures::json($wireZero, '/v1/jobs/'.$zeroJob.'/receipt', $receiptZ);
        AgentHubFixtures::json($wireZero, '/v1/jobs/'.$zeroJob.'/result', ['job_id' => $zeroJob, 'status' => 'COMPLETED', 'raw_output' => $brokenZeroRaw, 'output' => json_decode($brokenZeroRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $physZ)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($physZ);

        expect($finish($zeroLease, agentHubDialogueExtract($runZero, $zeroLease))->state?->value)->toBe('succeeded')
            ->and(DB::table('llm_async_operations')->count())->toBe(1);

        $pubZ = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $runZero->id->value)->where('stage', 'publication')->soleValue('id'))));
        $pubLeaseZ = FinalizeFixtures::running($pubZ);
        expect($finish($pubLeaseZ, $publish(new PublicationInput($runZero->id, $runZero->recipe->hash, 1), $open($pubLeaseZ)))->state?->value)->toBe('succeeded');

        $estZero = Estimate::query()->where('analysis_run_id', $runZero->id->value)->sole();
        $notesZ = CanonicalJson::decodeAssocObject((string) $estZero->validation_notes);
        expect($estZero->validation_status)->toBe('arithmetic_discrepancy_flagged')
            ->and($notesZ['reask_attempts'] ?? null)->toBe(0)
            ->and($notesZ['reask_reason'] ?? null)->toBe('budget_pricing_unavailable');
    } finally {
        $wireZero->stop();
    }
});

test('unit_multiplier_mismatch сохраняется как non-reaskable warning без блокировки и без траты токенов переспроса', function (): void {
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));

        [$run, $work] = launchAgentHubDialogue($wire, $window->run);
        $lease = FinalizeFixtures::running($work);
        $filename = agentHubDialogueUpload($wire, $run);

        $jobId = '40000000-0000-4000-8000-000000000001';
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobId, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        $finish($lease, agentHubDialogueExtract($run, $lease));
        $lease = FinalizeFixtures::rerun($work);

        $op = DB::table('llm_async_operations')->sole();
        Assert::string($op->physical_call_id);
        $physical = $op->physical_call_id;
        $submitReq = collect($wire->receipts())->where('path', '/v1/jobs')->sole();
        $body = ExtractionFixture::requestBody($submitReq);
        $bodyHash = CanonicalJson::hash(['dialogue' => $body, 'inline_files' => null, 'max_tokens' => null]);
        $requestHash = CanonicalJson::hash(['attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]], 'body_sha256' => $bodyHash, 'history' => null]);

        $raw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'item', 'name' => 'Кирпич', 'source_location' => 'Смета!A2', 'quantity' => '5000', 'unit' => '1 000 шт', 'unit_price_curr' => '200.00', 'total_price_curr' => '1000.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $receipt = agentHubDialogueReceipt($physical, $requestHash, $raw);
        $receipt['job_id'] = $jobId;
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId, ['job_id' => $jobId, 'status' => 'COMPLETED', 'request_sha256' => $requestHash]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/receipt', $receipt);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/result', ['job_id' => $jobId, 'status' => 'COMPLETED', 'raw_output' => $raw, 'output' => json_decode($raw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($physical);

        expect($finish($lease, agentHubDialogueExtract($run, $lease))->state?->value)->toBe('succeeded')
            ->and(DB::table('llm_async_operations')->count())->toBe(1);

        $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)->where('stage', 'publication')->soleValue('id'))));
        $pubLease = FinalizeFixtures::running($publication);
        expect($finish($pubLease, $publish(new PublicationInput($run->id, $run->recipe->hash, 1), $open($pubLease)))->state?->value)->toBe('succeeded');

        $estimate = Estimate::query()->where('analysis_run_id', $run->id->value)->sole();
        $notes = CanonicalJson::decodeAssocObject((string) $estimate->validation_notes);
        expect($notes['diagnostic_codes'] ?? [])->toContain('unit_multiplier_mismatch')
            ->and($notes['reask_reason'] ?? null)->toBe('only_non_reaskable_diagnostics')
            ->and($notes['reask_attempts'] ?? null)->toBe(0);
    } finally {
        $wire->stop();
    }
});

test('Точечное слияние многосметного ремонта не перезаписывает нецелевые сметы и строки и перепроверяет объединённый документ', function (): void {
    $handler = app(AttachedWorkRecovery::class);
    $mergeMethod = (new ReflectionClass($handler))->getMethod('mergeAuthorizedRepairTargets');
    $mergeMethod->setAccessible(true);

    $base = [
        'estimates' => [
            agentHubV2Estimate([
                'ordinal' => 1,
                'total_amount' => '1500.00',
                'rows' => [
                    agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'section_title' => 'Раздел 1']),
                    agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Нецелевая строка разд. 1', 'section_title' => 'Раздел 1', 'total_price_curr' => '500.00']),
                    agentHubV2Row(['row_index' => 3, 'row_type' => 'section_header', 'name' => 'Раздел 2', 'section_title' => 'Раздел 2']),
                    agentHubV2Row(['row_index' => 4, 'row_type' => 'item', 'name' => 'Сломанная строка разд. 2', 'section_title' => 'Раздел 2', 'total_price_curr' => '900.00']),
                ],
                'totals' => [['node_id' => 't1', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1500.00', 'chapter_number' => null, 'source_location' => 'S1!A5']],
            ]),
            agentHubV2Estimate([
                'ordinal' => 2,
                'total_amount' => '2000.00',
                'rows' => [
                    agentHubV2Row(['row_index' => 1, 'row_type' => 'item', 'name' => 'Смета 2 нетронутая', 'total_price_curr' => '2000.00']),
                ],
                'totals' => [],
            ]),
        ],
    ];

    // Ответ ремонта попытался вернуть только Раздел 2 + постороннюю подмену сметы 2, но авторизована ТОЛЬКО (estimate_ordinal=1, Раздел 2):
    $repairResponse = [
        'estimates' => [
            agentHubV2Estimate([
                'ordinal' => 1,
                'total_amount' => '1500.00',
                'rows' => [
                    agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'section_title' => 'Раздел 1']),
                    agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'ЧУЖАЯ ПОДМЕНА РАЗДЕЛА 1', 'section_title' => 'Раздел 1', 'total_price_curr' => '1.00']),
                    agentHubV2Row(['row_index' => 3, 'row_type' => 'section_header', 'name' => 'Раздел 2', 'section_title' => 'Раздел 2']),
                    agentHubV2Row(['row_index' => 4, 'row_type' => 'item', 'name' => 'Починенная строка разд. 2', 'section_title' => 'Раздел 2', 'total_price_curr' => '1000.00']),
                ],
                'totals' => [],
            ]),
        ],
    ];

    $repairPayload = [
        'targets' => [[
            'estimate_ordinal' => 1,
            'section_id' => 'Раздел 2',
            'section_identity' => 'estimate:1:Раздел 2',
            'anomalous_row_indexes' => [4],
        ]],
    ];

    $merged = $mergeMethod->invoke($handler, $base, $repairResponse, $repairPayload);
    expect(ExtractionFixture::field($merged, 'estimates'))->toHaveCount(2)
        ->and(ExtractionFixture::field($merged, 'estimates.0.rows.1.name'))->toBe('Нецелевая строка разд. 1')
        ->and(ExtractionFixture::field($merged, 'estimates.0.rows.3.name'))->toBe('Починенная строка разд. 2')
        ->and(ExtractionFixture::field($merged, 'estimates.0.rows.3.total_price_curr'))->toBe('1000.00')
        ->and(ExtractionFixture::field($merged, 'estimates.1.rows.0.name'))->toBe('Смета 2 нетронутая')
        ->and(ExtractionFixture::field($merged, 'estimates.1.rows.0.total_price_curr'))->toBe('2000.00');
});

test('ремонт по цели арифметической проверки сохраняет соседний одноимённый раздел и учитывает ordinal сметы', function (): void {
    $handler = app(AttachedWorkRecovery::class);
    $merge = new ReflectionMethod($handler, 'mergeAuthorizedRepairTargets');
    $contract = app(AttachedEstimateContract::class);
    $estimate = agentHubV2Estimate([
        'ordinal' => 7,
        'rows' => [
            agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Работы: монтаж']),
            agentHubV2Row(['row_index' => 2, 'total_price_curr' => '500.00']),
            agentHubV2Row(['row_index' => 3, 'row_type' => 'section_header', 'name' => 'Работы: монтаж']),
            agentHubV2Row(['row_index' => 4, 'total_price_curr' => '900.00']),
            agentHubV2Row(['row_index' => 5, 'row_type' => 'subtotal', 'name' => 'Итого по разделу', 'total_price_curr' => '1000.00']),
        ],
    ]);
    $base = ['estimates' => [$estimate, agentHubV2Estimate(['ordinal' => 1])]];
    $targets = $contract->verifyEstimate(ExtractionFixture::estimate($estimate))->repairTargets;
    $target = $targets[0] ?? throw new RuntimeException('Нет цели ремонта');
    expect($targets)->toHaveCount(1)
        ->and($target->sectionIdentity)->toBe('estimate:7:section:3:Работы: монтаж');
    $payload = ['targets' => [$target->toArray()]];

    $corrected = $estimate;
    $corrected['rows'][1]['total_price_curr'] = '1.00';
    $corrected['rows'][3]['total_price_curr'] = '1000.00';
    $repair = ['estimates' => [$base['estimates'][1], $corrected]];
    $merged = $merge->invoke($handler, $base, $repair, $payload);
    $expected = $base;
    $expected['estimates'][0]['rows'][3]['total_price_curr'] = '1000.00';
    expect($merged)->toBe($expected)
        ->and($contract->verifyEstimate(ExtractionFixture::estimate(ExtractionFixture::field($merged, 'estimates.0')))->repairTargets)->toBeEmpty();

    $headerOnly = $estimate;
    $headerOnly['rows'] = array_slice($headerOnly['rows'], 0, 3);
    expect($merge->invoke($handler, $base, ['estimates' => [$headerOnly]], $payload))->toBe($base);

    $corrected['ordinal'] = 1;
    expect($merge->invoke($handler, $base, ['estimates' => [$corrected]], $payload))->toBe($base);
});

test('точечный ремонт КС-3 и раздела без заголовка изменяет только отмеченные строки', function (string $identity): void {
    $handler = app(AttachedWorkRecovery::class);
    $merge = new ReflectionMethod($handler, 'mergeAuthorizedRepairTargets');
    $base = ['estimates' => [agentHubV2Estimate(['ordinal' => 3, 'rows' => [
        agentHubV2Row(['row_index' => 1, 'name' => 'Первая строка']),
        agentHubV2Row(['row_index' => 2, 'name' => 'Вторая строка']),
    ]])]];
    $response = $base;
    $response['estimates'][0]['rows'][0]['name'] = 'Лишняя правка';
    $response['estimates'][0]['rows'][1]['name'] = 'Исправлено';
    $payload = ['targets' => [[
        'estimate_ordinal' => 3,
        'section_identity' => $identity,
        'anomalous_row_indexes' => [2],
    ]]];
    $expected = $base;
    $expected['estimates'][0]['rows'][1]['name'] = 'Исправлено';

    expect($merge->invoke($handler, $base, $response, $payload))->toBe($expected);

    // Заявка на ремонт именованного раздела не должна поглотить отдельную правку строки до него.
    $header = agentHubV2Row(['row_index' => 3, 'row_type' => 'section_header', 'name' => 'Монтаж']);
    $item = agentHubV2Row(['row_index' => 4, 'name' => 'Старая позиция']);
    $corrected = [...$item, 'name' => 'Исправленная позиция'];
    array_push($base['estimates'][0]['rows'], $header, $item);
    array_push($response['estimates'][0]['rows'], $header, $corrected);
    array_push($expected['estimates'][0]['rows'], $header, $corrected);
    $payload['targets'][] = [
        'estimate_ordinal' => 3,
        'section_identity' => 'estimate:3:section:3:Монтаж',
        'anomalous_row_indexes' => [4],
    ];
    expect($merge->invoke($handler, $base, $response, $payload))->toBe($expected);
})->with(['estimate:3:ks3:2', 'estimate:3:section:root:Без заголовка']);

test('mergeAuthorizedRepairTargets корректно заменяет многострочный раздел без section_title без дублирования строк 2..N и защищает от cross-splice', function (): void {
    $handler = app(AttachedWorkRecovery::class);
    $mergeMethod = (new ReflectionClass($handler))->getMethod('mergeAuthorizedRepairTargets');
    $mergeMethod->setAccessible(true);

    $base = [
        'estimates' => [
            agentHubV2Estimate([
                'ordinal' => 1,
                'total_amount' => '1500.00',
                'rows' => [
                    agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'section_title' => 'Раздел 1']),
                    agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Нетронутая строка разд. 1', 'section_title' => 'Раздел 1', 'total_price_curr' => '500.00']),
                    agentHubV2Row(['row_index' => 3, 'row_type' => 'section_header', 'name' => 'Раздел 2', 'section_title' => 'Раздел 2']),
                    agentHubV2Row(['row_index' => 4, 'row_type' => 'item', 'name' => 'Устаревшая строка 2 разд. 2', 'section_title' => 'Раздел 2', 'total_price_curr' => '400.00']),
                    agentHubV2Row(['row_index' => 5, 'row_type' => 'item', 'name' => 'Устаревшая строка 3 разд. 2', 'section_title' => 'Раздел 2', 'total_price_curr' => '500.00']),
                ],
                'totals' => [['node_id' => 't1', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1500.00', 'chapter_number' => null, 'source_location' => 'S1!A6']],
            ]),
        ],
    ];

    // 1. Одиночный целевой раздел, ремонт вернул sub-slice без section_title:
    $untitledRepairResponse = [
        'estimates' => [
            agentHubV2Estimate([
                'ordinal' => 1,
                'total_amount' => '1500.00',
                'rows' => [
                    agentHubV2Row(['row_index' => 3, 'row_type' => 'section_header', 'name' => 'Раздел 2', 'section_title' => null]),
                    agentHubV2Row(['row_index' => 4, 'row_type' => 'item', 'name' => 'Починенная строка 1 разд. 2', 'section_title' => null, 'total_price_curr' => '1000.00']),
                ],
                'totals' => [],
            ]),
        ],
    ];

    $singleTargetPayload = [
        'targets' => [[
            'estimate_ordinal' => 1,
            'section_id' => 'Раздел 2',
            'section_identity' => 'estimate:1:Раздел 2',
            'anomalous_row_indexes' => [4, 5],
        ]],
    ];

    $mergedSingle = $mergeMethod->invoke($handler, $base, $untitledRepairResponse, $singleTargetPayload);
    $rowsSingle = Assert::isArray(ExtractionFixture::field($mergedSingle, 'estimates.0.rows'));
    expect($rowsSingle)->toHaveCount(4)
        ->and(array_column($rowsSingle, 'name'))->toBe([
            'Раздел 1',
            'Нетронутая строка разд. 1',
            'Раздел 2',
            'Починенная строка 1 разд. 2',
        ]);

    // 2. Несколько целевых разделов + sub-slice без section_title -> fallback не срабатывает, cross-splice не происходит:
    $multiTargetPayload = [
        'targets' => [
            [
                'estimate_ordinal' => 1,
                'section_id' => 'Раздел 1',
                'section_identity' => 'estimate:1:Раздел 1',
                'anomalous_row_indexes' => [2],
            ],
            [
                'estimate_ordinal' => 1,
                'section_id' => 'Раздел 2',
                'section_identity' => 'estimate:1:Раздел 2',
                'anomalous_row_indexes' => [4, 5],
            ],
        ],
    ];

    $mergedMulti = $mergeMethod->invoke($handler, $base, $untitledRepairResponse, $multiTargetPayload);
    expect(array_column(Assert::isArray(ExtractionFixture::field($mergedMulti, 'estimates.0.rows')), 'name'))->toBe([
        'Раздел 1',
        'Нетронутая строка разд. 1',
        'Раздел 2',
        'Устаревшая строка 2 разд. 2',
        'Устаревшая строка 3 разд. 2',
    ]);

    // 3. Одиночный целевой раздел (Раздел 2), но ремонт вернул строки другого раздела (Раздел 1) -> cross-splice не происходит:
    $wrongSectionRepairResponse = [
        'estimates' => [
            agentHubV2Estimate([
                'ordinal' => 1,
                'total_amount' => '1500.00',
                'rows' => [
                    agentHubV2Row(['row_index' => 1, 'row_type' => 'item', 'name' => 'Чужая строка разд. 1', 'section_title' => 'Раздел 1', 'total_price_curr' => '999.00']),
                ],
                'totals' => [],
            ]),
        ],
    ];

    $mergedWrongSection = $mergeMethod->invoke($handler, $base, $wrongSectionRepairResponse, $singleTargetPayload);
    expect(array_column(Assert::isArray(ExtractionFixture::field($mergedWrongSection, 'estimates.0.rows')), 'name'))->toBe([
        'Раздел 1',
        'Нетронутая строка разд. 1',
        'Раздел 2',
        'Устаревшая строка 2 разд. 2',
        'Устаревшая строка 3 разд. 2',
    ]);
});

test('EstimatePublisher читает persisted состояние ремонта (0, 1 успех, reask_exhausted) и строит VerificationContext для связанных документов', function (): void {
    [, $lease, $input, $window] = PublicationRuntimeFixtures::ready();
    $open = app(ExecutionContextFactory::class)->open(...);
    $finish = app(WorkFinalizer::class)->finish(...);
    $publish = app(PublicationHandler::class)->execute(...);
    $finish($lease, $publish($input, $open($lease)));

    $run = $window->run;
    $requests = app(AnalysisRequestRepository::class);
    $publisher = app(EstimatePublisher::class);
    $metaMethod = (new ReflectionClass($publisher))->getMethod('stitchedRepairMetadata');
    $metaMethod->setAccessible(true);

    // 1. 0 попыток:
    expect($metaMethod->invoke($publisher, $run))->toBe([0, null]);

    // 2. 1 успешный ремонт:
    $requests->recordRunRepairState($run->id, 1, 'repair_succeeded');
    expect($metaMethod->invoke($publisher, $run))->toBe([1, 'repair_succeeded']);

    // 3. reask_exhausted:
    $requests->recordRunRepairState($run->id, 1, 'reask_exhausted');
    expect($metaMethod->invoke($publisher, $run))->toBe([1, 'reask_exhausted']);

    // 4. VerificationContextBuilder загружает procurement initial_price и опубликованные сметы закупки:
    $procId = DB::table('prc_document_versions as v')
        ->join('prc_documents as d', 'd.id', '=', 'v.document_id')
        ->where('v.id', $run->documentVersionId)
        ->soleValue('procurement_id');
    DB::table('prc_procurements')->where('id', $procId)->update(['initial_price' => '50000.00']);

    $ctx = app(VerificationContextBuilder::class)->buildForDocumentVersion($run->documentVersionId);
    expect($ctx->procurementInitialPrice)->toBe('50000.00')
        ->and($ctx->procurementEstimates)->not->toBeEmpty();

    // 5. RequestIdentity различает schema retry и arithmetic repair по purpose + targetIdentity:
    $schemaId = new RequestIdentity(
        recipeHash: $run->recipe->hash->hex,
        inputHash: $window->subrangeInputHash($window->range)->hex,
        purpose: OperationPurpose::Generate,
        semanticReaskOrdinal: 1,
        replayIntentId: $run->id->value,
    );
    $repairTargetHash = SectionRepairTarget::payloadTargetIdentity([
        'targets' => [['estimate_ordinal' => 1, 'section_id' => 'Раздел 2', 'section_identity' => 'estimate:1:Раздел 2']],
    ]);
    $repairId = new RequestIdentity(
        recipeHash: $run->recipe->hash->hex,
        inputHash: $window->subrangeInputHash($window->range, TaskPurpose::Repair, $repairTargetHash)->hex,
        purpose: OperationPurpose::Generate,
        semanticReaskOrdinal: 1,
        replayIntentId: $run->id->value,
        taskPurpose: TaskPurpose::Repair->value,
        targetIdentity: $repairTargetHash,
    );
    expect($repairId->logicalKey)->not->toBe($schemaId->logicalKey)
        ->and($repairId->taskPurpose)->toBe('repair')
        ->and($repairId->targetIdentity)->toBe($repairTargetHash);
});

test('фрагмент только с итогами ждёт остальных строк сметы до проверки арифметики', function (): void {
    [, $pageLease, $pageRun] = PageRuntimeFixtures::work(coverageStrategy: new CoverageStrategy(4, 0));
    $windowRange = new PageRange(0, 4);
    $pageRange = new PageRange(0, 1);
    $pageWindow = new AnalysisWindowSnapshot(
        LedgerFixtures::uuid(),
        $pageRun,
        'pages:0:4',
        $windowRange,
        1,
        $pageRun->source?->anchorsFor($windowRange) ?? [],
    );
    app(ProcessTransaction::class)->run(function () use ($pageRun, $pageWindow): void {
        DB::select('SELECT id FROM prc_documents WHERE id=(SELECT document_id FROM prc_document_versions WHERE id=?) FOR UPDATE', [$pageRun->documentVersionId]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$pageRun->documentVersionId]);
        app(AnalysisRepository::class)->storeWindowsLocked($pageWindow->run, [$pageWindow]);
        app(AnalysisPlanRepository::class)->sealLocked($pageRun, [
            new AnalysisWindowPlan($pageRun, 1, $pageWindow->range, [$pageWindow]),
        ]);
    });
    $totalsOnlyOutput = new PageExtractionOutput(
        rows: [],
        totals: [
            new FlatTotalNode(
                estimate_ordinal: 1,
                node_id: 'tot1',
                parent_id: null,
                source_anchor: 'page:0:line:1',
                label: 'Всего',
                value: '1000.00',
                kind: TotalKind::GrandTotal,
                rate: null,
                chapter_number: null,
            ),
        ],
        covered_pages: [0],
    );
    expect(app(AnalysisPlanRepository::class)->planForWindow($pageWindow, singleOnly: true)?->windows)->toEqual([$pageWindow]);
    expect(app(WindowRepairPlanner::class)->evaluate(
        $pageWindow,
        $pageRange,
        $totalsOnlyOutput,
        new RepairBudget(new ExtractionProgress, null, '1.00000000', '0.00000000', 0),
        app(ExecutionContextFactory::class)->open($pageLease),
    ))->toBeNull();
});

test('provider checkpoint_seq синхронизируется с ExecutionContext при pinKnownRetry, consume+pin и clear без LeaseLost; rollback не мутирует context', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        $execution = app(ExecutionContextFactory::class)->open($lease);
        $coordinator = app(AnalysisCallCoordinator::class);
        $async = app(AgentHubAsyncGeneration::class);
        $hub = $async->connection($run, $work);
        $period = $async->requireBudget($hub);
        $codec = app(AgentHubWireCodec::class);
        $connections = app(AnalysisProviderConnections::class);
        $context = app(AnalysisRequestRepository::class)->effectiveContext($run, $work);
        $connection = $connections->for($context);
        $schema = new CanonicalSchema(CanonicalJson::decodeObject(Assert::string($context->options['attached_schema'] ?? null)));
        $planFor = static function (int $ordinal) use ($run, $lease, $context, $connection, $codec, $schema): array {
            $plan = new ProviderOperationPlan(
                identity: new RequestIdentity(
                    recipeHash: $run->recipe->hash->hex,
                    inputHash: $lease->inputHash->hex,
                    purpose: OperationPurpose::Generate,
                    semanticReaskOrdinal: $ordinal,
                    replayIntentId: $run->id->value,
                ),
                context: $context,
                pricing: $connection->pricing,
                consumerCorrelationId: $lease->workId->value->value,
                spendScopeKey: 'doc_ver:'.$run->documentVersionId,
            );
            $wireReq = $codec->compile($plan, $connection->origin, 'sys', 'usr', $schema->object(), AgentHubFixtures::FILE);

            return [$plan, $wireReq];
        };
        [$opPlan1, $wireReq1] = $planFor(0);

        // 1. Rollback транзакции в authorize() не мутирует ExecutionContext::$lease.
        expect(fn () => $coordinator->authorize(
            $execution->lease(),
            $run->id,
            $opPlan1,
            $period,
            $wireReq1,
            static fn () => throw new RuntimeException('injected rollback'),
            execution: $execution,
        ))->toThrow(RuntimeException::class, 'injected rollback');
        expect($execution->lease()->checkpointSeq)->toBe(0)
            ->and($execution->lease()->checkpoint)->toBeNull();

        // 2. Успешный authorize() (seq 0 -> 1) + pinKnownRetry() (seq 1 -> 2), затем $execution->checkpoint() (seq 2 -> 3).
        $op1 = $coordinator->authorize($execution->lease(), $run->id, $opPlan1, $period, $wireReq1, execution: $execution);
        expect($execution->lease()->checkpointSeq)->toBe(1)
            ->and(Assert::isInstanceOf($execution->lease()->checkpoint?->providerRecoveryPlan, ProviderRecoveryPlan::class)->mode)->toBe(ProviderRecoveryMode::BlockedUnknown);

        DB::transaction(fn () => app(RequestRepository::class)->interruptLocked(app(RequestRepository::class)->get($op1->physicalCallId)));

        $hold = $coordinator->pinKnownRetry($execution->lease(), $op1, execution: $execution);
        expect($hold)->toBeNull()
            ->and($execution->lease()->checkpointSeq)->toBe(2)
            ->and(Assert::isInstanceOf($execution->lease()->checkpoint?->providerRecoveryPlan, ProviderRecoveryPlan::class)->mode)->toBe(ProviderRecoveryMode::KnownRetryEligible);

        $sourceHash = new ContentHash(Assert::isInstanceOf(app(AnalysisInputRepository::class)->sourceBlob($run->documentVersionId), LedgerRow::class)->string('blob_hash'));
        $uploadProgress = new AttachedDocumentUpload(
            fileId: new ProcessUuid(AgentHubFixtures::FILE),
            sourceHash: $sourceHash,
        );
        $saved = $execution->checkpoint($uploadProgress);
        expect($saved->checkpointSeq)->toBe(3)
            ->and($execution->lease()->checkpointSeq)->toBe(3);

        // 3. consume + pin (повторный authorize поверх KnownRetryEligible меняет seq дважды: 3 -> 4 -> 5).
        $op2 = $coordinator->authorize($execution->lease(), $run->id, $opPlan1, $period, $wireReq1, execution: $execution);
        expect($op2->physicalCallId)->not->toBe($op1->physicalCallId)
            ->and($execution->lease()->checkpointSeq)->toBe(5)
            ->and(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('checkpoint_seq'))->toBe(5);

        // 4. clearSettledProviderOperationLocked (acceptAgentHubReceipt с consumeLinkage: true): seq 5 -> 6.
        expect(DB::transaction(fn () => app(RequestRepository::class)->claimFinancialLocked($op2, $wireReq1->fingerprint)))->toBeTrue();
        $call2 = app(RequestRepository::class)->get($op2->physicalCallId);
        $receipt = app(ReceiptStore::class)->put($call2, 422, '{"error":{"code":"invalid_request","message":"bad"}}');
        $coordinator->acceptAgentHubReceipt($execution->lease(), $receipt, consumeLinkage: true, execution: $execution);
        expect($execution->lease()->checkpointSeq)->toBe(6)
            ->and($execution->lease()->checkpoint?->providerRecoveryPlan)->toBeInstanceOf(NoProviderRecovery::class);

        // Повторный clear без pinned plan (plan === null) не меняет seq (остаётся 6).
        app(ProcessTransaction::class)->run(function () use ($work, $op2): void {
            $row = LedgerRow::one('SELECT * FROM prc_process_work WHERE id = ? FOR UPDATE', [$work->value->value]);
            $sync = app(WorkStoreRepository::class)->clearSettledProviderOperationLocked($work, Assert::isInstanceOf($row, LedgerRow::class), new ProcessUuid($op2->physicalCallId));
            expect($sync->checkpointSeq)->toBe(6);
        });
        expect(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('checkpoint_seq'))->toBe(6);

        // Последующий $execution->checkpoint() с актуальным seq=6 проходит без LeaseLost.
        $saved2 = $execution->checkpoint(new AttachedDocumentUpload(
            fileId: new ProcessUuid(AgentHubFixtures::FILE),
            sourceHash: $sourceHash,
            reaskCount: 0,
        ));
        expect($saved2->checkpointSeq)->toBe(7);

        // 5. Реальная потеря lease (внешний cancel/revoke) по-прежнему отклоняет checkpoint с LeaseLost.
        expect(app(CancelWork::class)->execute($work, 'revoke lease')->status->value)->toBe('applied');
        expect(fn () => $execution->checkpoint($uploadProgress))->toThrow(LeaseLost::class);
    } finally {
        $wire->stop();
    }
});

test('AttachedWorkRecovery: resume() -> pinKnownRetry() -> checkpoint($progress) завершается без LeaseLost', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        agentHubDialogueUpload($wire, $run);
        $coordinator = app(AnalysisCallCoordinator::class);
        $async = app(AgentHubAsyncGeneration::class);
        $hub = $async->connection($run, $work);
        $period = $async->requireBudget($hub);
        $context = app(AnalysisRequestRepository::class)->effectiveContext($run, $work);
        $connection = app(AnalysisProviderConnections::class)->for($context);
        $schema = new CanonicalSchema(CanonicalJson::decodeObject(Assert::string($context->options['attached_schema'] ?? null)));
        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: $lease->inputHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: $run->id->value,
            ),
            context: $context,
            pricing: $connection->pricing,
            consumerCorrelationId: $work->value->value,
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
        );
        $wireReq = app(AgentHubWireCodec::class)->compile(
            $plan,
            $connection->origin,
            Assert::string($context->options['attached_system'] ?? null),
            Assert::string($context->options['attached_user'] ?? null),
            $schema->object(),
            AgentHubFixtures::FILE,
        );

        // Предыдущая попытка оставила authorized call в outcome='not_sent' (without AttachedDocumentUpload progress).
        $coordinator->authorize($lease, $run->id, $plan, $period, $wireReq);
        // Следующий worker перехватывает работу: новый claim/lease видит checkpoint_seq = 1 и pinned BlockedUnknown plan.
        FinalizeFixtures::expire($work);
        expect(app(RecoveryReconciler::class)->recoverExpiredRunning())->toBe(1);
        $freshLease = FinalizeFixtures::running($work);
        $execution = app(ExecutionContextFactory::class)->open($freshLease);
        $seqBefore = $execution->lease()->checkpointSeq;

        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);

        // Путь AttachedWorkRecovery: resume() -> pinKnownRetry() (seq+1) -> upload -> $execution->checkpoint($progress) -> submit().
        $outcome = app(AttachedWorkRecovery::class)->execute(
            new DocumentExtractionInput($run->id, $run->recipe->hash),
            $execution,
        );
        expect($outcome)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($outcome, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob)
            ->and($execution->lease()->checkpointSeq)->toBeGreaterThan($seqBefore + 1);
    } finally {
        $wire->stop();
    }
});

test('subscription_quota переключается по failover на codex и gemini при timeout/provider_error и блокируется на 3-й попытке как policy_review', function (): void {
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        app(WorkFinalizer::class)->finish(
            $initialLease,
            app(PublicationHandler::class)->execute($initialInput, app(ExecutionContextFactory::class)->open($initialLease)),
        );
        $basis = $window->run;

        AgentHubFixtures::install($wire);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'failover fixture');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $accounts = [
            ['id' => '11111111-1111-4111-8111-111111111111', 'provider' => 'agy', 'label' => 'sub-agy', 'model_id' => 'gemini-4-hydrogen', 'vendor' => 'gemini'],
            ['id' => '22222222-2222-4222-8222-222222222222', 'provider' => 'codex', 'label' => 'sub-codex', 'model_id' => 'gpt-6.1-sol', 'vendor' => 'openai'],
            ['id' => '33333333-3333-4333-8333-333333333333', 'provider' => 'gemini', 'label' => 'sub-gemini', 'model_id' => 'gemini-4-neon', 'vendor' => 'gemini'],
        ];
        $catalogTargets = [];
        foreach ($accounts as $idx => $spec) {
            $model = LlmModel::query()->updateOrCreate(
                ['model_key' => $spec['model_id']],
                [
                    'vendor' => $spec['vendor'],
                    'display_name' => $spec['model_id'],
                    'complexity_tier' => 'medium',
                    'context_window_tokens' => 1_048_576,
                    'max_output_tokens' => 65_536,
                    'allowed_efforts' => ['low', 'high'],
                    'default_effort' => 'low',
                    'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                    'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_million_usd' => '1.00', 'output_per_million_usd' => '8.00'],
                    'is_active' => true,
                    'sort_order' => 10 + $idx,
                ],
            );
            LlmRoutingPolicy::query()->updateOrCreate(
                [
                    'scope_key' => 'any',
                    'purpose' => 'extraction',
                    'complexity_tier' => 'any',
                    'priority' => $idx,
                ],
                [
                    'model_id' => $model->id,
                    'preferred_execution_via' => 'agenthub_cli',
                    'pinned_account_id' => null,
                    'input_mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
                    'service_tier' => 'standard',
                    'effort' => 'low',
                    'max_output_tokens' => null,
                    'criteria' => ['requires_raw_pdf_vision' => false],
                    'criteria_schema_version' => 1,
                    'is_active' => true,
                ],
            );
            $catalogTargets[] = [
                'account_id' => $spec['id'],
                'kind' => 'cli',
                'provider' => $spec['provider'],
                'label' => $spec['label'],
                'model_id' => $spec['model_id'],
                'display_name' => $spec['model_id'],
                'allowed_efforts' => ['low', 'high'],
                'default_effort' => 'low',
                'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'group-'.$idx,
                'billing_mode' => 'subscription_quota',
                'billing_tier' => 'subscription_pro',
                'availability' => 'ready',
                'cooldown_until' => null,
            ];
        }
        AgentHubFixtures::json($wire, '/v1/catalog', [
            'revision' => 10,
            'observed_at' => '2026-12-16T10:00:00Z',
            'targets' => $catalogTargets,
        ]);
        app(AgentHubCatalogSynchronizer::class)->sync();

        $primaryTarget = ExecutionTarget::query()
            ->whereHas('account', fn ($q) => $q->where('remote_account_id', $accounts[0]['id']))
            ->sole();
        $runId = storedDialogueCandidate($basis, $primaryTarget, 'low');
        $run = app(AnalysisRepository::class)->getRun($runId);
        $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $runId->value)->soleValue('id'))));
        $callsBefore = DB::table('llm_provider_calls')->count();
        $finish = app(WorkFinalizer::class)->finish(...);

        $original = DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('filename');
        $ext = preg_replace('/[^a-zA-Z0-9]+/', '', pathinfo(Assert::string($original), PATHINFO_EXTENSION));
        $filename = $ext === '' ? 'document' : 'document.'.$ext;

        $attemptSpecs = [
            ['job' => '10000000-0000-4000-8000-000000000001', 'error_code' => 'timeout', 'account' => $accounts[0]],
            ['job' => '10000000-0000-4000-8000-000000000002', 'error_code' => 'provider_error', 'account' => $accounts[1]],
            ['job' => '10000000-0000-4000-8000-000000000003', 'error_code' => 'timeout', 'account' => $accounts[2]],
        ];

        foreach ($attemptSpecs as $index => $step) {
            $lease = $index === 0 ? FinalizeFixtures::running($work) : FinalizeFixtures::rerun($work);
            AgentHubFixtures::json($wire, '/v1/files', ['id' => AgentHubFixtures::FILE, 'bytes' => strlen('fixture source'), 'filename' => $filename], 201, 'POST');
            AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => $step['job'], 'status' => 'QUEUED'], 202, 'POST');
            AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
            $submitOutcome = agentHubDialogueExtract($run, $lease);
            expect($submitOutcome)->toBeInstanceOf(StageDeferred::class)
                ->and(Assert::isInstanceOf($submitOutcome, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob);
            $finish($lease, $submitOutcome);

            $op = DB::table('llm_async_operations')
                ->orderByDesc('created_at')
                ->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")
                ->first();
            Assert::isInstanceOf($op, stdClass::class);
            Assert::string($op->physical_call_id);
            AgentHubFixtures::json($wire, '/v1/jobs/'.$step['job'], [
                'job_id' => $step['job'],
                'status' => 'FAILED',
                'request_sha256' => $op->request_hash,
            ]);
            AgentHubFixtures::json($wire, '/v1/jobs/'.$step['job'].'/receipt', [
                'schema_version' => '1.0',
                'job_id' => $step['job'],
                'idempotency_key' => $op->physical_call_id,
                'request_sha256' => $op->request_hash,
                'status' => 'FAILED',
                'actual_account_id' => $step['account']['id'],
                'provider' => $step['account']['provider'],
                'requested_model' => $step['account']['model_id'],
                'requested_effort' => 'low',
                'cost_confirmed' => true,
                'total_cost_usd' => '0.000000',
                'billing_mode' => 'subscription_quota',
                'reported_model' => $step['account']['model_id'],
                'attempts' => [[
                    'attempt_id' => ProcessUuid::random()->value,
                    'account_id' => $step['account']['id'],
                    'cost_usd' => '0.000000',
                    'status' => 'FAILED',
                    'error_code' => $step['error_code'],
                    'http_status' => $step['error_code'] === 'timeout' ? 504 : 503,
                ]],
            ]);
            $observeLease = FinalizeFixtures::rerun($work);
            AgentHubFixtures::tickRemote($op->physical_call_id);
            $observeOutcome = agentHubDialogueExtract($run, $observeLease);
            expect($observeOutcome)->toBeInstanceOf(StageDeferred::class)
                ->and(Assert::isInstanceOf($observeOutcome, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob);
            $finish($observeLease, $observeOutcome);

            $pollLease = FinalizeFixtures::rerun($work);
            AgentHubFixtures::tickRemote($op->physical_call_id);
            $pollOutcome = agentHubDialogueExtract($run, $pollLease);

            if ($index < 2) {
                expect($pollOutcome)->toBeInstanceOf(StageDeferred::class)
                    ->and(Assert::isInstanceOf($pollOutcome, StageDeferred::class)->reason)->toBe(DeferralReason::TargetCooldown);
                $finish($pollLease, $pollOutcome);

                $cooldownAccount = LlmAccount::query()->where('remote_account_id', $step['account']['id'])->sole();
                expect($cooldownAccount->cooldown_until)->not->toBeNull();

                $failover = app(AnalysisRequestRepository::class)->failoverState($work);
                expect($failover)->not->toBeNull()
                    ->and(ExtractionFixture::field($failover, 'hop_count'))->toBe($index + 1)
                    ->and($failover['context']->model ?? null)->toBe($attemptSpecs[$index + 1]['account']['model_id']);
            } else {
                expect($pollOutcome)->toBeInstanceOf(StageBlocked::class)
                    ->and(Assert::isInstanceOf($pollOutcome, StageBlocked::class)->reason)->toBe(BlockedReason::PolicyReview);
                $final = $finish($pollLease, $pollOutcome);
                expect($final->state?->value)->toBe('blocked')
                    ->and(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('reason_code'))->toBe('policy_review')
                    ->and(DB::table('llm_provider_calls')->count())->toBe($callsBefore + 3)
                    ->and(DB::table('prc_analysis_llm_requests')->where('work_id', $work->value->value)->where('recovery_active', true)->count())->toBe(0);
            }
        }
    } finally {
        $wire->stop();
    }
});

test('ingest_invalid_input не ретраится на subscription_quota и сразу блокирует работу как document_quality', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        $callsBefore = DB::table('llm_provider_calls')->count();
        agentHubDialogueUpload($wire, $run);
        AgentHubFixtures::json($wire, '/v1/jobs', ['job_id' => AgentHubFixtures::JOB, 'status' => 'QUEUED'], 202, 'POST');
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish = app(WorkFinalizer::class)->finish(...);
        $finish($lease, agentHubDialogueExtract($run, $lease));

        $op = DB::table('llm_async_operations')->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")->sole();
        Assert::string($op->physical_call_id);
        Assert::string($op->request_hash);
        AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB, [
            'job_id' => AgentHubFixtures::JOB,
            'status' => 'FAILED',
            'request_sha256' => $op->request_hash,
        ]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.AgentHubFixtures::JOB.'/receipt', [
            'schema_version' => '1.0',
            'job_id' => AgentHubFixtures::JOB,
            'idempotency_key' => $op->physical_call_id,
            'request_sha256' => $op->request_hash,
            'status' => 'FAILED',
            'actual_account_id' => AgentHubFixtures::ACCOUNT,
            'provider' => 'agy',
            'requested_model' => 'fixture-model',
            'requested_effort' => 'low',
            'cost_confirmed' => true,
            'total_cost_usd' => '0.000000',
            'billing_mode' => 'subscription_quota',
            'reported_model' => 'fixture-model',
            'attempts' => [[
                'attempt_id' => ProcessUuid::random()->value,
                'account_id' => AgentHubFixtures::ACCOUNT,
                'cost_usd' => '0.000000',
                'status' => 'FAILED',
                'error_code' => 'ingest_invalid_input',
                'http_status' => 422,
            ]],
        ]);

        $observeLease = FinalizeFixtures::rerun($work);
        AgentHubFixtures::tickRemote($op->physical_call_id);
        $observeOutcome = agentHubDialogueExtract($run, $observeLease);
        expect($observeOutcome)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($observeOutcome, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob);
        $finish($observeLease, $observeOutcome);

        $pollLease = FinalizeFixtures::rerun($work);
        AgentHubFixtures::tickRemote($op->physical_call_id);
        $outcome = agentHubDialogueExtract($run, $pollLease);
        $final = $finish($pollLease, $outcome);

        expect($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and(Assert::isInstanceOf($outcome, StageBlocked::class)->reason)->toBe(BlockedReason::DocumentQuality)
            ->and($final->state?->value)->toBe('blocked')
            ->and(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('reason_code'))->toBe('document_quality')
            ->and(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('quarantine_tier'))->toBe('structural')
            ->and(DB::table('llm_provider_calls')->count())->toBe($callsBefore + 1)
            ->and(DB::table('llm_async_operations')->where('physical_call_id', $op->physical_call_id)->soleValue('terminal_receipt_body'))->not->toBeNull();
    } finally {
        $wire->stop();
    }
});

test('agy CLI квитанция с tool_calls_count: null и валидным read_attachment_ids успешно завершает extraction вместо ai_response_invalid', function (): void {
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));

        [$run, $work] = launchAgentHubDialogue($wire, $window->run);
        $lease = FinalizeFixtures::running($work);
        $filename = agentHubDialogueUpload($wire, $run);

        $jobId = '42000000-0000-4000-8000-000000000001';
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobId, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $submitOutcome = agentHubDialogueExtract($run, $lease);
        expect($submitOutcome)->toBeInstanceOf(StageDeferred::class);
        $finish($lease, $submitOutcome);

        $op = DB::table('llm_async_operations')->where('remote_job_id', $jobId)->sole();
        Assert::string($op->physical_call_id);
        $physical = $op->physical_call_id;
        $submitReq = collect($wire->receipts())->where('path', '/v1/jobs')->sole();
        $submittedBody = ExtractionFixture::requestBody($submitReq);
        $requestHash = CanonicalJson::hash([
            'attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $submittedBody, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);

        $validRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '200.00',
            'source_sheet_name' => 'Смета',
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '2', 'unit' => 'шт', 'unit_price_curr' => '100.00', 'total_price_curr' => '200.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '200.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $usageWithNullCount = [
            'input_tokens' => 5100,
            'cached_read_tokens' => 0,
            'output_tokens' => 290,
            'reasoning_tokens' => 45,
            'tool_calls_count' => null,
            'read_attachment_ids' => [AgentHubFixtures::FILE],
        ];
        $receipt = agentHubDialogueReceipt($physical, $requestHash, $validRaw);
        $receipt['job_id'] = $jobId;
        $receipt['provider'] = 'agy';
        $receipt['requested_effort'] = 'LOW';
        $receipt['usage'] = $usageWithNullCount;
        $receipt['attempts'][0]['usage'] = $usageWithNullCount;

        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId, ['job_id' => $jobId, 'status' => 'COMPLETED', 'request_sha256' => $requestHash]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/receipt', $receipt);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/result', ['job_id' => $jobId, 'status' => 'COMPLETED', 'raw_output' => $validRaw, 'output' => json_decode($validRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($physical);

        $pollLease = FinalizeFixtures::rerun($work);
        $outcome = agentHubDialogueExtract($run, $pollLease);
        expect($finish($pollLease, $outcome)->state?->value)->toBe('succeeded');

        $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)->where('stage', 'publication')->soleValue('id'))));
        $pubLease = FinalizeFixtures::running($publication);
        expect($finish($pubLease, app(PublicationHandler::class)->execute(new PublicationInput($run->id, $run->recipe->hash, 1), $open($pubLease)))->state?->value)->toBe('succeeded')
            ->and(Estimate::query()->where('analysis_run_id', $run->id->value)->sole()->total_amount)->toBe('200.00');
    } finally {
        $wire->stop();
    }
});

test('сохранённое second_opinion на альтернативной модели разрешает или помечает конфликт', function (bool $secondResolves, bool $adoptPrimary): void {
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));
        $basis = $window->run;

        AgentHubFixtures::install($wire);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'second opinion fixture');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $primarySpec = ['id' => '11111111-1111-4111-8111-111111111111', 'provider' => 'agy', 'label' => 'sub-agy', 'model_id' => 'gemini-4-hydrogen', 'vendor' => 'gemini'];
        $secondSpec = ['id' => '22222222-2222-4222-8222-222222222222', 'provider' => 'codex', 'label' => 'sub-codex', 'model_id' => 'gpt-6.1-terra', 'vendor' => 'openai'];
        $catalogTargets = [];
        foreach ([$primarySpec, $secondSpec] as $idx => $spec) {
            $model = LlmModel::query()->updateOrCreate(
                ['model_key' => $spec['model_id']],
                [
                    'vendor' => $spec['vendor'],
                    'display_name' => $spec['model_id'],
                    'complexity_tier' => 'medium',
                    'context_window_tokens' => 1_048_576,
                    'max_output_tokens' => 65_536,
                    'allowed_efforts' => ['low', 'medium', 'high'],
                    'default_effort' => 'medium',
                    'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                    'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_million_usd' => '1.00', 'output_per_million_usd' => '8.00'],
                    'is_active' => true,
                    'sort_order' => 10 + $idx,
                ],
            );
            LlmRoutingPolicy::query()->updateOrCreate(
                [
                    'scope_key' => 'any',
                    'purpose' => 'extraction',
                    'complexity_tier' => 'medium',
                    'priority' => $idx,
                ],
                [
                    'model_id' => $model->id,
                    'preferred_execution_via' => 'agenthub_cli',
                    'pinned_account_id' => null,
                    'input_mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
                    'service_tier' => 'standard',
                    'effort' => 'medium',
                    'max_output_tokens' => null,
                    'criteria' => ['requires_raw_pdf_vision' => false],
                    'criteria_schema_version' => 1,
                    'is_active' => true,
                ],
            );
            $catalogTargets[] = [
                'account_id' => $spec['id'],
                'kind' => 'cli',
                'provider' => $spec['provider'],
                'label' => $spec['label'],
                'model_id' => $spec['model_id'],
                'display_name' => $spec['model_id'],
                'allowed_efforts' => ['low', 'medium', 'high'],
                'default_effort' => 'medium',
                'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'group-'.$idx,
                'billing_mode' => 'subscription_quota',
                'billing_tier' => 'subscription_pro',
                'availability' => 'ready',
                'cooldown_until' => null,
            ];
        }
        AgentHubFixtures::json($wire, '/v1/catalog', ['revision' => 20, 'observed_at' => '2026-12-16T10:00:00Z', 'targets' => $catalogTargets]);
        app(AgentHubCatalogSynchronizer::class)->sync();

        $primaryTarget = ExecutionTarget::query()
            ->whereHas('account', fn ($q) => $q->where('remote_account_id', $primarySpec['id']))
            ->sole();
        $runId = storedDialogueCandidate($basis, $primaryTarget, 'medium');
        $run = app(AnalysisRepository::class)->getRun($runId);
        $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $runId->value)->soleValue('id'))));
        $filename = agentHubDialogueUpload($wire, $run);

        $brokenRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '900.00', 'total_price_curr' => '900.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $secondTotal = $secondResolves ? '1000.00' : '1250.00';
        $secondPrice = $adoptPrimary ? '800.00' : $secondTotal;
        $secondRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => $secondTotal,
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => $secondPrice, 'total_price_curr' => $secondPrice]),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => $secondTotal, 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $jobs = ['43000000-0000-4000-8000-000000000001', '43000000-0000-4000-8000-000000000002'];
        // Tick 1: primary submit
        $lease = FinalizeFixtures::running($work);
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobs[0], 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish($lease, agentHubDialogueExtract($run, $lease));

        // Tick 2: primary completes with discrepancy -> resume previously pinned second opinion
        $op0 = DB::table('llm_async_operations')->where('remote_job_id', $jobs[0])->sole();
        Assert::string($op0->physical_call_id);
        $submit0 = collect($wire->receipts())->where('path', '/v1/jobs')->last();
        $body0 = ExtractionFixture::requestBody($submit0);
        $reqHash0 = CanonicalJson::hash([
            'attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body0, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $r0 = agentHubDialogueReceipt($op0->physical_call_id, $reqHash0, $brokenRaw);
        $r0['job_id'] = $jobs[0];
        $r0['actual_account_id'] = $primarySpec['id'];
        $r0['provider'] = $primarySpec['provider'];
        $r0['requested_model'] = $primarySpec['model_id'];
        $r0['reported_model'] = $primarySpec['model_id'];
        $r0['requested_effort'] = 'medium';
        $r0['attempts'][0]['account_id'] = $primarySpec['id'];
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[0], ['job_id' => $jobs[0], 'status' => 'COMPLETED', 'request_sha256' => $reqHash0]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[0].'/receipt', $r0);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[0].'/result', ['job_id' => $jobs[0], 'status' => 'COMPLETED', 'raw_output' => $brokenRaw, 'output' => json_decode($brokenRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $op0->physical_call_id)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($op0->physical_call_id);
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobs[1], 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        $pollLease = FinalizeFixtures::rerun($work);
        $pollLease = storedDialogueRetry($run, $pollLease, $brokenRaw, $jobs[0], $secondSpec['id']);
        $escalationOutcome = agentHubDialogueExtract($run, $pollLease);
        expect($escalationOutcome)->toBeInstanceOf(StageDeferred::class);
        $finish($pollLease, $escalationOutcome);

        $op1 = DB::table('llm_async_operations')->where('remote_job_id', $jobs[1])->sole();
        Assert::string($op1->physical_call_id);
        $submit1 = collect($wire->receipts())->where('path', '/v1/jobs')->last();
        $body1 = ExtractionFixture::requestBody($submit1);
        expect(ExtractionFixture::field($body1, 'target.account_id'))->toBe($secondSpec['id'])
            ->and(ExtractionFixture::field($body1, 'messages.1.content'))->toContain('extraction:second_opinion');

        // Tick 3: second opinion completes -> reconciles + publishes (max 2 ops total!)
        $reqHash1 = CanonicalJson::hash([
            'attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body1, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $r1 = agentHubDialogueReceipt($op1->physical_call_id, $reqHash1, $secondRaw);
        $r1['job_id'] = $jobs[1];
        $r1['actual_account_id'] = $secondSpec['id'];
        $r1['provider'] = $secondSpec['provider'];
        $r1['requested_model'] = $secondSpec['model_id'];
        $r1['reported_model'] = $secondSpec['model_id'];
        $r1['requested_effort'] = 'medium';
        $r1['attempts'][0]['account_id'] = $secondSpec['id'];
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[1], ['job_id' => $jobs[1], 'status' => 'COMPLETED', 'request_sha256' => $reqHash1]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[1].'/receipt', $r1);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[1].'/result', ['job_id' => $jobs[1], 'status' => 'COMPLETED', 'raw_output' => $secondRaw, 'output' => json_decode($secondRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $op1->physical_call_id)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($op1->physical_call_id);

        $finalLease = FinalizeFixtures::rerun($work);
        $outcome = agentHubDialogueExtract($run, $finalLease);
        if (! $outcome instanceof StageSucceeded || ! $outcome->result instanceof DocumentExtractionCompleted) {
            throw new RuntimeException('Ожидался завершённый разбор документа.');
        }
        $completed = $outcome->result;
        expect($completed->physicalCallId->value)->toBe($adoptPrimary ? $op0->physical_call_id : $op1->physical_call_id)
            ->and($completed->remoteJobId->value)->toBe($jobs[$adoptPrimary ? 0 : 1])
            ->and($completed->secondOpinion['adopted'] ?? null)->toBe($adoptPrimary ? 'primary' : 'second')
            ->and($completed->secondOpinion['primary_physical_call_id'] ?? null)->toBe($op0->physical_call_id)
            ->and($completed->secondOpinion['second_opinion_call_id'] ?? null)->toBe($op1->physical_call_id);

        expect($finish($finalLease, $outcome)->state?->value)->toBe('succeeded')
            ->and(DB::table('llm_async_operations')->count())->toBe(2);

        $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)->where('stage', 'publication')->soleValue('id'))));
        $pubLease = FinalizeFixtures::running($publication);
        expect($finish($pubLease, $publish(new PublicationInput($run->id, $run->recipe->hash, 1), $open($pubLease)))->state?->value)->toBe('succeeded');

        app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(
            ProcessUuid::random()->value,
            $basis->documentVersionId,
            $run->id->value,
            1,
        ));

        $analysis = DB::table('prc_ai_analyses')->where('analysis_run_id', $run->id->value)->where('step', 'extraction')->sole();
        $resultJson = CanonicalJson::decodeAssocObject(Assert::string($analysis->result));
        $estimate = Estimate::query()->where('analysis_run_id', $run->id->value)->sole();
        if ($secondResolves) {
            // The models agree on arithmetic. This legacy document still has no independent position manifest.
            $notes = CanonicalJson::decodeAssocObject((string) $estimate->validation_notes);
            expect($estimate->total_amount)->toBe('1000.00')
                ->and($resultJson['needs_review'] ?? null)->toBeTrue()
                ->and($resultJson['branch_reason'] ?? null)->toBeNull()
                ->and($notes['coverage_confidence'])->toBe('unknown')
                ->and($notes['needs_review'])->toBeTrue()
                ->and($notes['reask_reason'])->toBe('second_opinion_resolved')
                ->and(data_get($resultJson, 'second_opinion.status'))->toBe('confirmed')
                ->and(data_get($resultJson, 'second_opinion.adopted'))->toBe('second')
                ->and(data_get($resultJson, 'second_opinion.agreed'))->toBeTrue();
        } else {
            $notes = CanonicalJson::decodeAssocObject((string) $estimate->validation_notes);
            expect($estimate->total_amount)->toBe($adoptPrimary ? '1000.00' : '1250.00')
                ->and($resultJson['needs_review'] ?? null)->toBeTrue()
                ->and($resultJson['branch_reason'] ?? null)->toBe('second_opinion_conflict')
                ->and($notes['needs_review'] ?? null)->toBeTrue()
                ->and($notes['branch_reason'] ?? null)->toBe('second_opinion_conflict');
        }
    } finally {
        $wire->stop();
    }
})->with([
    'вторая модель подтверждает итог и исправляет позицию' => [true, false],
    'вторая модель даёт расхождение итогов и помечает needs_review' => [false, false],
    'P0.7: при большем расхождении второго мнения сохраняются оба идентификатора первичного вызова' => [false, true],
]);

test('subscription_quota extraction без доступной альтернативной модели сохраняет needs_review = true и branch_reason', function (): void {
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));

        [$run, $work] = launchAgentHubDialogue($wire, $window->run, metered: false);
        $lease = FinalizeFixtures::running($work);
        $filename = agentHubDialogueUpload($wire, $run);

        $jobId = '44000000-0000-4000-8000-000000000001';
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobId, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish($lease, agentHubDialogueExtract($run, $lease));

        $op = DB::table('llm_async_operations')->where('remote_job_id', $jobId)->sole();
        Assert::string($op->physical_call_id);
        $submit = collect($wire->receipts())->where('path', '/v1/jobs')->sole();
        $body = ExtractionFixture::requestBody($submit);
        $reqHash = CanonicalJson::hash([
            'attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $brokenRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '900.00', 'total_price_curr' => '900.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $receipt = agentHubDialogueReceipt($op->physical_call_id, $reqHash, $brokenRaw);
        $receipt['job_id'] = $jobId;
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId, ['job_id' => $jobId, 'status' => 'COMPLETED', 'request_sha256' => $reqHash]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/receipt', $receipt);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/result', ['job_id' => $jobId, 'status' => 'COMPLETED', 'raw_output' => $brokenRaw, 'output' => json_decode($brokenRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $op->physical_call_id)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($op->physical_call_id);

        $pollLease = FinalizeFixtures::rerun($work);
        expect($finish($pollLease, agentHubDialogueExtract($run, $pollLease))->state?->value)->toBe('succeeded')
            ->and(DB::table('llm_async_operations')->count())->toBe(1);

        $publication = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $run->id->value)->where('stage', 'publication')->soleValue('id'))));
        $pubLease = FinalizeFixtures::running($publication);
        expect($finish($pubLease, $publish(new PublicationInput($run->id, $run->recipe->hash, 1), $open($pubLease)))->state?->value)->toBe('succeeded');

        app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(
            ProcessUuid::random()->value,
            $window->run->documentVersionId,
            $run->id->value,
            1,
        ));

        $analysis = DB::table('prc_ai_analyses')->where('analysis_run_id', $run->id->value)->where('step', 'extraction')->sole();
        $resultJson = CanonicalJson::decodeAssocObject(Assert::string($analysis->result));
        $estimate = Estimate::query()->where('analysis_run_id', $run->id->value)->sole();
        $notes = CanonicalJson::decodeAssocObject((string) $estimate->validation_notes);

        expect($resultJson['needs_review'] ?? null)->toBeTrue()
            ->and($resultJson['branch_reason'] ?? null)->toBe('budget_pricing_unavailable')
            ->and($notes['needs_review'] ?? null)->toBeTrue()
            ->and($notes['branch_reason'] ?? null)->toBe('budget_pricing_unavailable');
    } finally {
        $wire->stop();
    }
});

test('503 pool_busy на 4+ попытках подряд в extraction и second_opinion откладывает задачу (defer) с ротацией capacity epoch без policy_review и handler_fault', function (string $hubCode): void {
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));
        $basis = $window->run;

        AgentHubFixtures::install($wire);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'capacity wait fixture');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $primarySpec = ['id' => '11111111-1111-4111-8111-111111111111', 'provider' => 'agy', 'label' => 'sub-agy', 'model_id' => 'gemini-4-hydrogen', 'vendor' => 'gemini'];
        $secondSpec = ['id' => '22222222-2222-4222-8222-222222222222', 'provider' => 'codex', 'label' => 'sub-codex', 'model_id' => 'gpt-6.1-terra', 'vendor' => 'openai'];
        $catalogTargets = [];
        foreach ([$primarySpec, $secondSpec] as $idx => $spec) {
            $model = LlmModel::query()->updateOrCreate(
                ['model_key' => $spec['model_id']],
                [
                    'vendor' => $spec['vendor'],
                    'display_name' => $spec['model_id'],
                    'complexity_tier' => 'medium',
                    'context_window_tokens' => 1_048_576,
                    'max_output_tokens' => 65_536,
                    'allowed_efforts' => ['low', 'medium', 'high'],
                    'default_effort' => 'medium',
                    'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                    'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_million_usd' => '1.00', 'output_per_million_usd' => '8.00'],
                    'is_active' => true,
                    'sort_order' => 10 + $idx,
                ],
            );
            LlmRoutingPolicy::query()->updateOrCreate(
                [
                    'scope_key' => 'any',
                    'purpose' => 'extraction',
                    'complexity_tier' => 'medium',
                    'priority' => $idx,
                ],
                [
                    'model_id' => $model->id,
                    'preferred_execution_via' => 'agenthub_cli',
                    'pinned_account_id' => null,
                    'input_mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
                    'service_tier' => 'standard',
                    'effort' => 'medium',
                    'max_output_tokens' => null,
                    'criteria' => ['requires_raw_pdf_vision' => false],
                    'criteria_schema_version' => 1,
                    'is_active' => true,
                ],
            );
            $catalogTargets[] = [
                'account_id' => $spec['id'],
                'kind' => 'cli',
                'provider' => $spec['provider'],
                'label' => $spec['label'],
                'model_id' => $spec['model_id'],
                'display_name' => $spec['model_id'],
                'allowed_efforts' => ['low', 'medium', 'high'],
                'default_effort' => 'medium',
                'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'group-'.$idx,
                'billing_mode' => 'subscription_quota',
                'billing_tier' => 'subscription_pro',
                'availability' => 'ready',
                'cooldown_until' => null,
            ];
        }
        AgentHubFixtures::json($wire, '/v1/catalog', ['revision' => 20, 'observed_at' => '2026-12-16T10:00:00Z', 'targets' => $catalogTargets]);
        app(AgentHubCatalogSynchronizer::class)->sync();

        $primaryTarget = ExecutionTarget::query()
            ->whereHas('account', fn ($q) => $q->where('remote_account_id', $primarySpec['id']))
            ->sole();
        $runId = storedDialogueCandidate($basis, $primaryTarget, 'medium');
        $run = app(AnalysisRepository::class)->getRun($runId);
        $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $runId->value)->soleValue('id'))));
        $filename = agentHubDialogueUpload($wire, $run);

        $brokenRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '900.00', 'total_price_curr' => '900.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $secondRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '1000.00', 'total_price_curr' => '1000.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $jobs = ['53000000-0000-4000-8000-000000000001', '53000000-0000-4000-8000-000000000002'];
        // Tick 1: primary submit
        $lease = FinalizeFixtures::running($work);
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobs[0], 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish($lease, agentHubDialogueExtract($run, $lease));

        // Tick 2: primary completes -> запускается second_opinion, но AgentHub 4 раза подряд отвечает 503 $hubCode!
        $op0 = DB::table('llm_async_operations')->where('remote_job_id', $jobs[0])->sole();
        Assert::string($op0->physical_call_id);
        $submit0 = collect($wire->receipts())->where('path', '/v1/jobs')->last();
        $body0 = ExtractionFixture::requestBody($submit0);
        $reqHash0 = CanonicalJson::hash([
            'attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body0, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $r0 = agentHubDialogueReceipt($op0->physical_call_id, $reqHash0, $brokenRaw);
        $r0['job_id'] = $jobs[0];
        $r0['actual_account_id'] = $primarySpec['id'];
        $r0['provider'] = $primarySpec['provider'];
        $r0['requested_model'] = $primarySpec['model_id'];
        $r0['reported_model'] = $primarySpec['model_id'];
        $r0['requested_effort'] = 'medium';
        $r0['attempts'][0]['account_id'] = $primarySpec['id'];
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[0], ['job_id' => $jobs[0], 'status' => 'COMPLETED', 'request_sha256' => $reqHash0]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[0].'/receipt', $r0);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[0].'/result', ['job_id' => $jobs[0], 'status' => 'COMPLETED', 'raw_output' => $brokenRaw, 'output' => json_decode($brokenRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $op0->physical_call_id)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($op0->physical_call_id);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            // Все аккаунты кроме second_opinion делаем cooldown-free перед каждым тиком, чтобы проверить чистую ротацию capacity epoch.
            DB::table('llm_accounts')->update(['cooldown_until' => null]);
            $wire->respond(
                '/v1/jobs',
                json_encode(['error' => ['code' => $hubCode, 'message' => 'Pool saturated']], JSON_THROW_ON_ERROR),
                503,
                ['Content-Type' => 'application/json', 'Retry-After' => '5'],
                'POST',
                recordBody: true,
            );
            $retryLease = FinalizeFixtures::rerun($work);
            if ($attempt === 1) {
                $retryLease = storedDialogueRetry($run, $retryLease, $brokenRaw, $jobs[0], $secondSpec['id']);
            }
            $before = time();
            $outcome = agentHubDialogueExtract($run, $retryLease);
            expect($outcome)->toBeInstanceOf(StageDeferred::class)
                ->and(Assert::isInstanceOf($outcome, StageDeferred::class)->reason)->not->toBe(DeferralReason::HandlerFault);
            if ($hubCode === 'pool_busy') {
                $deferred = Assert::isInstanceOf($outcome, StageDeferred::class);
                expect($deferred->reason)->toBe(DeferralReason::CapacityWait)
                    ->and($deferred->retryAt->value->getTimestamp())->toBeGreaterThanOrEqual($before + 12);
            }
            $finish($retryLease, $outcome);

            $workRow = DB::table('prc_process_work')->where('id', $work->value->value)->sole();
            expect($workRow->state)->toBe('deferred')
                ->and($workRow->reason_code)->not->toBe('handler_fault')
                ->and($workRow->reason_code)->not->toBe('policy_review');
        }

        // Проверяем: capacity epoch продвинулся, 4 попытки завершились deferred, ни одного fault_signature и ни одного policy_review!
        expect(app(AnalysisRequestRepository::class)->capacityRetryEpoch($work, 'extraction_second_opinion'))->toBeGreaterThanOrEqual(1)
            ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature')->count())->toBe(0)
            ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->where('error_code', 'handler_fault')->count())->toBe(0)
            ->and(DB::table('prc_process_handler_holds')->where('state', 'held')->count())->toBe(0);

        // На 5-м тике AgentHub освобождается и принимает second_opinion!
        DB::table('llm_accounts')->update(['cooldown_until' => null]);
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobs[1], 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        $acceptedLease = FinalizeFixtures::rerun($work);
        $acceptedOutcome = agentHubDialogueExtract($run, $acceptedLease);
        expect($acceptedOutcome)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($acceptedOutcome, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob);
        $finish($acceptedLease, $acceptedOutcome);

        $op1 = DB::table('llm_async_operations')->where('remote_job_id', $jobs[1])->sole();
        Assert::string($op1->physical_call_id);
        $submit1 = collect($wire->receipts())->where('path', '/v1/jobs')->last();
        $body1 = ExtractionFixture::requestBody($submit1);
        $reqHash1 = CanonicalJson::hash([
            'attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body1, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $r1 = agentHubDialogueReceipt($op1->physical_call_id, $reqHash1, $secondRaw);
        $r1['job_id'] = $jobs[1];
        $r1['actual_account_id'] = $secondSpec['id'];
        $r1['provider'] = $secondSpec['provider'];
        $r1['requested_model'] = $secondSpec['model_id'];
        $r1['reported_model'] = $secondSpec['model_id'];
        $r1['requested_effort'] = 'medium';
        $r1['attempts'][0]['account_id'] = $secondSpec['id'];
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[1], ['job_id' => $jobs[1], 'status' => 'COMPLETED', 'request_sha256' => $reqHash1]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[1].'/receipt', $r1);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobs[1].'/result', ['job_id' => $jobs[1], 'status' => 'COMPLETED', 'raw_output' => $secondRaw, 'output' => json_decode($secondRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $op1->physical_call_id)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($op1->physical_call_id);

        $finalLease = FinalizeFixtures::rerun($work);
        expect($finish($finalLease, agentHubDialogueExtract($run, $finalLease))->state?->value)->toBe('succeeded');
    } finally {
        $wire->stop();
    }
})->with([
    'pool_busy' => 'pool_busy',
    'route_unavailable' => 'route_unavailable',
]);

test('fallback second_opinion на primary через completedCallIdForRemoteJob не падает с QueryException (l.created_at) и конфликтом потребления', function (): void {
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready();
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));
        $basis = $window->run;

        AgentHubFixtures::install($wire);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'fallback fixture');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $primarySpec = ['id' => '11111111-1111-4111-8111-111111111111', 'provider' => 'agy', 'label' => 'sub-agy', 'model_id' => 'gemini-4-hydrogen', 'vendor' => 'gemini'];
        $secondSpec = ['id' => '22222222-2222-4222-8222-222222222222', 'provider' => 'codex', 'label' => 'sub-codex', 'model_id' => 'gpt-6.1-terra', 'vendor' => 'openai'];
        $catalogTargets = [];
        foreach ([$primarySpec, $secondSpec] as $idx => $spec) {
            $model = LlmModel::query()->updateOrCreate(
                ['model_key' => $spec['model_id']],
                [
                    'vendor' => $spec['vendor'],
                    'display_name' => $spec['model_id'],
                    'complexity_tier' => 'medium',
                    'context_window_tokens' => 1_048_576,
                    'max_output_tokens' => 65_536,
                    'allowed_efforts' => ['low', 'medium', 'high'],
                    'default_effort' => 'medium',
                    'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                    'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_million_usd' => '1.00', 'output_per_million_usd' => '8.00'],
                    'is_active' => true,
                    'sort_order' => 10 + $idx,
                ],
            );
            LlmRoutingPolicy::query()->updateOrCreate(
                [
                    'scope_key' => 'any',
                    'purpose' => 'extraction',
                    'complexity_tier' => 'medium',
                    'priority' => $idx,
                ],
                [
                    'model_id' => $model->id,
                    'preferred_execution_via' => 'agenthub_cli',
                    'pinned_account_id' => null,
                    'input_mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
                    'service_tier' => 'standard',
                    'effort' => 'medium',
                    'max_output_tokens' => null,
                    'criteria' => ['requires_raw_pdf_vision' => false],
                    'criteria_schema_version' => 1,
                    'is_active' => true,
                ],
            );
            $catalogTargets[] = [
                'account_id' => $spec['id'],
                'kind' => 'cli',
                'provider' => $spec['provider'],
                'label' => $spec['label'],
                'model_id' => $spec['model_id'],
                'display_name' => $spec['model_id'],
                'allowed_efforts' => ['low', 'medium', 'high'],
                'default_effort' => 'medium',
                'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'group-'.$idx,
                'billing_mode' => 'subscription_quota',
                'billing_tier' => 'subscription_pro',
                'availability' => 'ready',
                'cooldown_until' => null,
            ];
        }
        AgentHubFixtures::json($wire, '/v1/catalog', ['revision' => 20, 'observed_at' => '2026-12-16T10:00:00Z', 'targets' => $catalogTargets]);
        app(AgentHubCatalogSynchronizer::class)->sync();

        $primaryTarget = ExecutionTarget::query()
            ->whereHas('account', fn ($q) => $q->where('remote_account_id', $primarySpec['id']))
            ->sole();
        $runId = storedDialogueCandidate($basis, $primaryTarget, 'medium');
        $run = app(AnalysisRepository::class)->getRun($runId);
        $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $runId->value)->soleValue('id'))));
        $filename = agentHubDialogueUpload($wire, $run);

        $brokenRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '900.00', 'total_price_curr' => '900.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $primaryJob = '64000000-0000-4000-8000-000000000001';
        $lease = FinalizeFixtures::running($work);
        $wire->respond('/v1/jobs', json_encode(['job_id' => $primaryJob, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish($lease, agentHubDialogueExtract($run, $lease));

        $op0 = DB::table('llm_async_operations')->where('remote_job_id', $primaryJob)->sole();
        Assert::string($op0->physical_call_id);
        $submit0 = collect($wire->receipts())->where('path', '/v1/jobs')->last();
        $body0 = ExtractionFixture::requestBody($submit0);
        $reqHash0 = CanonicalJson::hash([
            'attachments' => [[$filename, strlen('fixture source'), hash('sha256', 'fixture source')]],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body0, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $r0 = agentHubDialogueReceipt($op0->physical_call_id, $reqHash0, $brokenRaw);
        $r0['job_id'] = $primaryJob;
        $r0['actual_account_id'] = $primarySpec['id'];
        $r0['provider'] = $primarySpec['provider'];
        $r0['requested_model'] = $primarySpec['model_id'];
        $r0['reported_model'] = $primarySpec['model_id'];
        $r0['requested_effort'] = 'medium';
        $r0['attempts'][0]['account_id'] = $primarySpec['id'];
        AgentHubFixtures::json($wire, '/v1/jobs/'.$primaryJob, ['job_id' => $primaryJob, 'status' => 'COMPLETED', 'request_sha256' => $reqHash0]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$primaryJob.'/receipt', $r0);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$primaryJob.'/result', ['job_id' => $primaryJob, 'status' => 'COMPLETED', 'raw_output' => $brokenRaw, 'output' => json_decode($brokenRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $op0->physical_call_id)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($op0->physical_call_id);

        // Вторая модель 3 раза падает не-capacity структурной ошибкой (422 unsupported_parameter) → на 1-й раз second_opinion откатывается на primary без handler_fault!
        $wire->respond(
            '/v1/jobs',
            json_encode(['error' => ['code' => 'unsupported_parameter', 'message' => 'Bad param']], JSON_THROW_ON_ERROR),
            422,
            ['Content-Type' => 'application/json'],
            'POST',
            recordBody: true,
        );
        $secondLease = FinalizeFixtures::rerun($work);
        $secondLease = storedDialogueRetry($run, $secondLease, $brokenRaw, $primaryJob, $secondSpec['id']);
        $outcome = agentHubDialogueExtract($run, $secondLease);
        expect($finish($secondLease, $outcome)->state?->value)->toBe('succeeded')
            ->and(DB::table('prc_process_attempts')->where('work_id', $work->value->value)->whereNotNull('fault_signature')->count())->toBe(0);

        $docResult = DB::table('prc_analysis_document_results')->where('analysis_run_id', $run->id->value)->sole();
        $resultJson = CanonicalJson::decodeAssocObject(Assert::string($docResult->validation_summary));
        expect($resultJson['needs_review'] ?? null)->toBeTrue()
            ->and($resultJson['branch_reason'] ?? null)->toBe('second_opinion_failed');
    } finally {
        $wire->stop();
    }
});

test('чтение подтверждённого agelto_reference.txt (reference_bundle) засчитывается при tool_calls_count > 0 без document_not_read', function (): void {
    config(['llm.agenthub.attach_reference_bundle' => true]);
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready(
            metadata: new SourceDocumentMetadata('fixture.txt', 'text/plain'),
        );
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));

        [$run, $work] = launchAgentHubDialogue($wire, $window->run);
        $lease = FinalizeFixtures::running($work);
        $filename = agentHubDialogueUpload($wire, $run);

        $refFileId = '2ae20718-d5ca-4872-a057-aabfc4e9988d';
        $ocr = PreparedReference::loadPreparedReferenceText(
            $run->documentVersionId,
            representationId: $run->representationId,
            expectedHash: $run->representationHash->hex,
        );
        $refContent = ReferenceBundle::assemble(null, $ocr, 52_428_800)->content;
        expect($refContent)->toBeString();
        AgentHubFixtures::json($wire, '/v1/files', [
            'id' => $refFileId,
            'bytes' => strlen((string) $refContent),
            'filename' => 'agelto_reference.txt',
        ], 201, 'POST');

        $jobId = '74000000-0000-4000-8000-000000000001';
        $wire->respond('/v1/jobs', json_encode(['job_id' => $jobId, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $submitOutcome = agentHubDialogueExtract($run, $lease);
        expect($submitOutcome)->toBeInstanceOf(StageDeferred::class);
        $finish($lease, $submitOutcome);

        $op = DB::table('llm_async_operations')->where('remote_job_id', $jobId)->sole();
        Assert::string($op->physical_call_id);
        $physical = $op->physical_call_id;
        $submitReq = collect($wire->receipts())->where('path', '/v1/jobs')->sole();
        $submittedBody = CanonicalJson::decodeAssocObject(Assert::string(base64_decode(Assert::string($submitReq['body_base64'] ?? null), true)));
        expect(ExtractionFixture::field($submittedBody, 'attachments'))->toBe([
            ['file_id' => AgentHubFixtures::FILE, 'role' => 'document'],
            ['file_id' => $refFileId, 'role' => 'reference'],
        ]);

        $requestHash = CanonicalJson::hash([
            'attachments' => [
                [$filename, strlen('fixture source'), hash('sha256', 'fixture source')],
                ['agelto_reference.txt', strlen((string) $refContent), hash('sha256', (string) $refContent)],
            ],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $submittedBody, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);

        $validRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '200.00',
            'source_sheet_name' => 'Смета',
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'page:1:line:1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'page:1:line:2', 'quantity' => '2', 'unit' => 'шт', 'unit_price_curr' => '100.00', 'total_price_curr' => '200.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '200.00', 'chapter_number' => null, 'source_location' => 'page:1:line:3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $usageWithRefOnly = [
            'input_tokens' => 30726,
            'cached_read_tokens' => 35487,
            'output_tokens' => 9682,
            'reasoning_tokens' => 1393,
            'tool_calls_count' => 3,
            'read_attachment_ids' => [$refFileId],
        ];
        $receipt = agentHubDialogueReceipt($physical, $requestHash, $validRaw);
        $receipt['job_id'] = $jobId;
        $receipt['usage'] = $usageWithRefOnly;
        $receipt['attempts'][0]['usage'] = $usageWithRefOnly;

        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId, ['job_id' => $jobId, 'status' => 'COMPLETED', 'request_sha256' => $requestHash]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/receipt', $receipt);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$jobId.'/result', ['job_id' => $jobId, 'status' => 'COMPLETED', 'raw_output' => $validRaw, 'output' => json_decode($validRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $physical)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($physical);

        $pollLease = FinalizeFixtures::rerun($work);
        $outcome = agentHubDialogueExtract($run, $pollLease);
        expect($finish($pollLease, $outcome)->state?->value)->toBe('succeeded');
    } finally {
        $wire->stop();
    }
});

test('отказ AgentHubDocumentRead (missing_read_attachment_ids) на втором мнении сохраняет валидный primary с needs_review=true', function (): void {
    config(['llm.agenthub.attach_reference_bundle' => true]);
    $wire = new WireFixture;
    try {
        [, $initialLease, $initialInput, $window] = PublicationRuntimeFixtures::ready(
            metadata: new SourceDocumentMetadata('fixture.txt', 'text/plain'),
        );
        $open = app(ExecutionContextFactory::class)->open(...);
        $finish = app(WorkFinalizer::class)->finish(...);
        $publish = app(PublicationHandler::class)->execute(...);
        $finish($initialLease, $publish($initialInput, $open($initialLease)));
        $basis = $window->run;

        AgentHubFixtures::install($wire);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'second opinion doc-read fallback');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $primarySpec = ['id' => '11111111-1111-4111-8111-111111111121', 'provider' => 'agy', 'label' => 'sub-agy-docread', 'model_id' => 'gemini-4-hydrogen', 'vendor' => 'gemini'];
        $secondSpec = ['id' => '22222222-2222-4222-8222-222222222232', 'provider' => 'codex', 'label' => 'sub-codex-docread', 'model_id' => 'gpt-6.1-terra', 'vendor' => 'openai'];
        $catalogTargets = [];
        foreach ([$primarySpec, $secondSpec] as $idx => $spec) {
            $model = LlmModel::query()->updateOrCreate(
                ['model_key' => $spec['model_id']],
                [
                    'vendor' => $spec['vendor'],
                    'display_name' => $spec['model_id'],
                    'complexity_tier' => 'medium',
                    'context_window_tokens' => 1_048_576,
                    'max_output_tokens' => 65_536,
                    'allowed_efforts' => ['low', 'medium', 'high'],
                    'default_effort' => 'medium',
                    'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                    'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_million_usd' => '1.00', 'output_per_million_usd' => '8.00'],
                    'is_active' => true,
                    'sort_order' => 10 + $idx,
                ],
            );
            LlmRoutingPolicy::query()->updateOrCreate(
                [
                    'scope_key' => 'any',
                    'purpose' => 'extraction',
                    'complexity_tier' => 'medium',
                    'priority' => $idx,
                ],
                [
                    'model_id' => $model->id,
                    'preferred_execution_via' => 'agenthub_cli',
                    'pinned_account_id' => null,
                    'input_mode' => AnalysisInputMode::AttachedDocumentDialogue->value,
                    'service_tier' => 'standard',
                    'effort' => 'medium',
                    'max_output_tokens' => null,
                    'criteria' => ['requires_raw_pdf_vision' => false],
                    'criteria_schema_version' => 1,
                    'is_active' => true,
                ],
            );
            $catalogTargets[] = [
                'account_id' => $spec['id'],
                'kind' => 'cli',
                'provider' => $spec['provider'],
                'label' => $spec['label'],
                'model_id' => $spec['model_id'],
                'display_name' => $spec['model_id'],
                'allowed_efforts' => ['low', 'medium', 'high'],
                'default_effort' => 'medium',
                'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'docread-group-'.$idx,
                'billing_mode' => 'subscription_quota',
                'billing_tier' => 'subscription_pro',
                'availability' => 'ready',
                'cooldown_until' => null,
            ];
        }
        AgentHubFixtures::json($wire, '/v1/catalog', ['revision' => 25, 'observed_at' => '2026-12-16T10:00:00Z', 'targets' => $catalogTargets]);
        app(AgentHubCatalogSynchronizer::class)->sync();

        $primaryTarget = ExecutionTarget::query()
            ->whereHas('account', fn ($q) => $q->where('remote_account_id', $primarySpec['id']))
            ->sole();
        $runId = storedDialogueCandidate($basis, $primaryTarget, 'medium');
        $run = app(AnalysisRepository::class)->getRun($runId);
        $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('analysis_run_id', $runId->value)->soleValue('id'))));
        $filename = agentHubDialogueUpload($wire, $run);

        $refFileId1 = '3ae20718-d5ca-4872-a057-aabfc4e9988d';
        $ocr = PreparedReference::loadPreparedReferenceText(
            $run->documentVersionId,
            representationId: $run->representationId,
            expectedHash: $run->representationHash->hex,
        );
        $refContent = ReferenceBundle::assemble(null, $ocr, 52_428_800)->content;
        expect($refContent)->toBeString();
        AgentHubFixtures::json($wire, '/v1/files', [
            'id' => $refFileId1,
            'bytes' => strlen((string) $refContent),
            'filename' => 'agelto_reference.txt',
        ], 201, 'POST');

        $brokenRaw = json_encode(['estimates' => [agentHubV2Estimate([
            'total_amount' => '1000.00',
            'source_sheet_name' => 'Смета',
            'passport' => array_merge(agentHubV2Passport(), ['tax_regime' => 'vat_exempt_no_compensation']),
            'rows' => [
                agentHubV2Row(['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1', 'source_location' => 'Смета!A1']),
                agentHubV2Row(['row_index' => 2, 'row_type' => 'item', 'name' => 'Монтаж', 'source_location' => 'Смета!A2', 'quantity' => '1', 'unit' => 'шт', 'unit_price_curr' => '900.00', 'total_price_curr' => '900.00']),
            ],
            'totals' => [
                ['node_id' => 'total', 'parent_id' => null, 'label' => 'Всего', 'kind' => 'grand_total', 'rate' => null, 'value' => '1000.00', 'chapter_number' => null, 'source_location' => 'Смета!F3'],
            ],
        ])]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $primaryJob = '64000000-0000-4000-8000-000000000101';
        $lease = FinalizeFixtures::running($work);
        $wire->respond('/v1/jobs', json_encode(['job_id' => $primaryJob, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        AgentHubFixtures::tickRemote(ProcessUuid::random()->value);
        $finish($lease, agentHubDialogueExtract($run, $lease));

        $op0 = DB::table('llm_async_operations')->where('remote_job_id', $primaryJob)->sole();
        Assert::string($op0->physical_call_id);
        $primaryCallId = $op0->physical_call_id;
        $logicalKeyHex = DB::table('llm_provider_requests')
            ->where('logical_request_id', DB::table('llm_provider_calls')->where('physical_call_id', $primaryCallId)->soleValue('logical_request_id'))
            ->selectRaw("encode(logical_key, 'hex') AS hex")
            ->soleValue('hex');
        $expectedAttachedIdentity = new RequestIdentity(
            recipeHash: $run->recipe->hash->hex,
            inputHash: $lease->inputHash->hex,
            purpose: OperationPurpose::Generate,
            semanticReaskOrdinal: 0,
            replayIntentId: $run->id->value,
            taskPurpose: 'attached_full',
        );
        expect($logicalKeyHex)->toBe($expectedAttachedIdentity->logicalKey);

        $submit0 = collect($wire->receipts())->where('path', '/v1/jobs')->last();
        $body0 = ExtractionFixture::requestBody($submit0);
        $reqHash0 = CanonicalJson::hash([
            'attachments' => [
                [$filename, strlen('fixture source'), hash('sha256', 'fixture source')],
                ['agelto_reference.txt', strlen((string) $refContent), hash('sha256', (string) $refContent)],
            ],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body0, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $r0 = agentHubDialogueReceipt($primaryCallId, $reqHash0, $brokenRaw);
        $r0['job_id'] = $primaryJob;
        $r0['actual_account_id'] = $primarySpec['id'];
        $r0['provider'] = $primarySpec['provider'];
        $r0['requested_model'] = $primarySpec['model_id'];
        $r0['reported_model'] = $primarySpec['model_id'];
        $r0['requested_effort'] = 'medium';
        $r0['attempts'][0]['account_id'] = $primarySpec['id'];
        AgentHubFixtures::json($wire, '/v1/jobs/'.$primaryJob, ['job_id' => $primaryJob, 'status' => 'COMPLETED', 'request_sha256' => $reqHash0]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$primaryJob.'/receipt', $r0);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$primaryJob.'/result', ['job_id' => $primaryJob, 'status' => 'COMPLETED', 'raw_output' => $brokenRaw, 'output' => json_decode($brokenRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $primaryCallId)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($primaryCallId);

        // Second opinion ALSO gets agelto_reference.txt uploaded in submit, then completes WITHOUT read_attachment_ids!
        $refFileId2 = '4ae20718-d5ca-4872-a057-aabfc4e9988d';
        AgentHubFixtures::json($wire, '/v1/files', [
            'id' => $refFileId2,
            'bytes' => strlen((string) $refContent),
            'filename' => 'agelto_reference.txt',
        ], 201, 'POST');
        $secondJob = '64000000-0000-4000-8000-000000000102';
        $wire->respond('/v1/jobs', json_encode(['job_id' => $secondJob, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        $secondSubmitLease = FinalizeFixtures::rerun($work);
        $secondSubmitLease = storedDialogueRetry($run, $secondSubmitLease, $brokenRaw, $primaryJob, $secondSpec['id']);
        expect($finish($secondSubmitLease, agentHubDialogueExtract($run, $secondSubmitLease)))->not->toBeNull();

        $op1 = DB::table('llm_async_operations')->where('remote_job_id', $secondJob)->sole();
        Assert::string($op1->physical_call_id);
        $secondCallId = $op1->physical_call_id;
        $submit1 = collect($wire->receipts())->where('path', '/v1/jobs')->last();
        $body1 = ExtractionFixture::requestBody($submit1);
        expect($body1->attachments)->toHaveCount(2)
            ->and(ExtractionFixture::field($body1, 'attachments.1.file_id'))->toBe($refFileId2);

        $reqHash1 = CanonicalJson::hash([
            'attachments' => [
                [$filename, strlen('fixture source'), hash('sha256', 'fixture source')],
                ['agelto_reference.txt', strlen((string) $refContent), hash('sha256', (string) $refContent)],
            ],
            'body_sha256' => CanonicalJson::hash(['dialogue' => $body1, 'inline_files' => null, 'max_tokens' => null]),
            'history' => null,
        ]);
        $r1 = agentHubDialogueReceipt($secondCallId, $reqHash1, $brokenRaw);
        $r1['job_id'] = $secondJob;
        $r1['actual_account_id'] = $secondSpec['id'];
        $r1['provider'] = $secondSpec['provider'];
        $r1['requested_model'] = $secondSpec['model_id'];
        $r1['reported_model'] = $secondSpec['model_id'];
        $r1['requested_effort'] = 'medium';
        $r1['usage'] = ['input_tokens' => 100, 'cached_read_tokens' => 0, 'output_tokens' => 50, 'reasoning_tokens' => 0, 'tool_calls_count' => 2, 'read_attachment_ids' => null];
        $r1['attempts'][0]['account_id'] = $secondSpec['id'];
        $r1['attempts'][0]['usage'] = ['tool_calls_count' => 2, 'read_attachment_ids' => null];

        AgentHubFixtures::json($wire, '/v1/jobs/'.$secondJob, ['job_id' => $secondJob, 'status' => 'COMPLETED', 'request_sha256' => $reqHash1]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$secondJob.'/receipt', $r1);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$secondJob.'/result', ['job_id' => $secondJob, 'status' => 'COMPLETED', 'raw_output' => $brokenRaw, 'output' => json_decode($brokenRaw, true, flags: JSON_THROW_ON_ERROR)]);
        DB::table('llm_async_operations')->where('physical_call_id', $secondCallId)->update([
            'remote_status' => 'completed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote($secondCallId);

        $secondPollLease = FinalizeFixtures::rerun($work);
        $finalOutcome = agentHubDialogueExtract($run, $secondPollLease);
        expect($finish($secondPollLease, $finalOutcome)->state?->value)->toBe('succeeded');

        $docResult = DB::table('prc_analysis_document_results')->where('analysis_run_id', $run->id->value)->sole();
        $summary = CanonicalJson::decodeAssocObject(Assert::string($docResult->validation_summary));
        expect($docResult->physical_call_id)->toBe($primaryCallId)
            ->and($docResult->remote_job_id)->toBe($primaryJob)
            ->and($summary['needs_review'] ?? null)->toBeTrue()
            ->and($summary['branch_reason'] ?? null)->toBe('second_opinion_failed')
            ->and(data_get($summary, 'second_opinion.status'))->toBe('failed')
            ->and(data_get($summary, 'second_opinion.error'))->toBe('missing_read_attachment_ids')
            ->and(data_get($summary, 'second_opinion.primary_physical_call_id'))->toBe($primaryCallId)
            ->and(data_get($summary, 'second_opinion.second_opinion_call_id'))->toBe($secondCallId);
    } finally {
        $wire->stop();
    }
});

test('недоступный или исчерпанный LLM-аккаунт блокирует extraction до /v1/files и authorize как policy_review, не paused', function (string $mode): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        $callsBefore = DB::table('llm_provider_calls')->count();
        $account = LlmAccount::query()->sole();
        $target = ExecutionTarget::query()->sole();

        match ($mode) {
            'account_disabled' => $account->update(['locally_enabled' => false]),
            'account_remote' => $account->update(['is_available_remote' => false]),
            'target_disabled' => $target->update(['locally_enabled' => false]),
            'balance_exhausted' => $account->update(['status' => 'balance_exhausted', 'status_reason' => 'balance_exhausted_guard']),
            default => throw new InvalidArgumentException($mode),
        };

        $outcome = agentHubDialogueExtract($run, $lease);
        expect($outcome)->toBeInstanceOf(StageBlocked::class)
            ->and(Assert::isInstanceOf($outcome, StageBlocked::class)->reason)->toBe(BlockedReason::PolicyReview)
            ->and(DB::table('llm_provider_calls')->count())->toBe($callsBefore);

        $wire->stop();
        $uploadHits = collect($wire->receipts())->where('method', 'POST')->count();
        expect($uploadHits)->toBe(0);

        $final = app(WorkFinalizer::class)->finish($lease, $outcome);
        expect($final->state?->value)->toBe('blocked')
            ->and(DB::table('prc_process_work')->where('id', $work->value->value)->soleValue('reason_code'))->toBe('policy_review')
            ->and(app(RecoveryReconciler::class)->releaseBlocked())->toBe(0);
    } finally {
        $wire->stop();
    }
})->with([
    'locally_enabled = false' => ['account_disabled'],
    'is_available_remote = false' => ['account_remote'],
    'target locally_enabled = false' => ['target_disabled'],
    'account status = balance_exhausted' => ['balance_exhausted'],
]);

test('capacity retry после двух pool_busy и доказанного not_sent освобождает только свою привязку', function (): void {
    $wire = new WireFixture;
    try {
        [$run, $work, $lease] = agentHubDialogueWork($wire);
        $execution = app(ExecutionContextFactory::class)->open($lease);
        $coordinator = app(AnalysisCallCoordinator::class);
        $async = app(AgentHubAsyncGeneration::class);
        $period = $async->requireBudget($async->connection($run, $work));
        $mapping = app(AnalysisRequestRepository::class);
        $requests = app(RequestRepository::class);
        $context = $mapping->effectiveContext($run, $work);
        $connection = app(AnalysisProviderConnections::class)->for($context);
        $schema = new CanonicalSchema(CanonicalJson::decodeObject(Assert::string($context->options['attached_schema'] ?? null)));
        $compile = static function () use ($mapping, $run, $work, $lease, $context, $connection, $schema) {
            $plan = new ProviderOperationPlan(
                new RequestIdentity($run->recipe->hash->hex, $lease->inputHash->hex, OperationPurpose::Generate,
                    0, $mapping->effectiveReplayIntentId($run->id, $work)),
                $context, $connection->pricing, $work->value->value, spendScopeKey: 'doc_ver:'.$run->documentVersionId,
            );

            return app(AgentHubWireCodec::class)->compile($plan, $connection->origin, 'sys', 'usr', $schema->object(), AgentHubFixtures::FILE);
        };
        $request = $compile();
        foreach (['busy', 'busy', 'not_sent'] as $result) {
            $operation = $coordinator->authorize($execution->lease(), $run->id, $request->operation, $period, $request, execution: $execution);
            expect(DB::transaction(fn () => $requests->claimFinancialLocked($operation, $request->fingerprint)))->toBeTrue();
            $call = $requests->get($operation->physicalCallId);
            if ($result === 'busy') {
                $receipt = app(ReceiptStore::class)->put($call, 503, '{"error":{"code":"pool_busy","message":"Pool saturated"}}');
                $coordinator->acceptAgentHubReceipt($execution->lease(), $receipt, execution: $execution);
            } else {
                DB::transaction(fn () => $requests->interruptLocked($call, provedNotSent: true));
            }
            $coordinator->pinKnownRetry($execution->lease(), $operation, execution: $execution);
        }

        expect(fn () => $async->submit($run, $execution, $request, AgentHubFixtures::FILE))
            ->toThrow(OperationDenied::class, 'capacity_wait');
        expect($mapping->capacityRetryEpoch($work))->toBe(1)
            ->and($mapping->active($work))->toBeNull()
            ->and($execution->lease()->checkpoint?->providerRecoveryPlan)->toBeInstanceOf(NoProviderRecovery::class)
            ->and(DB::table('llm_provider_calls')->where('logical_request_id', $operation->logicalRequestId)->count())->toBe(3);
        $next = $compile();
        $new = $coordinator->authorize($execution->lease(), $run->id, $next->operation, $period, $next, execution: $execution);
        expect($new->logicalRequestId)->not->toBe($operation->logicalRequestId)
            ->and($mapping->active($work)?->physicalCallId)->toBe($new->physicalCallId);
    } finally {
        $wire->stop();
    }
});

<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecLlmPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\Dto\AnalysisSummary;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Contracts\StagePublicationPreparation;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use Illuminate\Support\Facades\DB;
use Tests\Support\Doubles\ExtractionlessAnalyzer;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('structured-extraction-contract', 'analysis-execution');

test('TaskPurpose и TechSpecLlmPurpose регистрируют extract_tech_spec_proposal, сохраняя v1 и круговой проход рецепта', function (): void {
    expect(TaskPurpose::ExtractTechSpecProposal->value)->toBe('extract_tech_spec_proposal')
        ->and(TaskPurpose::ExtractTechSpecProposal->label())->not->toBe('')
        ->and(TaskPurpose::ExtractTechSpecProposal->label())->not->toBe(TaskPurpose::ExtractTechSpecProposal->value)
        ->and(TechSpecLlmPurpose::ExtractTechSpecProposal->value)->toBe('extract_tech_spec_proposal')
        ->and(TechSpecLlmPurpose::ExtractTechSpecProposal->label())->not->toBe('')
        ->and(TechSpecLlmPurpose::ExtractTechSpecProposal->label())->not->toBe(TechSpecLlmPurpose::ExtractTechSpecProposal->value)
        ->and(TechSpecLlmPurpose::ExtractTechSpecSummary->value)->toBe('extract_tech_spec_summary')
        ->and(TechSpecLlmPurpose::ExtractTechSpecSummary->label())->toBe('Извлечение резюме технического задания')
        ->and(TaskPurpose::fromPurpose(TechSpecLlmPurpose::ExtractTechSpecProposal))->toBe(TaskPurpose::ExtractTechSpecProposal)
        ->and(TaskPurpose::fromPurpose('extract_tech_spec_proposal'))->toBe(TaskPurpose::ExtractTechSpecProposal);

    $baseRecipe = AiFixtures::recipe();
    $baseJson = $baseRecipe->json;
    $baseHash = $baseRecipe->hash->hex;
    expect(AnalysisRecipe::restore($baseJson, AnalysisRecipe::CODEC_VERSION))->toEqual($baseRecipe)
        ->and(AnalysisRecipe::restore($baseJson, AnalysisRecipe::CODEC_VERSION)->hash->hex)->toBe($baseHash);

    $schema = new CanonicalSchema([
        'type' => 'object',
        'properties' => (object) ['claims' => (object) ['type' => 'array']],
        'required' => ['claims'],
        'additionalProperties' => false,
    ]);
    $prompt = new PromptSnapshot('Извлеки проверяемые требования из ТЗ.', 1);

    $fromDomainEnum = new AnalysisRecipe(
        preparationHash: $baseRecipe->preparationHash,
        analyzerVersion: $baseRecipe->analyzerVersion,
        tasks: new TaskManifest([
            $baseRecipe->tasks->task(TaskPurpose::Screening),
            new TaskSnapshot(TaskPurpose::ExtractTechSpecProposal, $prompt, $schema),
        ]),
        llm: $baseRecipe->llm,
        coverage: $baseRecipe->coverage,
        currency: $baseRecipe->currency,
        locale: $baseRecipe->locale,
        screening: $baseRecipe->screening,
    );
    $fromTechSpecEnum = new AnalysisRecipe(
        preparationHash: $baseRecipe->preparationHash,
        analyzerVersion: $baseRecipe->analyzerVersion,
        tasks: new TaskManifest([
            $baseRecipe->tasks->task(TaskPurpose::Screening),
            new TaskSnapshot(TechSpecLlmPurpose::ExtractTechSpecProposal, $prompt, $schema),
        ]),
        llm: $baseRecipe->llm,
        coverage: $baseRecipe->coverage,
        currency: $baseRecipe->currency,
        locale: $baseRecipe->locale,
        screening: $baseRecipe->screening,
    );

    $restored = AnalysisRecipe::restore($fromTechSpecEnum->json, AnalysisRecipe::CODEC_VERSION);
    expect($fromTechSpecEnum->json)->toBe($fromDomainEnum->json)
        ->and($fromTechSpecEnum->hash)->toEqual($fromDomainEnum->hash)
        ->and($restored)->toEqual($fromDomainEnum)
        ->and($restored->tasks->task(TaskPurpose::ExtractTechSpecProposal)->purpose)->toBe(TaskPurpose::ExtractTechSpecProposal)
        ->and($restored->tasks->task(TechSpecLlmPurpose::ExtractTechSpecProposal)->purpose)->toBe(TaskPurpose::ExtractTechSpecProposal);
});

test('неизвестный task_purpose в рецепте кидает InvalidArgumentException (не ValueError) и даёт StageBlocked(InvalidRecipeConfiguration) в AnalysisStageRouter', function (): void {
    $baseRecipe = AiFixtures::recipe();
    $screening = $baseRecipe->tasks->task(TaskPurpose::Screening);

    // 1. Попытка запечатать неизвестное назначение (включая v1 extract_tech_spec_summary) даёт InvalidArgumentException, а не ValueError.
    foreach ([TechSpecLlmPurpose::ExtractTechSpecSummary, 'unknown_purpose_v99'] as $unknownPurpose) {
        try {
            new AnalysisRecipe(
                preparationHash: $baseRecipe->preparationHash,
                analyzerVersion: $baseRecipe->analyzerVersion,
                tasks: new TaskManifest([
                    $screening,
                    new TaskSnapshot($unknownPurpose, $screening->prompt, $screening->schema),
                ]),
                llm: $baseRecipe->llm,
                coverage: $baseRecipe->coverage,
                currency: $baseRecipe->currency,
                locale: $baseRecipe->locale,
                screening: $baseRecipe->screening,
            );
            $this->fail('Expected InvalidArgumentException for unknown task purpose.');
        } catch (InvalidArgumentException $error) {
            expect($error->getPrevious())->toBeInstanceOf(ValueError::class);
        }
    }

    // 2. Восстановление канонического JSON с неизвестным purpose кидает InvalidArgumentException (не необработанный ValueError).
    $tampered = json_decode($baseRecipe->json, true, flags: JSON_THROW_ON_ERROR);
    $tampered['tasks']['tasks'][0]['purpose'] = 'unregistered_step';
    usort(
        $tampered['tasks']['tasks'],
        static fn (array $left, array $right): int => strcmp((string) $left['purpose'], (string) $right['purpose']),
    );
    $tamperedJson = CanonicalJson::encode($tampered);
    $tamperedHash = ContentHash::of($tamperedJson);

    try {
        AnalysisRecipe::restore($tamperedJson, AnalysisRecipe::CODEC_VERSION);
        $this->fail('Expected InvalidArgumentException from AnalysisRecipe::restore().');
    } catch (InvalidArgumentException $error) {
        expect($error->getMessage())->toBe('Unknown analysis task purpose.')
            ->and($error->getPrevious())->toBeInstanceOf(ValueError::class);
    }

    // 3. В реальной БД при таком рецепте AnalysisStageRouter возвращает StageBlocked(InvalidRecipeConfiguration) вместо падения демона.
    [, , $window] = ExtractionRuntimeFixtures::work();
    $run = $window->run;
    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at) VALUES (decode(?, 'hex'), ?::jsonb, now())",
        [$tamperedHash->hex, $tamperedJson],
    );
    DB::statement('ALTER TABLE prc_analysis_runs DISABLE TRIGGER prc_analysis_runs_immutable');
    try {
        DB::update(
            "UPDATE prc_analysis_runs SET recipe_hash = decode(?, 'hex'), screening_result = ?::jsonb, screening_result_schema_version = 2, screening_disposition = 'extract' WHERE id = ?",
            [$tamperedHash->hex, '{"document_type":"tech_spec"}', $run->id->value],
        );
    } finally {
        DB::statement('ALTER TABLE prc_analysis_runs ENABLE TRIGGER prc_analysis_runs_immutable');
    }

    $plugin = Mockery::mock(SupportsAnalysisPipeline::class);
    $plugin->shouldReceive('promptSteps', 'purposes')->andReturn([]);
    $plugin->shouldReceive('hasExtraction')->andReturn(true);
    $plugin->shouldReceive('usesWindowPlan')->andReturn(false);
    app()->instance(SupportsAnalysisPipeline::class, $plugin);
    config(['ai.analyzers' => [AiDocumentType::TechSpec->value => SupportsAnalysisPipeline::class]]);

    $router = new AnalysisStageRouter(app(AnalysisRepository::class), new DocumentAnalyzerRegistry(app()));
    $input = new DocumentExtractionInput($run->id, $tamperedHash);

    $workId = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($workId, $input, $run): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $workId,
            input: $input,
            inputRevision: $run->expectedDocumentHeadGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });
    $lease = FinalizeFixtures::running($workId);
    $execution = app(ExecutionContextFactory::class)->open($lease);

    expect(fn () => $router->pipeline($input))->toThrow(PublicationBlocked::class);

    $outcome = $router->execute($input, $execution);
    expect($outcome)->toBeInstanceOf(StageBlocked::class)
        ->and($outcome->reason)->toBe(BlockedReason::InvalidRecipeConfiguration);
});

test('ExtractionStageCodec кодирует и декодирует DocumentExtractionProgress v6, DocumentExtractionEnvelope и legacy v1-v5 побитово идемпотентно', function (): void {
    $codec = new ExtractionStageCodec;

    expect($codec->initialCheckpoint())->toBeInstanceOf(ExtractionProgress::class);

    // Schema v6: минимальный и полный DocumentExtractionProgress.
    $minimalV6 = new DocumentExtractionProgress;
    $encodedMinimal = $codec->encodeCheckpoint($minimalV6);
    $decodedMinimal = $codec->decodeCheckpoint($encodedMinimal);
    expect($encodedMinimal->schemaVersion)->toBe(6)
        ->and($decodedMinimal)->toEqual($minimalV6)
        ->and($codec->encodeCheckpoint($decodedMinimal)->json)->toBe($encodedMinimal->json);

    $fullV6 = new DocumentExtractionProgress(
        inputHash: ContentHash::of('tech-spec-input'),
        receiptId: LedgerFixtures::uuid(),
        reaskOrdinal: 1,
        blockedReason: BlockedReason::AiResponseInvalid,
        intelSynthesisId: LedgerFixtures::uuid(),
        epochMonth: '2026-12-01',
        payloadSha256: ContentHash::of('envelope-payload'),
    );
    $encodedFull = $codec->encodeCheckpoint($fullV6);
    $decodedFull = $codec->decodeCheckpoint($encodedFull);
    expect($encodedFull->schemaVersion)->toBe(6)
        ->and($decodedFull)->toEqual($fullV6)
        ->and($codec->encodeCheckpoint($decodedFull)->json)->toBe($encodedFull->json);

    // DocumentExtractionEnvelope (document-extraction/1) с секциями, покрытием и source_observed_at.
    $envelope = new DocumentExtractionEnvelope(
        sections: [
            [
                'role' => 'tech_spec',
                'fragment_span' => ['part_start' => 0, 'part_end' => 3],
                'schema' => 'tech-spec-proposal/2',
                'status' => 'accepted',
                'null_reason' => null,
                'payload' => ['claims' => [['item' => 'Насос ЦНС 180-128']], 'issues' => []],
                'prompt_version' => 'extraction:tech_spec_proposal_v2@1',
                'span_hash' => ContentHash::of('span:0-3')->hex,
                'claims_count' => 1,
                'issues_count' => 0,
            ],
            [
                'role' => 'estimate_ref',
                'fragment_span' => ['sheet' => 'ЛСР-1'],
                'schema' => 'estimate-ref/1',
                'status' => 'ref_only',
                'null_reason' => null,
                'payload' => null,
                'estimate_id' => 42,
            ],
            [
                'role' => 'marketplace_offer',
                'fragment_span' => [],
                'schema' => 'marketplace-offer/1',
                'status' => 'empty',
                'null_reason' => 'not_stated',
                'payload' => [],
                'source_channel' => 'ozon',
            ],
        ],
        coverage: ['parts_read' => 4, 'parts_total' => 4, 'complete' => true],
        sourceObservedAt: '2026-12-20T10:15:30Z',
    );
    $encodedEnvelope = $codec->encodeEnvelope($envelope);
    $decodedEnvelope = $codec->decodeEnvelope($encodedEnvelope);
    expect($envelope->stage())->toBe(StageCode::Extraction)
        ->and($encodedEnvelope->schemaVersion)->toBe(1)
        ->and($decodedEnvelope)->toEqual($envelope)
        ->and($codec->encodeEnvelope($decodedEnvelope)->json)->toBe($encodedEnvelope->json)
        ->and(DocumentExtractionEnvelope::fromArray($decodedEnvelope->toArray())->toJson())->toBe($envelope->toJson())
        ->and($decodedEnvelope->sha256())->toEqual($envelope->sha256());

    // Побитовая совместимость legacy v1–v5.
    $legacyCases = [
        1 => new ExtractionProgress,
        2 => new AttachedDocumentUpload(LedgerFixtures::uuid(), ContentHash::of('legacy-file-v2')),
        3 => new AttachedDocumentUpload(
            fileId: LedgerFixtures::uuid(),
            sourceHash: ContentHash::of('legacy-file-v3'),
            reaskCount: 1,
            primaryCostUsd: '0.01230000',
            cumulativeReaskCostUsd: '0.00450000',
            previousJobId: 'job-v3',
            pendingCanonicalJson: '{"rows":[]}',
            pendingRepairPayload: ['reason' => 'arithmetic'],
            escalationMode: 'repair_escalated',
        ),
        4 => new ExtractionProgress(
            repairAttempts: 1,
            primaryCostUsd: '0.02000000',
            cumulativeRepairCostUsd: '0.00500000',
            repairReason: 'missing_rows',
            repairPayload: ['scope' => 'window'],
            pendingFallbackChunkJson: '{"rows":[]}',
        ),
        5 => new ExtractionProgress(
            checkpoint: new ExtractionCheckpoint([new PositionRange(0, 10)], []),
            calls: 2,
            repairAttempts: 0,
        ),
    ];

    foreach ($legacyCases as $expectedVersion => $checkpoint) {
        $encoded = $codec->encodeCheckpoint($checkpoint);
        $decoded = $codec->decodeCheckpoint($encoded);
        expect($encoded->schemaVersion)->toBe($expectedVersion)
            ->and($decoded)->toEqual($checkpoint)
            ->and($codec->encodeCheckpoint($decoded)->json)->toBe($encoded->json);
    }

    // Негативные проверки: неизвестная версия (v99), повреждённый v6 и битый envelope.
    expect(fn () => $codec->decodeCheckpoint(new VersionedPayload('{}', 99)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload(null, null)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload('{"input_hash":null}', 6)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload(CanonicalJson::encode([
            'input_hash' => null,
            'receipt_id' => null,
            'reask_ordinal' => 0,
            'blocked_reason' => null,
            'intel_synthesis_id' => null,
            'epoch_month' => null,
            'payload_sha256' => null,
            'extra_key' => true,
        ]), 6)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload(CanonicalJson::encode([
            'input_hash' => 'not-a-sha256',
            'receipt_id' => null,
            'reask_ordinal' => 0,
            'blocked_reason' => null,
            'intel_synthesis_id' => null,
            'epoch_month' => null,
            'payload_sha256' => null,
        ]), 6)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload(CanonicalJson::encode([
            'input_hash' => null,
            'receipt_id' => null,
            'reask_ordinal' => 2,
            'blocked_reason' => null,
            'intel_synthesis_id' => null,
            'epoch_month' => null,
            'payload_sha256' => null,
        ]), 6)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload(CanonicalJson::encode([
            'input_hash' => null,
            'receipt_id' => null,
            'reask_ordinal' => 0,
            'blocked_reason' => 'nonexistent_reason',
            'intel_synthesis_id' => null,
            'epoch_month' => null,
            'payload_sha256' => null,
        ]), 6)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeCheckpoint(new VersionedPayload(CanonicalJson::encode([
            'input_hash' => null,
            'receipt_id' => null,
            'reask_ordinal' => 0,
            'blocked_reason' => null,
            'intel_synthesis_id' => LedgerFixtures::uuid()->value,
            'epoch_month' => '2026-12-15',
            'payload_sha256' => ContentHash::of('x')->hex,
        ]), 6)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $codec->decodeEnvelope(new VersionedPayload($encodedEnvelope->json, 2)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DocumentExtractionEnvelope::fromJson('{"schema":"document-extraction/99","sections":[],"coverage":{},"source_observed_at":null}'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new DocumentExtractionEnvelope(sections: [[
            'role' => 'unknown_role',
            'fragment_span' => [],
            'schema' => 's/1',
            'status' => 'accepted',
            'null_reason' => null,
            'payload' => null,
        ]]))->toThrow(InvalidArgumentException::class);

    // Конкурентное/чередующееся декодирование v1–v5 (сметы) и v6 (ТЗ) на одном воркере без порчи состояния.
    $encodedStreams = [
        'v1' => [$codec->encodeCheckpoint($legacyCases[1]), $legacyCases[1]],
        'v2' => [$codec->encodeCheckpoint($legacyCases[2]), $legacyCases[2]],
        'v3' => [$codec->encodeCheckpoint($legacyCases[3]), $legacyCases[3]],
        'v4' => [$codec->encodeCheckpoint($legacyCases[4]), $legacyCases[4]],
        'v5' => [$codec->encodeCheckpoint($legacyCases[5]), $legacyCases[5]],
        'v6_min' => [$encodedMinimal, $minimalV6],
        'v6_full' => [$encodedFull, $fullV6],
    ];
    for ($iteration = 0; $iteration < 20; $iteration++) {
        foreach ($encodedStreams as [$payload, $expected]) {
            $decoded = $codec->decodeCheckpoint($payload);
            expect($decoded)->toEqual($expected)
                ->and($codec->encodeCheckpoint($decoded)->json)->toBe($payload->json);
        }
        $decodedEnv = $codec->decodeEnvelope($encodedEnvelope);
        expect($decodedEnv)->toEqual($envelope)
            ->and($codec->encodeEnvelope($decodedEnv)->json)->toBe($encodedEnvelope->json);
    }
});

test('DocumentAnalyzerRegistry разделяет pipeline() и registeredPipeline(), сохраняя исполнение in-flight работ после выключения флага', function (): void {
    [, , $window] = ExtractionRuntimeFixtures::work();
    $run = $window->run;
    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => '{"document_type":"tech_spec"}',
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'extract',
    ]);

    $state = (object) [
        'enabled' => true,
        'progressSaved' => null,
        'extractionResultSaved' => null,
        'publicationPrepared' => false,
        'publicationSaved' => false,
    ];

    $extractionHandler = new class($state) implements StageHandler
    {
        public function __construct(private readonly object $state) {}

        public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
        {
            if ($this->state->progressSaved === null) {
                $progress = new DocumentExtractionProgress(
                    inputHash: ContentHash::of('doc-input'),
                    receiptId: LedgerFixtures::uuid(),
                    reaskOrdinal: 0,
                );

                return new StagePartial($progress, new MissingParts(['awaiting_synthesis']));
            }

            return new StageSucceeded(new DocumentExtractionEnvelope(
                sections: [[
                    'role' => 'tech_spec',
                    'fragment_span' => ['part_start' => 0, 'part_end' => 1],
                    'schema' => 'tech-spec-proposal/2',
                    'status' => 'accepted',
                    'null_reason' => null,
                    'payload' => ['claims' => []],
                ]],
                coverage: ['parts_read' => 1, 'parts_total' => 1],
                sourceObservedAt: '2026-12-20T12:00:00Z',
            ));
        }
    };

    $publicationHandler = new class implements StageHandler
    {
        public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
        {
            assert($input instanceof PublicationInput);

            return new StageSucceeded(new PublicationCompleted(
                runId: $input->analysisRunId,
                recipeHash: $input->recipeHash,
                generation: $input->resultGeneration,
                digest: ContentHash::of('tech-spec-pub'),
            ));
        }
    };

    $resultsRepository = new class($state) implements StagePublicationPreparation, StageResultRepository
    {
        public function __construct(private readonly object $state) {}

        public function preparePublication(ValidatedStageResult $result): void
        {
            $this->state->publicationPrepared = true;
        }

        public function storeProgress(WorkInput $input, StageCheckpoint $progress): void
        {
            $this->state->progressSaved = $progress;
        }

        public function storeResult(WorkInput $input, ValidatedStageResult $result): array
        {
            if ($input->stage() === StageCode::Extraction) {
                $this->state->extractionResultSaved = $result;
            } else {
                $this->state->publicationSaved = true;
            }

            return [];
        }
    };

    $pipeline = new class($state, $extractionHandler, $publicationHandler, $resultsRepository) implements SupportsAnalysisPipeline
    {
        public function __construct(
            private readonly object $state,
            private readonly StageHandler $extractionHandler,
            private readonly StageHandler $publicationHandler,
            private readonly StageResultRepository $resultsRepository,
        ) {}

        public function hasExtraction(): bool
        {
            return $this->state->enabled;
        }

        public function dispatchExtraction(int $documentId): void {}

        public function promptSteps(): array
        {
            return [];
        }

        public function purposes(): array
        {
            return [];
        }

        public function summarize(Analysis $analysis): AnalysisSummary
        {
            return new AnalysisSummary('ТЗ');
        }

        public function tasks(Closure $prompt): array
        {
            return [];
        }

        public function usesWindowPlan(): bool
        {
            return false;
        }

        public function handler(StageCode $stage): StageHandler
        {
            return $stage === StageCode::Extraction ? $this->extractionHandler : $this->publicationHandler;
        }

        public function results(StageCode $stage): StageResultRepository
        {
            return $this->resultsRepository;
        }
    };

    app()->instance($pipeline::class, $pipeline);
    config(['ai.analyzers' => [
        AiDocumentType::TechSpec->value => $pipeline::class,
        AiDocumentType::Protocol->value => ExtractionlessAnalyzer::class,
    ]]);

    $registry = new DocumentAnalyzerRegistry(app());
    $router = new AnalysisStageRouter(app(AnalysisRepository::class), $registry);

    // До выключения флага admission и runtime оба видят пайплайн.
    expect($registry->pipeline(AiDocumentType::TechSpec))->toBe($pipeline)
        ->and($registry->registeredPipeline(AiDocumentType::TechSpec))->toBe($pipeline)
        ->and($registry->pipeline(AiDocumentType::Protocol))->toBeNull()
        ->and($registry->registeredPipeline(AiDocumentType::Protocol))->toBeNull();

    // Выключаем флаг hasExtraction() ПОСЛЕ постановки работы (kill-switch).
    $state->enabled = false;
    expect($registry->pipeline(AiDocumentType::TechSpec))->toBeNull()
        ->and($registry->registeredPipeline(AiDocumentType::TechSpec))->toBe($pipeline);

    $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);
    $publicationInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    $windowInput = new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash);

    // Негатив: ExtractionWindowInput для usesWindowPlan() === false -> PublicationBlocked / StageBlocked(InvalidRecipeConfiguration).
    try {
        $router->pipeline($windowInput);
        $this->fail('Expected PublicationBlocked for ExtractionWindowInput on non-windowed analyzer.');
    } catch (PublicationBlocked $blocked) {
        expect($blocked->reason)->toBe(BlockedReason::InvalidRecipeConfiguration);
    }

    $workId = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($workId, $extractionInput, $run): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $workId,
            input: $extractionInput,
            inputRevision: $run->expectedDocumentHeadGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });
    $execution = app(ExecutionContextFactory::class)->open(FinalizeFixtures::running($workId));

    $windowOutcome = $router->execute($windowInput, $execution);
    expect($windowOutcome)->toBeInstanceOf(StageBlocked::class)
        ->and($windowOutcome->reason)->toBe(BlockedReason::InvalidRecipeConfiguration);

    // In-flight DocumentExtractionInput проходит паузу -> checkpoint v6 -> возобновление -> фиксацию результата при выключенном флаге.
    expect($router->pipeline($extractionInput))->toBe($pipeline)
        ->and($router->pipeline($publicationInput))->toBe($pipeline);

    $firstOutcome = $router->execute($extractionInput, $execution);
    expect($firstOutcome)->toBeInstanceOf(StagePartial::class)
        ->and($firstOutcome->checkpoint)->toBeInstanceOf(DocumentExtractionProgress::class);
    $router->storeProgress($extractionInput, $firstOutcome->checkpoint);

    $secondOutcome = $router->execute($extractionInput, $execution);
    expect($secondOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($secondOutcome->result)->toBeInstanceOf(DocumentExtractionEnvelope::class);
    $router->storeResult($extractionInput, $secondOutcome->result);

    // In-flight PublicationInput проходит preparePublication + execute + storeResult при выключенном флаге.
    $pubOutcome = $router->execute($publicationInput, $execution);
    expect($pubOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($pubOutcome->result)->toBeInstanceOf(PublicationCompleted::class);
    $router->preparePublication($pubOutcome->result);
    $router->storeResult($publicationInput, $pubOutcome->result);

    expect($state->progressSaved)->toBeInstanceOf(DocumentExtractionProgress::class)
        ->and($state->extractionResultSaved)->toBeInstanceOf(DocumentExtractionEnvelope::class)
        ->and($state->publicationPrepared)->toBeTrue()
        ->and($state->publicationSaved)->toBeTrue();
});

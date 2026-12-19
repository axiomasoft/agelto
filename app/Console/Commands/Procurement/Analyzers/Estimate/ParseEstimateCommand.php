<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate;

use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\CliAnalysisStorage;
use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\CliAnalysisWork;
use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\CliEstimateStitcher;
use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\CliEstimateVerification;
use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\EstimateParseProfile;
use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\LiveEstimateCall;
use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\LiveEstimateReport;
use App\Console\Commands\Procurement\Analyzers\Estimate\Parsing\LiveEstimateRun;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Analyzers\Estimate\EvaluationRepository;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalMetrics;
use App\Services\Procurement\Analyzers\Estimate\Eval\LocalEstimateSourcePreparer;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Локальный CLI-инструмент разбора сметы (.pdf/.xlsx/.xls/.gsfx или код эталона).
 * По умолчанию работает в режиме --dry-run (ноль HTTP, ноль расходов).
 * Режим --live требует явного --cap= и активного provisioned-подключения, исполняясь строго через
 * RequestLedger + ReceiptStore + StructuredCallExecutor + AnalysisProviderSendGate.
 */
#[Description('Разобрать смету локально (--dry-run по умолчанию, --live через канонический леджер)')]
#[AsCommand(name: 'estimate:parse')]
#[Signature('estimate:parse
        {source : Path to .pdf/.xlsx/.xls/.gsfx file or fixture code}
        {--profile= : Explicit LLM profile from config/llm.php}
        {--dry-run : Compile wire & inspect plan without HTTP}
        {--live : Execute through canonical RequestLedger + AnalysisProviderSendGate}
        {--cap= : Explicit USD budget cap required for --live}
        {--stage=all : screening|discovery|all}
        {--gold= : Optional path to .gold.json for EvalMetrics diff}
        {--json : Machine-readable JSON output}')]
final class ParseEstimateCommand extends Command
{
    private const int DEFAULT_WINDOW_SPAN = 10;

    private const int DEFAULT_OVERLAP = 2;

    private readonly EstimateParseProfile $profiles;

    private readonly LiveEstimateRun $live;

    public function __construct(
        private readonly LocalEstimateSourcePreparer $sourcePreparer,
        private readonly AnalysisRecipeFactory $recipeFactory,
        private readonly StructuredCallExecutor $executor,
        private readonly CanonicalSchemaValidator $schemaValidator,
        private readonly ProviderSchemaCompiler $schemaCompiler,
        EvalMetrics $evalMetrics,
        EstimateArithmeticVerifier $arithmeticVerifier = new EstimateArithmeticVerifier,
        ChunkStitcher $chunkStitcher = new ChunkStitcher,
        ReaskPolicy $reaskPolicy = new ReaskPolicy,
        EvaluationRepository $evaluation = new EvaluationRepository,
    ) {
        parent::__construct();
        $this->profiles = new EstimateParseProfile;
        $report = new LiveEstimateReport($evalMetrics, $this->profiles);
        $calls = new LiveEstimateCall($executor, $schemaCompiler, $evaluation);
        $storage = new CliAnalysisStorage($evaluation);
        $work = new CliAnalysisWork($evaluation);
        $stitching = new CliEstimateStitcher($chunkStitcher);
        $verification = new CliEstimateVerification($arithmeticVerifier, $reaskPolicy, $stitching);
        $this->live = new LiveEstimateRun(
            $recipeFactory,
            $report,
            $calls,
            $storage,
            $work,
            $this->profiles,
            $verification,
        );
    }

    public function handle(): int
    {
        $live = (bool) $this->option('live');
        if ($live && $this->option('dry-run')) {
            $this->error('Выберите один режим разбора: --dry-run или --live.');

            return self::FAILURE;
        }

        $stage = $this->optionString('stage', 'all');
        if (! in_array($stage, ['screening', 'discovery', 'all'], true)) {
            $this->error("Недопустимый --stage={$stage} (ожидается screening|discovery|all).");

            return self::FAILURE;
        }

        $sourceArg = $this->argument('source');
        try {
            $resolved = $this->sourcePreparer->resolveSource($sourceArg);
            if ($resolved === null) {
                $this->error("Источник не найден или формат не поддерживается: {$sourceArg}");

                return self::FAILURE;
            }

            $prepared = $this->sourcePreparer->prepareDocument($resolved['path'], $resolved['format']);
        } catch (\Throwable $failure) {
            $this->error('Ошибка подготовки документа: '.$failure->getMessage());

            return self::FAILURE;
        }

        $manifest = $prepared['manifest'];
        $wholeRange = new PageRange(0, $manifest->pageCount);
        $coverage = new CoverageStrategy(
            windowSpan: min(self::DEFAULT_WINDOW_SPAN, max(1, $manifest->pageCount)),
            overlap: $manifest->pageCount > 2 ? min(self::DEFAULT_OVERLAP, $manifest->pageCount - 1) : 0,
        );
        $windows = $this->planWindows($wholeRange, $coverage, $manifest->anchors);

        if (! $live) {
            return $this->runDryRun(
                format: $resolved['format'],
                sourcePath: $resolved['path'],
                rawText: $prepared['raw'],
                anchoredText: $prepared['anchored'],
                preparationHash: $prepared['hash'],
                manifest: $manifest,
                coverageSpec: $prepared['coverage'],
                coverage: $coverage,
                windows: $windows,
                stage: $stage,
            );
        }

        return $this->live->runLive(
            $this,
            format: $resolved['format'],
            sourcePath: $resolved['path'],
            rawText: $prepared['raw'],
            anchoredText: $prepared['anchored'],
            preparationHash: $prepared['hash'],
            manifest: $manifest,
            coverageSpec: $prepared['coverage'],
            coverage: $coverage,
            stage: $stage,
            defaultGoldPath: $resolved['gold_path'],
        );
    }

    /**
     * @param  list<PageRange>  $windows
     */
    private function runDryRun(
        string $format,
        string $sourcePath,
        string $rawText,
        string $anchoredText,
        ContentHash $preparationHash,
        PageSourceManifest $manifest,
        RepresentationCoverage $coverageSpec,
        CoverageStrategy $coverage,
        array $windows,
        string $stage,
    ): int {
        $profileOption = $this->profiles->optionNullableString($this, 'profile');

        try {
            $target = $this->profiles->resolveDryRunProfile($profileOption, $this->profiles->localAnalysisInput($manifest, $coverageSpec, $rawText));
        } catch (\Throwable $failure) {
            $this->error('Не удалось разрешить LLM-профиль для --dry-run: '.$failure->getMessage());

            return self::FAILURE;
        }

        $recipe = $this->recipeFactory->make($preparationHash, $target['context'], $coverage);
        foreach ($recipe->tasks->tasks as $task) {
            $this->schemaValidator->assertSchema($task->schema);
        }

        $screeningSnapshot = $recipe->tasks->task(TaskPurpose::Screening);
        $providerSchema = $this->schemaCompiler->compile($screeningSnapshot->schema);
        $token = substr(hash('sha256', $recipe->hash->hex.':'.$preparationHash->hex), 0, 12);
        $document = (new UntrustedDocumentSanitizer)->wrap($anchoredText, $token);
        $user = $document."\n\n".CanonicalJson::encode(['semantic_reask_ordinal' => 0]);

        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $recipe->hash->hex,
                inputHash: $preparationHash->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: (string) Str::uuid(),
            ),
            context: $target['context'],
            pricing: $target['pricing'],
            consumerCorrelationId: 'cli-dry-run',
            generation: new ProviderGenerationInput(
                system: $screeningSnapshot->prompt,
                user: $user,
                schema: $providerSchema,
                purpose: TaskPurpose::Screening,
            ),
        );

        $wire = $this->executor->compileGeneration($plan, $target['origin']);
        $authHeader = $this->redactAuthScheme($wire->authScheme);
        $plannedCalls = match ($stage) {
            'screening' => 1,
            'discovery' => 2,
            default => 2 + count($windows),
        };
        $totalUpperBound = bcmul($target['pricing']->upperBound, (string) $plannedCalls, 8);

        $report = [
            'mode' => 'dry-run',
            'source' => $sourcePath,
            'format' => $format,
            'page_count' => $manifest->pageCount,
            'char_count' => strlen($anchoredText),
            'provider' => $target['context']->provider,
            'model' => $target['context']->model,
            'endpoint_url' => $wire->endpoint,
            'auth_header_scheme' => $authHeader,
            'stage' => $stage,
            'window_plan' => [
                'window_span' => $coverage->windowSpan,
                'overlap' => $coverage->overlap,
                'window_count' => count($windows),
                'ranges' => array_map(static fn (PageRange $r): array => $r->fields(), $windows),
            ],
            'budget_upper_bound' => [
                'currency' => $target['pricing']->currency,
                'per_call' => $target['pricing']->upperBound,
                'planned_calls' => $plannedCalls,
                'total_upper_bound' => $totalUpperBound,
            ],
            'wire_body_sha256' => $wire->bodyHash,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('estimate:parse [dry-run] — 0 HTTP, 0 USD');
        $this->table(
            ['Параметр', 'Значение'],
            [
                ['Формат', $format],
                ['Страниц', (string) $manifest->pageCount],
                ['Символов (anchored)', (string) strlen($anchoredText)],
                ['Провайдер', $target['context']->provider],
                ['Модель', $target['context']->model],
                ['Endpoint URL', $wire->endpoint],
                ['Auth Header', $authHeader],
                ['Окон (plan)', count($windows)." (span={$coverage->windowSpan}, overlap={$coverage->overlap})"],
                ['Бюджет upper bound (call)', $target['pricing']->upperBound.' '.$target['pricing']->currency],
                ['Бюджет upper bound (total)', $totalUpperBound.' '.$target['pricing']->currency." ({$plannedCalls} calls)"],
            ],
        );

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $sourceAnchors
     * @return list<PageRange>
     */
    private function planWindows(PageRange $whole, CoverageStrategy $coverage, array $sourceAnchors = []): array
    {
        $windows = [];
        for ($start = $whole->start; $start < $whole->end;) {
            $end = min($whole->end, $start + $coverage->windowSpan);
            if ($sourceAnchors !== []) {
                $countLineAnchors = static fn (int $sliceStart, int $sliceEnd): int => count(array_filter(
                    $sourceAnchors,
                    static fn (int $page, string $anchor): bool => $page >= $sliceStart && $page < $sliceEnd && preg_match('/^page:[0-9]+$/D', $anchor) !== 1,
                    ARRAY_FILTER_USE_BOTH,
                ));
                while ($end > $start + 1 && $countLineAnchors($start, $end) > 4096) {
                    $end--;
                }
            }
            $windows[] = new PageRange($start, $end);
            if ($end === $whole->end) {
                break;
            }
            $start = $end;
        }

        return $windows;
    }

    private function redactAuthScheme(AuthHeaderScheme $scheme): string
    {
        return match ($scheme) {
            AuthHeaderScheme::Bearer => 'Authorization: Bearer ***',
            AuthHeaderScheme::XGoogApiKey => 'x-goog-api-key: ***',
            AuthHeaderScheme::XApiKey => 'x-api-key: ***',
        };
    }

    private function optionString(string $key, string $default): string
    {
        $value = $this->option($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}

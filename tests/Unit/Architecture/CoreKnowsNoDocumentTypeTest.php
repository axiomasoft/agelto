<?php

declare(strict_types=1);

use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PlatformSourceRules;

/** @return list<string> */
function coreNamespacesOfContract(): array
{
    return [
        'App\Services\Procurement\Screening', 'App\Services\Procurement\Extraction',
        'App\Services\Procurement\Contracts',
        'App\Repositories\Llm', 'App\Models\Llm', 'App\Jobs\Procurement',
        'App\Services\Procurement\Fixture', 'App\Support\Files',
    ];
}

/**
 * Периметр ядра как пары «класс → файл», собранные Finder'ом по восьми неймспейсам §6.2, за
 * вычетом сегмента `\Analyzers\` (типовая поверхность). Динамический сбор — не перечень руками:
 * новый файл ядра попадает в периметр сам, новый файл анализатора вычитается сам.
 *
 * @return list<array{class: string, path: string}>
 */
function coreClassesOfContract(): array
{
    $classes = [];

    foreach (coreNamespacesOfContract() as $namespace) {
        $directory = app_path(str_replace('\\', '/', substr($namespace, strlen('App\\'))));

        foreach (Finder::create()->files()->in($directory)->name('*.php') as $file) {
            $class = $namespace.'\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (str_contains($class, '\Analyzers\\')) {
                continue;
            }

            $classes[] = ['class' => $class, 'path' => $file->getPathname()];
        }
    }

    return $classes;
}

test('периметр ядра собран правилом вычитания §6.2, не перечнем руками', function (): void {
    $classes = coreClassesOfContract();

    $names = array_column($classes, 'class');
    expect($classes)->toHaveCount(243)
        ->and($names)->toContain(
            'App\Models\Llm\ParsingDictionary',
            'App\Repositories\Llm\AgentHubProviderRepository',
            'App\Services\Procurement\Fixture\FixtureRegistrar',
            'App\Support\Files\PipelineTemporaryFile',
            'App\Services\Procurement\Screening\ExtractionRoutePolicy',
            'App\Services\Procurement\Extraction\Tracks\HybridPositionRows',
            'App\Services\Procurement\Extraction\Tracks\Hybrid\WorkbookEvaluator',
            'App\Services\Procurement\Extraction\Tracks\Native\GsfxEstimateMapper',
            'App\Services\Procurement\Extraction\Tracks\Native\GgeEstimateMapper',
            'App\Services\Procurement\Extraction\Tracks\Native\ArpsEstimateMapper',
            'App\Services\Procurement\Extraction\Pipeline\PositionBatch',
            'App\Services\Procurement\Extraction\Orchestration\Repair\AssembledRepairGuard',
            'App\Services\Procurement\Contracts\SupportsAnalysisPipeline',
            'App\Services\Procurement\Extraction\Batch\DirectBatchBillingService',
            'App\Services\Procurement\Extraction\Batch\DirectBatchCoordinator',
            'App\Services\Procurement\Extraction\Batch\DirectBatchPolicy',
            'App\Services\Procurement\Extraction\Batch\DirectBatchProcessor',
            'App\Services\Procurement\Extraction\Batch\DirectBatchProcessWake',
            'App\Services\Procurement\Extraction\Batch\DirectBatchReceiptMapper',
            'App\Services\Procurement\Extraction\Batch\DirectBatchSendGate',
            'App\Services\Procurement\Extraction\Batch\DirectBatchTransport',
            'App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchFailureTransitions',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchPreparation',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchResultRetrieval',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchRetrySchedule',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchSettlement',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchSubmission',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchSubmissionReconciliation',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchSubmissionResponse',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchUpload',
            'App\Services\Procurement\Extraction\Batch\Processing\BatchWireReader',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GeminiAssetPreparation',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GeminiInteractions',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationAttachments',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationEvents',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationFailureHandler',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPlanBuilder',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPricing',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPrompt',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationReceiptRecovery',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationRouting',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationSourceFiles',
            'App\Services\Procurement\Extraction\Orchestration\Generation\GenerationWireCompiler',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubAttemptEvents',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubFailover',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubFailurePolicy',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubPolling',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubReceiptRecovery',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubRecoveryState',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubRetries',
            'App\Services\Procurement\Extraction\Provider\Async\AgentHubTerminalReceipts',
            'App\Services\Procurement\Extraction\Orchestration\AnalysisRoutingLookup',
            'App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter',
            'App\Services\Procurement\Extraction\Orchestration\EstimateExtractionHandler',
            'App\Services\Procurement\Extraction\Publication\EstimatePublicationHandler',
            'App\Services\Procurement\Extraction\Publication\ReusedEstimateLinks',
            'App\Services\Procurement\Extraction\Publication\ReusedEstimateFactory',
            'App\Services\Procurement\Extraction\Verification\EstimateRowName',
            'App\Services\Procurement\Extraction\Verification\LsrQuantityIndex',
            'App\Services\Procurement\Extraction\Verification\VorVerifier',
            'App\Services\Procurement\Extraction\Orchestration\ExtractionWindowSplitter',
            'App\Services\Procurement\Extraction\Orchestration\Repair\WindowRepairPlanner',
            'App\Services\Procurement\Extraction\Orchestration\Repair\RepairBudget',
            'App\Services\Procurement\Extraction\Legacy\AttachedWorkRecovery',
            'App\Services\Procurement\Extraction\Legacy\AuthorizedRepairMerger',
            'App\Services\Procurement\Extraction\Legacy\StoredDocumentSlices',
            'App\Services\Procurement\Extraction\Pipeline\SourceLocation',
            'App\Services\Procurement\Extraction\Provider\LegacyAttachmentTransport',
            'App\Services\Procurement\Extraction\Provider\PreparedReference',
            'App\Services\Procurement\Extraction\Orchestration\AnalysisFeederBackoff',
            'App\Services\Procurement\Extraction\Orchestration\ReferenceBundle',
            'App\Repositories\Llm\LlmAccountReadRepository',
            'App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis',
            'App\Jobs\Procurement\Process\ExecuteWorkJob',
        )
        ->and(class_exists(LlmModel::class))->toBeTrue()
        ->and(class_exists(LlmRoutingPolicy::class))->toBeTrue()
        ->and(class_exists(LlmAccountRepository::class))->toBeTrue()
        ->and($names)->not->toContain('App\Jobs\Procurement\Analyzers\Estimate\EvalRunJob');
});

test('ядро не импортирует поверхность типа документа — (а)/(б)/(в) §6.3', function (): void {
    foreach (coreClassesOfContract() as $entry) {
        foreach (['App\*\Procurement\Analyzers', 'App\Dto\Procurement\Analyzers\Estimate', 'App\Models\Procurement\Estimate'] as $target) {
            expect($entry['class'])->not->toUse($target);
        }

        // Покрываем также строковые имена классов и любой слой с сегментом Analyzers.
        $source = PlatformSourceRules::inspect((string) file_get_contents($entry['path']));
        foreach ($source['dependencies'] as $dependency) {
            expect($dependency)->not->toContain('\Procurement\Analyzers\\', 'App\Models\Procurement\Estimate\\');
        }
    }
});

test('ControLlm execution port не импортирует Procurement и Gemini codec не отправляет HTTP', function (): void {
    foreach (File::allFiles(base_path('vendor/axiomasoft/controllm-core/src/Application/Execution')) as $file) {
        $source = $file->getContents();
        expect($source)->not->toContain('App\\Services\\Procurement', 'App\\Repositories\\Procurement', 'App\\Dto\\Procurement');
    }
    $codec = file_get_contents(base_path('vendor/axiomasoft/controllm-core/src/Application/Providers/GeminiGenerateContentClient.php'));
    expect($codec)->not->toContain('Facades\\Http', 'PendingRequest', 'Prism\\', 'ProxyResolver', '->send(', '->retry(');
});

test('provider layers не знают тип документа а analyzer pipeline не зависит от площадки', function (): void {
    foreach (['Repositories/Llm', 'Models/Llm'] as $root) {
        foreach (File::allFiles(app_path($root)) as $file) {
            $dependencies = PlatformSourceRules::inspect($file->getContents())['dependencies'];
            expect(array_values(array_filter($dependencies, fn (string $d): bool => str_contains($d, '\\Procurement\\'))))->toBe([]);
        }
    }
    foreach (['Services/Procurement/Extraction', 'Services/Procurement/Screening', 'Services/Procurement/Analyzers/Estimate'] as $root) {
        foreach (File::allFiles(app_path($root)) as $file) {
            $dependencies = PlatformSourceRules::inspect($file->getContents())['dependencies'];
            expect(array_values(array_filter($dependencies, fn (string $d): bool => str_contains($d, '\\Platforms\\'))))->toBe([]);
        }
    }
});

<?php

declare(strict_types=1);

use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;
use Tests\Support\Architecture\PlatformSourceRules;

/*
 * Ядро транспорта
 * и скрининга не имеет права знать про конкретный тип документа. Периметр — восемь неймспейсов
 * §6.2, вычитание — сегмент пути `\Analyzers\` (правило вычитания §6.2, не именованный список
 * файлов — иначе гейт молча перестаёт ловить новый файл ядра, Implementation Rule 9в). Форма
 * гейта — РАБОЧАЯ из `findings/core-arch-gate-2026-07-30.md` §3: таргеты `toUse()` перебираются
 * ПООДИНОЧКЕ (массив таргетов даёт гейт без красного исхода — проба D, `findings/…` §2),
 * `->ignoring()` не используется (ослепляет проверку `uses`-стороны, `findings/…` §2).
 */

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
 * @return list<array{class: string, path: string|false}>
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

            $classes[] = ['class' => $class, 'path' => $file->getRealPath()];
        }
    }

    return $classes;
}

test('периметр ядра собран правилом вычитания §6.2, не перечнем руками', function (): void {
    $classes = coreClassesOfContract();

    // Счётчик — канарейка периметра ядра (после выноса ControLlm остаётся host-периметр).
    expect($classes)->toHaveCount(156)
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Screening\ExtractionRoutePolicy')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Tracks\HybridPositionRows')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Pipeline\PositionBatch')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\Repair\AssembledRepairGuard')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Contracts\SupportsAnalysisPipeline')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchBillingService')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchCoordinator')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchPolicy')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchProcessor')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchProcessWake')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchReceiptMapper')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchSendGate')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchTransport')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\EstimateExtractionHandler')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Publication\EstimatePublicationHandler')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Publication\ReusedEstimateLinks')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Publication\ReusedEstimateFactory')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Verification\EstimateRowName')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Verification\LsrQuantityIndex')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Verification\VorVerifier')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\ExtractionWindowSplitter')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\Repair\WindowRepairPlanner')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\Repair\RepairBudget')
        ->and(array_column($classes, 'class'))->toContain(
            'App\Services\Procurement\Extraction\Legacy\AttachedWorkRecovery',
            'App\Services\Procurement\Extraction\Legacy\StoredDocumentSlices',
            'App\Services\Procurement\Extraction\Pipeline\SourceLocation',
            'App\Services\Procurement\Extraction\Provider\LegacyAttachmentTransport',
            'App\Services\Procurement\Extraction\Provider\PreparedReference',
        )
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\AnalysisFeederBackoff')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\ReferenceBundle')
        ->and(array_column($classes, 'class'))->toContain('App\Repositories\Llm\LlmAccountReadRepository')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis')
        ->and(array_column($classes, 'class'))->toContain('App\Jobs\Procurement\Process\ExecuteWorkJob')
        ->and(class_exists(LlmModel::class))->toBeTrue()
        ->and(class_exists(LlmRoutingPolicy::class))->toBeTrue()
        ->and(class_exists(LlmAccountRepository::class))->toBeTrue()
        ->and(array_column($classes, 'class'))->not->toContain('App\Jobs\Procurement\Analyzers\Estimate\EstimateExtractionJob');
});

test('ядро не импортирует поверхность типа документа — (а)/(б)/(в) §6.3', function (): void {
    foreach (coreClassesOfContract() as $entry) {
        expect($entry['class'])->not->toUse([
            'App\*\Procurement\Analyzers',
            'App\Dto\Procurement\Analyzers\Estimate',
            'App\Models\Procurement\Estimate',
        ]);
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

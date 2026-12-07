<?php

declare(strict_types=1);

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
        'App\Services\Llm', 'App\Services\Procurement\Contracts',
        'App\Enums\Llm', 'App\Repositories\Llm', 'App\Models\Llm', 'App\Jobs\Procurement',
        'App\Services\Procurement\Fixture', 'App\Support\Files',
    ];
}

/**
 * Периметр ядра как пары «класс → файл», собранные Finder'ом по восьми неймспейсам §6.2, за
 * вычетом сегмента `\Analyzers\` (типовая поверхность). Динамический сбор — не перечень руками:
 * новый файл ядра попадает в периметр сам, новый файл анализатора вычитается сам.
 *
 * @return list<array{class: class-string, path: string}>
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

    // Счётчик — канарейка периметра ядра: любой добавленный или удалённый файл ядра
    // меняет число и требует осознанно обновить его здесь вместе с причиной в коммите.
    // 174 = 168 (P4.1 + P2.1: 167 + ComplexityTier + CatalogProfileBuilder - GeminiResponseSchemaAdapter) + 6 новых ядровых файлов P2.2 (ProviderErrorKind, OpenAiResponsesClient, OpenAiFileClient, OpenAiCostsClient, GeminiInteractionsClient, HeaderAwareReceiptPolicy).
    expect($classes)->toHaveCount(174)
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis')
        ->and(array_column($classes, 'class'))->toContain('App\Services\Procurement\Contracts\DiagnosticSourceMethod')
        ->and(array_column($classes, 'class'))->toContain('App\Jobs\Procurement\Process\ExecuteWorkJob')
        ->and(array_column($classes, 'class'))->toContain('App\Models\Llm\LlmModel', 'App\Models\Llm\LlmRoutingPolicy', 'App\Repositories\Llm\Catalog\LlmModelRepository')
        ->and(array_column($classes, 'class'))->not->toContain('App\Services\Llm\Providers\UnsupportedProvider', 'App\Services\Llm\Providers\OpenAiCompatibleProvider', 'App\Services\Llm\Providers\CatalogOnlyProvider')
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

test('новый Llm execution port не импортирует Procurement и Gemini codec не отправляет HTTP', function (): void {
    foreach (File::allFiles(app_path('Services/Llm/Execution')) as $file) {
        $source = $file->getContents();
        expect($source)->not->toContain('App\\Services\\Procurement', 'App\\Repositories\\Procurement', 'App\\Dto\\Procurement');
    }
    $codec = file_get_contents(app_path('Services/Llm/Providers/GeminiGenerateContentClient.php'));
    expect($codec)->not->toContain('Facades\\Http', 'PendingRequest', 'Prism\\', 'ProxyResolver', '->send(', '->retry(');
});

test('provider layers не знают тип документа а analyzer pipeline не зависит от площадки', function (): void {
    foreach (['Services/Llm', 'Repositories/Llm', 'Models/Llm', 'Dto/Llm'] as $root) {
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

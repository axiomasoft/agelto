<?php

declare(strict_types=1);

use App\Dto\Procurement\Analyzers\Estimate\Diff\DiffEntry;
use App\Dto\Procurement\Analyzers\Estimate\Diff\DiffReport;
use App\Exceptions\Procurement\InvalidEvalDiffPayload;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Ai\EvalRunReadRepository;
use App\Services\Procurement\Tuning\EvalConsolePresenter;
use App\Services\Procurement\Tuning\EvalRunComparator;

test('сравнение отклоняет отсутствующие и некорректные параметры до чтения прогонов', function (): void {
    $presenter = app(EvalConsolePresenter::class);
    $runs = app(EvalRunReadRepository::class);
    expect(fn () => $presenter->resolveCompareInputs($runs, null, 2, 'patch', null))->toThrow(RuntimeException::class, 'Нужны --base')
        ->and(fn () => $presenter->resolveCompareInputs($runs, 1, 2, 'invalid', null))->toThrow(RuntimeException::class, 'Неизвестный --criterion')
        ->and(fn () => $presenter->resolveCompareInputs($runs, 1, 2, EvalRunComparator::CRITERION_NOISE_AWARE, null))->toThrow(RuntimeException::class, 'требует --noise-pair')
        ->and(fn () => $presenter->resolveCompareInputs($runs, 1, 2, 'patch', '1,x'))->toThrow(RuntimeException::class, '--noise-pair ожидает')
        ->and(fn () => $presenter->resolveCompareInputs($runs, 1, 2, 'patch', '1,2'))->toThrow(RuntimeException::class, 'нулевой пары не найден')
        ->and(fn () => $presenter->resolveCompareInputs($runs, 1, 2, 'patch', null))->toThrow(RuntimeException::class, 'EvalRun не найден');
});

test('отчёт показывает каждую группу расхождений и сохраняет значения', function (): void {
    $presenter = app(EvalConsolePresenter::class);
    $analysis = new Analysis;
    $analysis->id = 17;
    $report = new DiffReport([], [], [new DiffEntry(1, 2, 'field_mismatch', 'quantity', '1.50', '2.00')], [], [new DiffEntry(1, null, 'extra', null, null, ['sum' => '42'])], [], ['shown' => 1, 'total' => 3], 'review');
    $markdown = $presenter->renderDiffMarkdown('fixture', $analysis, $report);
    expect($markdown)->toContain('Analysis #17', 'Показано строчных расхождений 1 из 3.', '| 1 | 2 | field_mismatch | quantity | 1.50 | 2.00 |', 'Расхождений нет.', '{"sum":"42"}');
});

test('вход сравнения отклоняет неструктурированные сметы', function (): void {
    $presenter = app(EvalConsolePresenter::class);
    expect($presenter->extractEstimates([['number' => '1']], 'gold'))->toBe([['number' => '1']])
        ->and(fn () => $presenter->extractEstimates(null, 'gold'))->toThrow(InvalidEvalDiffPayload::class, 'списком объектов')
        ->and(fn () => $presenter->extractEstimates(['invalid'], 'gold'))->toThrow(InvalidEvalDiffPayload::class, 'только объекты')
        ->and(fn () => $presenter->extractEstimates([[1 => 'invalid']], 'gold'))->toThrow(InvalidEvalDiffPayload::class, 'нестроковый ключ');
});

<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\ProcessCore\PageRuntimeFixtures;

pest()->group('document-processing', 'analysis-execution');

test('при одном отказе из первых 50 планируется ещё ровно одна версия со второй страницы', function (): void {
    [$run] = PageRuntimeFixtures::preparedBacklog(54);
    DB::table('prc_documents')->update(['title' => 'Приложение.pdf', 'extension' => 'pdf']);
    $ids = DB::table('prc_document_versions')->orderBy('id')->pluck('id')->all();
    // Последние по ID должны попасть в начало очереди ещё до ограничения выборки.
    DB::table('prc_documents')->whereIn('current_version_id', array_slice($ids, -2))->update(['title' => 'ЛСР.pdf']);
    $ordered = [...array_slice($ids, -2), ...array_slice($ids, 0, -2)];
    $seen = [];
    $selector = Mockery::mock(AnalysisTargetSelector::class);
    $selector->allows('selectForDocument')->andReturnUsing(static function (PreparedAnalysisCandidate $candidate) use (&$seen, $run): PinnedLlmContext {
        $seen[] = $candidate->documentVersionId;
        if (count($seen) === 1) {
            throw new OperationDenied('llm_all_routes_exhausted');
        }

        return $run->recipe->llm;
    });
    app()->instance(AnalysisTargetSelector::class, $selector);
    $feeder = app(AnalysisFeeder::class);
    expect($feeder->reconcile())->toBe(50)
        ->and($seen)->toBe(array_slice($ordered, 0, 51))
        ->and(DB::table('prc_analysis_runs')->count())->toBe(50)
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->count())->toBe(50);

    // Курсор действует только в пределах одного прохода. Пропущенная версия снова доступна.
    $seen = [];
    expect($feeder->reconcile())->toBe(3)
        ->and($seen)->toBe([$ordered[0], ...array_slice($ordered, 51)])
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
});

test('планировщик не пишет текст отказа маршрутизатора в журнал', function (): void {
    [$run] = PageRuntimeFixtures::prepared();
    $selector = Mockery::mock(AnalysisTargetSelector::class);
    $selector->allows('selectForDocument')->andThrow(new OperationDenied('private-fixture-detail'));
    app()->instance(AnalysisTargetSelector::class, $selector);
    $feeder = app(AnalysisFeeder::class);
    Log::spy();
    expect($feeder->reconcile())->toBe(0);
    Log::shouldHaveReceived('log')->withArgs(static fn (string $level, string $event, array $context): bool => $level === 'warning'
        && $event === 'process.analysis_feeder_skipped'
        && $context['document_version_id'] === $run->documentVersionId
        && ($context['exception'] ?? null) === OperationDenied::class
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'private-fixture-detail'))->once();
});

test('ручной запуск использует один снимок приоритета без отдельных чтений OCR и кода площадки', function (): void {
    [$run, $documentId] = PageRuntimeFixtures::prepared(meta: ['ocr_page_ratio' => 0.75]);
    DB::table('prc_documents')->where('id', $documentId)->update(['title' => 'Объект (ТЗ).pdf', 'extension' => 'pdf']);
    $manual = app(ManualDocumentAnalysis::class);
    $manual->request($documentId, ProcessUuid::random(), $run->recipe->llm, User::factory()->create()->id, forceFresh: true);
    expect(app(AnalysisRepository::class)->preparedBacklog())->toBeEmpty();
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'priority_score') || str_contains($query->sql, 'AS ocr_page_ratio')
            || str_contains($query->sql, 'SELECT code FROM prc_platforms WHERE id=')) {
            $queries[] = $query->sql;
        }
    });
    expect($manual->reconcile())->toBe(1)
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('priority'))->toBe(37)
        ->and($queries)->toHaveCount(1)
        ->and($queries[0])->toContain('priority_score');
    Http::assertNothingSent();
});

test('ручной запрос после чтения страницы получает приоритет над автоматическим запуском', function (): void {
    [$run, $documentId] = PageRuntimeFixtures::prepared();
    $actor = User::factory()->create()->id;
    $manual = app(ManualDocumentAnalysis::class);
    $selector = Mockery::mock(AnalysisTargetSelector::class);
    $selector->expects('selectForDocument')->andReturnUsing(static function () use ($manual, $documentId, $actor, $run): PinnedLlmContext {
        $manual->request($documentId, ProcessUuid::random(), $run->recipe->llm, $actor, forceFresh: true);

        return $run->recipe->llm;
    });
    app()->instance(AnalysisTargetSelector::class, $selector);

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(0)
        ->and(DB::table('prc_analysis_runs')->count())->toBe(0)
        ->and(app(AnalysisRepository::class)->preparedBacklog())->toBeEmpty()
        ->and($manual->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->soleValue('document_version_id'))->toBe($run->documentVersionId)
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->count())->toBe(1);
    Http::assertNothingSent();
});

test('смена приоритета при отказе не возвращает версию в этот же проход', function (): void {
    [$run, $documentId] = PageRuntimeFixtures::preparedBacklog(53);
    DB::table('prc_documents')->update(['title' => 'Приложение.pdf', 'extension' => 'pdf']);
    DB::table('prc_documents')->where('id', $documentId)->update(['title' => 'ЛСР.pdf']);
    $seen = [];
    $selector = Mockery::mock(AnalysisTargetSelector::class);
    $selector->allows('selectForDocument')->andReturnUsing(static function (PreparedAnalysisCandidate $candidate) use (&$seen, $documentId): never {
        $seen[] = $candidate->documentVersionId;
        if ($candidate->documentId === $documentId) {
            DB::table('prc_documents')->where('id', $documentId)->update(['title' => 'Контракт.pdf']);
        }

        throw new OperationDenied('llm_all_routes_exhausted');
    });
    app()->instance(AnalysisTargetSelector::class, $selector);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(0)
        ->and($seen[0])->toBe($run->documentVersionId)
        ->and($seen)->toHaveCount(53)
        ->and(array_unique($seen))->toHaveCount(53);
    Http::assertNothingSent();
});

test('повреждённый снимок модели завершает только свою ручную заявку', function (?string $value): void {
    [$run, $documentId] = PageRuntimeFixtures::preparedBacklog(2);
    $other = DB::table('prc_documents')->where('id', '<>', $documentId)->sole();
    $actor = User::factory()->create()->id;
    $manual = app(ManualDocumentAnalysis::class);
    $manual->request($documentId, ProcessUuid::random(), $run->recipe->llm, $actor);
    $request = DB::table('prc_process_runs')->where('kind', 'manual')->sole();
    $snapshot = json_decode($request->configuration_snapshot, true, flags: JSON_THROW_ON_ERROR);
    $snapshot['llm'] = $value;
    DB::table('prc_process_runs')->where('id', $request->id)->update([
        'configuration_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
    ]);
    $manual->request($other->id, ProcessUuid::random(), $run->recipe->llm, $actor);

    expect($manual->reconcile())->toBe(2)
        ->and(DB::table('prc_process_runs')->where('id', $request->id)->soleValue('discovery_reason_code'))->toBe('document_analysis_unavailable')
        ->and(DB::table('prc_analysis_runs')->soleValue('document_version_id'))->toBe($other->current_version_id)
        ->and($manual->reconcile())->toBe(0)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with(['незакрытый JSON' => ['{'], 'неверный состав полей' => ['{}'], 'нет значения' => [null]]);

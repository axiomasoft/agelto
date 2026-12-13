<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\ProcessCore\PageRuntimeFixtures;

pest()->group('document-processing', 'analysis-execution');

test('полная последняя страница не вызывает повторную сортировку очереди', function (int $count, array $sizes): void {
    PageRuntimeFixtures::preparedBacklog($count);
    DB::table('prc_documents')->update(['title' => 'Приложение.pdf', 'extension' => 'pdf']);
    $reads = 0;
    DB::listen(static function ($query) use (&$reads): void {
        if (str_contains($query->sql, 'priority_score')) {
            $reads++;
        }
    });

    $pages = iterator_to_array(app(AnalysisRepository::class)->preparedPages(4));
    expect(array_map(count(...), $pages))->toBe($sizes)
        ->and($reads)->toBe(count($sizes))
        ->and(array_column(array_merge(...$pages), 'documentVersionId'))->toBe(
            DB::table('prc_document_versions')->orderBy('id')->pluck('id')->all(),
        );
})->with([[50, [50]], [51, [50, 1]], [100, [50, 50]]]);

test('следующая страница перечитывает доступных и пропускает предыдущую при смене приоритета', function (): void {
    PageRuntimeFixtures::preparedBacklog(53);
    DB::table('prc_documents')->update(['title' => 'Приложение.pdf', 'extension' => 'pdf']);
    $ids = DB::table('prc_document_versions')->orderBy('id')->pluck('id')->all();
    $pages = app(AnalysisRepository::class)->preparedPages(2);
    expect(array_column($pages->current(), 'documentVersionId'))->toBe(array_slice($ids, 0, 50));
    DB::table('prc_documents')->where('current_version_id', $ids[0])->update(['title' => 'Контракт.pdf']);
    DB::table('prc_documents')->where('current_version_id', $ids[50])->update(['removed_at' => now()]);
    $pages->next();
    expect(array_column($pages->current(), 'documentVersionId'))->toBe(array_slice($ids, 51));
});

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

test('повреждённая ручная команда завершает только свою заявку', function (string $field, mixed $value): void {
    [$run, $documentId] = PageRuntimeFixtures::preparedBacklog(2);
    $other = DB::table('prc_documents')->where('id', '<>', $documentId)->sole();
    $actor = User::factory()->create()->id;
    $manual = app(ManualDocumentAnalysis::class);
    $manual->request($documentId, ProcessUuid::random(), $run->recipe->llm, $actor);
    $request = DB::table('prc_process_runs')->where('kind', 'manual')->sole();
    $snapshot = json_decode($request->configuration_snapshot, true, flags: JSON_THROW_ON_ERROR);
    if ($field !== 'hash') {
        $snapshot[$field] = $field === 'document_id' && $value === 'other' ? $other->id : $value;
    }
    $hash = $field === 'hash' ? str_repeat('0', 64) : CanonicalJson::hash($snapshot);
    DB::update("UPDATE prc_process_runs SET configuration_snapshot = ?::jsonb, configuration_hash = decode(?, 'hex') WHERE id = ?",
        [CanonicalJson::encode($snapshot), $hash, $request->id]);
    $manual->request($other->id, ProcessUuid::random(), $run->recipe->llm, $actor);

    expect($manual->reconcile())->toBe(2)
        ->and(DB::table('prc_process_runs')->where('id', $request->id)->soleValue('discovery_reason_code'))->toBe('document_analysis_unavailable')
        ->and(DB::table('prc_analysis_runs')->soleValue('document_version_id'))->toBe($other->current_version_id)
        ->and($manual->reconcile())->toBe(0)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'незакрытый JSON' => ['llm', '{'],
    'неверный состав полей' => ['llm', '{}'],
    'нет модели' => ['llm', null],
    'подменённый документ' => ['document_id', 'other'],
    'нечисловой документ' => ['document_id', 'не указан'],
    'переполнение идентификатора версии строкой' => ['restore_version_id', str_repeat('9', 40)],
    'неверный флаг повторного анализа' => ['force_fresh', 'нет'],
    'неопределённый флаг повторного анализа' => ['force_fresh', null],
    'утраченная версия восстановления' => ['restore_version_id', null],
    'нет версии для повтора' => ['previous_analysis_run_id', '12345678-0000-0000-0000-123456789012'],
    'поколение удаления архива без версии восстановления' => ['archive_deletion_generation', 1],
    'отрицательное поколение удаления архива' => ['archive_deletion_generation', -1],
    'неизвестное поле команды' => ['unexpected', 'extra'],
    'неверный идентификатор команды' => ['command_id', 'other'],
    'другая операция' => ['pipeline', 'other'],
    'изменённый хеш' => ['hash', null],
]);

test('повреждённые метаданные, числовое переполнение и неверный ключ запуска не мешают соседней заявке', function (string $fault): void {
    [$run, $documentId] = PageRuntimeFixtures::preparedBacklog(2);
    $other = DB::table('prc_documents')->where('id', '<>', $documentId)->sole();
    $actor = User::factory()->create()->id;
    $manual = app(ManualDocumentAnalysis::class);
    $manual->request($documentId, ProcessUuid::random(), $run->recipe->llm, $actor);
    $request = DB::table('prc_process_runs')->where('kind', 'manual')->sole();

    match ($fault) {
        'json-number-overflow' => DB::update(
            "UPDATE prc_process_runs SET configuration_snapshot = jsonb_set(configuration_snapshot, '{restore_version_id}', '9999999999999999999999999999999999999999'::jsonb) WHERE id = ?",
            [$request->id],
        ),
        'json-array' => DB::update(
            "UPDATE prc_process_runs SET configuration_snapshot = '[]'::jsonb, configuration_hash = decode(?, 'hex') WHERE id = ?",
            [CanonicalJson::hash([]), $request->id],
        ),
        'no-actor' => DB::table('prc_process_runs')->where('id', $request->id)->update(['requested_by' => null]),
        'bad-trigger-text' => DB::table('prc_process_runs')->where('id', $request->id)->update(['trigger_key' => 'document-analysis:abc:'.$request->id]),
        'bad-trigger-overflow' => DB::table('prc_process_runs')->where('id', $request->id)->update(['trigger_key' => 'document-analysis:'.str_repeat('9', 40).':'.$request->id]),
    };
    $manual->request($other->id, ProcessUuid::random(), $run->recipe->llm, $actor);

    expect($manual->reconcile())->toBe(2)
        ->and(DB::table('prc_process_runs')->where('id', $request->id)->soleValue('discovery_reason_code'))->toBe('document_analysis_unavailable')
        ->and(DB::table('prc_analysis_runs')->soleValue('document_version_id'))->toBe($other->current_version_id)
        ->and($manual->reconcile())->toBe(0)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'переполнение числа JSON' => 'json-number-overflow',
    'массив вместо объекта JSON' => 'json-array',
    'отсутствует автор' => 'no-actor',
    'нечисловой ключ запуска' => 'bad-trigger-text',
    'переполнение ID в ключе запуска' => 'bad-trigger-overflow',
]);

test('непригодная ручная команда отклоняется до обращения к файловому хранилищу', function (): void {
    [$run, $documentId] = PageRuntimeFixtures::prepared();
    $manual = app(ManualDocumentAnalysis::class);
    $manual->request($documentId, ProcessUuid::random(), $run->recipe->llm, User::factory()->create()->id);
    $request = DB::table('prc_process_runs')->where('kind', 'manual')->sole();
    DB::table('prc_document_blobs')->where('id', DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('blob_id'))
        ->update(['disk' => 'missing_invalid_disk']);
    DB::table('prc_process_runs')->where('id', $request->id)->update(['configuration_schema_version' => 2]);

    expect($manual->reconcile())->toBe(1)
        ->and(DB::table('prc_process_runs')->where('id', $request->id)->soleValue('discovery_reason_code'))->toBe('document_analysis_unavailable')
        ->and(DB::table('prc_analysis_runs')->count())->toBe(0);
    Http::assertNothingSent();
});

test('изменение команды между чтением и захватом блокировки требует новой сверки', function (): void {
    [$run, $documentId] = PageRuntimeFixtures::prepared();
    $manual = app(ManualDocumentAnalysis::class);
    $manual->request($documentId, ProcessUuid::random(), $run->recipe->llm, User::factory()->create()->id);
    $changed = false;
    DB::listen(static function ($query) use (&$changed): void {
        if (! $changed && str_contains($query->sql, 'AS archive_attempted')) {
            $changed = true;
            DB::table('prc_process_runs')->where('kind', 'manual')->update(['configuration_schema_version' => 999]);
        }
    });

    expect($manual->reconcile())->toBe(0)
        ->and($changed)->toBeTrue()
        ->and(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('discovery_outcome'))->toBe('collecting')
        ->and($manual->reconcile())->toBe(1)
        ->and(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('discovery_reason_code'))->toBe('document_analysis_unavailable')
        ->and(DB::table('prc_analysis_runs')->count())->toBe(0);
    Http::assertNothingSent();
});

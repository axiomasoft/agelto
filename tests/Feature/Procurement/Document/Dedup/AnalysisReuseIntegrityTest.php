<?php

declare(strict_types=1);

use App\Actions\Procurement\Ai\ReviewAnalysisAction;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisResultProjectionRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Doubles\DefaultEnvTargetSelector;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

pest()->group('document-processing', 'analysis-execution');

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

/** @return array{AnalysisRunSnapshot, AnalysisRunSnapshot} */
function publishedAnalysisReusePair(
    string $targetBytes = 'scan-1000',
    AnalysisInputMode $mode = AnalysisInputMode::WindowedStructured,
    bool $legacyCopy = false,
    string $disposition = 'extract',
    string $analyzerVersion = AnalysisRecipe::POSITION_ANALYZER,
    bool $withManifest = true,
    string $donorReason = 'seed',
): array {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    $base = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make($base->preparationHash, $base->llm, new CoverageStrategy(8, 1), analyzerVersion: $analyzerVersion);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection($recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
    app()->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    $domain = DocumentStorageFixtures::domain();
    $text = DocumentStorageFixtures::upload("[page:1]\nЛСР 02-01-01\n1 Работа 1000\n", $domain);
    $prepare = function (string $bytes, string $reason = 'seed') use ($domain, $text, $recipe, $mode, $withManifest): AnalysisRunSnapshot {
        $procurement = Procurement::factory()->create();
        $doc = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'ЛСР.pdf', 'extension' => 'pdf']);
        $rev = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload($bytes, $domain));
        $repId = app(ProcessTransaction::class)->run(function () use ($domain, $rev, $text, $recipe, $withManifest): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            $coverage = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

            return app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $text, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $coverage,
                $withManifest ? AiFixtures::singlePositionMeta($text->hash) : []);
        });

        return new AnalysisRunSnapshot(ProcessUuid::random(), $rev->id, $repId, $text->hash, $recipe, 1, $rev->head->generation, 2, $reason, inputMode: $mode);
    };
    $publish = function (AnalysisRunSnapshot $run, ?ProcessUuid $copiedFrom = null) use ($disposition): void {
        app(ProcessTransaction::class)->run(function () use ($run, $copiedFrom, $disposition): void {
            $document = DB::table('prc_documents')->where('current_version_id', $run->documentVersionId)->lockForUpdate()->sole();
            DB::table('prc_document_versions')->where('id', $run->documentVersionId)->lockForUpdate()->sole();
            $screening = CanonicalJson::encode([
                'document_type' => $disposition === 'extract' ? 'estimate' : 'contract_draft',
                'confidence' => 0.99,
                'summary' => $disposition === 'extract' ? 'ЛСР' : 'Не смета',
                'estimate_cardinality' => $disposition === 'extract' ? 'single' : 'none',
                'tags' => [],
            ]);
            $analyses = app(AnalysisRepository::class);
            if ($copiedFrom === null) {
                $analyses->storeRunLocked($run);
                DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
                    'screening_result' => $screening, 'screening_result_schema_version' => 1, 'screening_disposition' => $disposition,
                ]);
            } else {
                expect($analyses->startReusedRunLocked($document->id, $run, $copiedFrom, null, null, $screening, 1, $disposition))->toBeTrue();
            }
            if ($disposition !== 'extract') {
                return;
            }
            DB::update("UPDATE prc_analysis_runs SET publication_status='published', publication_digest=decode(?, 'hex') WHERE id=?",
                [ContentHash::of('published-estimate')->hex, $run->id->value]);
            DB::table('prc_document_versions')->where('id', $run->documentVersionId)->update(['published_analysis_run_id' => $run->id->value]);
            DB::table('prc_estimates')->insert([
                'uuid' => (string) Str::uuid(), 'analysis_run_id' => $run->id->value, 'document_version_id' => $run->documentVersionId,
                'ordinal' => 1, 'estimate_number' => '02-01-01', 'currency' => 'RUB', 'total_amount' => '1000.00', 'rows_extracted' => 1,
                'validation_status' => 'valid', 'analysis_provenance' => '{}', 'analysis_provenance_schema_version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    };

    $donor = $prepare('scan-1000', $donorReason);
    $publish($donor);
    if ($legacyCopy) {
        // Ранее ошибочно скопированная сумма не должна стать источником для новых версий.
        $publish($prepare('scan-2000'), $donor->id);
    }

    return [$donor, $prepare($targetBytes)];
}

test('публикация PDF с прежним рецептом или без точного манифеста требует нового скрининга', function (string $version, bool $withManifest): void {
    [, $target] = publishedAnalysisReusePair(analyzerVersion: $version, withManifest: $withManifest);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'прежний рецепт' => ['estimate-pages/1', true],
    'без манифеста' => [AnalysisRecipe::POSITION_ANALYZER, false],
]);

test('ошибка чтения скрининга не превращается в запрос нового анализа', function (): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $failed = false;
    DB::listen(static function (QueryExecuted $event) use (&$failed): void {
        if (! $failed && str_contains($event->sql, 'SELECT result::text AS result_json, document_type')) {
            $failed = true;
            throw new QueryException('pgsql', $event->sql, [], new PDOException('fixture read failure'));
        }
    });

    $feeder = app(AnalysisFeeder::class);
    expect(fn () => $feeder->reconcile())->toThrow(QueryException::class, 'fixture read failure');
    expect(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->count())->toBe(0)
        ->and(DB::table('prc_process_work')->count())->toBe(0)
        ->and($feeder->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))->toBe($donor->id->value);
    Http::assertNothingSent();
});

test('скрининг донора должен соответствовать решению о публикации', function (bool $agrees): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $projection = StoredScreeningResult::fromArray([
        'schema_version' => 2,
        'screening' => ['confidence' => 0.99, 'summary' => 'ЛСР', 'estimate_cardinality' => 'single', 'tags' => []],
        'decision' => $agrees
            ? ['disposition' => 'extract', 'reason' => 'analyzer_available', 'extraction_dispatched' => true]
            : ['disposition' => 'retain', 'reason' => 'low_confidence', 'extraction_dispatched' => false],
    ]);
    app(ProcessTransaction::class)->run(fn () => app(AnalysisResultProjectionRepository::class)
        ->screening($donor, $projection, AiDocumentType::Estimate));

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))
        ->toBe($agrees ? $donor->id->value : null)
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->count())->toBe((int) $agrees);
    Http::assertNothingSent();
})->with([true, false]);

test('отклонённый оператором анализ не становится источником даже при valid у всех смет', function (): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $analysis = app(ProcessTransaction::class)->run(fn () => app(AnalysisResultProjectionRepository::class)
        ->extraction($donor, ContentHash::of('published-estimate')));
    $rejected = app(ReviewAnalysisAction::class)->rejectWithCorrection($analysis, User::factory()->create()->id, [
        'reason' => CorrectionReason::WrongValue->value, 'content' => 'Проверить сумму',
    ]);

    expect($rejected)->toBeTrue()
        ->and(DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('validation_status'))->toBe('valid')
        ->and(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->count())->toBe(0);
    Http::assertNothingSent();
});

test('изменение или блокировка источника при публикации откатывает только копию и оставляет заявку для следующего прохода', function (string $conflict, bool $manual): void {
    [$donor, $target] = publishedAnalysisReusePair();
    if ($conflict === 'rejected') {
        app(ProcessTransaction::class)->run(fn () => app(AnalysisResultProjectionRepository::class)
            ->extraction($donor, ContentHash::of('published-estimate')));
    }
    $document = DB::table('prc_document_versions')->where('id', $target->documentVersionId)->soleValue('document_id');
    $planner = $manual ? app(ManualDocumentAnalysis::class) : app(AnalysisFeeder::class);
    if ($manual) {
        $planner->request($document, ProcessUuid::random(), $target->recipe->llm, User::factory()->create()->id);
    }

    $other = 'reuse_fixture_'.bin2hex(random_bytes(5));
    config(["database.connections.{$other}" => config('database.connections.pgsql')]);
    $review = DB::connection($other);
    $changed = false;
    try {
        expect($review->getDatabaseName())->toBe(DB::connection()->getDatabaseName())
            ->and($review->selectOne('SELECT pg_backend_pid() AS pid')->pid)->not->toBe(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
        $review->statement("SET lock_timeout = '500ms'");
        DB::listen(static function (QueryExecuted $event) use (&$changed, $review, $donor, $conflict): void {
            if ($changed || ! str_contains($event->sql, 'INSERT INTO prc_analysis_promotions')) {
                return;
            }
            $changed = true;
            if ($conflict === 'busy') {
                $review->beginTransaction();
                $review->table('prc_document_versions')->where('id', $donor->documentVersionId)->lockForUpdate()->sole();
            } elseif ($conflict === 'busy-run') {
                $review->beginTransaction();
                $review->selectOne('SELECT id FROM prc_analysis_runs WHERE id = ? FOR NO KEY UPDATE', [$donor->id->value]);
            } elseif ($conflict === 'busy-estimate') {
                $review->beginTransaction();
                $review->table('prc_estimates')->where('analysis_run_id', $donor->id->value)->lockForUpdate()->sole();
            } elseif ($conflict === 'rejected') {
                $review->table('prc_ai_analyses')->where('analysis_run_id', $donor->id->value)->update(['review_status' => 'rejected']);
            } else {
                $review->table('prc_estimates')->where('analysis_run_id', $donor->id->value)->update(['validation_status' => 'suspicious']);
            }
        });
        $created = $planner->reconcile();
        expect($changed)->toBeTrue()
            ->and($created)->toBe(0)
            ->and(DB::transactionLevel())->toBe(0)
            ->and(DB::table('prc_document_versions')->where('id', $target->documentVersionId)->soleValue('current_analysis_run_id'))->toBeNull();
        foreach (['prc_analysis_runs', 'prc_ai_analyses', 'prc_estimates', 'prc_analysis_promotions', 'prc_process_work'] as $table) {
            expect(DB::table($table)->where('document_version_id', $target->documentVersionId)->count())->toBe(0);
        }
        if ($manual) {
            expect(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('discovery_outcome'))->toBe('collecting');
        }
    } finally {
        if ($review->transactionLevel() > 0) {
            $review->rollBack();
        }
        DB::purge($other);
    }

    expect($planner->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))
        ->toBe(str_starts_with($conflict, 'busy') ? $donor->id->value : null)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([['busy', false], ['busy', true], ['busy-run', false], ['busy-estimate', false], ['invalid', false], ['invalid', true], ['rejected', true]]);

test('отклонение или блокировка источника ignore и retain запрещает копирование', function (string $disposition, string $conflict, bool $manual): void {
    [$donor, $target] = publishedAnalysisReusePair(disposition: $disposition);
    $projection = StoredScreeningResult::fromArray([
        'schema_version' => 2,
        'screening' => ['confidence' => 0.95, 'summary' => 'Не смета', 'estimate_cardinality' => 'none', 'tags' => []],
        'decision' => [
            'disposition' => $disposition,
            'reason' => $disposition === 'ignore' ? 'ignore_rule' : 'low_confidence',
            'extraction_dispatched' => false,
        ],
    ]);
    $analysisId = app(ProcessTransaction::class)->run(fn () => app(AnalysisResultProjectionRepository::class)
        ->screening($donor, $projection, AiDocumentType::ContractDraft));

    $document = DB::table('prc_document_versions')->where('id', $target->documentVersionId)->soleValue('document_id');
    $planner = $manual ? app(ManualDocumentAnalysis::class) : app(AnalysisFeeder::class);
    if ($manual) {
        $planner->request($document, ProcessUuid::random(), $target->recipe->llm, User::factory()->create()->id);
    }

    if ($conflict === 'rejected-before') {
        expect(app(ReviewAnalysisAction::class)->rejectWithCorrection($analysisId, User::factory()->create()->id, [
            'reason' => CorrectionReason::WrongValue->value, 'content' => 'Неверная классификация',
        ]))->toBeTrue();
        expect($planner->reconcile())->toBe(1)
            ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))->toBeNull()
            ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1);
        Http::assertNothingSent();

        return;
    }

    $other = 'reuse_screening_'.bin2hex(random_bytes(5));
    config(["database.connections.{$other}" => config('database.connections.pgsql')]);
    $review = DB::connection($other);
    $changed = false;
    try {
        $review->statement("SET lock_timeout = '500ms'");
        DB::listen(static function (QueryExecuted $event) use (&$changed, $review, $donor, $conflict): void {
            if ($changed || ! str_contains(strtolower($event->sql), 'insert into "prc_ai_analyses"')) {
                return;
            }
            $changed = true;
            if ($conflict === 'busy') {
                $review->beginTransaction();
                $review->table('prc_document_versions')->where('id', $donor->documentVersionId)->lockForUpdate()->sole();
            } else {
                $review->table('prc_ai_analyses')->where('analysis_run_id', $donor->id->value)->update(['review_status' => 'rejected']);
            }
        });
        expect($planner->reconcile())->toBe(0)
            ->and($changed)->toBeTrue()
            ->and(DB::table('prc_document_versions')->where('id', $target->documentVersionId)->soleValue('current_analysis_run_id'))->toBeNull()
            ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->count())->toBe(0)
            ->and(DB::table('prc_ai_analyses')->where('document_version_id', $target->documentVersionId)->count())->toBe(0);
        if ($manual) {
            expect(DB::table('prc_process_runs')->where('kind', 'manual')->soleValue('discovery_outcome'))->toBe('collecting');
        }
    } finally {
        if ($review->transactionLevel() > 0) {
            $review->rollBack();
        }
        DB::purge($other);
    }

    expect($planner->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))
        ->toBe($conflict === 'busy' ? $donor->id->value : null);
    Http::assertNothingSent();
})->with([
    'ignore отклонено до запуска' => ['ignore', 'rejected-before', false],
    'retain отклонено до ручного запуска' => ['retain', 'rejected-before', true],
    'ignore занято при фиксации' => ['ignore', 'busy', true],
    'retain отклонено при фиксации' => ['retain', 'rejected-late', false],
]);

test('Одинаковый текст разных оригиналов не переносит опубликованную смету в другую закупку', function (AnalysisInputMode $mode, bool $legacyCopy): void {
    // У двух сканов одинаковая длина и текстовая шапка. Суммы отличаются только в изображении.
    [, $target] = publishedAnalysisReusePair('scan-2000', $mode, $legacyCopy);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $fresh = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($fresh->reused_from_run_id)->toBeNull()
        ->and($fresh->publication_status)->toBe('unpublished')
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'вложенный оригинал' => [AnalysisInputMode::AttachedDocumentDialogue, false],
    'маршрут выбирается после скрининга' => [AnalysisInputMode::WindowedStructured, false],
    'есть старая копия с неверным источником' => [AnalysisInputMode::AttachedDocumentDialogue, true],
]);

test('перенос читает дочерние таблицы пакетами и разделяет локальные ключи смет', function (int $count, int $reads, ?int $secondRows): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $first = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    // ID и ordinal идут в разном порядке, все локальные ключи совпадают.
    foreach (range($count, 1) as $ordinal) {
        $id = $ordinal === 1 ? $first : DB::table('prc_estimates')->insertGetId([
            'uuid' => (string) Str::uuid(), 'analysis_run_id' => $donor->id->value,
            'document_version_id' => $donor->documentVersionId, 'ordinal' => $ordinal,
            'rows_extracted' => $ordinal === 2 ? $secondRows : 1, 'validation_status' => 'valid',
        ]);
        $section = DB::table('prc_estimate_sections')->insertGetId(['estimate_id' => $id, 'position' => 1, 'title' => 'Р-'.$ordinal]);
        $workType = DB::table('prc_estimate_work_types')->insertGetId(['estimate_id' => $id, 'position' => 1, 'title' => 'В-'.$ordinal]);
        $item = DB::table('prc_estimate_items')->insertGetId([
            'estimate_id' => $id, 'row_index' => 1, 'section_id' => $section, 'work_type_id' => $workType, 'name' => 'П-'.$ordinal,
        ]);
        DB::table('prc_estimate_resources')->insert(['item_id' => $item, 'resource_type' => 'material', 'name' => 'М-'.$ordinal]);
        DB::table('prc_estimate_totals')->insert(['estimate_id' => $id, 'position' => 1, 'label' => 'И-'.$ordinal, 'source_node_id' => 'sum']);
    }

    $queries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        if (preg_match('/^\s*SELECT\b.*?\bFROM prc_estimate_(sections|items|work_types|resources|totals)\b/is', $query->sql)
            && ! str_contains($query->sql, 'FOR UPDATE')) {
            $queries++;
        }
    });
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and($queries)->toBe($reads);
    $rows = DB::select('SELECT e.ordinal, s.title AS section, w.title AS work_type, i.name, r.name AS material, t.label
        FROM prc_estimates e JOIN prc_estimate_items i ON i.estimate_id=e.id
        JOIN prc_estimate_sections s ON i.section_id=s.id AND s.estimate_id=e.id
        JOIN prc_estimate_work_types w ON w.id=i.work_type_id AND w.estimate_id=e.id
        JOIN prc_estimate_resources r ON r.item_id=i.id JOIN prc_estimate_totals t ON t.estimate_id=e.id
        WHERE e.document_version_id=? ORDER BY e.ordinal', [$target->documentVersionId]);
    expect($rows)->toHaveCount($count);
    foreach ($rows as $offset => $row) {
        $n = $offset + 1;
        expect(array_values((array) $row))->toBe([$n, 'Р-'.$n, 'В-'.$n, 'П-'.$n, 'М-'.$n, 'И-'.$n]);
    }
    Http::assertNothingSent();
})->with([
    'один пакет' => [6, 5, 1],
    'превышено число смет' => [17, 10, 1],
    'неизвестный объём' => [3, 15, null],
    'крупная смета' => [3, 15, 1000],
    'ровно тысяча позиций' => [3, 5, 998],
]);

test('Переиспользование связывает ранний подраздел и старые итоги с родителями новой сметы', function (): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $estimateId = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    $section = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 20, 'title' => 'Земляные работы',
    ]);
    $subsection = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 1, 'title' => 'Выемка', 'parent_id' => $section,
    ]);
    $rates = [
        'overhead_code' => 'НР-01', 'overhead_rate' => '102.123456', 'overhead_rate_curr' => '108.654321',
        'profit_code' => 'СП-02', 'profit_rate' => '55.010010', 'profit_rate_curr' => '0.000000',
    ];
    $workType = DB::table('prc_estimate_work_types')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 1, 'title' => 'Разработка', ...$rates,
    ]);
    DB::table('prc_estimate_work_types')->insert([
        'estimate_id' => $estimateId, 'position' => 2, 'title' => 'Погрузка',
    ]);
    DB::table('prc_estimate_items')->insert([
        'estimate_id' => $estimateId, 'row_index' => 2, 'section_id' => $subsection, 'work_type_id' => $workType, 'name' => 'Разработка грунта',
    ]);

    $root = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 4, 'label' => 'Всего', 'amount' => '1000.00',
    ]);
    // Существующий ключ совпадает с тем, который обычно генерируется для корня.
    $childKey = 'node_'.$root;
    $child = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 2, 'label' => 'Материалы', 'parent_id' => $root,
        'source_node_id' => $childKey, 'analysis_provenance' => '{"page":7}', 'analysis_provenance_schema_version' => 1,
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $estimateId, 'position' => 1, 'label' => 'Песок', 'parent_id' => $child,
        'source_node_id' => null, 'source_parent_node_id' => null,
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $estimateId, 'position' => 3, 'label' => 'Гравий', 'source_node_id' => '0',
        'source_parent_node_id' => $childKey,
    ]);

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $run = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($run->reused_from_run_id)->toBe($donor->id->value)
        ->and($run->publication_status)->toBe('published');
    $clone = DB::table('prc_estimates')->where('analysis_run_id', $run->id)->sole();
    $sections = DB::table('prc_estimate_sections')->where('estimate_id', $clone->id)->get()->keyBy('position');
    $item = DB::table('prc_estimate_items')->where('estimate_id', $clone->id)->sole();
    $workTypes = DB::table('prc_estimate_work_types')->where('estimate_id', $clone->id)->get()->keyBy('position');
    foreach ($rates as $column => $value) {
        expect($workTypes[1]->{$column})->toBe($value)->and($workTypes[2]->{$column})->toBeNull();
    }
    $totals = DB::table('prc_estimate_totals')->where('estimate_id', $clone->id)->get()->keyBy('position');
    $provenance = json_decode($totals[2]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
    expect($sections[1]->parent_id)->toBe($sections[20]->id)->not->toBe($section)
        ->and($item->section_id)->toBe($sections[1]->id)
        ->and($item->work_type_id)->toBe($workTypes[1]->id)
        ->and($item->analysis_provenance_schema_version)->toBe(1)
        ->and($totals)->toHaveCount(4)
        ->and($totals[4]->source_node_id)->not->toBeNull()->not->toBe($childKey)
        ->and($totals[2]->source_node_id)->toBe($childKey)
        ->and($totals[2]->parent_id)->toBe($totals[4]->id)
        ->and($totals[2]->source_parent_node_id)->toBe($totals[4]->source_node_id)
        ->and($totals[1]->source_parent_node_id)->toBe($childKey)
        ->and($totals[1]->parent_id)->toBe($totals[2]->id)
        ->and($totals[3]->source_node_id)->toBe('0')
        ->and($totals[3]->parent_id)->toBe($totals[2]->id)
        ->and($provenance['page'])->toBe(7)
        ->and($provenance['reused_from_run_id'])->toBe($donor->id->value)
        ->and(DB::table('prc_estimate_totals')->where('id', $root)->soleValue('source_node_id'))->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'screening')->count())->toBe(0);
    Http::assertNothingSent();
});

test('Копия вложенной сметы сохраняет версию происхождения и координаты на каждом уровне', function (): void {
    [$donor, $target] = publishedAnalysisReusePair(mode: AnalysisInputMode::AttachedDocumentDialogue);
    $estimateId = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    $evidence = static fn (string $location): array => [
        'analysis_provenance_schema_version' => 2,
        'analysis_provenance' => CanonicalJson::encode([
            'analysis_run_id' => $donor->id->value, 'document_version_id' => $donor->documentVersionId,
            'recipe_hash' => $donor->recipe->hash->hex, 'source_location' => $location, 'slice_index' => 2,
        ]),
    ];
    DB::table('prc_estimates')->where('id', $estimateId)->update($evidence('p2:r1'));
    $section = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $estimateId, 'position' => 1, 'title' => 'Раздел', ...$evidence('p2:r2'),
    ]);
    $item = DB::table('prc_estimate_items')->insertGetId([
        'estimate_id' => $estimateId, 'section_id' => $section, 'row_index' => 2, 'name' => 'Работы', ...$evidence('p2:r3'),
    ]);
    DB::table('prc_estimate_resources')->insert([
        'item_id' => $item, 'resource_type' => 'material', 'name' => 'Песок', ...$evidence('p2:r4'),
    ]);
    DB::table('prc_estimate_totals')->insert([
        'estimate_id' => $estimateId, 'position' => 1, 'label' => 'Всего', 'amount' => '1000.00', ...$evidence('p2:r5'),
    ]);

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $run = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($run->reused_from_run_id)->toBe($donor->id->value)
        ->and($run->input_mode)->toBe(AnalysisInputMode::AttachedDocumentDialogue->value);
    $copy = DB::table('prc_estimates')->where('analysis_run_id', $run->id)->sole();
    $itemCopy = DB::table('prc_estimate_items')->where('estimate_id', $copy->id)->sole();
    foreach ([
        'p2:r1' => $copy,
        'p2:r2' => DB::table('prc_estimate_sections')->where('estimate_id', $copy->id)->sole(),
        'p2:r3' => $itemCopy,
        'p2:r4' => DB::table('prc_estimate_resources')->where('item_id', $itemCopy->id)->sole(),
        'p2:r5' => DB::table('prc_estimate_totals')->where('estimate_id', $copy->id)->sole(),
    ] as $location => $row) {
        $source = CanonicalJson::decodeAssocObject($row->analysis_provenance);
        expect($row->analysis_provenance_schema_version)->toBe(2)
            ->and($source['source_location'])->toBe($location)
            ->and($source['slice_index'])->toBe(2)
            ->and($source['reused_from_run_id'])->toBe($donor->id->value)
            ->and($source['source_document_version_id'])->toBe($donor->documentVersionId);
    }
    Http::assertNothingSent();
});

test('Фидер отказывается от всего переноса при нарушении целостности второй сметы', function (string $fault): void {
    [$donor, $target] = publishedAnalysisReusePair();
    $first = DB::table('prc_estimates')->where('analysis_run_id', $donor->id->value)->soleValue('id');
    $second = DB::table('prc_estimates')->insertGetId([
        'uuid' => (string) Str::uuid(), 'analysis_run_id' => $donor->id->value, 'document_version_id' => $donor->documentVersionId,
        'ordinal' => 2, 'validation_status' => 'valid',
    ]);
    $section = DB::table('prc_estimate_sections')->insertGetId([
        'estimate_id' => $first, 'position' => 1, 'title' => 'Чужой раздел',
    ]);
    $foreignTotal = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $first, 'position' => 1, 'label' => 'Итого по первой смете',
    ]);
    $root = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $second, 'position' => 1, 'label' => 'Всего', 'source_node_id' => 'total',
    ]);
    $child = DB::table('prc_estimate_totals')->insertGetId([
        'estimate_id' => $second, 'position' => 2, 'label' => 'Материалы', 'source_node_id' => 'materials', 'parent_id' => $root,
    ]);
    $changedAfterSelection = false;
    match ($fault) {
        'version' => DB::table('prc_estimates')->where('id', $second)->update(['document_version_id' => $target->documentVersionId]),
        'provenance' => DB::table('prc_estimate_totals')->where('id', $child)->update([
            'analysis_provenance_schema_version' => 2, 'analysis_provenance' => '"invalid"',
        ]),
        'validation', 'late-validation' => DB::listen(static function (QueryExecuted $query) use ($second, $fault, &$changedAfterSelection): void {
            // Статус может измениться как до чтения заголовков, так и при сборке позиций.
            $marker = $fault === 'validation' ? 'AS pub_digest_hex' : 'FROM prc_estimate_items WHERE estimate_id';
            if (! $changedAfterSelection && str_contains($query->sql, $marker)) {
                $changedAfterSelection = true;
                DB::table('prc_estimates')->where('id', $second)->update(['validation_status' => 'suspicious']);
            }
        }),
        'section' => DB::table('prc_estimate_sections')->insert([
            'estimate_id' => $second, 'position' => 2, 'title' => 'Подраздел', 'parent_id' => $section,
        ]),
        'item' => DB::table('prc_estimate_items')->insert([
            'estimate_id' => $second, 'row_index' => 1, 'name' => 'Разработка грунта', 'section_id' => $section,
        ]),
        'positions' => DB::table('prc_estimate_sections')->insert([
            ['estimate_id' => $second, 'position' => 1, 'title' => 'Раздел А'],
            ['estimate_id' => $second, 'position' => 1, 'title' => 'Раздел Б'],
        ]),
        'work-types' => DB::table('prc_estimate_work_types')->insert([
            ['estimate_id' => $second, 'position' => 1, 'title' => 'Выемка'],
            ['estimate_id' => $second, 'position' => 2, 'title' => 'Выемка'],
        ]),
        'hierarchy' => DB::table('prc_estimate_work_types')->insert([
            'estimate_id' => $second, 'position' => 2, 'title' => 'Выемка',
            'parent_id' => DB::table('prc_estimate_work_types')->insertGetId([
                'estimate_id' => $second, 'position' => 1, 'title' => 'Земляные работы',
            ]),
        ]),
        'rate' => DB::table('prc_estimate_work_types')->insert([
            'estimate_id' => $second, 'position' => 1, 'title' => 'Выемка', 'overhead_rate' => 'NaN',
        ]),
        'header-nan' => DB::table('prc_estimates')->where('id', $second)->update(['total_amount' => 'NaN']),
        'item-nan' => DB::table('prc_estimate_items')->insert([
            'estimate_id' => $second, 'row_index' => 1, 'name' => 'Позиция', 'quantity' => 'NaN',
        ]),
        'resource-nan' => DB::table('prc_estimate_resources')->insert([
            'item_id' => DB::table('prc_estimate_items')->insertGetId([
                'estimate_id' => $second, 'row_index' => 1, 'name' => 'Позиция',
            ]),
            'resource_type' => 'material', 'name' => 'Песок', 'price_curr' => 'Infinity',
        ]),
        'total-nan' => DB::table('prc_estimate_totals')->where('id', $root)->update(['amount' => 'NaN']),
        'total' => DB::table('prc_estimate_totals')->where('id', $child)->update(['parent_id' => $foreignTotal]),
        'cycle' => DB::table('prc_estimate_totals')->where('id', $root)->update(['parent_id' => $child]),
        'unknown' => DB::table('prc_estimate_totals')->where('id', $root)->update(['source_parent_node_id' => 'missing']),
        'blank' => DB::table('prc_estimate_totals')->where('id', $root)->update(['source_parent_node_id' => '   ']),
        'blank-with-parent' => DB::table('prc_estimate_totals')->where('id', $child)->update(['source_parent_node_id' => '   ']),
        'conflict' => DB::table('prc_estimate_totals')->where('id', $child)->update(['source_parent_node_id' => 'other']),
    };

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    if (in_array($fault, ['validation', 'late-validation'], true)) {
        expect($changedAfterSelection)->toBeTrue();
    }
    $run = DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->sole();
    expect($run->reused_from_run_id)->toBeNull()
        ->and($run->publication_status)->toBe('unpublished')
        ->and(DB::table('prc_estimates')->where('analysis_run_id', $run->id)->exists())->toBeFalse()
        ->and(DB::table('prc_analysis_promotions')->where('document_version_id', $target->documentVersionId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'другая версия документа' => 'version',
    'повреждённые сведения об источнике итога' => 'provenance',
    'отмена подтверждения после выбора донора' => 'validation',
    'отмена проверки после чтения заголовка' => 'late-validation',
    'родитель подраздела из другой сметы' => 'section',
    'позиция ссылается на чужой раздел' => 'item',
    'повтор позиции раздела' => 'positions',
    'неоднозначное название вида работ' => 'work-types',
    'вложенный вид работ' => 'hierarchy',
    'нечисловая ставка накладных расходов' => 'rate',
    'NaN в сумме заголовка сметы' => 'header-nan',
    'NaN в количестве позиции' => 'item-nan',
    'Infinity в цене ресурса' => 'resource-nan',
    'NaN в сумме итога' => 'total-nan',
    'родитель итога из другой сметы' => 'total',
    'цикл в итогах' => 'cycle',
    'неизвестный ключ родителя' => 'unknown',
    'родитель указан одними пробелами' => 'blank',
    'пробельный ключ родителя при заполненном parent_id' => 'blank-with-parent',
    'ключ противоречит parent_id' => 'conflict',
]);

test('готовое решение по SHA не переносит область донора и не заменяет план получателя', function (bool $source): void {
    config(['intel.ir.enabled' => true, 'intel.ir.region_dispatch' => true]);
    [$donor, $target] = publishedAnalysisReusePair();
    $owner = $source ? $donor : $target;
    $region = DB::table('prc_analysis_regions')->insertGetId([
        'document_version_id' => $owner->documentVersionId, 'prepared_hash' => $owner->representationHash->hex,
        'ir_hash' => hash('sha256', 'ir'), 'planner' => RegionPlanner::VERSION, 'analyzer' => 'estimate',
        'addresses' => '["page:1/block:1"]', 'evidence' => 'heading',
        'input_hash' => hash('sha256', 'region'), 'input_bytes' => 6,
    ]);
    if ($source) {
        DB::table('prc_region_runs')->insert([
            'region_id' => $region, 'document_version_id' => $donor->documentVersionId,
            'parent_run_id' => $donor->id->value, 'analysis_run_id' => $donor->id->value,
        ]);
    }
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1);
    Http::assertNothingSent();
})->with(['исходная область' => [true], 'новый план' => [false]]);

test('анализ без оригинала не служит донором при совпадении SHA', function (): void {
    [, $target] = publishedAnalysisReusePair(donorReason: 'prepared_ir:'.hash('sha256', 'receipt'));
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->where('document_version_id', $target->documentVersionId)->soleValue('reused_from_run_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('document_version_id', $target->documentVersionId)->exists())->toBeFalse()
        ->and(DB::table('prc_process_work')->where('document_version_id', $target->documentVersionId)->where('stage', 'screening')->count())->toBe(1);
    Http::assertNothingSent();
});

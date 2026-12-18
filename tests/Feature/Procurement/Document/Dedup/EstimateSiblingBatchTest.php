<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Filament\Resources\Procurement\Procurements\Support\ProcurementEstimateSummaryService;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\EstimateParsingSettings;
use Database\Factories\Procurement\Document\CanonicalArtifactFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AiFixtures;

use function Pest\Laravel\actingAs;

pest()->group('document-processing', 'analysis-execution');

function siblingEstimate(Procurement $procurement, string $extension, array $fields = [], ?Estimate $sameFile = null): Estimate
{
    $owner = ['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id];
    if ($sameFile === null) {
        $document = Document::factory()->create($owner + ['extension' => $extension]);
        $version = DocumentVersion::factory()->create(['document_id' => $document->id]);
        $analysis = Analysis::factory()->create(['document_version_id' => $version->id, 'step' => AnalysisStep::Extraction]);
        $source = ['document_version_id' => $version->id, 'analysis_id' => $analysis->id, 'ordinal' => 1];
    } else {
        $source = ['document_version_id' => $sameFile->document_version_id, 'analysis_id' => $sameFile->analysis_id, 'ordinal' => 2];
    }

    return Estimate::factory()->create($owner + $fields + $source + [
        'estimate_number' => null,
        'total_amount' => '100.00',
        'rows_extracted' => 50,
    ]);
}

/** @return array{int, int, int} Изменено указателей, запросов отпечатков, запросов записи. */
function siblingQueryCounts(Procurement $procurement): array
{
    $deduplicator = app(ProcurementSiblingDeduplicator::class);
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $changed = $deduplicator->deduplicateEstimatesForProcurementLocked($procurement->id);
        $sql = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    return [
        $changed,
        count(preg_grep('/prc_estimate_(sections|items)/i', preg_grep('/FOR UPDATE/i', $sql, PREG_GREP_INVERT))),
        count(preg_grep('/UPDATE\s+"?prc_estimates/i', $sql)),
    ];
}

test('безномерные сметы используют один пакет отпечатков и один пакет изменений без цепочек дублей', function (): void {
    $procurement = Procurement::factory()->create();
    $pdf = siblingEstimate($procurement, 'pdf', ['estimate_number' => '№ ', 'total_amount' => '100.05', 'rows_extracted' => 49]);
    $sheet = siblingEstimate($procurement, 'xlsx', ['currency' => 'rub']);
    $canonical = siblingEstimate($procurement, 'gge', ['rows_extracted' => null, 'duplicate_of_estimate_id' => $pdf->id]);
    $different = siblingEstimate($procurement, 'pdf');
    $empty = siblingEstimate($procurement, 'pdf');

    // У канона семь признаков. На границе 7/10 сходство достаточно, при 7/11 уже нет.
    // Вне первых 50 строк с каждой стороны лежит уникальный признак, который учитывать нельзя.
    foreach ([[$canonical, 5], [$pdf, 8], [$sheet, 8], [$different, 9]] as [$estimate, $codes]) {
        $sections = $items = [];
        for ($i = $estimate === $canonical ? 50 : 51; $i > 0; $i--) {
            $sections[] = ['estimate_id' => $estimate->id, 'position' => $i, 'title' => $i === 51 ? 'Лишний' : 'Раздел'];
            $items[] = [
                'estimate_id' => $estimate->id,
                'row_index' => $i,
                'code' => $i === 51 ? 'Лишний' : ($i <= $codes ? 'ФЕР-'.$i : null),
                'name' => str_repeat('Я', 64).$estimate->id,
            ];
        }
        DB::table('prc_estimate_sections')->insert($sections);
        DB::table('prc_estimate_items')->insert($items);
    }

    $first = siblingQueryCounts($procurement);
    expect($canonical->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($pdf->refresh()->duplicate_of_estimate_id)->toBe($canonical->id)
        ->and($sheet->refresh()->duplicate_of_estimate_id)->toBe($canonical->id)
        ->and($different->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($empty->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($first)->toBe([3, 1, 1])
        ->and(siblingQueryCounts($procurement))->toBe([0, 1, 0]);
});

test('номера, разные документы и точные пороги проверяются до чтения отпечатков', function (): void {
    $procurement = Procurement::factory()->create();
    $canonical = siblingEstimate($procurement, 'xml', ['estimate_number' => '№ 12–А']);
    $same = siblingEstimate($procurement, 'xml', ['estimate_number' => '12-А'], $canonical);
    $other = siblingEstimate($procurement, 'xlsx', ['estimate_number' => 'No.12-а']);
    $unnumbered = siblingEstimate($procurement, 'pdf');
    siblingEstimate($procurement, 'pdf', sameFile: $unnumbered);
    siblingEstimate($procurement, 'pdf', ['total_amount' => '100.0501']);
    siblingEstimate($procurement, 'pdf', ['rows_extracted' => 48]);
    siblingEstimate($procurement, 'pdf', ['currency' => 'USD']);
    $noTotal = siblingEstimate($procurement, 'pdf', ['total_amount' => null, 'duplicate_of_estimate_id' => $canonical->id]);

    expect(siblingQueryCounts($procurement))->toBe([2, 0, 1])
        ->and($same->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($other->refresh()->duplicate_of_estimate_id)->toBe($canonical->id)
        ->and($noTotal->refresh()->duplicate_of_estimate_id)->toBeNull();
});

test('канон действует и для сметы за границей первого пакета из 64 отпечатков', function (): void {
    $procurement = Procurement::factory()->create();
    $canonical = siblingEstimate($procurement, 'xml');
    $first = siblingEstimate($procurement, 'pdf');
    $sections = [
        ['estimate_id' => $canonical->id, 'position' => 1, 'title' => ' Раздел '],
        ['estimate_id' => $first->id, 'position' => 1, 'title' => 'раздел'],
    ];
    for ($i = 2; $i <= 64; $i++) {
        $next = siblingEstimate($procurement, 'pdf', ['ordinal' => $i], $first);
        $sections[] = ['estimate_id' => $next->id, 'position' => 1, 'title' => 'РАЗДЕЛ'];
    }
    DB::table('prc_estimate_sections')->insert($sections);

    expect(siblingQueryCounts($procurement))->toBe([64, 2, 1])
        ->and(Estimate::query()->where('duplicate_of_estimate_id', $canonical->id)->count())->toBe(64);
});

test('разные диапазоны суммы не конкурируют, цепочка совпадений не заменяет прямой канон', function (): void {
    $procurement = Procurement::factory()->create();
    $canonical = siblingEstimate($procurement, 'xml', ['estimate_number' => '1']);
    $mid = siblingEstimate($procurement, 'xlsx', ['estimate_number' => '1', 'total_amount' => '100.05']);
    $last = siblingEstimate($procurement, 'pdf', ['estimate_number' => '1', 'total_amount' => '100.10']);
    $low = siblingEstimate($procurement, 'xml', ['estimate_number' => '1', 'total_amount' => '-100.05']);
    $nearLow = siblingEstimate($procurement, 'xlsx', ['estimate_number' => '1', 'total_amount' => '-100.00']);
    $outlier = siblingEstimate($procurement, 'pdf', ['estimate_number' => '1', 'total_amount' => '-99.9499']);

    expect(siblingQueryCounts($procurement))->toBe([2, 0, 1])
        ->and($mid->refresh()->duplicate_of_estimate_id)->toBe($canonical->id)
        ->and($last->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($nearLow->refresh()->duplicate_of_estimate_id)->toBe($low->id)
        ->and($outlier->refresh()->duplicate_of_estimate_id)->toBeNull();
});

test('выбор канона в плотных группах совпадает с полным перебором по приоритету и ID', function (bool $unnumbered): void {
    $procurement = Procurement::factory()->create();
    $files = ['a' => 'xml', 'b' => 'xml', 'c' => 'xlsx', 'd' => 'pdf'];
    $priorities = ['xml' => 1, 'xlsx' => 4, 'pdf' => 5];
    $sources = $ordinals = $candidates = $sections = [];
    foreach ([
        // Документ, число строк, сумма, число общих признаков от первого до N.
        ['d', 100, '-100.00', 7], ['a', 100, '-100.00', 7], ['a', 100, '-100.00', 10],
        ['b', 100, '-100.00', 11], ['b', 100, '-100.00', 0], ['c', 100, '-100.00', 10],
        ['a', 49, '-100.05', 8], ['c', 50, '-100.00', 9], ['d', 51, '-99.95', 10],
        ['d', 0, '0', 2], ['c', 0, '0.05', 2], ['a', 1, '0', 2], ['a', 1, '0', 2],
        ['b', 0, '1.00', 2], ['d', 0, '1.0501', 2],
        ['a', 980000, '10', 10], ['b', 1000001, '10', 7], ['c', 1000002, '10', 11],
    ] as [$file, $rows, $amount, $size]) {
        $ordinals[$file] = ($ordinals[$file] ?? 0) + 1;
        $estimate = siblingEstimate($procurement, $files[$file], [
            'ordinal' => $ordinals[$file], 'rows_extracted' => $rows, 'total_amount' => $amount,
            'estimate_number' => $unnumbered ? null : '7',
        ], $sources[$file] ?? null);
        $sources[$file] ??= $estimate;
        $tokens = $size === 0 ? [] : range(1, $size);
        foreach ($tokens as $token) {
            $sections[] = ['estimate_id' => $estimate->id, 'position' => $token, 'title' => 'Раздел '.$token];
        }
        $candidates[] = ['id' => $estimate->id, 'priority' => $priorities[$files[$file]],
            'file' => $file, 'rows' => $rows, 'amount' => $amount, 'tokens' => $tokens];
    }
    DB::table('prc_estimate_sections')->insert($sections);

    usort($candidates, static fn (array $a, array $b): int => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);
    $anchors = $expected = [];
    foreach ($candidates as $candidate) {
        foreach ($anchors as $anchor) {
            $diff = bcsub($candidate['amount'], $anchor['amount'], 4);
            $rowDiff = abs($candidate['rows'] - $anchor['rows']);
            $maxRows = max($candidate['rows'], $anchor['rows'], 1);
            if ($candidate['file'] === $anchor['file'] || bccomp(ltrim($diff, '-'), '0.05', 4) > 0
                || bccomp(bcdiv((string) $rowDiff, (string) $maxRows, 6), '0.02', 6) > 0) {
                continue;
            }
            if ($unnumbered) {
                $union = array_unique([...$candidate['tokens'], ...$anchor['tokens']]);
                $common = array_intersect($candidate['tokens'], $anchor['tokens']);
                if ($union === [] || count($common) / count($union) < 0.7) {
                    continue;
                }
            }
            $expected[$candidate['id']] = $anchor['id'];

            continue 2;
        }
        $anchors[] = $candidate;
    }
    ksort($expected);
    expect(siblingQueryCounts($procurement))->toBe([count($expected), (int) $unnumbered, 1])
        ->and(DB::table('prc_estimates')->where('procurement_id', $procurement->id)
            ->whereNotNull('duplicate_of_estimate_id')->orderBy('id')->pluck('duplicate_of_estimate_id', 'id')->all())
        ->toBe($expected);
})->with(['с номером' => false, 'без номера' => true]);

test('при отключении дедупликации удалённый или заменённый канон очищает stale-ссылки и не создаёт новых дублей', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $procurement = Procurement::factory()->create(['currency' => 'RUB']);
    $deduplicator = app(ProcurementSiblingDeduplicator::class);
    $summaryService = app(ProcurementEstimateSummaryService::class);
    $transactions = app(ProcessTransaction::class);
    $catalog = app(DocumentCatalogRepository::class);

    // 1. Удаление и восстановление документа A при отключённой дедупликации (в многовалютной закупке).
    $canonA = siblingEstimate($procurement, 'gsfx', ['estimate_number' => 'ЛСР-1', 'total_amount' => '100.00', 'currency' => 'RUB']);
    $dupB = siblingEstimate($procurement, 'pdf', ['estimate_number' => 'ЛСР-1', 'total_amount' => '100.00', 'currency' => 'RUB']);
    $chainC = siblingEstimate($procurement, 'pdf', ['estimate_number' => 'ЛСР-99', 'total_amount' => '50.00', 'currency' => 'RUB', 'duplicate_of_estimate_id' => $dupB->id]);
    $indepRub = siblingEstimate($procurement, 'xlsx', ['estimate_number' => 'ЛСР-1', 'total_amount' => '100.00', 'currency' => 'RUB']);
    $usd1 = siblingEstimate($procurement, 'gsfx', ['estimate_number' => 'USD-1', 'total_amount' => '250.00', 'currency' => 'USD']);
    $usd2 = siblingEstimate($procurement, 'pdf', ['estimate_number' => 'USD-1', 'total_amount' => '250.00', 'currency' => 'USD']);

    $docAId = (int) DocumentVersion::query()->findOrFail($canonA->document_version_id)->document_id;
    $docBId = (int) DocumentVersion::query()->findOrFail($dupB->document_version_id)->document_id;
    $docCId = (int) DocumentVersion::query()->findOrFail($chainC->document_version_id)->document_id;
    $docUsd1Id = (int) DocumentVersion::query()->findOrFail($usd1->document_version_id)->document_id;

    // Включённая дедупликация связывает dupB -> canonA и usd2 -> usd1, но сначала фиксируем только canonA/dupB.
    DB::table('prc_estimates')->where('id', $dupB->id)->update(['duplicate_of_estimate_id' => $canonA->id]);
    DB::table('prc_estimates')->where('id', $usd2->id)->update(['duplicate_of_estimate_id' => $usd1->id]);
    DB::table('prc_procurement_documents')->insert([
        ['procurement_id' => $procurement->id, 'document_id' => $docAId, 'observed_at' => now()],
        ['procurement_id' => $procurement->id, 'document_id' => $docBId, 'observed_at' => now()],
        ['procurement_id' => $procurement->id, 'document_id' => $docCId, 'observed_at' => now()],
        ['procurement_id' => $procurement->id, 'document_id' => $docUsd1Id, 'observed_at' => now()],
    ]);

    $settings = app(EstimateParsingSettings::class);
    $settings->enable_sibling_format_dedup = false;
    $settings->save();
    app()->forgetInstance(EstimateParsingSettings::class);

    // Удаляем документ A через DocumentCatalogRepository::reconcile -> stale-ссылка B и цепочка C очищаются,
    // но независимая смета indepRub и пара usd1/usd2 не получают новых связей.
    $transactions->run(fn () => $catalog->reconcile($procurement->id, [$docBId, $docCId, $docUsd1Id]));

    expect($dupB->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($chainC->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($indepRub->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($usd2->refresh()->duplicate_of_estimate_id)->toBe($usd1->id)
        ->and($deduplicator->procurementCanonicalTotalsByCurrency($procurement->id))->toBe([
            'RUB' => '250.00',
            'USD' => '250.00',
        ]);

    $summary = $summaryService->summarize($procurement);
    expect($summary['canonical_totals_by_currency'])->toBe(['RUB' => '250.00', 'USD' => '250.00'])
        ->and($summary['included_count'])->toBe(4)
        ->and($summary['excluded_duplicate_count'])->toBe(1);

    // Восстановление документа A при отключённой дедупликации: все активные сметы остаются в итогах, новые связи не создаются.
    $transactions->run(fn () => $catalog->reconcile($procurement->id, [$docAId, $docBId, $docCId, $docUsd1Id]));

    expect($dupB->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($indepRub->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($deduplicator->procurementCanonicalTotalsByCurrency($procurement->id))->toBe([
            'RUB' => '350.00',
            'USD' => '250.00',
        ]);

    // 2. Смена версии документа A при отключённой дедупликации очищает stale-ссылку B.
    $procVer = Procurement::factory()->create(['currency' => 'RUB']);
    $docVerA = Document::factory()->create([
        'procurement_id' => $procVer->id,
        'platform_id' => $procVer->platform_id,
        'title' => 'ver-a.gsfx',
        'extension' => 'gsfx',
        'status' => 'prepared',
    ]);
    $revA1 = DocumentVersion::factory()->create([
        'document_id' => $docVerA->id,
        'filename' => 'ver-a.gsfx',
        'extension' => 'gsfx',
    ]);
    $analysisVerA = Analysis::factory()->create(['document_version_id' => $revA1->id, 'step' => AnalysisStep::Extraction]);
    $estVerA = Estimate::factory()->create([
        'procurement_id' => $procVer->id,
        'platform_id' => $procVer->platform_id,
        'document_version_id' => $revA1->id,
        'analysis_id' => $analysisVerA->id,
        'estimate_number' => 'ЛСР-10',
        'total_amount' => '400.00',
        'currency' => 'RUB',
    ]);
    $estVerB = siblingEstimate($procVer, 'pdf', [
        'estimate_number' => 'ЛСР-10',
        'total_amount' => '400.00',
        'currency' => 'RUB',
        'duplicate_of_estimate_id' => $estVerA->id,
    ]);

    $v2Hash = ContentHash::of('ver-a-v2');
    $v2Path = 'documents/ver-a-v2.gsfx';
    $v2BlobId = CanonicalArtifactFactory::blob([
        'disk' => 'local',
        'storage_path' => $v2Path,
        'content_hash' => $v2Hash->hex,
        'size_bytes' => 256,
    ]);
    $v2DomainId = (string) DB::table('prc_document_blobs')->where('id', $v2BlobId)->value('storage_domain_id');
    $blobV2 = new BlobReference(
        id: new ProcessUuid($v2BlobId),
        domainId: new ProcessUuid($v2DomainId),
        hash: $v2Hash,
        disk: 'local',
        objectKey: $v2Path,
        sizeBytes: 256,
    );
    $transactions->run(function () use ($docVerA, $revA1, $blobV2): void {
        app(DocumentVersionRepository::class)->observeBlobLocked(
            new DocumentHead($docVerA->id, (int) $docVerA->refresh()->head_generation, $revA1->id),
            $blobV2,
            new SourceDocumentMetadata('ver-a.gsfx', 'application/octet-stream', detectedExtension: 'gsfx'),
        );
    });

    expect($estVerB->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($deduplicator->procurementCanonicalTotalsByCurrency($procVer->id))->toBe(['RUB' => '400.00'])
        ->and($summaryService->summarize($procVer)['canonical_total'])->toBe('400.00');

    // 3. Смена опубликованного анализа A через SelectPrimaryEstimateAction при отключённой дедупликации.
    $procRun = Procurement::factory()->create(['currency' => 'RUB']);
    $docRunA = Document::factory()->create([
        'procurement_id' => $procRun->id,
        'platform_id' => $procRun->platform_id,
        'title' => 'run-a.gsfx',
        'extension' => 'gsfx',
        'status' => 'prepared',
    ]);
    $revRunA = DocumentVersion::factory()->create(['document_id' => $docRunA->id]);
    $rep = DocumentRepresentation::factory()->create([
        'document_version_id' => $revRunA->id,
        'kind' => RepresentationKind::StructuredXml,
    ]);
    $repId = $rep->id;
    $repHashHex = (string) DB::table('prc_document_representations')
        ->where('id', $repId)
        ->selectRaw("encode(content_hash, 'hex') AS hash_hex")
        ->value('hash_hex');
    $recipeOld = (new AnalysisRecipeFactory)->make(ContentHash::of('prep-old'), AiFixtures::recipe()->llm, new CoverageStrategy(8, 1));
    $recipeNew = (new AnalysisRecipeFactory)->make(ContentHash::of('prep-new'), AiFixtures::recipe()->llm, new CoverageStrategy(8, 1));
    $runOldId = ProcessUuid::random()->value;
    $runNewId = ProcessUuid::random()->value;
    DB::insert(
        "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,publication_status,publication_digest,run_role,input_mode)
         VALUES (?,?,?,decode(?,'hex'),?::jsonb,2,decode(?,'hex'),1,1,1,'initial','published',decode(?,'hex'),'default','windowed_structured')",
        [$runOldId, $revRunA->id, $repId, $repHashHex, $recipeOld->json, $recipeOld->hash->hex, ContentHash::of('pub-old')->hex],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_json,recipe_schema_version,recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,publication_status,publication_digest,run_role,input_mode,basis_run_id)
         VALUES (?,?,?,decode(?,'hex'),?::jsonb,2,decode(?,'hex'),1,1,2,'candidate','published',decode(?,'hex'),'candidate','windowed_structured',?)",
        [$runNewId, $revRunA->id, $repId, $repHashHex, $recipeNew->json, $recipeNew->hash->hex, ContentHash::of('pub-new')->hex, $runOldId],
    );
    DB::table('prc_document_versions')->where('id', $revRunA->id)->update(['published_analysis_run_id' => $runOldId]);

    $estRunOld = Estimate::factory()->create([
        'procurement_id' => $procRun->id,
        'platform_id' => $procRun->platform_id,
        'document_version_id' => $revRunA->id,
        'analysis_id' => null,
        'analysis_run_id' => $runOldId,
        'estimate_number' => 'ЛСР-50',
        'total_amount' => '300.00',
        'currency' => 'RUB',
    ]);
    $estRunNew = Estimate::factory()->create([
        'procurement_id' => $procRun->id,
        'platform_id' => $procRun->platform_id,
        'document_version_id' => $revRunA->id,
        'analysis_id' => null,
        'analysis_run_id' => $runNewId,
        'estimate_number' => 'ЛСР-50',
        'total_amount' => '310.00',
        'currency' => 'RUB',
    ]);
    $estRunSibling = siblingEstimate($procRun, 'pdf', [
        'estimate_number' => 'ЛСР-50',
        'total_amount' => '300.00',
        'currency' => 'RUB',
        'duplicate_of_estimate_id' => $estRunOld->id,
    ]);

    app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(
        commandId: ProcessUuid::random()->value,
        documentVersionId: $revRunA->id,
        targetRunId: $runNewId,
        expectedSelectionRevision: 0,
        actorId: $analyst->id,
        reason: 'switch_primary_with_dedup_off',
    ));

    expect($estRunSibling->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($estRunNew->refresh()->duplicate_of_estimate_id)->toBeNull()
        ->and($deduplicator->procurementCanonicalTotalsByCurrency($procRun->id))->toBe(['RUB' => '610.00'])
        ->and($summaryService->summarize($procRun)['canonical_total'])->toBe('610.00');
});

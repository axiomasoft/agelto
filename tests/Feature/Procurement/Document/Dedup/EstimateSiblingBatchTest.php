<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use Illuminate\Support\Facades\DB;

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

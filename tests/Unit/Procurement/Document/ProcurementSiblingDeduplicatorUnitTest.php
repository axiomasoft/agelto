<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Settings\EstimateParsingSettings;
use App\Support\Database\SqlRow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

function makeSiblingDeduplicator(?EstimateParsingSettings $settings = null): ProcurementSiblingDeduplicator
{
    return new ProcurementSiblingDeduplicator(settings: $settings);
}

/**
 * @template TReturn
 *
 * @param  Closure(ProcurementSiblingDeduplicator): TReturn  $callback
 * @return TReturn
 */
function callDeduplicatorPrivate(Closure $callback, ?ProcurementSiblingDeduplicator $instance = null): mixed
{
    $deduplicator = $instance ?? makeSiblingDeduplicator();
    $bound = Closure::bind($callback, $deduplicator, ProcurementSiblingDeduplicator::class);
    assert($bound instanceof Closure);

    return $bound($deduplicator);
}

/**
 * @template TReturn
 *
 * @param  Closure(): TReturn  $callback
 * @return TReturn
 */
function callDeduplicatorStatic(Closure $callback): mixed
{
    $bound = Closure::bind($callback, null, ProcurementSiblingDeduplicator::class);
    assert($bound instanceof Closure);

    return $bound();
}

function makeDedupSettings(bool $enabled): EstimateParsingSettings
{
    $ref = new ReflectionClass(EstimateParsingSettings::class);
    $settings = $ref->newInstanceWithoutConstructor();
    $settings->enable_sibling_format_dedup = $enabled;

    return $settings;
}

function makeCompleteCoverageJson(string $unit = 'section'): string
{
    if ($unit === 'page') {
        return json_encode([
            'complete' => true,
            'unit' => 'page',
            'missing' => [],
            'source_units' => 1,
            'covered' => [[0, 1]],
            'pages' => [['page' => 1, 'status' => 'native_text']],
        ], JSON_THROW_ON_ERROR);
    }

    return json_encode([
        'complete' => true,
        'unit' => $unit,
        'missing' => [],
        'source_units' => 1,
        'covered' => [[0, 1]],
    ], JSON_THROW_ON_ERROR);
}

function makeIncompleteCoverageJson(): string
{
    return json_encode([
        'complete' => false,
        'unit' => 'section',
        'missing' => [0],
        'source_units' => 1,
        'covered' => [],
    ], JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makeSiblingLedgerRow(array $overrides = []): LedgerRow
{
    $defaults = [
        'id' => 1,
        'current_version_id' => 101,
        'parent_document_id' => null,
        'title' => 'ЛСР_02-01-01.gsfx',
        'extension' => 'gsfx',
        'current_analysis_run_id' => null,
        'repr_kind' => RepresentationKind::StructuredXml->value,
        'coverage_manifest' => makeCompleteCoverageJson('section'),
        'repr_disk' => 'dedup-fake',
        'repr_path' => 'heads/gsfx.txt',
        'repr_size' => 12,
        'repr_meta' => null,
    ];

    $sqlRow = SqlRow::from((object) array_merge($defaults, $overrides));
    $ref = new ReflectionClass(LedgerRow::class);
    $ledgerRow = $ref->newInstanceWithoutConstructor();
    $ref->getProperty('row')->setValue($ledgerRow, $sqlRow);

    return $ledgerRow;
}

// ============================================================================
// isEnabled()
// ============================================================================

test('isEnabled возвращает значение настройки, true при MissingSettings и PolicyUnavailableException при QueryException', function (): void {
    expect(makeSiblingDeduplicator(makeDedupSettings(true))->isEnabled())->toBeTrue()
        ->and(makeSiblingDeduplicator(makeDedupSettings(false))->isEnabled())->toBeFalse();

    $hadBinding = app()->bound(EstimateParsingSettings::class);
    try {
        app()->bind(EstimateParsingSettings::class, static function (): never {
            throw MissingSettings::create(EstimateParsingSettings::class, ['enable_sibling_format_dedup'], 'loading');
        });
        expect(makeSiblingDeduplicator()->isEnabled())->toBeTrue();

        app()->bind(EstimateParsingSettings::class, static function (): never {
            throw new QueryException('pgsql', 'select 1', [], new RuntimeException('db down'));
        });
        expect(fn (): bool => makeSiblingDeduplicator()->isEnabled())
            ->toThrow(PolicyUnavailableException::class, 'Unable to read sibling dedup policy from database.');
    } finally {
        if (! $hadBinding) {
            app()->offsetUnset(EstimateParsingSettings::class);
        }
    }
});

// ============================================================================
// formatPriority() + resolveExtension() + isScannedPdfMeta()
// ============================================================================

test('formatPriority корректно ранжирует форматы, извлекает расширение и определяет scanned PDF на границе 0.5', function (?string $extension, string $title, ?string $metaJson, int $expected): void {
    expect(ProcurementSiblingDeduplicator::formatPriority($extension, $title, $metaJson))->toBe($expected);
})->with([
    'gge' => ['gge', 'smeta.gge', null, 1],
    'xml' => ['xml', 'smeta.xml', null, 1],
    'gsfx' => ['gsfx', 'smeta.gsfx', null, 2],
    'arps' => ['arps', 'smeta.arps', null, 3],
    'xlsx' => ['xlsx', 'smeta.xlsx', null, 4],
    'xls' => ['xls', 'smeta.xls', null, 4],
    'ods' => ['ods', 'smeta.ods', null, 4],
    'pdf without meta' => ['pdf', 'smeta.pdf', null, 5],
    'pdf empty meta' => ['pdf', 'smeta.pdf', '', 5],
    'pdf invalid json' => ['pdf', 'smeta.pdf', '{broken', 5],
    'pdf non-array json scalar' => ['pdf', 'smeta.pdf', '123', 5],
    'pdf missing ratio' => ['pdf', 'smeta.pdf', '{"tool":"pdftotext"}', 5],
    'pdf string ratio ignored' => ['pdf', 'smeta.pdf', '{"ocr_page_ratio":"0.9"}', 5],
    'pdf bool ratio ignored' => ['pdf', 'smeta.pdf', '{"ocr_page_ratio":true}', 5],
    'pdf ratio zero int' => ['pdf', 'smeta.pdf', '{"ocr_page_ratio":0}', 5],
    'pdf ratio exact 0.5 boundary is digital' => ['pdf', 'smeta.pdf', '{"ocr_page_ratio":0.5}', 5],
    'pdf ratio 0.501 is scanned' => ['pdf', 'smeta.pdf', '{"ocr_page_ratio":0.501}', 6],
    'pdf ratio int 1 is scanned' => ['pdf', 'smeta.pdf', '{"ocr_page_ratio":1}', 6],
    'docx' => ['docx', 'smeta.docx', null, 7],
    'doc' => ['doc', 'smeta.doc', null, 7],
    'rtf' => ['rtf', 'smeta.rtf', null, 7],
    'unknown extension' => ['txt', 'readme.txt', null, 99],
    'empty extension falls back to title' => ['', '  Report.XLSX  ', null, 4],
    'null extension falls back to title' => [null, 'archive.GGE', null, 1],
    'null extension with no dot in title' => [null, 'noext', null, 99],
    'leading dot and spaces and uppercase in extension' => ['  .PDF  ', 'ignored.xlsx', '{"ocr_page_ratio":0.6}', 6],
    'leading dot digital pdf' => ['.pdf', 'a.pdf', '{"ocr_page_ratio":0.2}', 5],
]);

// ============================================================================
// versionBoundReason()
// ============================================================================

test('versionBoundReason формирует каноническую строку привязки версий', function (): void {
    expect(ProcurementSiblingDeduplicator::versionBoundReason(14, 9))->toBe('higher_fidelity_format_sibling:v14:by_v9')
        ->and(ProcurementSiblingDeduplicator::versionBoundReason(0, 1))->toBe('higher_fidelity_format_sibling:v0:by_v1');
});

// ============================================================================
// normalizeStem()
// ============================================================================

test('normalizeStem нормализует пути, снимает расширения и повторяющиеся служебные суффиксы, сохраняя значимые номера', function (string $title, ?string $extension, string $expected): void {
    expect(ProcurementSiblingDeduplicator::normalizeStem($title, $extension))->toBe($expected);
})->with([
    'windows path with spaces' => ['  C:\\docs\\sub\\ЛСР 02-01-01.pdf  ', 'pdf', 'лср 02 01 01'],
    'unix path with regex fallback extension' => ['/var/data/Смета_Объекта.xlsx', null, 'смета объекта'],
    'explicit long extension stripped beyond 8 chars' => ['Смета.customformat', 'customformat', 'смета'],
    'explicit extension mismatch triggers regex fallback' => ['Смета.pdf', 'xlsx', 'смета'],
    'no dot before extension not stripped' => ['myfilepdf', 'pdf', 'myfilepdf'],
    'trailing dot with empty extension preserved' => ['file.', '', 'file.'],
    'regex fallback does not strip >8 char suffix when extension differs' => ['Смета.customformat', 'xlsx', 'смета.customformat'],
    'regex fallback strips 8 char suffix when extension differs' => ['Смета.12345678', 'xlsx', 'смета'],
    'parenthesized copy number (1)' => ['ЛСР 02-01-01 (1).pdf', 'pdf', 'лср 02 01 01'],
    'bracketed russian copy [копия 2]' => ['ЛСР 02-01-01 [копия 2].xlsx', 'xlsx', 'лср 02 01 01'],
    'bracketed english copy [copy 12]' => ['Estimate [copy 12].pdf', 'pdf', 'estimate'],
    'parenthesized copy without number' => ['Bridge works (копия).pdf', 'pdf', 'bridge works'],
    '3-digit parenthesized id preserved' => ['Bridge works (123).pdf', 'pdf', 'bridge works (123)'],
    'redakciya with dot' => ['ЛСР 02-01-01 ред.2.pdf', 'pdf', 'лср 02 01 01'],
    'rev with space' => ['ЛСР 02-01-01 rev 3.pdf', 'pdf', 'лср 02 01 01'],
    'versiya 4' => ['ЛСР 02-01-01 версия 4.pdf', 'pdf', 'лср 02 01 01'],
    'ver dot 1' => ['ЛСР 02-01-01 вер.1.pdf', 'pdf', 'лср 02 01 01'],
    'izm dot 1' => ['ЛСР 02-01-01 изм.1.pdf', 'pdf', 'лср 02 01 01'],
    'v2 with separator' => ['ЛСР 02-01-01_v2.pdf', 'pdf', 'лср 02 01 01'],
    'v2 attached to word is preserved' => ['nav2.pdf', 'pdf', 'nav2'],
    'iso date YYYY-MM-DD' => ['ЛСР 02-01-01 2026-03-15.pdf', 'pdf', 'лср 02 01 01'],
    'ru date DD.MM.YYYY' => ['ЛСР 02-01-01_15.03.2026.pdf', 'pdf', 'лср 02 01 01'],
    'invalid month date preserved' => ['ЛСР 2026-13-01.pdf', 'pdf', 'лср 2026 13 01'],
    'year 1899 preserved' => ['ЛСР 1899-03-15.pdf', 'pdf', 'лср 1899 03 15'],
    'trailing copy 1' => ['ЛСР 02-01-01 copy 1.pdf', 'pdf', 'лср 02 01 01'],
    'stacked suffixes stripped iteratively' => ['ЛСР_02-01-01_ред.2_v3_2026-03-15_копия 1 (2) [copy 3].gsfx', 'gsfx', 'лср 02 01 01'],
    'collapses mixed whitespace underscores and hyphens' => ['  ЛСР___02--01   01  .pdf', 'pdf', 'лср 02 01 01'],
    'only extension becomes empty stem' => ['.pdf', 'pdf', ''],
]);

// ============================================================================
// normalizeEstimateNumber()
// ============================================================================

test('normalizeEstimateNumber нормализует номера смет и граничные значения', function (?string $input, string $expected): void {
    expect(ProcurementSiblingDeduplicator::normalizeEstimateNumber($input))->toBe($expected);
})->with([
    'null' => [null, ''],
    'empty string' => ['', ''],
    'whitespace only' => ["  \t\n ", ''],
    'numero sign' => ['№ 02-01-01', '02-01-01'],
    'No. prefix' => ['No. 15/А', '15/а'],
    'no without dot' => ['no 7', '7'],
    'hash prefix' => ['# 42', '42'],
    'em dash en dash minus' => ['  № ЛСР—01–02−03  ', 'лср-01-02-03'],
    'spaces removed and cyrillic lowercased' => ['  СМЕТА 01 А  ', 'смета01а'],
    'numero only in middle stays' => ['Смета №1', 'смета№1'],
]);

// ============================================================================
// structuralEstimateFingerprint()
// ============================================================================

test('structuralEstimateFingerprint возвращает null при невалидных входных данных', function (?string $total, array $codes, int $itemCount): void {
    expect(ProcurementSiblingDeduplicator::structuralEstimateFingerprint($total, $codes, $itemCount))->toBeNull();
})->with([
    'null total' => [null, ['ФЕР01'], 5],
    'empty total' => ['', ['ФЕР01'], 5],
    'whitespace total' => ['   ', ['ФЕР01'], 5],
    'zero itemCount' => ['100.00', ['ФЕР01'], 0],
    'negative itemCount' => ['100.00', ['ФЕР01'], -3],
    'non-numeric total' => ['abc', ['ФЕР01'], 5],
    'dash only total' => ['---', ['ФЕР01'], 5],
    'empty codes array' => ['100.00', [], 5],
    'only blank and separator codes' => ['100.00', ['', '   ', '._-'], 5],
]);

test('structuralEstimateFingerprint детерминированно хеширует округлённую сумму, первые 3 кода и число позиций', function (): void {
    $expected = hash('sha256', '1234568|фер010100101,гэсн0802001,тц123|42');

    $fpComma = ProcurementSiblingDeduplicator::structuralEstimateFingerprint(' 1 234 567,89 ', ['ФЕР 01-01.001_01', 'ГЭСН 08-02-001', 'ТЦ_123', 'EXTRA-4'], 42);
    $fpDot = ProcurementSiblingDeduplicator::structuralEstimateFingerprint('1234568.49', ['', 'фер010100101', 'гэсн0802001', 'тц123', 'OTHER-4'], 42);

    expect($fpComma)->toBe($expected)
        ->and($fpDot)->toBe($expected);

    $fpOneItem = ProcurementSiblingDeduplicator::structuralEstimateFingerprint('-100.40', ['ABC-1'], 1);
    expect($fpOneItem)->toBe(hash('sha256', '-100|abc1|1'));

    $fpDifferentRound = ProcurementSiblingDeduplicator::structuralEstimateFingerprint('1234567.49', ['фер010100101', 'гэсн0802001', 'тц123'], 42);
    expect($fpDifferentRound)->not->toBe($expected);
});

// ============================================================================
// isCanonicalRepresentationEligible()
// ============================================================================

test('isCanonicalRepresentationEligible проверяет вид представления, полноту coverage и метаданные', function (string $reprKind, string $coverageJson, ?string $metaJson, bool $expected): void {
    $result = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): bool => $d->isCanonicalRepresentationEligible($reprKind, $coverageJson, $metaJson),
    );

    expect($result)->toBe($expected);
})->with([
    'structured_xml with null meta' => [RepresentationKind::StructuredXml->value, makeCompleteCoverageJson(), null, true],
    'text_grid with empty meta' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '', true],
    'text kind rejected' => [RepresentationKind::Text->value, makeCompleteCoverageJson('page'), null, false],
    'incomplete coverage rejected' => [RepresentationKind::StructuredXml->value, makeIncompleteCoverageJson(), null, false],
    'malformed meta json rejected' => [RepresentationKind::StructuredXml->value, makeCompleteCoverageJson(), '{broken', false],
    'scalar meta json rejected' => [RepresentationKind::StructuredXml->value, makeCompleteCoverageJson(), '123', false],
    'libreoffice+pdftotext tool rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"tool":"libreoffice+pdftotext"}', false],
    'safe tool accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"tool":"calamine"}', true],
    'fallback_from non-null rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"fallback_from":"pdf"}', false],
    'fallback_from null accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"fallback_from":null}', true],
    'non-empty warnings array rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"warnings":["truncated"]}', false],
    'empty warnings array accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"warnings":[]}', true],
    'has_warnings true rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"has_warnings":true}', false],
    'has_warnings false accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"has_warnings":false}', true],
    'lost_content true rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"lost_content":true}', false],
    'has_lost_content true rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"has_lost_content":true}', false],
    'incomplete true rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"incomplete":true}', false],
    'truncated true rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"truncated":true}', false],
    'warnings_count > 0 rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"warnings_count":1}', false],
    'warnings_count === 0 accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"warnings_count":0}', true],
    'unmapped unparsable > 0 rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"unmapped":{"UnparsableRows":1}}', false],
    'unmapped lost non-int rejected' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"unmapped":{"lost":"0"}}', false],
    'unmapped skipped === 0 accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"unmapped":{"skipped_cells":0,"truncated":0,"incomplete":0}}', true],
    'unmapped safe key > 0 accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"unmapped":{"custom_notes":5}}', true],
    'unmapped numeric key > 0 accepted' => [RepresentationKind::TextGrid->value, makeCompleteCoverageJson(), '{"unmapped":[3]}', true],
]);

// ============================================================================
// isAmbiguousStem()
// ============================================================================

test('isAmbiguousStem отличает общие имена от однозначных сметных наименований', function (string $stem, bool $expected): void {
    $result = callDeduplicatorStatic(
        static fn (): bool => ProcurementSiblingDeduplicator::isAmbiguousStem($stem),
    );

    expect($result)->toBe($expected);
})->with([
    'empty stem' => ['', true],
    'only generic tokens' => ['смета локальная расчет приложение', true],
    'single ordinal' => ['приложение 1', true],
    'two short numeric segments' => ['лср 02 01', false],
    'two standalone short numbers' => ['01 02', false],
    'three digit token' => ['смета 123', false],
    'token with 3+ digits inside' => ['к123', false],
    'utf8 4-char word with generic is still ambiguous' => ['смета мост', true],
    'utf8 5-char word is unambiguous' => ['кровл', false],
    'two short non-generic tokens are unambiguous' => ['мост цех', false],
    'one short non-generic token is ambiguous' => ['мост', true],
    'one short non-generic plus one short numeric is still ambiguous' => ['мост 02', true],
]);

// ============================================================================
// extractEstimateIdentifiers()
// ============================================================================

test('extractEstimateIdentifiers извлекает и дедуплицирует идентификаторы из JSON и текста', function (): void {
    $empty = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): array => $d->extractEstimateIdentifiers(''),
    );
    expect($empty)->toBe([]);

    $singleJson = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): array => $d->extractEstimateIdentifiers('{"loc_num": "02-01"}'),
    );
    expect($singleJson)->toBe(['02-01']);

    $longNumber = str_repeat('1', 49);
    $text = implode("\n", [
        '{"loc_num": "№ 02-01/1"}',
        '{"doc_num": "ABC"}',
        '{"estimate_number": "1"}',
        '{"document_number": "'.$longNumber.'"}',
        '{"document_number": "КС—15"}',
        'ЛСР № 02-01/1 и смета No. 15/А, акт # 77, КС-2 № 12-а, кс3 99-б',
        '№ 5 слишком короткий, а № 50 валидный',
    ]);

    $ids = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): array => $d->extractEstimateIdentifiers($text),
    );

    expect($ids)->toBe([
        '02-01/1',
        'кс-15',
        '15/а',
        77,
        '12-а',
        '99-б',
        50,
    ]);
});

// ============================================================================
// extractDistinctiveContentTokens()
// ============================================================================

test('extractDistinctiveContentTokens фильтрует короткие, служебные токены и ограничивает до 60', function (): void {
    $empty = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): array => $d->extractDistinctiveContentTokens(''),
    );
    expect($empty)->toBe([]);

    $shortAndGeneric = 'дом смета локальная page sheet header data окно тепло-трасса КРОВЛЯ';
    $tokens = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): array => $d->extractDistinctiveContentTokens($shortAndGeneric),
    );

    expect(array_keys($tokens))->toBe(['окно', 'тепло-трасса', 'кровля']);

    $manyWords = implode(' ', array_map(static fn (int $i): string => 'позиция'.$i, range(1, 70)));
    $limited = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): array => $d->extractDistinctiveContentTokens($manyWords),
    );

    expect($limited)->toHaveCount(60)
        ->and($limited)->toHaveKey('позиция1')
        ->and($limited)->toHaveKey('позиция60')
        ->and($limited)->not->toHaveKey('позиция61');
});

// ============================================================================
// corroboratesSiblingIdentity()
// ============================================================================

test('corroboratesSiblingIdentity сопоставляет номера смет, однозначные имена и общие отличительные токены', function (string $stem, string $canonHead, string $siblingHead, bool $expected): void {
    $result = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): bool => $d->corroboratesSiblingIdentity($stem, $canonHead, $siblingHead),
    );

    expect($result)->toBe($expected);
})->with([
    'matching estimate identifiers' => ['смета', 'ЛСР № 02-01-01 монтаж', 'Смета № 02-01-01', true],
    'conflicting identifiers override unambiguous stem and tokens' => ['кровля бетонная', 'ЛСР № 02-01 бетон монолит', 'ЛСР № 02-02 бетон монолит', false],
    'unambiguous stem without identifiers' => ['лср 02 01', 'текст без номера', 'другой текст', true],
    'unambiguous stem when only one side has identifier' => ['вентиляция', 'ЛСР № 10', 'просто вентиляция', true],
    'ambiguous stem with >=2 shared distinctive tokens' => ['смета', 'монтаж фундамента арматура бетон', 'бетон монтаж плиты', true],
    'ambiguous stem with only 1 shared distinctive token' => ['смета', 'монтаж фундамента', 'монтаж кровли', false],
    'ambiguous stem with 0 shared distinctive tokens' => ['смета', 'фундамент', 'кровля', false],
]);

// ============================================================================
// normalizeDecimal() & normalizeCurrency()
// ============================================================================

test('normalizeDecimal нормализует десятичные строки с масштабом 4 и отклоняет невалидные', function (?string $raw, ?string $expected): void {
    $result = callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): ?string => $d->normalizeDecimal($raw),
    );

    expect($result)->toBe($expected);
})->with([
    'null' => [null, null],
    'empty' => ['', null],
    'spaces only' => ['   ', null],
    'non-numeric' => ['abc', null],
    'comma decimal rejected' => ['12,34', null],
    'scientific notation rejected' => ['1e5', null],
    'plus sign rejected' => ['+10.5', null],
    'trailing dot rejected' => ['10.', null],
    'integer padded to 4 decimals' => ['  123  ', '123.0000'],
    'negative decimal' => ['-45.67', '-45.6700'],
    'truncated at 4 decimals' => ['0.12349', '0.1234'],
]);

test('normalizeCurrency приводит валюту к верхнему регистру или UNKNOWN', function (?string $currency, string $expected): void {
    $result = callDeduplicatorStatic(
        static fn (): string => ProcurementSiblingDeduplicator::normalizeCurrency($currency),
    );

    expect($result)->toBe($expected);
})->with([
    'null' => [null, 'UNKNOWN'],
    'empty' => ['', 'UNKNOWN'],
    'spaces' => ['   ', 'UNKNOWN'],
    'lowercase with spaces' => [' rub ', 'RUB'],
    'mixed case' => ['Usd', 'USD'],
]);

// ============================================================================
// readRepresentationHead()
// ============================================================================

test('readRepresentationHead корректно читает префикс из Storage::fake и обрабатывает краевые случаи', function (): void {
    Storage::fake('dedup-fake');
    $disk = Storage::disk('dedup-fake');

    $disk->put('blank.txt', "   \n\t  ");
    $disk->put('one.txt', 'A');
    $disk->put('short.txt', 'hello world');
    $disk->put('exact-limit.txt', str_repeat('A', 16384));
    $disk->put('oversized.txt', str_repeat('B', 16384).'TAIL');

    $read = fn (string $diskName, string $path, int $size): ?string => callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): ?string => $d->readRepresentationHead($diskName, $path, $size),
    );

    expect($read('dedup-fake', 'short.txt', 0))->toBeNull()
        ->and($read('dedup-fake', 'short.txt', -1))->toBeNull()
        ->and($read('dedup-fake', 'one.txt', 1))->toBe('A')
        ->and($read('dedup-fake', 'missing.txt', 10))->toBeNull()
        ->and($read('dedup-fake', 'blank.txt', 7))->toBeNull()
        ->and($read('dedup-fake', 'short.txt', 20))->toBeNull()
        ->and($read('dedup-fake', 'short.txt', 11))->toBe('hello world')
        ->and($read('dedup-fake', 'exact-limit.txt', 16384))->toBe(str_repeat('A', 16384))
        ->and($read('dedup-fake', 'oversized.txt', 16388))->toBe(str_repeat('B', 16384))
        ->and($read('nonexistent-disk', 'short.txt', 11))->toBeNull();
});

// ============================================================================
// matchingSiblings()
// ============================================================================

test('matchingSiblings группирует по родителю, выбирает лучший канон и отсеивает неподходящих кандидатов', function (): void {
    Storage::fake('dedup-fake');
    $disk = Storage::disk('dedup-fake');

    $canonContent = "ЛСР № 02-01-01\nМонтаж фундамента бетон арматура";
    $canon2Content = "ЛСР № 02-01-01\nВторой канон с большим id";
    $pdfContent = "ЛСР № 02-01-01\nМонтаж фундамента бетон";
    $pdfDifferentIdContent = "ЛСР № 99-99-99\nМонтаж фундамента бетон";
    $pdfDigitalCanonContent = "Смета на благоустройство\nМонтаж бордюра асфальт";
    $pdfScannedSiblingContent = "Смета на благоустройство\nМонтаж бордюра асфальт";

    $disk->put('canon1.txt', $canonContent);
    $disk->put('canon2.txt', $canon2Content);
    $disk->put('pdf-match.txt', $pdfContent);
    $disk->put('pdf-mismatch.txt', $pdfDifferentIdContent);
    $disk->put('pdf-digital-canon.txt', $pdfDigitalCanonContent);
    $disk->put('pdf-scanned-sibling.txt', $pdfScannedSiblingContent);

    $runMatching = fn (array $rows): array => callDeduplicatorPrivate(
        fn (ProcurementSiblingDeduplicator $d): array => $d->matchingSiblings($rows),
    );

    // < 2 строк
    expect($runMatching([]))->toBe([])
        ->and($runMatching([makeSiblingLedgerRow()]))->toBe([]);

    // Ровно 2 строки в одном родителе с однозначным 5-символьным stem 'кровл' и без общих токенов
    $disk->put('krovlya-canon.txt', 'материал рулонный битумный');
    $disk->put('krovlya-pdf.txt', 'ведомость работ демонтаж');
    expect($runMatching([
        makeSiblingLedgerRow([
            'id' => 101,
            'current_version_id' => 1001,
            'parent_document_id' => 100,
            'title' => 'Кровл.gsfx',
            'extension' => 'gsfx',
            'repr_kind' => RepresentationKind::StructuredXml->value,
            'repr_path' => 'krovlya-canon.txt',
            'repr_size' => strlen('материал рулонный битумный'),
        ]),
        makeSiblingLedgerRow([
            'id' => 102,
            'current_version_id' => 1002,
            'parent_document_id' => 100,
            'title' => 'Кровл (1).pdf',
            'extension' => 'pdf',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'krovlya-pdf.txt',
            'repr_size' => strlen('ведомость работ демонтаж'),
        ]),
    ]))->toBe([
        [101, ProcurementSiblingDeduplicator::versionBoundReason(1002, 1001), 102, 1002],
    ]);

    // Разные parent_document_id (10 vs 20 vs null) с одинаковым stem не группируются,
    // а пустые stem / неполный coverage / singleton / группа без канона перед валидной парой не мешают ей (break vs continue).
    // Также группа parent=100 со stem='смета' и лишь 1 общим токеном не матчится (ловит срез groupKey после ':').
    $disk->put('one-shared-a.txt', 'монтаж фундамента');
    $disk->put('one-shared-b.txt', 'монтаж перекрытия');
    expect($runMatching([
        makeSiblingLedgerRow(['id' => 201, 'title' => '.gsfx', 'extension' => 'gsfx']),
        makeSiblingLedgerRow(['id' => 202, 'coverage_manifest' => makeIncompleteCoverageJson()]),
        makeSiblingLedgerRow(['id' => 203, 'parent_document_id' => 10, 'title' => 'Смета объекта.gsfx', 'extension' => 'gsfx', 'repr_path' => 'canon1.txt', 'repr_size' => strlen($canonContent)]),
        makeSiblingLedgerRow(['id' => 204, 'parent_document_id' => 20, 'title' => 'Смета объекта.pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
        makeSiblingLedgerRow(['id' => 205, 'parent_document_id' => null, 'title' => 'Смета объекта.pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
        makeSiblingLedgerRow(['id' => 206, 'parent_document_id' => 30, 'title' => 'Акт 1.pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
        makeSiblingLedgerRow(['id' => 207, 'parent_document_id' => 30, 'title' => 'Акт 1 (1).pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
        makeSiblingLedgerRow(['id' => 208, 'parent_document_id' => 100, 'title' => 'Смета.gsfx', 'extension' => 'gsfx', 'repr_path' => 'one-shared-a.txt', 'repr_size' => strlen('монтаж фундамента')]),
        makeSiblingLedgerRow(['id' => 209, 'parent_document_id' => 100, 'title' => 'Смета (1).pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'one-shared-b.txt', 'repr_size' => strlen('монтаж перекрытия')]),
        // Валидная пара с не-eligible gge (id=210, priority=1) первым, eligible xlsx (id=211, priority=4) вторым и eligible gge (id=212, priority=1) третьим -> побеждает id=212
        makeSiblingLedgerRow(['id' => 210, 'current_version_id' => 2100, 'parent_document_id' => 40, 'title' => 'Вентиляция.gge', 'extension' => 'gge', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'canon1.txt', 'repr_size' => strlen($canonContent)]),
        makeSiblingLedgerRow(['id' => 211, 'current_version_id' => 2110, 'parent_document_id' => 40, 'title' => 'Вентиляция.xlsx', 'extension' => 'xlsx', 'repr_kind' => RepresentationKind::TextGrid->value, 'repr_path' => 'canon1.txt', 'repr_size' => strlen($canonContent)]),
        makeSiblingLedgerRow(['id' => 212, 'current_version_id' => 2120, 'parent_document_id' => 40, 'title' => 'Вентиляция (1).gge', 'extension' => 'gge', 'repr_kind' => RepresentationKind::StructuredXml->value, 'repr_path' => 'canon1.txt', 'repr_size' => strlen($canonContent)]),
        makeSiblingLedgerRow(['id' => 213, 'current_version_id' => 2130, 'parent_document_id' => 40, 'title' => 'Вентиляция.pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
    ]))->toBe([
        [212, ProcurementSiblingDeduplicator::versionBoundReason(2130, 2120), 213, 2130],
    ]);

    // Отдельно: 1-й элемент группы не-eligible (ключ 0 отфильтрован), 2-й — единственный eligible -> проверка array_values
    expect($runMatching([
        makeSiblingLedgerRow(['id' => 301, 'current_version_id' => 3010, 'parent_document_id' => 50, 'title' => 'Отопление.gge', 'extension' => 'gge', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'canon1.txt', 'repr_size' => strlen($canonContent)]),
        makeSiblingLedgerRow(['id' => 302, 'current_version_id' => 3020, 'parent_document_id' => 50, 'title' => 'Отопление.xlsx', 'extension' => 'xlsx', 'repr_kind' => RepresentationKind::TextGrid->value, 'repr_path' => 'canon1.txt', 'repr_size' => strlen($canonContent)]),
        makeSiblingLedgerRow(['id' => 303, 'current_version_id' => 3030, 'parent_document_id' => 50, 'title' => 'Отопление.pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
    ]))->toBe([
        [302, ProcurementSiblingDeduplicator::versionBoundReason(3030, 3020), 303, 3030],
    ]);

    // Группа без канона, пустой stem, неполный coverage, разные parent_document_id
    $noMatchRows = [
        // Пустой stem
        makeSiblingLedgerRow(['id' => 1, 'title' => '.gsfx', 'extension' => 'gsfx']),
        // Неполный coverage
        makeSiblingLedgerRow(['id' => 2, 'coverage_manifest' => makeIncompleteCoverageJson()]),
        // Группа parent=10 с единственным валидным элементом (не хватает пары)
        makeSiblingLedgerRow(['id' => 3, 'parent_document_id' => 10, 'title' => 'ЛСР 02-01-01.gsfx', 'extension' => 'gsfx', 'repr_path' => 'canon1.txt', 'repr_size' => strlen($canonContent)]),
        // Группа parent=null без канонического кандидата (оба text)
        makeSiblingLedgerRow(['id' => 4, 'parent_document_id' => null, 'title' => 'Акт 1.pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
        makeSiblingLedgerRow(['id' => 5, 'parent_document_id' => null, 'title' => 'Акт 1 (1).pdf', 'extension' => 'pdf', 'repr_kind' => RepresentationKind::Text->value, 'repr_path' => 'pdf-match.txt', 'repr_size' => strlen($pdfContent)]),
    ];
    expect($runMatching($noMatchRows))->toBe([]);

    // Полноценная группа: два канона с одинаковым приоритетом (выбирается меньший id=10),
    // не-pdf docx (пропускается), pdf с active run (пропускается), pdf с mismatch id (пропускается),
    // pdf с отсутствующим файлом (пропускается), два валидных pdf-дубля (второй переиспользует кеш головы канона).
    // Плюс отдельная группа с digital PDF-каноном (priority 5) и scanned PDF-дублем (priority 6) + ещё одним digital PDF (priority 5 <= 5, пропускается).
    $rows = [
        makeSiblingLedgerRow([
            'id' => 12,
            'current_version_id' => 120,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01.xlsx',
            'extension' => 'xlsx',
            'repr_kind' => RepresentationKind::TextGrid->value,
            'repr_path' => 'canon2.txt',
            'repr_size' => strlen($canon2Content),
        ]),
        makeSiblingLedgerRow([
            'id' => 10,
            'current_version_id' => 100,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01 (1).xlsx',
            'extension' => 'xlsx',
            'repr_kind' => RepresentationKind::TextGrid->value,
            'repr_path' => 'canon1.txt',
            'repr_size' => strlen($canonContent),
        ]),
        makeSiblingLedgerRow([
            'id' => 13,
            'current_version_id' => 130,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01.docx',
            'extension' => 'docx',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'pdf-match.txt',
            'repr_size' => strlen($pdfContent),
        ]),
        makeSiblingLedgerRow([
            'id' => 14,
            'current_version_id' => 140,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01_ред2.pdf',
            'extension' => 'pdf',
            'current_analysis_run_id' => '01950000-0000-7000-8000-000000000001',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'pdf-match.txt',
            'repr_size' => strlen($pdfContent),
        ]),
        makeSiblingLedgerRow([
            'id' => 15,
            'current_version_id' => 150,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01_copy.pdf',
            'extension' => 'pdf',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'pdf-mismatch.txt',
            'repr_size' => strlen($pdfDifferentIdContent),
        ]),
        makeSiblingLedgerRow([
            'id' => 16,
            'current_version_id' => 160,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01_v2.pdf',
            'extension' => 'pdf',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'missing-head.txt',
            'repr_size' => 10,
        ]),
        makeSiblingLedgerRow([
            'id' => 17,
            'current_version_id' => 170,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01 (2).pdf',
            'extension' => 'pdf',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'pdf-match.txt',
            'repr_size' => strlen($pdfContent),
        ]),
        makeSiblingLedgerRow([
            'id' => 18,
            'current_version_id' => 180,
            'parent_document_id' => 77,
            'title' => 'ЛСР 02-01-01 (3).pdf',
            'extension' => 'pdf',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'pdf-match.txt',
            'repr_size' => strlen($pdfContent),
        ]),
        // Вторая группа (parent=null -> 'root'): digital PDF (priority 5) vs digital PDF (5) vs scanned PDF (6)
        makeSiblingLedgerRow([
            'id' => 20,
            'current_version_id' => 200,
            'parent_document_id' => null,
            'title' => 'Благоустройство двора.pdf',
            'extension' => 'pdf',
            'repr_kind' => RepresentationKind::TextGrid->value,
            'repr_path' => 'pdf-digital-canon.txt',
            'repr_size' => strlen($pdfDigitalCanonContent),
            'repr_meta' => '{"ocr_page_ratio":0.1}',
        ]),
        makeSiblingLedgerRow([
            'id' => 21,
            'current_version_id' => 210,
            'parent_document_id' => null,
            'title' => 'Благоустройство двора (1).pdf',
            'extension' => 'pdf',
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'pdf-digital-canon.txt',
            'repr_size' => strlen($pdfDigitalCanonContent),
            'repr_meta' => '{"ocr_page_ratio":0.5}',
        ]),
        makeSiblingLedgerRow([
            'id' => 22,
            'current_version_id' => 220,
            'parent_document_id' => null,
            'title' => 'Благоустройство двора_скан.pdf',
            'extension' => null,
            'repr_kind' => RepresentationKind::Text->value,
            'repr_path' => 'pdf-scanned-sibling.txt',
            'repr_size' => strlen($pdfScannedSiblingContent),
            'repr_meta' => '{"ocr_page_ratio":0.9}',
        ]),
    ];

    // Примечание: у строки id=22 title='Благоустройство двора_скан.pdf' другой stem ('благоустройство двора скан'),
    // добавим ещё один scanned PDF со stem 'благоустройство двора' чтобы сработал матч, а id=22 остался не в паре.
    $rows[] = makeSiblingLedgerRow([
        'id' => 23,
        'current_version_id' => 230,
        'parent_document_id' => null,
        'title' => 'Благоустройство двора [копия].pdf',
        'extension' => null,
        'repr_kind' => RepresentationKind::Text->value,
        'repr_path' => 'pdf-scanned-sibling.txt',
        'repr_size' => strlen($pdfScannedSiblingContent),
        'repr_meta' => '{"ocr_page_ratio":0.9}',
    ]);

    expect($runMatching($rows))->toBe([
        [10, ProcurementSiblingDeduplicator::versionBoundReason(170, 100), 17, 170],
        [10, ProcurementSiblingDeduplicator::versionBoundReason(180, 100), 18, 180],
        [20, ProcurementSiblingDeduplicator::versionBoundReason(230, 200), 23, 230],
    ]);
});

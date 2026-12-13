<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Exceptions\Procurement\Prepare\PreparationRecipeMismatch;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\Arps\Arps110Parser;
use App\Services\Procurement\Prepare\DocumentFormatInspector;
use App\Services\Procurement\Prepare\Gge\GgeXmlParser;
use App\Services\Procurement\Prepare\Gsfx\GsfxReader;
use App\Services\Procurement\Prepare\Gsfx\GsfxUnreadableException;
use App\Services\Procurement\Prepare\NativeEstimateFormatDetector;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\OcrConverter;
use App\Services\Procurement\Prepare\Tools\PaddleOcrFallback;
use App\Services\Procurement\Prepare\Tools\PageBatchOcr;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Ods as OdsWriter;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\Support\ProcessCore\FakePrepareTools;
use Tests\Support\ProcessCore\ToolContext;

uses(RefreshDatabase::class);

afterEach(fn () => FakePrepareTools::cleanup());

function tempRegressionFile(string $bytes, string $suffix = ''): string
{
    $base = tempnam(sys_get_temp_dir(), 'p36_reg_');
    if ($base === false) {
        throw new RuntimeException('Cannot allocate temp file.');
    }
    $path = $suffix !== '' ? $base.'.'.$suffix : $base;
    if ($suffix !== '') {
        @unlink($base);
    }
    if (file_put_contents($path, $bytes) === false) {
        throw new RuntimeException('Cannot write temp file.');
    }

    return $path;
}

/** @param array<int, string> $values */
function p36ArpsLine(string $type, array $values = []): string
{
    $maxIndex = max(29, $values === [] ? 0 : max(array_keys($values)));
    $fields = array_fill(0, $maxIndex + 1, '');
    $fields[0] = $type;
    foreach ($values as $idx => $val) {
        $fields[$idx] = $val;
    }

    return implode('#', $fields);
}

test('GsfxXmlParser предпочитает PZ перед MT, читает раскладку OZ/EM/ZM, Equipment, вложенные Chapter и UTF-16LE', function (): void {
    // Seed a stale libxml error beforehand to verify libxml_clear_errors() isolation.
    $prev = libxml_use_internal_errors(true);
    simplexml_load_string('<broken');
    libxml_use_internal_errors($prev);

    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-16LE"?>
<Document>
  <Chapters>
    <Chapter Caption="Раздел 1" SysID="1">
      <Position Caption="Монтаж" Number="1" Code="ФЕР01-01" Units="т" Quantity="2">
        <PriceBase Value="1000,00" PZ="900,00" OZ="200,00" EM="300,00" ZM="50,00" MT="400,00"/>
        <PriceCurr PZ="2500,50" OZ="500,00" EM="700,00" ZM="100,00" MT="1300,50"/>
        <Resources>
          <Equipment Caption="Насос" Code="Э-01" Units="шт" Quantity="2" IndexCode="7">
            <PriceCurr Value="15000,00"/>
          </Equipment>
        </Resources>
      </Position>
      <Chapter Caption="Подраздел 1.1" SysID="2">
        <Position Caption="Доп. работа" Number="2" Code="ФЕР01-02" Units="м2" Quantity="5">
          <PriceCurr MT="120,00"/>
        </Position>
      </Chapter>
    </Chapter>
  </Chapters>
</Document>
XML;
    $utf16 = "\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
    $doc = (new GsfxReader)->parse('', $utf16);

    expect($doc->chapters)->toHaveCount(1);
    $ch1 = $doc->chapters[0];
    expect($ch1->positions[0]->price_base)->toBe('1000,00')
        ->and($ch1->positions[0]->price_curr)->toBe('2500,50')
        ->and($ch1->positions[0]->price_curr_parts)->toBe([
            'pz' => '2500,50', 'oz' => '500,00', 'em' => '700,00', 'zm' => '100,00', 'mt' => '1300,50',
        ])
        ->and($ch1->positions[0]->resources)->toHaveCount(1)
        ->and($ch1->positions[0]->resources[0]->resource_type)->toBe('Equipment')
        ->and($ch1->chapters)->toHaveCount(1)
        ->and($ch1->chapters[0]->caption)->toBe('Подраздел 1.1')
        ->and($ch1->chapters[0]->positions[0]->price_curr)->toBe('120,00');
});

test('Arps110Parser исправляет off-by-one в 10 и 30, читает 0/1/3/10/20/25/30/50, пропускает 40/2 с warning, считает Q_sub и не схлопывает самостоятельные 20#', function (): void {
    $lines = [
        '0#Ведущий комментарий перед сигнатурой',
        '1#АРПС 1.10#ГРАНД-Смета#15.3#',
        p36ArpsLine('3', [1 => 'ДОГ-1', 4 => 'ЛСР-01', 5 => 'Капремонт', 14 => '15000.50', 15 => '2022', 16 => '0', 20 => 'ФСНБ-2022']),
        p36ArpsLine('10', [1 => '1', 2 => 'Раздел-1', 3 => 'Общестроительные работы']),
        p36ArpsLine('20', [
            1 => '1', 2 => 'ФЕР08-02-001-01', 3 => 'м3', 4 => 'Кладка стен',
            15 => '1000,00', 16 => '300,00', 17 => '200,00', 18 => '50,00', 19 => '500,00',
            23 => '10', 24 => '2', 26 => '12.5', 27 => '0',
        ]),
        // Subordinate 20# with field[26]=0 and field[27]=0.25 -> Q_sub = 0.25 * 12.5 = 3.125000
        p36ArpsLine('20', [
            1 => '1.1', 2 => 'М-SUB', 3 => 'т', 4 => 'Раствор подчинённый',
            15 => '400,00', 19 => '400,00', 26 => '0', 27 => '0.25',
        ]),
        p36ArpsLine('25', [1 => '0', 2 => 'К-ИНД', 4 => 'Индекс СМР']),
        // Record 30 with field[8] local price priority and field[6] normative fallback
        p36ArpsLine('30', [1 => '01.1.01', 2 => 'кг', 3 => 'Арматура', 4 => '2', 5 => '2', 6 => '50', 7 => '60', 8 => '75']),
        // Record 30 with zero prices -> incomplete_arps_resources
        p36ArpsLine('30', [1 => '01.1.02', 2 => 'шт', 3 => 'Болт без цены', 4 => '2', 5 => '1', 6 => '0', 7 => '0', 8 => '0']),
        // Standalone material 20# (field[27] = 0/empty) must NOT collapse into previous item!
        p36ArpsLine('20', [
            1 => '2', 2 => 'ФССЦ-01', 3 => 'шт', 4 => 'Кирпич самостоятельный',
            15 => '25,00', 17 => '0', 19 => '25,00', 23 => '0', 24 => '0', 26 => '100', 27 => '0',
        ]),
        // Non-standard vendor record types 40 and 2 must not crash, emit non_standard_record_type warning
        '40#Нештатная строка 40#123#',
        '2#Нештатная строка 2#abc#',
        // Standard record 50
        p36ArpsLine('50', [1 => 'НДС 22%', 2 => '3300.11']),
    ];

    $path = tempRegressionFile(mb_convert_encoding(implode("\r\n", $lines)."\r\n", 'CP866', 'UTF-8'), 'arps');
    try {
        $parsed = (new Arps110Parser)->parse($path);

        expect($parsed['passport']['software'])->toBe('ГРАНД-Смета')
            ->and($parsed['passport']['total_cost'])->toBe('15000.50')
            ->and($parsed['sections'])->toHaveCount(1)
            ->and($parsed['sections'][0]['level'])->toBe('1')
            ->and($parsed['sections'][0]['num'])->toBe('Раздел-1')
            ->and($parsed['sections'][0]['name'])->toBe('Общестроительные работы')
            ->and($parsed['items'])->toHaveCount(2)
            ->and($parsed['items'][0]['total_direct_cost'])->toBe('12500.00')
            ->and($parsed['items'][0]['total_fot'])->toBe('4375.00')
            ->and($parsed['items'][0]['resources'])->toHaveCount(3)
            ->and($parsed['items'][0]['resources'][0]['code'])->toBe('М-SUB')
            ->and($parsed['items'][0]['resources'][0]['quantity'])->toBe('3.125000')
            ->and($parsed['items'][0]['resources'][1]['code'])->toBe('01.1.01')
            ->and($parsed['items'][0]['resources'][1]['unit_price'])->toBe('75')
            ->and($parsed['items'][0]['resources'][1]['quantity_total'])->toBe('6.2500000000')
            ->and($parsed['items'][0]['resources'][1]['cost_total'])->toBe('468.75')
            ->and($parsed['items'][0]['resources'][2]['incomplete_arps_resources'])->toBeTrue()
            ->and($parsed['items'][1]['code'])->toBe('ФССЦ-01')
            ->and($parsed['items'][1]['total_direct_cost'])->toBe('2500.00')
            ->and($parsed['limited_costs'])->toHaveCount(1)
            ->and($parsed['limited_costs'][0]['name'])->toBe('НДС 22%');

        $warningCodes = array_column($parsed['warnings'], 'code');
        expect($warningCodes)->toContain('incomplete_arps_resources', 'non_standard_record_type');
        $nonStandardTypes = array_values(array_map(
            static fn (array $w): string => $w['record_type'],
            array_filter($parsed['warnings'], static fn (array $w): bool => $w['code'] === 'non_standard_record_type'),
        ));
        expect($nonStandardTypes)->toBe(['40', '2']);
    } finally {
        @unlink($path);
    }
});

test('GgeXmlParser исправляет кириллические гомоглифы тегов, поддерживает все 8 XSD 2026, Cost/*, Equipment/TResourceExt, сброс секции и Windows-1251 + xml-stylesheet', function (string $schema, string $expectedFamily): void {
    $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="{$schema}">
  <Section Num="1" Name="Тест"/>
</Construction>
XML;
    $path = tempRegressionFile($xml, 'gge');
    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBe($expectedFamily)
            ->and((new GgeXmlParser)->parse($path)['schema_family'])->toBe($expectedFamily);
    } finally {
        @unlink($path);
    }
})->with([
    'П3.2 РИМ 3.01' => ['LocalEstimateResourceIndexMethod-3_01.xsd', 'gge_rim'],
    'П4.2 БИМ 3.01' => ['LocalEstimateBaseIndexMethod-3_01.xsd', 'gge_bim'],
    'П11.1 ВОР 3.01' => ['QuantityTakeoff-3_01.xsd', 'gge_vor'],
    'П8.5 КА 4.02' => ['MarketAnalysis-4_02.xsd', 'gge_market_analysis'],
    'П6.2 ОС 3.01' => ['ObjectEstimate-3_01.xsd', 'gge_object_estimate'],
    'П5.2 ССРСС 3.01' => ['SummaryEstimate-3_01.xsd', 'gge_summary_estimate'],
    'П7.2 Сводка 3.01' => ['CostsSummary-3_01.xsd', 'gge_costs_summary'],
    'П13.1 ПЗ' => ['ExplanatoryNote-01-05.xsd', 'gge_explanatory_note'],
]);

test('GgeXmlParser нормализует <ТerritoryТype>, сбрасывает Section после </Section>, читает Cost/*, Equipment/TResourceExt и Windows-1251 xml-stylesheet', function (): void {
    $rawXml = <<<'XML'
<?xml version="1.0" encoding="windows-1251"?>
<?xml-stylesheet type="text/xsl" href="estimate.xsl"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:gge="urn:minstroy:gge" xsi:noNamespaceSchemaLocation="LocalEstimateResourceIndexMethod-3_01.xsd">
  <Object>
    <Estimate>
      <GUID>11111111-2222-3333-4444-555555555555</GUID>
      <ТerritoryТype>Территория с Т в тексте не портится</ТerritoryТype>
      <Sections>
        <Section>
          <Num>1</Num>
          <Name>Раздел 1</Name>
          <SectionPrice>
            <Direct>10000.00</Direct>
            <Total>12500.00</Total>
          </SectionPrice>
          <Items>
            <Item>
              <Cost>
                <Num>1</Num>
                <Prefix>ГЭСН</Prefix>
                <Code>01-01-001</Code>
                <Name>Монтаж агрегата</Name>
                <Unit>шт</Unit>
                <Quantity>2</Quantity>
                <QuantityFormula>1+1</QuantityFormula>
                <QuantityTotal>2</QuantityTotal>
                <Totals><PriceCur>10000.00</PriceCur><PriceBase>4000.00</PriceBase></Totals>
              </Cost>
              <Resources>
                <Equipment>
                  <Code>О-1</Code>
                  <Name>Насос</Name>
                  <Unit>шт</Unit>
                  <Quantity>2</Quantity>
                  <QuantityFormula>1*2</QuantityFormula>
                  <isReturn>true</isReturn>
                  <PriceCur>8000.00</PriceCur>
                  <TResourceExt>
                    <Transport>350.00</Transport>
                    <WarehouseCur>160.00</WarehouseCur>
                  </TResourceExt>
                </Equipment>
              </Resources>
            </Item>
          </Items>
        </Section>
        <Items>
          <Item>
            <Cost><Num>2</Num><Name>Позиция вне раздела</Name></Cost>
          </Item>
        </Items>
      </Sections>
    </Estimate>
  </Object>
</Construction>
XML;
    $win1251 = mb_convert_encoding($rawXml, 'Windows-1251', 'UTF-8');
    $path = tempRegressionFile($win1251, 'gge');

    try {
        expect((new NativeEstimateFormatDetector)->detect($path))->toBe('gge_rim');

        $parsed = (new GgeXmlParser)->parse($path);
        expect($parsed['schema_family'])->toBe('gge_rim')
            ->and($parsed['schema_version'])->toBe('3_01')
            ->and($parsed['guid'])->toBe('11111111-2222-3333-4444-555555555555')
            ->and($parsed['sections'][0]['section_price']['total'] ?? null)->toBe('12500.00')
            ->and($parsed['items'])->toHaveCount(2)
            ->and($parsed['items'][0]['section_num'])->toBe('1')
            ->and($parsed['items'][0]['prefix'])->toBe('ГЭСН')
            ->and($parsed['items'][0]['quantity_formula'])->toBe('1+1')
            ->and($parsed['items'][0]['price_cur'])->toBe('10000.00')
            ->and($parsed['items'][0]['resources'][0]['resource_type'])->toBe('equipment')
            ->and($parsed['items'][0]['resources'][0]['is_deductible'])->toBeTrue()
            ->and($parsed['items'][0]['resources'][0]['transport_cost'])->toBe('350.00')
            ->and($parsed['items'][0]['resources'][0]['zsr_cost'])->toBe('160.00')
            ->and($parsed['items'][0]['resources'][0]['quantity_formula'])->toBe('1*2')
            // Item after </Section> must NOT inherit closed section 1!
            ->and($parsed['items'][1]['section_num'])->toBeNull()
            ->and($parsed['items'][1]['section_name'])->toBeNull();
    } finally {
        @unlink($path);
    }
});

test('2-ступенчатый фильтр Excel сохраняет скрытые листы Smeta.ru и фильтрует служебные и пустые листы', function (): void {
    $spreadsheet = new Spreadsheet;
    $visible = $spreadsheet->getActiveSheet();
    $visible->setTitle('Локальная смета');
    $visible->setCellValue('A1', 'Позиция 1');

    $service = $spreadsheet->createSheet();
    $service->setTitle('RV_DATA');
    $service->setCellValue('A1', 'service');

    $empty = $spreadsheet->createSheet();
    $empty->setTitle('Пустой лист');

    $hiddenJunk = $spreadsheet->createSheet();
    $hiddenJunk->setTitle('Скрытый хлам');
    $hiddenJunk->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $hiddenJunk->setCellValue('A1', 'junk');

    $smetaSource = $spreadsheet->createSheet();
    $smetaSource->setTitle('Source');
    $smetaSource->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $smetaSource->setCellValue('A1', 'SRC-1');

    $smetaRes = $spreadsheet->createSheet();
    $smetaRes->setTitle('SmtRes');
    $smetaRes->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);
    $smetaRes->setCellValue('A1', 'RES-1');

    $path = tempRegressionFile('', 'xlsx');
    (new XlsxWriter($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    try {
        $rendered = app(TextGridRenderer::class)->render($path, 'xlsx');
        expect($rendered)->not->toBeFalse()
            ->and($rendered['sheets'])->toBe(1)
            ->and($rendered['text'])->toContain('## SHEET: Локальная смета')
            ->and($rendered['text'])->not->toContain('RV_DATA', 'Пустой лист', 'Скрытый хлам')
            ->and($rendered['hidden_structured_sheets'])->toBe(['Source', 'SmtRes'])
            ->and($rendered['workbook_manifest']['has_smeta_ru_source_sheets'])->toBeTrue();

        // Now test broken Smeta.ru export: only service/empty visible sheets + hidden Source/SmtRes
        $smetaOnly = new Spreadsheet;
        $titleOnly = $smetaOnly->getActiveSheet();
        $titleOnly->setTitle('Титул');
        $titleOnly->setCellValue('A1', 'Титул');

        $src = $smetaOnly->createSheet();
        $src->setTitle('Source');
        $src->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $src->setCellValue('A1', 'Позиция из Source');

        $res = $smetaOnly->createSheet();
        $res->setTitle('SmtRes');
        $res->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);
        $res->setCellValue('A1', 'Ресурс из SmtRes');

        $junk = $smetaOnly->createSheet();
        $junk->setTitle('HiddenJunk');
        $junk->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $junk->setCellValue('A1', 'мусор');

        $smetaPath = tempRegressionFile('', 'xlsx');
        (new XlsxWriter($smetaOnly))->save($smetaPath);
        $smetaOnly->disconnectWorksheets();

        try {
            $fallback = app(TextGridRenderer::class)->render($smetaPath, 'xlsx');
            expect($fallback)->not->toBeFalse()
                ->and($fallback['sheets'])->toBe(2)
                ->and($fallback['text'])->toContain('## SHEET: Source', 'Позиция из Source', '## SHEET: SmtRes', 'Ресурс из SmtRes')
                ->and($fallback['text'])->not->toContain('HiddenJunk', 'Титул')
                ->and($fallback['workbook_manifest']['preserved_smeta_ru_fallback'])->toBeTrue();
        } finally {
            @unlink($smetaPath);
        }
    } finally {
        @unlink($path);
    }
});

test('TextGridRenderer читает кэшированное значение формулы при сбое вычисления и поддерживает .ods', function (): void {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Смета ODS');
    $sheet->setCellValue('A1', 'Итого');
    $sheet->setCellValue('B1', 42);
    $odsPath = tempRegressionFile('', 'ods');
    (new OdsWriter($spreadsheet))->save($odsPath);
    $spreadsheet->disconnectWorksheets();

    // XLSX with broken external formula + cached <v> value
    $xlsxSheet = new Spreadsheet;
    $xlsxSheet->getActiveSheet()->setCellValue('A1', 'cached');
    $xlsxPath = tempRegressionFile('', 'xlsx');
    (new XlsxWriter($xlsxSheet))->save($xlsxPath);
    $xlsxSheet->disconnectWorksheets();
    $zip = new ZipArchive;
    $zip->open($xlsxPath);
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1"><f>[999]Sheet1!A1</f><v>777.25</v></c></row></sheetData></worksheet>');
    $zip->close();

    try {
        $odsRendered = app(TextGridRenderer::class)->render($odsPath, 'ods');
        expect($odsRendered)->not->toBeFalse()
            ->and($odsRendered['text'])->toContain('## SHEET: Смета ODS', "1\tИтого\t42");

        $xlsxRendered = app(TextGridRenderer::class)->render($xlsxPath, 'xlsx');
        expect($xlsxRendered)->not->toBeFalse()
            ->and($xlsxRendered['text'])->toContain("1\t777.25");
    } finally {
        @unlink($odsPath);
        @unlink($xlsxPath);
    }
});

test('XlsxResourceGuard блокирует ZIP-бомбу в assertSafeXmlEntries (.docx/.odt) и считает table:number-rows/columns-repeated в .ods', function (): void {
    config(['ai.prepare.xlsx_max_compression_ratio' => 20, 'ai.prepare.xlsx_max_cells' => 50]);

    $bombDocx = PipelineTemporaryFile::create(prefix: 'bomb_', extension: 'docx');
    $zip = new ZipArchive;
    $zip->open($bombDocx, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', '<document>'.str_repeat('A', 50_000).'</document>');
    $zip->close();

    $odsBomb = PipelineTemporaryFile::create(prefix: 'ods_bomb_', extension: 'ods');
    $odsZip = new ZipArchive;
    $odsZip->open($odsBomb, ZipArchive::OVERWRITE);
    $odsZip->addFromString('content.xml', '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"><office:body><office:spreadsheet><table:table><table:table-row table:number-rows-repeated="10"><table:table-cell table:number-columns-repeated="6"/></table:table-row></table:table></office:spreadsheet></office:body></office:document-content>');
    $odsZip->close();

    try {
        $guard = app(XlsxResourceGuard::class);
        expect(fn () => $guard->assertSafeXmlEntries($bombDocx))->toThrow(RuntimeException::class, 'Коэффициент сжатия')
            ->and($guard->accepts($odsBomb, 'ods'))->toBeFalse();
    } finally {
        @unlink($bombDocx);
        @unlink($odsBomb);
    }
});

test('OcrConverter делит символы UTF-8 на фактическое число страниц до TEXT_LAYER_SAMPLE_PAGES', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->configure(key: 'pdftotext_bin', code: 'print("Кириллица")'); // 9 UTF-8 chars, 18 bytes
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');

    $pdf = tempRegressionFile('%PDF-1.4', 'pdf');
    try {
        $charsPerPage = app(OcrConverter::class)->textCharsPerPage($pdf);
        expect($charsPerPage)->toBe(9.0);
    } finally {
        @unlink($pdf);
    }
});

test('PageBatchOcr пропускает ocrmypdf для текстового PDF, сравнивает major-версии, откатывается при \\f и пробрасывает ToolUnavailable из TextGridRenderer', function (): void {
    $dir = storage_path('app/testing/pagebatch-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0700, true);

    try {
        $tools = FakePrepareTools::instance();
        $tools->configure(key: 'pdfinfo_bin', code: 'print("pdfinfo version 25.09.1\nPages: 2")');
        $tools->configure(key: 'qpdf_bin', code: 'print("qpdf version 12.2.99") if "--version" in args else Path(args[-1]).write_bytes(b"%PDF-1.4")');
        $tools->configure(key: 'tesseract_bin', code: 'print("tesseract 5.5.9")');
        $tools->configure(key: 'ocrmypdf_bin', code: 'print("16.9.2+dfsg1") if "--version" in args else sys.exit("ocrmypdf must not run")');
        $tools->configure(key: 'pdftoppm_bin', code: 'Path(args[-1] + ".pgm").write_bytes(b"P5\n100 100\n255\n" + b"\xff" * 10000)');
        $tools->configure(key: 'pdftotext_bin', code: <<<'PY'
if '-v' in args:
    print("pdftotext version 25.09.1")
elif '-f' in args:
    page = args[args.index('-f') + 1]
    print("Страница номер " + page + (" текст" * 6))
else:
    print("Часть1\fЧасть2\fЧасть3")
PY);

        $ocr = app(PageBatchOcr::class);
        $ctx = ToolContext::make();
        $deadline = hrtime(true) / 1e9 + 30;
        $pdf = tempRegressionFile('%PDF-1.4', 'pdf');

        try {
            expect($ocr->pageCount($pdf, $dir, $ctx, $deadline))->toBe(2);
            $batch = $ocr->batch($pdf, $dir, new PrepareRange(0, 2), $ctx, $deadline);
            expect($batch->pages)->toHaveCount(2)
                ->and($batch->pages[0]->status)->toBe(PageTextStatus::NativeText)
                ->and($batch->pages[1]->status)->toBe(PageTextStatus::NativeText)
                ->and($tools->calls('ocrmypdf_bin'))->toHaveCount(1); // Only --version during pageCount, never OCR during batch
        } finally {
            @unlink($pdf);
        }

        // Major version upgrade must still trigger PreparationRecipeMismatch
        $tools->configure(key: 'qpdf_bin', code: 'print("qpdf version 13.0.0")');
        $pdf2 = tempRegressionFile('%PDF-1.4', 'pdf');
        try {
            expect(fn () => app(PageBatchOcr::class)->pageCount($pdf2, $dir, $ctx, $deadline))->toThrow(PreparationRecipeMismatch::class);
        } finally {
            @unlink($pdf2);
        }

        // TextGridRenderer must propagate ToolUnavailable
        $xlsxPath = tempRegressionFile('', 'xlsx');
        $s = new Spreadsheet;
        $s->getActiveSheet()->setCellValue('A1', 'x');
        (new XlsxWriter($s))->save($xlsxPath);
        $s->disconnectWorksheets();
        config(['ai.tools.php_bin' => '/nonexistent/p36-missing-php']);

        try {
            expect(fn () => app(TextGridRenderer::class)->render($xlsxPath, 'xlsx'))->toThrow(ToolUnavailable::class);
        } finally {
            @unlink($xlsxPath);
        }
    } finally {
        File::deleteDirectory($dir);
    }
});

test('DocumentFormatInspector распознаёт формат magic-first и бросает DependencyUnavailable(Storage) при отсутствии объекта', function (): void {
    $disk = Storage::fake((string) config('documents.disk'));
    $inspector = app(DocumentFormatInspector::class);

    // 1. Missing object on disk -> DependencyUnavailable(Storage)
    $missingDoc = Document::factory()->create();
    $missingVersion = DocumentVersion::factory()->create([
        'document_id' => $missingDoc->id,
        'filename' => 'missing.pdf',
        'extension' => 'pdf',
        'storage_path' => 'documents/does-not-exist.pdf',
    ]);
    expect(fn () => $inspector->inspect($missingVersion))->toThrow(DependencyUnavailable::class);

    // 2. Spoofed filename: real OLE2 .xls uploaded with .pdf extension -> detected as xls!
    $xlsBytes = "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat("\0", 64)."W\x00o\x00r\x00k\x00b\x00o\x00o\x00k\x00";
    $disk->put('documents/spoofed.pdf', $xlsBytes);
    $spoofedVersion = DocumentVersion::factory()->create([
        'document_id' => $missingDoc->id,
        'filename' => 'Смета.pdf',
        'extension' => 'pdf',
        'mime' => 'application/pdf',
        'storage_path' => 'documents/spoofed.pdf',
        'size_bytes' => strlen($xlsBytes),
    ]);
    $evidence = $inspector->inspect($spoofedVersion);
    expect($evidence->reason)->toBeNull()
        ->and($evidence->format?->value)->toBe('xls')
        ->and($evidence->extension)->toBe('xls');
});

test('GsfxXmlParser вычисляет BCMath OZ+EM+MT, трактует PZ="" как null и GsfxReader блокирует UTF-16LE DOCTYPE', function (): void {
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Document>
  <Chapters>
    <Chapter Caption="Раздел 1" SysID="1">
      <Position Caption="Смешанная позиция" Number="1" Code="ФЕР01-01" Units="м3" Quantity="1">
        <PriceCurr PZ="" OZ="25" EM="15" MT="60"/>
        <PriceBase OZ="25" EM="15"/>
      </Position>
      <Position Caption="Материал" Number="2" Code="ФССЦ-01" Units="т" Quantity="1">
        <PriceCurr PZ="   " MT="88.50"/>
      </Position>
    </Chapter>
  </Chapters>
</Document>
XML;
    $doc = (new GsfxReader)->parse('', $xml);
    $pos1 = $doc->chapters[0]->positions[0];
    $pos2 = $doc->chapters[0]->positions[1];

    expect($pos1->price_curr)->toBe('100.00')
        ->and($pos1->price_curr_parts)->toBe(['pz' => null, 'oz' => '25', 'em' => '15', 'zm' => null, 'mt' => '60'])
        ->and($pos1->price_base)->toBe('40.00')
        ->and($pos2->price_curr)->toBe('88.50');

    $xxeUtf16 = "\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16LE"?><!DOCTYPE Document [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><Document/>', 'UTF-16LE', 'UTF-8');
    expect(fn () => (new GsfxReader)->parse('', $xxeUtf16))->toThrow(GsfxUnreadableException::class);
});

test('GgeXmlParser разбирает вложенные Summary/Chapter/ObjectEstimate/Estimate/Cost, self-closing Section, MarketAnalysis ItemFSBC, П13.1, Cost/Resources/Material, Transport, IsReturnMat, VOR и CDATA', function (): void {
    // 1. Nested ObjectEstimate/SummaryEstimate + self-closing Section
    $summaryXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="SummaryEstimate-3_01.xsd">
  <Summary>
    <Chapter>
      <Num>Глава 1</Num>
      <Name>Подготовка территории</Name>
      <ObjectEstimate>
        <Num>ОС-1</Num>
        <Name>Объектная смета 1</Name>
        <Estimate>
          <Num>ЛС-1</Num>
          <Name>Локальная смета 1</Name>
          <Totals><PriceCur>15000.00</PriceCur></Totals>
          <Cost>
            <Num>1.1</Num>
            <Name>Строка затрат</Name>
            <PriceCur>7500.00</PriceCur>
          </Cost>
        </Estimate>
      </ObjectEstimate>
    </Chapter>
  </Summary>
</Construction>
XML;
    $summaryPath = tempRegressionFile($summaryXml, 'gge');

    // 2. Self-closing <Section/> must reset section before following <Item>
    //    plus Cost/Resources/Material, structured Transport, IsReturnMat, CDATA homoglyph preservation
    $rimXml = <<<'XML'
<?xml version="1.0" encoding="windows-1251"?>
<!-- comment before stylesheet -->
<?xml-stylesheet type="text/xsl" href="rim.xsl"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateResourceIndexMethod-3_01.xsd">
  <ТerritoryТype><![CDATA[Не трогать <Тext> и <Сode> внутри CDATA]]></ТerritoryТype>
  <Section Num="1" Name="Пустой"/>
  <Item>
    <Cost>
      <Num>10</Num>
      <Name>Кладка</Name>
      <Totals><PriceCur>5000.00</PriceCur></Totals>
      <Resources>
        <Material>
          <Code>01.7.01</Code>
          <Name>Кирпич возвратный</Name>
          <Unit>шт</Unit>
          <Quantity>100</Quantity>
          <IsReturnMat>1</IsReturnMat>
          <PriceTotalCur>1200.00</PriceTotalCur>
          <Transport>
            <PriceTotalCur>320.50</PriceTotalCur>
            <PriceCur>120.00</PriceCur>
          </Transport>
        </Material>
      </Resources>
    </Cost>
  </Item>
</Construction>
XML;
    $rimPath = tempRegressionFile(mb_convert_encoding($rimXml, 'Windows-1251', 'UTF-8'), 'gge');

    // 3. MarketAnalysis 4.02 (ItemFSBC)
    $marketXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-4_02.xsd">
  <ItemFSBC>
    <Num>1</Num>
    <FSBCCode>01.2.03.04-0001</FSBCCode>
    <Name>Бетон В25</Name>
    <Measure>м3</Measure>
    <Quantity>10</Quantity>
    <Offers>
      <Offer>
        <PriceCur>6200.00</PriceCur>
        <Transport><PriceTotalCur>450.00</PriceTotalCur></Transport>
      </Offer>
    </Offers>
  </ItemFSBC>
</Construction>
XML;
    $marketPath = tempRegressionFile($marketXml, 'gge');

    // 4. П13.1 ExplanatoryNote (ObjectDescription, ProjectDocumentationContent, ExplanatoryNoteEstimate)
    $noteXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ExplanatoryNote xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="ExplanatoryNote-01-05.xsd">
  <ObjectDescription><ObjectName>Жилой дом</ObjectName><Cipher>ПД-01</Cipher></ObjectDescription>
  <ProjectDocumentationContent>
    <DocName>Том 1 ПЗ</DocName>
    <DocNumber>Т1</DocNumber>
    <ExplanatoryNoteEstimate>
      <Name>Сводка затрат</Name>
      <Cipher>СМ-01</Cipher>
      <EstimatedCost>980000.00</EstimatedCost>
    </ExplanatoryNoteEstimate>
  </ProjectDocumentationContent>
</ExplanatoryNote>
XML;
    $notePath = tempRegressionFile($noteXml, 'xml');

    // 5. QuantityTakeoff VOR reference fields (FileID, PageNumber, propertyValue, Comment)
    $vorXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="QuantityTakeoff-3_01.xsd">
  <Work>
    <Num>1</Num>
    <Name>Земляные работы</Name>
    <Comment>Примечание ВОР</Comment>
    <Links>
      <Link>
        <FileID>42</FileID>
        <PageNumber>7</PageNumber>
        <propertyValue>Лист КЖ-3</propertyValue>
      </Link>
    </Links>
  </Work>
</Construction>
XML;
    $vorPath = tempRegressionFile($vorXml, 'gge');

    try {
        $parser = new GgeXmlParser;
        $detector = new NativeEstimateFormatDetector;

        $summary = $parser->parse($summaryPath);
        $kinds = array_column($summary['items'], 'kind');
        expect($kinds)->toContain('chapter', 'objectestimate', 'estimate', 'cost')
            ->and(array_column($summary['items'], 'name'))->toContain('Объектная смета 1', 'Локальная смета 1', 'Строка затрат');

        expect($detector->detect($rimPath))->toBe('gge_rim');
        $rim = $parser->parse($rimPath);
        expect($rim['items'])->toHaveCount(1)
            ->and($rim['items'][0]['section_num'])->toBeNull()
            ->and($rim['items'][0]['resources'])->toHaveCount(1)
            ->and($rim['items'][0]['resources'][0]['resource_type'])->toBe('material')
            ->and($rim['items'][0]['resources'][0]['is_deductible'])->toBeTrue()
            ->and($rim['items'][0]['resources'][0]['price_cur'])->toBe('1200.00')
            ->and($rim['items'][0]['resources'][0]['transport_cost'])->toBe('320.50');

        $cdataRaw = '<Root><Тag><![CDATA[Не трогать <Тext>]]></Тag><Тext>Привет Т</Тext></Root>';
        expect(GgeXmlParser::normalizeTagHomoglyphs($cdataRaw))
            ->toBe('<Root><Tag><![CDATA[Не трогать <Тext>]]></Tag><Text>Привет Т</Text></Root>');

        $market = $parser->parse($marketPath);
        expect($market['schema_family'])->toBe('gge_market_analysis')
            ->and($market['items'])->toHaveCount(1)
            ->and($market['items'][0]['code'])->toBe('01.2.03.04-0001')
            ->and($market['items'][0]['price_cur'])->toBe('6200.00')
            ->and($market['items'][0]['transport_cost'])->toBe('450.00');

        $note = $parser->parse($notePath);
        expect($note['schema_family'])->toBe('gge_explanatory_note')
            ->and(array_column($note['items'], 'block'))->toBe(['ObjectDescription', 'ProjectDocumentationContent', 'ExplanatoryNoteEstimate'])
            ->and($note['items'][2]['price_cur'])->toBe('980000.00');

        $vor = $parser->parse($vorPath);
        expect($vor['items'][0]['comment'])->toBe('Примечание ВОР')
            ->and($vor['items'][0]['links'][0]['file_id'])->toBe('42')
            ->and($vor['items'][0]['links'][0]['page_number'])->toBe('7')
            ->and($vor['items'][0]['links'][0]['property_value'])->toBe('Лист КЖ-3');

        $utf16BomXml = "\xFF\xFE".mb_convert_encoding("<?xml version=\"1.0\"?>\n<!-- prolog comment -->\n<?xml-stylesheet type=\"text/xsl\" href=\"a.xsl\"?>\n<Construction/>", 'UTF-16LE', 'UTF-8');
        expect(DocumentExtensionDetector::looksLikeXml($utf16BomXml))->toBeTrue();
    } finally {
        @unlink($summaryPath);
        @unlink($rimPath);
        @unlink($marketPath);
        @unlink($notePath);
        @unlink($vorPath);
    }
});

test('TextGridRenderer передаёт правила словаря excel_service_sheets в subprocess и выводит якоря [sheet:S:row:R]', function (): void {
    $dictId = DB::table('llm_parsing_dictionaries')->where('code', 'excel_service_sheets')->value('id');
    if ($dictId === null) {
        $dictId = DB::table('llm_parsing_dictionaries')->insertGetId([
            'code' => 'excel_service_sheets',
            'kind' => 'service_sheets',
            'title' => 'Excel service sheets',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    $entryId = DB::table('llm_parsing_dictionary_entries')->insertGetId([
        'dictionary_id' => $dictId,
        'canonical_key' => 'custom_junk_sheet',
        'aliases' => json_encode(['СлужебнаяСводка']),
        'match_mode' => 'exact_ci',
        'sort_order' => 999,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $spreadsheet = new Spreadsheet;
    $visible = $spreadsheet->getActiveSheet();
    $visible->setTitle('Смета');
    $visible->setCellValue('A1', 'Позиция 1');
    $visible->setCellValue('A3', 'Позиция 3');

    $customService = $spreadsheet->createSheet();
    $customService->setTitle('СлужебнаяСводка');
    $customService->setCellValue('A1', 'Не должно попасть в сетку');

    $sourseHidden = $spreadsheet->createSheet();
    $sourseHidden->setTitle('SourseObsm');
    $sourseHidden->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $sourseHidden->setCellValue('A1', 'SMETA');

    $path = tempRegressionFile('', 'xlsx');
    (new XlsxWriter($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    try {
        $rendered = app(TextGridRenderer::class)->render($path, 'xlsx');
        expect($rendered)->not->toBeFalse()
            ->and($rendered['text'])->toContain('## SHEET: Смета', '[sheet:1:row:1]', "1\tПозиция 1", '[sheet:1:row:3]', "3\tПозиция 3")
            ->and($rendered['text'])->not->toContain('СлужебнаяСводка', 'Не должно попасть в сетку')
            ->and($rendered['hidden_structured_sheets'])->toBe(['SourseObsm']);
    } finally {
        @unlink($path);
        DB::table('llm_parsing_dictionary_entries')->where('id', $entryId)->delete();
    }
});

test('PageBatchOcr отвергает чёрный и усечённый растр PGM, принимает лишние dotted-версии в баннере и OcrConverter передаёт --image-dpi 300', function (): void {
    $dir = storage_path('app/testing/pagebatch-reg-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0700, true);

    try {
        $tools = FakePrepareTools::instance();
        $tools->configure(key: 'pdfinfo_bin', code: 'print("pdfinfo version 25.09.1\nPages: 1")');
        $tools->configure(key: 'qpdf_bin', code: 'print("qpdf version 12.2.99 (libjpeg 8.0)") if "--version" in args else Path(args[-1]).write_bytes(b"%PDF-1.4")');
        $tools->configure(key: 'tesseract_bin', code: 'print("tesseract 5.5.0 (leptonica-1.84.1)")');
        $tools->configure(key: 'ocrmypdf_bin', code: <<<'PY'
if '--version' in args:
    print("16.9.2+dfsg1 (pikepdf 9.4.0)")
else:
    Path(args[args.index('--sidecar') + 1]).write_text("\n")
    Path(args[-1]).write_bytes(b"%PDF-1.4")
PY);
        $tools->configure(key: 'pdftotext_bin', code: 'print("pdftotext version 25.09.1") if "-v" in args else print("")');
        $tools->configure(key: 'pdftoppm_bin', code: <<<'PY'
out = args[-1] + ".pgm"
# Completely black 10x10 raster (mean=0, stddev=0) must NOT be ProvedBlank!
Path(out).write_bytes(b"P5\n10 10\n255\n" + (b"\x00" * 100))
PY);

        $pdf = tempRegressionFile('%PDF-1.4', 'pdf');
        $ocr = app(PageBatchOcr::class);
        $ctx = ToolContext::make();
        $deadline = hrtime(true) / 1e9 + 30;

        try {
            expect($ocr->pageCount($pdf, $dir, $ctx, $deadline))->toBe(1);
            $blackBatch = $ocr->batch($pdf, $dir, new PrepareRange(0, 1), $ctx, $deadline);
            expect($blackBatch->pages[0]->status)->toBe(PageTextStatus::Unrecognized);

            // Truncated pixel buffer (10x10 header but only 1 white pixel) must NOT be ProvedBlank!
            $tools->configure(key: 'pdftoppm_bin', code: 'Path(args[-1] + ".pgm").write_bytes(b"P5\n10 10\n255\n\xff")');
            $truncatedBatch = $ocr->batch($pdf, $dir, new PrepareRange(0, 1), $ctx, $deadline);
            expect($truncatedBatch->pages[0]->status)->toBe(PageTextStatus::Unrecognized);

            // Bright white complete 10x10 raster (mean=255) IS ProvedBlank
            $tools->configure(key: 'pdftoppm_bin', code: 'Path(args[-1] + ".pgm").write_bytes(b"P5\n10 10\n255\n" + (b"\xff" * 100))');
            $whiteBatch = $ocr->batch($pdf, $dir, new PrepareRange(0, 1), $ctx, $deadline);
            expect($whiteBatch->pages[0]->status)->toBe(PageTextStatus::ProvedBlank);

            // OcrConverter passes --image-dpi 300 for raw image inputs
            $png = tempRegressionFile((string) file_get_contents(base_path('tests/Fixtures/Documents/sample.png')), 'png');
            try {
                app(OcrConverter::class)->run($png, $dir.'/out.pdf', $dir.'/out.txt', requirePdfChainTail: false);
                $ocrCalls = $tools->calls('ocrmypdf_bin');
                $lastCall = end($ocrCalls);
                expect($lastCall)->toContain('--image-dpi', '300');
            } finally {
                @unlink($png);
            }
        } finally {
            @unlink($pdf);
        }
    } finally {
        File::deleteDirectory($dir);
    }
});

test('SpreadsheetSheetFilter объединяет smeta_ru_structured_data из БД со встроенными алиасами (SourseObsm)', function (): void {
    $dictId = DB::table('llm_parsing_dictionaries')->where('code', 'excel_service_sheets')->value('id');
    if ($dictId === null) {
        $dictId = DB::table('llm_parsing_dictionaries')->insertGetId([
            'code' => 'excel_service_sheets',
            'kind' => 'service_sheets',
            'title' => 'Excel service sheets',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    $entryId = DB::table('llm_parsing_dictionary_entries')->insertGetId([
        'dictionary_id' => $dictId,
        'canonical_key' => 'smeta_ru_structured_data',
        'aliases' => json_encode(['Source', 'SmtRes']),
        'match_mode' => 'exact_ci',
        'sort_order' => 998,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $spreadsheet = new Spreadsheet;
    $service = $spreadsheet->getActiveSheet();
    $service->setTitle('RV_DATA');
    $service->setCellValue('A1', 'service');

    $sourseObsm = $spreadsheet->createSheet();
    $sourseObsm->setTitle('SourseObsm');
    $sourseObsm->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $sourseObsm->setCellValue('A1', 'Позиция из SourseObsm');

    $path = tempRegressionFile('', 'xlsx');
    (new XlsxWriter($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    try {
        $rendered = app(TextGridRenderer::class)->render($path, 'xlsx');
        expect($rendered)->not->toBeFalse()
            ->and($rendered['hidden_structured_sheets'])->toBe(['SourseObsm'])
            ->and($rendered['workbook_manifest']['preserved_smeta_ru_fallback'])->toBeTrue()
            ->and($rendered['text'])->toContain('## SHEET: SourseObsm', 'Позиция из SourseObsm');
    } finally {
        @unlink($path);
        DB::table('llm_parsing_dictionary_entries')->where('id', $entryId)->delete();
    }
});

test('GsfxXmlParser не маскирует OZ="n/a" под 0 и округляет смешанную цену через bcround', function (): void {
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Document>
  <Chapters>
    <Chapter Caption="Раздел 1" SysID="1">
      <Position Caption="Неполная цена" Number="1" Code="ФЕР01-01" Units="м3" Quantity="1">
        <PriceCurr OZ="n/a" EM="15" MT="60"/>
      </Position>
      <Position Caption="Округление" Number="2" Code="ФЕР01-02" Units="м3" Quantity="1">
        <PriceCurr OZ="10.005" EM="20.000" MT="0"/>
      </Position>
    </Chapter>
  </Chapters>
</Document>
XML;
    $doc = (new GsfxReader)->parse('', $xml);
    $pos1 = $doc->chapters[0]->positions[0];
    $pos2 = $doc->chapters[0]->positions[1];

    expect($pos1->price_curr)->toBeNull()
        ->and($pos1->warnings)->toContain('PriceCurr:unparsable_cost_component')
        ->and($doc->unmapped['PriceCurr@UnparsableComponent'] ?? null)->toBe(1)
        ->and($pos2->price_curr)->toBe('30.01')
        ->and($pos2->warnings)->toBe([]);
});

test('GgeXmlParser не дублирует дочерний Cost на пустом контейнере и сохраняет все Offer в MarketAnalysis 4.02', function (): void {
    $summaryXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="SummaryEstimate-3_01.xsd">
  <Summary>
    <Estimate>
      <Cost>
        <Num>1.1</Num>
        <Name>Единственная затрата</Name>
        <PriceCur>7500.00</PriceCur>
      </Cost>
    </Estimate>
  </Summary>
</Construction>
XML;
    $summaryPath = tempRegressionFile($summaryXml, 'gge');

    $marketXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-4_02.xsd">
  <ItemFSBC>
    <Num>1</Num>
    <FSBCCode>01.2.03.04-0001</FSBCCode>
    <Name>Бетон В25</Name>
    <Measure>м3</Measure>
    <Quantity>10</Quantity>
    <Offers>
      <Offer>
        <SupplierName>Поставщик 1</SupplierName>
        <PriceCur>6200.00</PriceCur>
        <Transport><PriceTotalCur>450.00</PriceTotalCur></Transport>
      </Offer>
      <Offer>
        <SupplierName>Поставщик 2</SupplierName>
        <PriceCur>7100.00</PriceCur>
        <Transport><PriceTotalCur>520.00</PriceTotalCur></Transport>
      </Offer>
    </Offers>
  </ItemFSBC>
</Construction>
XML;
    $marketPath = tempRegressionFile($marketXml, 'gge');

    try {
        $parser = new GgeXmlParser;

        $summary = $parser->parse($summaryPath);
        expect($summary['items'])->toHaveCount(1)
            ->and($summary['items'][0]['kind'])->toBe('cost')
            ->and($summary['items'][0]['num'])->toBe('1.1')
            ->and($summary['items'][0]['price_cur'])->toBe('7500.00');

        $market = $parser->parse($marketPath);
        expect($market['items'])->toHaveCount(1)
            ->and($market['items'][0]['price_cur'])->toBe('6200.00')
            ->and($market['items'][0]['offers'])->toHaveCount(2)
            ->and($market['items'][0]['offers'][0]['price_cur'])->toBe('6200.00')
            ->and($market['items'][0]['offers'][0]['transport_cost'])->toBe('450.00')
            ->and($market['items'][0]['offers'][1]['price_cur'])->toBe('7100.00')
            ->and($market['items'][0]['offers'][1]['transport_cost'])->toBe('520.00');
    } finally {
        @unlink($summaryPath);
        @unlink($marketPath);
    }
});

test('NativeEstimateFormatDetector обрезает неполную UTF-8 последовательность на границе 4096 байт и PdfTextExtractor не помечает непустой растр как ProvedBlank', function (): void {
    // 1. UTF-8 boundary at byte 4096: valid XML > 4096 bytes with <Construction...> in prefix and 2-byte Cyrillic 'Д' (\xD0\x94) straddling index 4095/4096
    $header = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Construction xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\" xsi:noNamespaceSchemaLocation=\"LocalEstimateResourceIndexMethod-3_01.xsd\">\n<!-- ";
    $padLen = 4095 - strlen($header);
    $xml = $header.str_repeat('a', $padLen).'Д'.str_repeat('b', 64)." -->\n<Section Num=\"1\" Name=\"Кириллица\"/></Construction>";
    expect(ord($xml[4095]))->toBe(0xD0)
        ->and(ord($xml[4096]))->toBe(0x94);

    $xmlPath = tempRegressionFile($xml, 'gge');
    $dir = storage_path('app/testing/pdftext-reg-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0700, true);

    try {
        expect((new NativeEstimateFormatDetector)->detect($xmlPath))->toBe('gge_rim');

        // 2. PdfTextExtractor with non-blank empty page where OCR fails -> Unrecognized (NEVER ProvedBlank!)
        $tools = FakePrepareTools::instance();
        $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 2")');
        $tools->configure(key: 'pdftotext_bin', code: 'print("Страница 1\f")');
        $tools->configure(key: 'pdftoppm_bin', code: 'Path(args[-1] + ".pgm").write_bytes(b"P5\n10 10\n255\n" + (b"\x00" * 100))');
        $tools->configure(key: 'ocrmypdf_bin', code: 'sys.exit(1)');

        $pdfPath = tempRegressionFile('%PDF-1.4', 'pdf');
        try {
            $extracted = app(PdfTextExtractor::class)->extractAnchoredPages($pdfPath, $dir, ToolContext::make(), hrtime(true) / 1e9 + 30);
            expect($extracted['pages'][0]->status)->toBe(PageTextStatus::NativeText)
                ->and($extracted['pages'][1]->status)->toBe(PageTextStatus::Unrecognized);
        } finally {
            @unlink($pdfPath);
        }
    } finally {
        @unlink($xmlPath);
        File::deleteDirectory($dir);
    }
});

test('PageBatchOcr различает короткий заголовок с растровой таблицей и обычную подпись', function (): void {
    $dir = storage_path('app/testing/mixed-page-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0700, true);
    $pdf = tempRegressionFile('%PDF-1.4', 'pdf');
    try {
        $tools = FakePrepareTools::instance();
        $tools->configure(key: 'qpdf_bin', code: 'Path(args[-1]).write_bytes(b"%PDF-1.4")');
        $tools->configure(key: 'pdftotext_bin', code: <<<'PY'
print("ЛСР\nИтого 125000 рублей\fПодпись\f" if args[-2].endswith("-ocr.pdf") else "ЛСР\fПодпись\f", end="")
PY);
        $tools->configure(key: 'pdftoppm_bin', code: <<<'PY'
page = args[args.index("-f") + 1]
pixels = bytearray(b"\xff" * 40000)
for y in range(10, 160 if page == "1" else 20):
    if y % 10 < 4:
        pixels[y*200+30:y*200+60] = b"\x00" * 30
Path(args[-1] + ".pgm").write_bytes(b"P5\n200 200\n255\n" + pixels)
PY);
        $tools->configure(key: 'ocrmypdf_bin', code: <<<'PY'
assert args[args.index("--pages") + 1] == "1"
Path(args[-1]).write_bytes(b"%PDF-1.4")
PY);
        $ocr = app(PageBatchOcr::class);
        $ctx = ToolContext::make();
        $deadline = hrtime(true) / 1e9 + 30;
        $batch = $ocr->batch($pdf, $dir, new PrepareRange(0, 2), $ctx, $deadline);
        expect($batch->anchoredText)->toContain('Итого 125000 рублей', 'Подпись')
            ->and($batch->pages[0]->status)->toBe(PageTextStatus::OcrText)
            ->and($batch->pages[1]->status)->toBe(PageTextStatus::NativeText);
        $limited = $ocr->batch($pdf, $dir, new PrepareRange(0, 2, ocrBudget: 0), $ctx, $deadline);
        expect($limited->pages[0]->status)->toBe(PageTextStatus::NotAttempted)
            ->and($limited->pages[1]->status)->toBe(PageTextStatus::NativeText)
            ->and($tools->calls('ocrmypdf_bin'))->toHaveCount(1);

        $tools->configure(key: 'pdftoppm_bin', code: <<<'PY'
if args[args.index("-f") + 1] == "1":
    sys.exit(1)
Path(args[-1] + ".pgm").write_bytes(b"P5\n200 200\n255\n" + b"\xff" * 10)
PY);
        $unknown = $ocr->batch($pdf, $dir, new PrepareRange(0, 2, ocrBudget: 0), $ctx, $deadline);
        expect($unknown->pages[0]->status)->toBe(PageTextStatus::NotAttempted)
            ->and($unknown->pages[1]->status)->toBe(PageTextStatus::NotAttempted)
            ->and($tools->calls('ocrmypdf_bin'))->toHaveCount(1);
    } finally {
        @unlink($pdf);
        File::deleteDirectory($dir);
    }
});

test('превышение лимита при построении растра сохраняет причину и не выдаёт заголовок за полную страницу', function (): void {
    config(['documents.prepare.artifact_bytes' => 1024]);
    $tools = FakePrepareTools::instance();
    $tools->configure('qpdf_bin', 'Path(args[-1]).write_bytes(b"%PDF-1.4")');
    $tools->configure('pdftotext_bin', 'print("ЛСР\f", end="")');
    $tools->configure('pdftoppm_bin', 'Path(args[-1] + ".pgm").touch(); print("x" * 4096)');
    app(BoundedToolProcess::class)->inWorkspace('pgm_limit_', static function (string $dir): void {
        $pdf = $dir.'/test.pdf';
        file_put_contents($pdf, '%PDF-1.4');
        $ocr = app(PageBatchOcr::class);
        $fault = null;
        try {
            $ocr->batch($pdf, $dir, new PrepareRange(0, 1, ocrBudget: 0), ToolContext::make(), hrtime(true) / 1e9 + 30);
        } catch (ToolFailed $failure) {
            $fault = $failure;
        }
        expect($fault?->reason)->toBe('tool_output_limit')
            ->and(glob($dir.'/*.pgm'))->toBe([]);
    });
});

test('PageBatchOcr ограничивает суммарный вывод pdftotext при повторе по страницам', function (): void {
    config(['documents.prepare.artifact_bytes' => 1024]);
    $tools = FakePrepareTools::instance();
    $tools->configure('qpdf_bin', 'Path(args[-1]).write_bytes(b"%PDF-1.4")');
    $tools->configure('pdftotext_bin', 'print("x" * 768 if "-f" in args else "\f" * 200, end="")');
    app(BoundedToolProcess::class)->inWorkspace('pdf_limit_', static function (string $dir): void {
        $pdf = $dir.'/test.pdf';
        file_put_contents($pdf, '%PDF-1.4');
        $ocr = app(PageBatchOcr::class);
        expect(fn () => $ocr->batch($pdf, $dir, new PrepareRange(0, 3), ToolContext::make(), hrtime(true) / 1e9 + 30))
            ->toThrow(ToolFailed::class);
    });
    expect($tools->calls('pdftotext_bin'))->toHaveCount(3);
});

test('PdfTextExtractor читает внешний файл постранично и не запускает pdftotext при нулевом остатке', function (int $bytesPerPage): void {
    config(['documents.prepare.artifact_bytes' => 1024]);
    $tools = FakePrepareTools::instance();
    $tools->configure('pdfinfo_bin', 'print("Pages: 2")');
    $tools->configure('pdftotext_bin', <<<'PY'
assert Path(args[-2]).read_bytes() == b"%PDF-1.4"
if "-f" in args:
    page = args[args.index("-f") + 1]
    sys.stdout.write(page * (data["bytes"] - 1) + "\f")
else:
    sys.stdout.write("\f" * 100)
PY, ['bytes' => $bytesPerPage]);
    $pdf = tempRegressionFile('%PDF-1.4', 'pdf');
    try {
        app(BoundedToolProcess::class)->inWorkspace('pdf_pages_', static function (string $dir) use ($pdf, $tools, $bytesPerPage): void {
            $extractor = app(PdfTextExtractor::class);
            $extract = static fn () => $extractor->extractAnchoredPages($pdf, $dir, null, hrtime(true) / 1e9 + 30);
            if ($bytesPerPage === 1024) {
                expect($extract)->toThrow(ToolFailed::class, 'tool_output_limit');
                expect($tools->calls('pdftotext_bin'))->toHaveCount(2);

                return;
            }
            $result = $extract();
            expect($result['text'])->toBe("[page:1]\n".str_repeat('1', 511)."\n[page:2]\n".str_repeat('2', 511)."\n")
                ->and($tools->calls('pdftotext_bin'))->toHaveCount(3);
        });
    } finally {
        @unlink($pdf);
    }
})->with([512, 1024]);

test('PdfTextExtractor сохраняет причину ограничения при повторном извлечении после OCR и удаляет временный PDF', function (): void {
    config(['documents.prepare.artifact_bytes' => 1024]);
    $tools = FakePrepareTools::instance();
    $tools->configure('pdfinfo_bin', 'print("Pages: 2")');
    $tools->configure('pdftotext_bin', <<<'PY'
if Path(args[-2]).read_bytes() == b"%PDF-1.4":
    sys.stdout.write("Текст\f\f")
else:
    sys.stdout.write("x" * 768 if "-f" in args else "\f" * 100)
PY);
    $tools->configure('pdftoppm_bin', 'Path(args[-1] + ".pgm").write_bytes(b"P5\n10 10\n255\n" + b"\x00" * 100)');
    $tools->configure('ocrmypdf_bin', 'Path(args[-1]).write_bytes(b"%PDF-ocr")');
    app(BoundedToolProcess::class)->inWorkspace('ocr_pages_', static function (string $dir): void {
        $pdf = $dir.'/test.pdf';
        file_put_contents($pdf, '%PDF-1.4');
        $fault = null;
        try {
            app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, ToolContext::make(), hrtime(true) / 1e9 + 30);
        } catch (ToolFailed $failure) {
            $fault = $failure;
        }
        expect($fault?->reason)->toBe('tool_output_limit')
            ->and(glob($dir.'/extract-ocr-*.pdf'))->toBe([]);
    });
    expect($tools->calls('pdftotext_bin'))->toHaveCount(4);
});

test('PdfTextExtractor отказывает до pdftotext при недостоверном числе страниц', function (string $reported, string $message): void {
    $tools = FakePrepareTools::instance();
    $tools->configure('pdfinfo_bin', 'print(data["info"])', ['info' => $reported]);
    $tools->configure('pdftotext_bin', 'sys.exit(1)');
    app(BoundedToolProcess::class)->inWorkspace('pdf_count_', static function (string $dir) use ($message): void {
        $pdf = $dir.'/test.pdf';
        file_put_contents($pdf, '%PDF-1.4');
        expect(fn () => app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, null, hrtime(true) / 1e9 + 30))
            ->toThrow(ToolFailed::class, $message);
    });
    expect($tools->calls('pdftotext_bin'))->toBe([]);
})->with([
    ['Pages: 0', 'invalid_pdf_page_count'],
    ['Pages: 99999999999999999999', 'page_mapping_mismatch'],
]);

test('PaddleOCR отличает сбой установки от ошибки отдельной страницы', function (int $exit, string $exception): void {
    config(['documents.prepare.paddle_bundle' => str_repeat('f', 64)]);
    $process = app(BoundedToolProcess::class);
    $process->inWorkspace('paddle_status_', static function (string $dir) use ($process, $exit, $exception): void {
        $script = $dir.'/recognize.py';
        file_put_contents($script, "raise SystemExit({$exit})\n");
        $ocr = new PaddleOcrFallback($process, app(PreparePolicy::class), python: 'python3', script: $script);
        expect(fn () => $ocr->recognize($dir.'/page.pdf', [3], $dir, ToolContext::make(), hrtime(true) / 1e9 + 30))
            ->toThrow($exception);
    });
})->with([[78, PreparationRecipeMismatch::class], [69, ToolUnavailable::class], [1, ToolFailed::class]]);

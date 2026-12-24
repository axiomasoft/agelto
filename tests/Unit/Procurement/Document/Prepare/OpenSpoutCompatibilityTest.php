<?php

declare(strict_types=1);

use App\Filament\Support\SpreadsheetExporter;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use Filament\Actions\Exports\ContentGenerators\XlsxExportContentGenerator;
use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\ODS\Writer as OdsWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

test('читает скрытый лист с пустой строкой и сохраняет координаты и цену', function (string $extension): void {
    $path = tempnam(sys_get_temp_dir(), 'hidden_');
    try {
        $writer = $extension === 'ods' ? new OdsWriter : new XlsxWriter;
        $writer->openToFile($path);
        try {
            $writer->getCurrentSheet()->setName('RV_DATA');
            $writer->addRow(Row::fromValues(['Примечание']));
            $writer->addNewSheetAndMakeItCurrent()->setName('Source')->setIsVisible(false);
            $writer->addRow(Row::fromValues(['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Всего', 'Баз. цена', 'Коэфф.', 'Всего баз.', 'Индекс', 'Всего тек.']));
            $writer->addRow(Row::fromValues(range(1, 12)));
            $writer->addRow(Row::fromValues(['']));
            $writer->addRow(Row::fromValues([1, 'ФЕР01', 'Укладка', 'м', 2, 1, 2, 60.25, '', 120.5, 3, 361.5]));
        } finally {
            $writer->close();
        }
        if ($extension === 'xlsx') {
            // Неполный dimension и физический пропуск I4 не должны сдвинуть сумму из L4.
            $zip = new ZipArchive;
            expect($zip->open($path))->toBeTrue();
            $sheet = $zip->getFromName('xl/worksheets/sheet2.xml');
            $sheet = preg_replace('/<dimension ref="[^"]+"\/>/', '<dimension ref="A1:H4"/>', $sheet);
            expect($sheet)->toContain('ref="A1:H4"', 'r="J4"', 'r="L4"')->not->toContain('r="I4"');
            $zip->addFromString('xl/worksheets/sheet2.xml', $sheet);
            $zip->close();
        }

        $result = (new DeterministicSpreadsheetEstimateParser(sheetFilter: new SpreadsheetSheetFilter(['RV_DATA'], [], ['Source'])))->parse($path, $extension);
        expect($result['hidden_structured_sheets'])->toBe(['Source'])
            ->and($result['items'])->toHaveCount(1)
            ->and($result['items'][0]['sheet'])->toBe('Source')
            ->and($result['items'][0]['source_location'])->toBe('sheet:2:row:4')
            ->and($result['items'][0]['total_price_curr'])->toBe('361.5');
    } finally {
        unlink($path);
    }
})->with(['xlsx', 'ods']);

test('Filament выгружает заголовок со стилем и текстовые данные через OpenSpout', function (): void {
    $stub = new class(new Export, [], []) extends SpreadsheetExporter
    {
        public static function getColumns(): array
        {
            return [];
        }

        public static function getCompletedNotificationBody(Export $export): string
        {
            return '';
        }

        public function getXlsxHeaderCellStyle(): Style
        {
            return new Style(fontBold: true);
        }
    };
    $disk = Storage::fake('exports');
    $export = new Export(['id' => 1, 'file_disk' => 'exports', 'file_name' => 'rows', 'exporter' => $stub::class]);
    $disk->put($export->getFileDirectory().'/headers.csv', "Код,Цена\n");
    $disk->put($export->getFileDirectory().'/0001.csv', "=1+1,0012\n");
    // Before the queued file is ready Filament streams the individual CSV fragments.
    $path = tempnam(sys_get_temp_dir(), 'streamed_');
    try {
        $writer = new XlsxWriter;
        $writer->openToFile($path);
        try {
            app(XlsxExportContentGenerator::class)($export, $writer);
        } finally {
            $writer->close();
        }
        $streamed = (new Xlsx)->load($path)->getActiveSheet();
        expect((string) $streamed->getCell('A1')->getValue())->toBe('Код')
            ->and($streamed->getCell('A2')->getDataType())->toBe(DataType::TYPE_INLINE)
            ->and((string) $streamed->getCell('A2')->getValue())->toBe('=1+1')
            ->and((string) $streamed->getCell('B2')->getValue())->toBe('0012');
    } finally {
        unlink($path);
    }
    (new CreateXlsxFile($export, []))->handle();

    $sheet = (new Xlsx)->load($disk->path($export->getFilePath().'.xlsx'))->getActiveSheet();
    expect((string) $sheet->getCell('A1')->getValue())->toBe('Код')
        ->and($sheet->getStyle('A1')->getFont()->getBold())->toBeTrue()
        ->and($sheet->getCell('A2')->getDataType())->toBe(DataType::TYPE_INLINE)
        ->and((string) $sheet->getCell('A2')->getValue())->toBe('=1+1')
        ->and((string) $sheet->getCell('B2')->getValue())->toBe('0012');
});

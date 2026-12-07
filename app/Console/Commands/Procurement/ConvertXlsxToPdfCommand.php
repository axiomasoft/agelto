<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf as MpdfWriter;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Excel→PDF выполняется отдельным PHP-процессом с memory_limit: загрузка большой книги
 * PhpSpreadsheet не должна исчерпать память соседних jobs. Landscape с fitToWidth(1)
 * и fitToHeight(0) сохраняет колонки на одной ширине, перенося строки между страницами.
 */
#[Description('Конвертирует Excel-файл в PDF (landscape, fitToWidth) для стадии подготовки документа')]
#[AsCommand(name: 'procurement:convert-xlsx-to-pdf')]
#[Signature('procurement:convert-xlsx-to-pdf {input} {output} {--max-rows= : Maximum total worksheet rows}')]
final class ConvertXlsxToPdfCommand extends Command
{
    public function handle(): int
    {
        $maxRowsRaw = $this->option('max-rows');
        $maxRows = null;
        if ($maxRowsRaw !== null) {
            if (preg_match('/^[1-9][0-9]*$/D', $maxRowsRaw) !== 1) {
                return self::FAILURE;
            }
            $maxRows = (int) $maxRowsRaw;
        }

        return self::convertFile(
            input: (string) $this->argument('input'),
            output: (string) $this->argument('output'),
            maxRows: $maxRows,
        ) ? self::SUCCESS : self::FAILURE;
    }

    public static function convertFile(string $input, string $output, ?int $maxRows = null): bool
    {
        IOFactory::registerWriter('Pdf', MpdfWriter::class);

        if (str_contains($input, '://')) {
            return false;
        }

        $realInput = realpath($input);

        if ($realInput === false || ! is_file($realInput)) {
            return false;
        }

        $reader = IOFactory::createReaderForFile($realInput);
        if ($maxRows !== null && (
            (! $reader instanceof Xls && ! $reader instanceof Xlsx)
            || $maxRows < 1
            || array_sum(array_column($reader->listWorksheetInfo($realInput), 'totalRows')) > $maxRows
        )) {
            return false;
        }
        $spreadsheet = $reader->load($realInput);

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
            $sheet->getPageSetup()->setFitToWidth(1);
            $sheet->getPageSetup()->setFitToHeight(0);
        }

        $writer = IOFactory::createWriter($spreadsheet, 'Pdf');
        if ($writer instanceof MpdfWriter) {
            $writer->setTempDir(sys_get_temp_dir());
        }
        $writer->setPreCalculateFormulas(false);
        $writer->save($output);

        $spreadsheet->disconnectWorksheets();

        return true;
    }
}

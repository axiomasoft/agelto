<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf as MpdfWriter;

final class SpreadsheetPdfConverter
{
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

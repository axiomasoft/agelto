<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Exports\ContentGenerators\XlsxExportContentGenerator;
use Filament\Actions\Exports\Models\Export;
use League\Csv\Reader;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/** Filament streams the CSV shards directly while the queued XLSX is unavailable. */
final class SpreadsheetStream extends XlsxExportContentGenerator
{
    public function __invoke(Export $export, Writer $writer): void
    {
        $disk = $export->getFileDisk();
        $directory = $export->getFileDirectory();
        $header = $directory.'/headers.csv';
        $files = array_filter($disk->files($directory), static fn (string $file): bool => basename($file) !== 'headers.csv' && str_ends_with($file, '.csv'));
        foreach ([$header, ...$files] as $file) {
            $stream = $disk->readStream($file);
            if (! is_resource($stream)) {
                throw new RuntimeException('Фрагмент выгрузки недоступен.');
            }
            try {
                $csv = Reader::from($stream);
                $csv->setEscape('');
                $csv->setDelimiter($export->exporter::getCsvDelimiter());
                foreach ($csv->getRecords() as $row) {
                    $writer->addRow(SpreadsheetExporter::csvRow($row));
                }
            } finally {
                fclose($stream);
            }
        }
    }
}

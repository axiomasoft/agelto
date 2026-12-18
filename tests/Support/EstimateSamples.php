<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Files\PipelineTemporaryFile;
use RuntimeException;
use ZipArchive;

final class EstimateSamples
{
    public static function workbookArchive(): string
    {
        $path = PipelineTemporaryFile::create('workbook_', 'zip');
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true
                || ! $zip->addFile(resource_path('corpus/estimates/samples/EST-XLSX-GRID-001.xlsx'), 'estimates/sample.xlsx')
                || ! $zip->setMtimeIndex(0, 946684800)
                || ! $zip->close()) {
                throw new RuntimeException('Не удалось собрать архив с книгой.');
            }

            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Services\Procurement\Prepare\Tools\SpreadsheetPdfConverter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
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

        return SpreadsheetPdfConverter::convertFile(
            input: (string) $this->argument('input'),
            output: (string) $this->argument('output'),
            maxRows: $maxRows,
        ) ? self::SUCCESS : self::FAILURE;
    }
}

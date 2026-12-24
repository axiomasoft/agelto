<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Exports\Exporter;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use UnexpectedValueException;

/** Базовый экспорт панели, пока Filament передаёт стиль вторым аргументом Row::fromValues(). */
abstract class SpreadsheetExporter extends Exporter
{
    /** @param array<mixed> $values */
    public function makeXlsxRow(array $values, ?Style $style = null): Row
    {
        return self::csvRow($values, $style);
    }

    /** @param array<mixed> $values */
    public static function csvRow(array $values, ?Style $style = null): Row
    {
        // CreateXlsxFile передаёт поля промежуточного CSV, включая пустые строки.
        $cells = [];
        foreach ($values as $value) {
            if ($value !== null && ! is_scalar($value)) {
                throw new UnexpectedValueException('Ожидалось скалярное поле CSV.');
            }
            $cells[] = $value;
        }

        return $style === null
            ? Row::fromValues($cells, detectFormulas: false)
            : Row::fromValuesWithStyle($cells, $style, detectFormulas: false);
    }
}

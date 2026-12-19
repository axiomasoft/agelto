<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Engine;

use App\Dto\Procurement\Parsing\Rules\CsvDialectRule;
use App\Exceptions\Procurement\Crawler\SourceResponseLimitExceeded;
use App\Services\Procurement\Platform\Contracts\CsvRecords;
use App\Services\Procurement\Platform\Contracts\TabularReader;
use Closure;
use RuntimeException;
use UnexpectedValueException;

/**
 * Универсальный потоковый читатель CSV/TSV-таблиц по декларативному диалекту.
 */
final class UniversalCsvReader implements TabularReader
{
    /**
     * @param  (Closure(): void)|null  $tick
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    public function read(
        string $content,
        CsvDialectRule $dialect,
        ?float $deadlineAt = null,
        int $maxRecords = 1000,
        int $maxFieldBytes = 262_144,
        ?Closure $tick = null,
    ): array {
        $normalized = $content;

        if ($dialect->stripBom && str_starts_with($normalized, "\xEF\xBB\xBF")) {
            $normalized = substr($normalized, 3);
        }

        if (strtoupper($dialect->encoding) !== 'UTF-8') {
            $converted = mb_convert_encoding($normalized, 'UTF-8', $dialect->encoding);
            if (is_string($converted)) {
                $normalized = $converted;
            }
        }

        if (substr_count($normalized, $dialect->delimiter) > 128_000) {
            throw new SourceResponseLimitExceeded('CSV separator count exceeds the resource limit.');
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Failed to open temporary stream for CSV reading.');
        }

        try {
            if (fwrite($stream, $normalized) !== strlen($normalized)) {
                throw new RuntimeException('Incomplete CSV stream write.');
            }
            rewind($stream);

            $allRows = [];
            $records = 0;
            $rawLines = 0;
            $maxRawLines = max(50_000, $maxRecords * 20);

            $rawRecords = CsvRecords::read(
                $stream, $dialect->delimiter, $dialect->enclosure, $deadlineAt, $maxFieldBytes, $tick,
                static fn (string $reason): UnexpectedValueException => new UnexpectedValueException(match ($reason) {
                    CsvRecords::INVALID_QUOTING => 'Invalid CSV quoting.',
                    CsvRecords::UNTERMINATED_FIELD => 'Unterminated CSV field.',
                }),
            );
            foreach ($rawRecords as $cells) {
                CsvRecords::assertTime($deadlineAt);
                $rawLines++;
                if ($rawLines > $maxRawLines) {
                    throw new SourceResponseLimitExceeded('CSV raw line count exceeds the configured limit.');
                }

                if (count($cells) > 256) {
                    throw new SourceResponseLimitExceeded('CSV column count exceeds the resource limit.');
                }

                foreach ($cells as $cell) {
                    if (strlen($cell) > $maxFieldBytes) {
                        throw new SourceResponseLimitExceeded('CSV field exceeds the configured byte limit.');
                    }
                }

                if ($dialect->skipEmptyRows && $this->isRowEmpty($cells)) {
                    continue;
                }

                $allRows[] = $cells;
                $records++;

                if (count($allRows) > $dialect->headerRowIndex + 1 && ($records - ($dialect->headerRowIndex + 1)) > $maxRecords) {
                    throw new SourceResponseLimitExceeded('CSV record count exceeds the configured limit.');
                }
            }
        } finally {
            fclose($stream);
        }

        if ($allRows === [] || ! isset($allRows[$dialect->headerRowIndex])) {
            return ['headers' => [], 'rows' => []];
        }

        $headers = array_map(trim(...), $allRows[$dialect->headerRowIndex]);
        $rows = array_slice($allRows, $dialect->headerRowIndex + 1);

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<string>  $cells
     */
    private function isRowEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Input;

use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Services\Procurement\Prepare\Spreadsheet\RawSpreadsheetNumericReader;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use DateTimeInterface;
use Illuminate\Support\Facades\Crypt;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/** Отдельный локальный добор скрытого листа. Квитанцию IR или разрешение на GC не выдаёт. */
final readonly class HiddenSheetCheckpoint
{
    private const int MAX_BYTES = 524288;

    /**
     * Каждая подтверждённая часть хранит курсор и SHA предыдущей части.
     *
     * @return array{parts:int,cells:int,complete:bool,redacted:bool}
     */
    public function resume(string $path, int $sheet, string $directory, int $maxParts = 1): array
    {
        if (str_contains($path, '://') || ! is_file($path) || $sheet < 1 || $maxParts < 1 || $maxParts > 100
            || str_contains($directory, '://') || ! is_dir($directory) || is_link($directory)
            || (fileperms($directory) & 0077) !== 0) {
            throw new RuntimeException('Нужен локальный файл и закрытый каталог.');
        }
        $sha = hash_file('sha256', $path);
        if (! is_string($sha)) {
            throw new RuntimeException('Не удалось прочитать книгу.');
        }
        $prefix = $directory.'/sheet-';
        $parts = $count = $last = 0;
        $complete = $redacted = false;
        $previous = null;
        $source = ['version' => 1, 'redactor' => PiiRedactor::REDACTOR_VERSION, 'source' => $sha, 'sheet' => $sheet];
        $files = glob($prefix.'*.part');
        if ($files === false) {
            throw new RuntimeException('Недоступна опись частей.');
        }
        foreach ($files as $file) {
            if ($complete || $file !== sprintf('%s%06d.part', $prefix, $parts) || is_link($file) || filesize($file) > 8388608) {
                throw new RuntimeException('Нарушен порядок частей.');
            }
            $blob = file_get_contents($file);
            if (! is_string($blob)) {
                throw new RuntimeException('Не удалось прочитать часть.');
            }
            $data = json_decode(Crypt::decryptString($blob), true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ($data['source'] ?? null) !== $source || ($data['previous'] ?? null) !== $previous
                || ! is_int($data['last'] ?? null) || $data['last'] < $last || ! is_array($data['cells'] ?? null)
                || ! is_bool($data['complete'] ?? null) || ! is_bool($data['redacted'] ?? null)) {
                throw new RuntimeException('Часть не соответствует источнику.');
            }
            $previous = hash('sha256', $blob);
            $last = $data['last'];
            $count += count($data['cells']);
            $redacted = $redacted || $data['redacted'];
            $complete = $data['complete'];
            $parts++;
        }
        if ($complete) {
            return ['parts' => $parts, 'cells' => $count, 'complete' => true, 'redacted' => $redacted];
        }
        if (! (new XlsxResourceGuard)->accepts($path, 'xlsx')) {
            throw new RuntimeException('Недопустимая книга.');
        }

        $options = new Options;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($options);
        $reader->open($path);
        try {
            foreach ($reader->getSheetIterator() as $tab) {
                if ($tab->getIndex() + 1 !== $sheet || $tab->isVisible()) {
                    continue;
                }
                $numbers = RawSpreadsheetNumericReader::extract($path, 'xlsx')[$tab->getName()] ?? [];
                $cells = [];
                $bytes = 0;
                $cursor = $last;
                foreach ($tab->getRowIterator() as $row => $record) {
                    if (! is_int($row) || $row < 1 || $row > 1048576) {
                        throw new RuntimeException('Недопустимый номер строки.');
                    }
                    if ($row * 16384 <= $last) {
                        continue;
                    }
                    foreach ($record->getCells() as $index => $cell) {
                        if ($index < 0 || $index >= 16384) {
                            throw new RuntimeException('Недопустимый номер столбца.');
                        }
                        $coordinate = ($row - 1) * 16384 + $index + 1;
                        if ($coordinate <= $last) {
                            continue;
                        }
                        $number = $numbers[$row][$index + 1] ?? null;
                        $value = $cell instanceof ErrorCell ? $cell->getRawValue() : $cell->getValue();
                        if ($value === null || $value === '') {
                            continue;
                        }
                        if ($coordinate <= $cursor || ($cell instanceof NumericCell && $number === null)) {
                            throw new RuntimeException('Неопределённый адрес или число.');
                        }
                        if ($value instanceof DateTimeInterface) {
                            $value = $value->format(DATE_ATOM);
                        }
                        if (! is_scalar($value)) {
                            throw new RuntimeException('Неизвестный тип ячейки.');
                        }
                        $entry = [$row, $index + 1, $cell instanceof FormulaCell, $cell instanceof NumericCell ? $number : $value, $number];
                        $length = strlen(json_encode($entry, JSON_THROW_ON_ERROR));
                        if ($length > self::MAX_BYTES) {
                            throw new RuntimeException('Ячейка превышает бюджет.');
                        }
                        if ($bytes + $length > self::MAX_BYTES || count($cells) >= 512) {
                            [$previous, $masked] = $this->write($path, $source, $prefix, $parts, $previous, $cells, $cursor, false);
                            $redacted = $redacted || $masked;
                            $count += count($cells);
                            $parts++;
                            if (--$maxParts === 0) {
                                return ['parts' => $parts, 'cells' => $count, 'complete' => false, 'redacted' => $redacted];
                            }
                            $bytes = 0;
                            $cells = [];
                        }
                        $cells[] = $entry;
                        $cursor = $coordinate;
                        $bytes += $length;
                    }
                }
                [, $masked] = $this->write($path, $source, $prefix, $parts, $previous, $cells, $cursor, true);

                return ['parts' => $parts + 1, 'cells' => $count + count($cells), 'complete' => true, 'redacted' => $redacted || $masked];
            }
        } finally {
            $reader->close();
        }
        throw new RuntimeException('Не найден скрытый лист.');
    }

    /**
     * @param  array{version:int,redactor:int,source:string,sheet:int}  $source
     * @param  list<array<mixed>>  $cells
     * @return array{string,bool}
     */
    private function write(string $path, array $source, string $prefix, int $parts, ?string $previous, array $cells, int $last, bool $complete): array
    {
        if (hash_file('sha256', $path) !== $source['source']) {
            throw new RuntimeException('Книга изменилась.');
        }
        $clean = (new PiiRedactor)->redactPayload($cells);
        $redacted = $clean->payload !== $cells;
        $blob = Crypt::encryptString(json_encode([
            'source' => $source, 'previous' => $previous, 'last' => $last,
            'complete' => $complete, 'redacted' => $redacted, 'cells' => $clean->payload,
        ], JSON_THROW_ON_ERROR));
        $file = sprintf('%s%06d.part', $prefix, $parts);
        $temp = tempnam(dirname($file), 'pending-');
        if ($temp === false) {
            throw new RuntimeException('Нет места для записи.');
        }
        try {
            if (file_put_contents($temp, $blob) !== strlen($blob) || file_get_contents($temp) !== $blob || ! @link($temp, $file)) {
                throw new RuntimeException('Часть не записана или уже существует.');
            }
        } finally {
            unlink($temp);
        }

        return [hash('sha256', $blob), $redacted];
    }
}

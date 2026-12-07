<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform\Contracts;

use App\Dto\Procurement\Parsing\Rules\CsvDialectRule;
use Closure;

/**
 * Контракт чтения табличных данных (CSV/TSV) в нормализованную матрицу заголовков и строк.
 */
interface TabularReader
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
    ): array;
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Classification;

interface ClassificationRules
{
    /** @return array<string, list<non-empty-string>> */
    public function compiledRowPatterns(): array;

    /** @return list<array{canonical_key: string, sort_order: int, aliases: list<string>}> */
    public function totalLabels(): array;

    /** @return array<string, list<string>> */
    public function resourceTypes(): array;
}

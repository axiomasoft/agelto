<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

/** A completed member is committed last. Only authenticated records for this source may be returned. */
interface XlsxCheckpoints
{
    public function pending(string $stream, int $ordinal): ?string;

    public function stage(string $stream, int $ordinal, string $bytes): void;
}

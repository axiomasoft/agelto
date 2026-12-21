<?php

declare(strict_types=1);

namespace App\Services\Storage;

use DateTimeImmutable;

/**
 * Контракт проверки и подготовки партиции перед безопасным снятием (DETACH CONCURRENTLY + DROP).
 * Вызывается строго вне открытой транзакции БД.
 */
interface PartitionPreDropHook
{
    public function verifyAndPrepareBeforeDetach(
        string $parentTable,
        string $partitionName,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
    ): PreDropVerdict;
}

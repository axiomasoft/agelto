<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

/**
 * Запись об исключении видимого документа текущей закупки из рабочего состава.
 * Не содержит скрытых площадок, чужих закупок или недоступных предков (I9).
 */
final readonly class PackageExclusion
{
    public function __construct(
        public int $documentId,
        public PackageExclusionReason $reason,
    ) {}
}

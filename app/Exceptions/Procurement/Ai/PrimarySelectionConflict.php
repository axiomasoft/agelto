<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Ai;

final class PrimarySelectionConflict extends \RuntimeException
{
    public function __construct(public readonly int $currentRevision)
    {
        parent::__construct("Выбор основной сметы изменился. Текущая ревизия {$currentRevision}.", 409);
    }
}

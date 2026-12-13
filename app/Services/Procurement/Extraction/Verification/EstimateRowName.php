<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

/** Общий ключ названия для сверки ВОР с ЛСР и для строк КС-3 без кода и номера. */
final readonly class EstimateRowName
{
    public static function prefix(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', mb_strtolower(trim($name))) ?? '';

        return mb_substr($collapsed, 0, 250);
    }
}

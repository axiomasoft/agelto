<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement;

final class UnknownReportFormat extends OperationFailed
{
    public function __construct(string $format)
    {
        parent::__construct("Неизвестный --format={$format} (ожидается json|md).");
    }
}

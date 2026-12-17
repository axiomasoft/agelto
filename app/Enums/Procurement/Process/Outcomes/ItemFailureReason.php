<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

enum ItemFailureReason: string
{
    case InvalidInput = 'invalid_input';
    case ContractRejected = 'contract_rejected';

    public function label(): string
    {
        return match ($this) {
            self::InvalidInput => 'Невозможно обработать входные данные',
            self::ContractRejected => 'Данные не прошли проверку',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

enum AdapterObservationKind: string
{
    case AdapterValidation = 'adapter_validation';
    case AdapterValidationReset = 'adapter_validation_reset';
}

<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

enum Channel: string
{
    case Telegram = 'telegram';
    case Mail = 'mail';
}

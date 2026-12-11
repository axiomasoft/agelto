<?php

declare(strict_types=1);

namespace App\Contracts\Procurement\Errors;

use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;

/**
 * Единый контракт типизированных отказов конвейера (crawl → desktop-worker → архивы → подготовка).
 *
 * Реализуется только backed-enum: значение кейса — стабильная причина, `node()` — источник,
 * `recovery()` — политика повтора. Полный код для журналов: {@see FailureNode::code()}.
 */
interface ClassifiedFailure extends \BackedEnum
{
    public function node(): FailureNode;

    public function recovery(): FailureRecovery;
}

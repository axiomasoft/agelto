<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Prepare;

/** Следующий процесс не смог бы прочитать такую контрольную точку или результат. */
final class PreparePayloadLimitExceeded extends \InvalidArgumentException {}

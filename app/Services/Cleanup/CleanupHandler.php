<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

interface CleanupHandler
{
    /** В режиме просмотра разрешены только чтение и подсчёт кандидатов. */
    public function run(CleanupContext $context): CleanupResult;
}

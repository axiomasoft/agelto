<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform\Contracts;

use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Outcome\TransportOutcome;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\BrowseHub\TaskKind;

/**
 * Нейтральный контракт асинхронного получения текстового артефакта (CSV/RSS листинга,
 * HTML/XML вкладки карточки) через desktop-worker.
 * Не блокирует воркер ожиданием: при отсутствии готового артефакта возвращает TransportDeferred.
 */
interface DesktopListingTransport
{
    /**
     * @param  array<string, mixed>  $readingContext
     */
    public function fetch(
        OutboundRequestPlan $plan,
        ExecutionContext $context,
        string $platformCode,
        string $routeProfileKey,
        ?string $refererUrl = null,
        ?string $expectedFilename = null,
        bool $allowDirect = false,
        int $pollDeferSeconds = 30,
        int $maxAttempts = 3,
        string $taskKind = TaskKind::ListingCsv->value,
        bool $allowHtml = false,
        ?string $expectedFormat = null,
        ?string $readingKey = null,
        array $readingContext = [],
    ): TransportOutcome;

    public function hasActiveTaskForUrl(ExecutionContext $context, string $taskKind, string $sourceUrl): bool;

    public function reject(ProcessUuid $taskId, string $errorCode, string $detail): void;

    public function consume(ProcessUuid $taskId): void;
}

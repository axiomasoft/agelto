<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Prepare;

use App\Exceptions\Procurement\Process\ExecutionInterrupted;

/**
 * Версия документа устарела (сменился current_version_id) до завершения стадии prepare.
 * Не является дефектом обработчика: WorkRunner переводит работу в superseded без сжигания fault budget.
 */
final class PreparationSourceSuperseded extends ExecutionInterrupted
{
    public static function forVersion(int $versionId, int $documentId, ?int $currentVersionId): self
    {
        $current = $currentVersionId === null ? 'none' : (string) $currentVersionId;

        return new self("Preparation source superseded for version {$versionId} of document {$documentId} (current: {$current}).");
    }
}

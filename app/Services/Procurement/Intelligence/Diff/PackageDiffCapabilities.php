<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

/**
 * Разрешённые права AzGuard для текущего пользователя при формировании `PackageDiff` (05.4, I9).
 */
final readonly class PackageDiffCapabilities
{
    public function __construct(
        public bool $canViewDocuments,
        public bool $canViewAnalyses,
        public bool $canViewEstimates,
    ) {}

    public function hasAnyPackageAccess(): bool
    {
        return $this->canViewDocuments || $this->canViewAnalyses || $this->canViewEstimates;
    }
}

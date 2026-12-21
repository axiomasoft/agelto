<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

/**
 * Серверная матрица прав AzGuard пользователя для единого слоя чтения (06.1a, D01, I9).
 */
final readonly class AgentCapabilities
{
    public function __construct(
        public bool $canViewProcurements,
        public bool $canViewDocuments,
        public bool $canViewAnalyses,
        public bool $canViewEstimates,
        public string $visibilityVersion,
    ) {}

    /**
     * @return array{
     *     can_view_procurements: bool,
     *     can_view_documents: bool,
     *     can_view_analyses: bool,
     *     can_view_estimates: bool,
     *     visibility_version: string
     * }
     */
    public function toArray(): array
    {
        return [
            'can_view_procurements' => $this->canViewProcurements,
            'can_view_documents' => $this->canViewDocuments,
            'can_view_analyses' => $this->canViewAnalyses,
            'can_view_estimates' => $this->canViewEstimates,
            'visibility_version' => $this->visibilityVersion,
        ];
    }
}

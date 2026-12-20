<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Package;

/**
 * Какие слои пакета были прочитаны в рамках серверной области видимости.
 */
final readonly class PackageReadCapabilities
{
    public function __construct(
        public bool $canReadDocuments,
        public bool $canReadAnalyses,
        public bool $canReadEstimates,
    ) {}

    public function isFull(): bool
    {
        return $this->canReadDocuments
            && $this->canReadAnalyses
            && $this->canReadEstimates;
    }

    /**
     * @return list<string>
     */
    public function restrictedResources(): array
    {
        $restricted = [];

        if (! $this->canReadDocuments) {
            $restricted[] = 'documents';
        }

        if (! $this->canReadAnalyses) {
            $restricted[] = 'analyses';
        }

        if (! $this->canReadEstimates) {
            $restricted[] = 'estimates';
        }

        return $restricted;
    }
}

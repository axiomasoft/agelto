<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Intelligence\Baseline;

use App\Enums\Procurement\Ai\AiDocumentType;
use InvalidArgumentException;

/**
 * Параметры контрольного baseline-поиска (01.3, S04).
 */
final readonly class BaselineSearchQuery
{
    public function __construct(
        public BaselineSearchMode $mode,
        public ?string $search = null,
        public ?string $tag = null,
        public ?AiDocumentType $documentType = null,
        public int $page = 1,
        public int $perPage = 20,
    ) {
        if ($this->page < 1) {
            throw new InvalidArgumentException('Page must be >= 1.');
        }

        if ($this->perPage < 1 || $this->perPage > 100) {
            throw new InvalidArgumentException('Per-page limit must be between 1 and 100.');
        }
    }

    public function normalizedSearch(): string
    {
        return trim($this->search ?? '');
    }

    public function normalizedTag(): ?string
    {
        if ($this->tag === null) {
            return null;
        }

        $trimmed = trim($this->tag);

        return $trimmed === '' ? null : $trimmed;
    }

    public function hasScreeningOnlyFilters(): bool
    {
        return $this->normalizedTag() !== null || $this->documentType !== null;
    }
}

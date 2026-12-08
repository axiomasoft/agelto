<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\TotalKind;

/**
 * Строка концевика / итогового узла сметы для Уровней 2–4 верификации.
 */
final readonly class VerifiableTotal
{
    public function __construct(
        public string $nodeId,
        public ?string $parentId,
        public string $label,
        public ?string $value = null,
        public ?TotalKind $kind = null,
        public ?string $rate = null,
        public ?int $chapterNumber = null,
        public ?string $sourceLocation = null,
        public ?string $taxableBase = null,
    ) {}
}

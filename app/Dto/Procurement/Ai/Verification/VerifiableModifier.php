<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\ModifierKind;

/**
 * Поправочный коэффициент строки или ресурса сметы для 4-уровневой верификации.
 */
final readonly class VerifiableModifier
{
    public function __construct(
        public ?string $value,
        public ?string $code = null,
        public ?ModifierKind $kind = null,
        public ?string $name = null,
    ) {}
}

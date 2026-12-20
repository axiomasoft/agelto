<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

/**
 * Результат разрешения ссылки на фрагмент через `FragmentLocator`.
 */
final readonly class FragmentLocatorResult
{
    public const string ERROR_UNKNOWN_FRAGMENT = 'unknown_fragment';

    public const string ERROR_REPRESENTATION_MISMATCH = 'representation_mismatch';

    public const string ERROR_VERSION_MISMATCH = 'version_mismatch';

    public const string ERROR_SUBJECT_MISMATCH = 'subject_mismatch';

    public const string ERROR_QUOTE_MISMATCH = 'quote_mismatch';

    private function __construct(
        public bool $resolved,
        public string $fragmentId,
        public ?string $errorCode,
        public ?FragmentPart $part,
        public ?FragmentNavigationType $navigationType,
        public ?int $originalPage,
        public ?int $blockIndex,
    ) {}

    public static function resolved(FragmentPart $part): self
    {
        return new self(
            resolved: true,
            fragmentId: $part->id,
            errorCode: null,
            part: $part,
            navigationType: $part->navigationType,
            originalPage: $part->originalPage,
            blockIndex: $part->blockIndex,
        );
    }

    public static function denied(string $errorCode, string $fragmentId): self
    {
        return new self(
            resolved: false,
            fragmentId: $fragmentId,
            errorCode: $errorCode,
            part: null,
            navigationType: null,
            originalPage: null,
            blockIndex: null,
        );
    }

    /**
     * @return array<string, int|string>|null
     */
    public function locator(): ?array
    {
        return $this->part?->locator();
    }
}

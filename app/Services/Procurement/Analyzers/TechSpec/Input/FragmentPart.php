<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

use InvalidArgumentException;

/**
 * Проиндексированный фрагмент подготовленного представления (S02: SourcePart).
 *
 * ID локален в представлении. Повторяющиеся заголовки таблиц на разрыве страниц
 * маркируются как `isContextOnly = true` и не участвуют как дополнительный объём.
 */
final readonly class FragmentPart
{
    public function __construct(
        public string $id,
        public int $documentVersionId,
        public int $representationId,
        public string $representationHash,
        public FragmentPartKind $kind,
        public FragmentNavigationType $navigationType,
        public ?int $originalPage,
        public int $blockIndex,
        public int $charStart,
        public int $charEnd,
        public string $text,
        public bool $isContextOnly = false,
        public bool $checked = true,
        public ?string $repeatsFragmentId = null,
        public ?string $sourceAddress = null,
    ) {
        if ($this->id === '') {
            throw new InvalidArgumentException('Fragment ID must not be empty.');
        }

        if ($this->navigationType === FragmentNavigationType::VerifiedOriginalPage && ($this->originalPage === null || $this->originalPage < 1)) {
            throw new InvalidArgumentException('Verified original page navigation requires a positive originalPage.');
        }

        if ($this->navigationType === FragmentNavigationType::RepresentationBlock && $this->originalPage !== null) {
            throw new InvalidArgumentException('Representation block navigation must not fabricate originalPage.');
        }

        if ($this->blockIndex < 1) {
            throw new InvalidArgumentException('Block index must be >= 1.');
        }

        if ($this->charStart < 0 || $this->charEnd < $this->charStart) {
            throw new InvalidArgumentException('Fragment character range is invalid.');
        }
    }

    /**
     * Структурированный локатор фрагмента.
     *
     * Для `representation_block` ключ `page` никогда не добавляется.
     *
     * @return array<string, int|string>
     */
    public function locator(): array
    {
        $base = [
            'fragment_id' => $this->id,
            'document_version_id' => $this->documentVersionId,
            'representation_id' => $this->representationId,
            'navigation_type' => $this->navigationType->value,
            'block_index' => $this->blockIndex,
            'char_start' => $this->charStart,
            'char_end' => $this->charEnd,
        ];

        if ($this->navigationType === FragmentNavigationType::VerifiedOriginalPage && $this->originalPage !== null) {
            $base['page'] = $this->originalPage;
        }

        if ($this->sourceAddress !== null) {
            $base['source_address'] = $this->sourceAddress;
        }

        return $base;
    }
}

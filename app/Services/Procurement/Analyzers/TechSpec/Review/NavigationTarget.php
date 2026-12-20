<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Review;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentNavigationType;
use InvalidArgumentException;

/**
 * Проверенная навигационная ссылка на фрагмент источника, строго привязанная
 * к владельцу `(SubjectRef, document_version_id, representation_id)`.
 *
 * Для `representation_block` поле `originalPage` всегда `null` и ключ `page`
 * никогда не попадает в сериализованный массив.
 */
final readonly class NavigationTarget
{
    public function __construct(
        public SubjectRef $subject,
        public int $documentVersionId,
        public int $representationId,
        public string $fragmentId,
        public FragmentNavigationType $navigationType,
        public ?int $originalPage,
        public int $blockIndex,
        public ?string $heading,
        public ?string $quote,
        public int $charStart,
        public int $charEnd,
    ) {
        if ($this->documentVersionId <= 0) {
            throw new InvalidArgumentException('Document version ID must be a positive integer.');
        }

        if ($this->representationId <= 0) {
            throw new InvalidArgumentException('Representation ID must be a positive integer.');
        }

        if ($this->fragmentId === '') {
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
            throw new InvalidArgumentException('Navigation character range is invalid.');
        }
    }

    public function matchesOwner(SubjectRef $subject, int $documentVersionId): bool
    {
        return $this->subject->subjectKind === $subject->subjectKind
            && $this->subject->subjectId === $subject->subjectId
            && $this->subject->tenantId === $subject->tenantId
            && $this->documentVersionId === $documentVersionId;
    }

    public function identityKey(): string
    {
        return sprintf(
            '%s:%d:%s:%d:%d:%s:%s:%d:%d',
            $this->subject->subjectKind->value,
            $this->subject->subjectId,
            $this->subject->tenantId === null ? 'null' : (string) $this->subject->tenantId,
            $this->documentVersionId,
            $this->representationId,
            $this->fragmentId,
            $this->navigationType->value,
            $this->charStart,
            $this->charEnd,
        );
    }

    public function label(): string
    {
        $parts = [];

        if ($this->navigationType === FragmentNavigationType::VerifiedOriginalPage && $this->originalPage !== null) {
            $parts[] = 'стр. '.$this->originalPage;
        } else {
            $parts[] = 'блок '.$this->blockIndex;
        }

        if ($this->heading !== null && $this->heading !== '') {
            $parts[] = $this->heading;
        }

        return implode(', ', $parts);
    }

    /**
     * @return array<string, int|string|array<string, int|string|null>|null>
     */
    public function toArray(): array
    {
        $data = [
            'subject' => [
                'subject_kind' => $this->subject->subjectKind->value,
                'subject_id' => $this->subject->subjectId,
                'tenant_id' => $this->subject->tenantId,
            ],
            'document_version_id' => $this->documentVersionId,
            'representation_id' => $this->representationId,
            'fragment_id' => $this->fragmentId,
            'navigation_type' => $this->navigationType->value,
            'block_index' => $this->blockIndex,
            'heading' => $this->heading,
            'quote' => $this->quote,
            'char_start' => $this->charStart,
            'char_end' => $this->charEnd,
        ];

        if ($this->navigationType === FragmentNavigationType::VerifiedOriginalPage && $this->originalPage !== null) {
            $data['page'] = $this->originalPage;
        }

        return $data;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;

/**
 * Разрешение ссылок на фрагменты строго в границах `FragmentManifest` (S02, S03, 02.1).
 *
 * Гарантирует:
 * - запрет чужих `fragment_id`;
 * - отклонение второго представления той же версии (`representation_mismatch`);
 * - немедленную остановку при смене `content_hash` того же `representation_id` (`ManifestHashDriftException`);
 * - изоляцию по `SubjectRef` и `document_version_id`;
 * - выдачу `original_page` только при подтверждённой пагинации (иначе `representation_block`).
 */
final readonly class FragmentLocator
{
    public function __construct(
        private FragmentManifest $manifest,
    ) {}

    public function manifest(): FragmentManifest
    {
        return $this->manifest;
    }

    public function verifyContentHash(string $currentContentHash): void
    {
        $this->manifest->assertHashMatches($currentContentHash);
    }

    public function verifyText(string $currentText): void
    {
        $this->manifest->assertHashMatches(hash('sha256', $currentText));
    }

    public function locate(
        string $fragmentId,
        ?int $representationId = null,
        ?string $contentHash = null,
        ?int $documentVersionId = null,
        ?SubjectRef $subject = null,
        ?string $quote = null,
    ): FragmentLocatorResult {
        if ($subject !== null && ! $this->sameSubject($subject)) {
            return FragmentLocatorResult::denied(FragmentLocatorResult::ERROR_SUBJECT_MISMATCH, $fragmentId);
        }

        if ($documentVersionId !== null && $documentVersionId !== $this->manifest->documentVersionId) {
            return FragmentLocatorResult::denied(FragmentLocatorResult::ERROR_VERSION_MISMATCH, $fragmentId);
        }

        if ($representationId !== null && $representationId !== $this->manifest->representationId) {
            return FragmentLocatorResult::denied(FragmentLocatorResult::ERROR_REPRESENTATION_MISMATCH, $fragmentId);
        }

        if ($contentHash !== null) {
            $this->manifest->assertHashMatches($contentHash);
        }

        $part = $this->manifest->part($fragmentId);
        if ($part === null) {
            return FragmentLocatorResult::denied(FragmentLocatorResult::ERROR_UNKNOWN_FRAGMENT, $fragmentId);
        }

        if ($quote !== null && $quote !== '' && ! $this->quoteMatchesPart($quote, $part->text)) {
            return FragmentLocatorResult::denied(FragmentLocatorResult::ERROR_QUOTE_MISMATCH, $fragmentId);
        }

        return FragmentLocatorResult::resolved($part);
    }

    private function sameSubject(SubjectRef $candidate): bool
    {
        return $candidate->subjectKind === $this->manifest->subject->subjectKind
            && $candidate->subjectId === $this->manifest->subject->subjectId
            && $candidate->tenantId === $this->manifest->subject->tenantId;
    }

    private function quoteMatchesPart(string $quote, string $partText): bool
    {
        if (str_contains($partText, $quote)) {
            return true;
        }

        $normalizedQuote = preg_replace('/\s+/u', ' ', trim($quote)) ?? trim($quote);
        $normalizedPart = preg_replace('/\s+/u', ' ', trim($partText)) ?? trim($partText);

        return $normalizedQuote !== '' && str_contains($normalizedPart, $normalizedQuote);
    }
}

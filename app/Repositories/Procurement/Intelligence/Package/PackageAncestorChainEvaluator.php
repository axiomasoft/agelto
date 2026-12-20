<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Package;

use App\Enums\Procurement\Document\DocumentStatus;
use App\Models\Procurement\Document\Document;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Пакетная догрузка предков и проверка всей цепочки вложенности документа
 * с применением действующей политики видимости на каждом переходе (01.1, I9).
 */
final readonly class PackageAncestorChainEvaluator
{
    private const int MAX_ARCHIVE_DEPTH = 10;

    /**
     * @param  Builder<Document>  $documentsScope
     * @param  array<int, Document>  $knownDocsById
     * @return array<int, Document>
     */
    public function loadMissingAncestors(Builder $documentsScope, array $knownDocsById): array
    {
        /** @var array<int, true> $attempted */
        $attempted = [];

        for ($depth = 0; $depth < self::MAX_ARCHIVE_DEPTH; $depth++) {
            /** @var list<int> $missingIds */
            $missingIds = [];

            foreach ($knownDocsById as $doc) {
                $parentId = $doc->parent_document_id;
                if ($parentId !== null && ! isset($knownDocsById[$parentId]) && ! isset($attempted[$parentId])) {
                    $missingIds[] = $parentId;
                    $attempted[$parentId] = true;
                }
            }

            if ($missingIds === []) {
                return $knownDocsById;
            }

            $parents = (clone $documentsScope)
                ->publicPlatform()
                ->whereIn('prc_documents.id', $missingIds)
                ->select([
                    'prc_documents.id',
                    'prc_documents.procurement_id',
                    'prc_documents.platform_id',
                    'prc_documents.title',
                    'prc_documents.status',
                    'prc_documents.current_version_id',
                    'prc_documents.parent_document_id',
                    'prc_documents.deduplicated_by_document_id',
                    'prc_documents.removed_at',
                ])
                ->get();

            foreach ($parents as $parent) {
                $parentId = $this->requireInt($parent->getKey(), 'parent_document.id');
                $knownDocsById[$parentId] = $parent;
            }
        }

        return $knownDocsById;
    }

    /**
     * @param  array<int, Document>  $knownDocsById
     * @param  array<int, array{removed_at: ?string}>  $linksByDocId
     * @param  array<int, array{id: int, document_id: int, parent_version_id: ?int, archive_entry_path: ?string, has_original_blob: bool, has_text_representation: bool, has_any_representation: bool}>  $versionsById
     * @return array{valid: bool, inaccessible: bool, direct_parent_title: ?string}
     */
    public function evaluate(
        Document $document,
        int $procurementId,
        int $platformId,
        array $knownDocsById,
        array $linksByDocId,
        array $versionsById,
    ): array {
        $docId = $this->requireInt($document->getKey(), 'document.id');
        /** @var array<int, true> $visited */
        $visited = [$docId => true];
        $cursor = $document;
        $directParentTitle = null;

        for ($depth = 0; $depth < self::MAX_ARCHIVE_DEPTH; $depth++) {
            $parentId = $cursor->parent_document_id;
            if ($parentId === null) {
                return [
                    'valid' => true,
                    'inaccessible' => false,
                    'direct_parent_title' => $directParentTitle,
                ];
            }

            if (isset($visited[$parentId])) {
                return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
            }
            $visited[$parentId] = true;

            $parent = $knownDocsById[$parentId] ?? null;
            if ($parent === null) {
                return ['valid' => false, 'inaccessible' => true, 'direct_parent_title' => null];
            }

            if ($parent->procurement_id !== $procurementId || $parent->platform_id !== $platformId) {
                return ['valid' => false, 'inaccessible' => true, 'direct_parent_title' => null];
            }

            $parentLinkRemoved = ($linksByDocId[$parentId]['removed_at'] ?? null) !== null;
            if (
                $parent->removed_at !== null
                || $parentLinkRemoved
                || $parent->deduplicated_by_document_id !== null
                || $parent->status === DocumentStatus::DeduplicatedSibling
            ) {
                return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
            }

            $cursorVersionId = $this->nullableInt($cursor->getAttribute('current_version_id'));
            $parentVersionIdOnChild = $cursorVersionId !== null ? ($versionsById[$cursorVersionId]['parent_version_id'] ?? null) : null;
            $parentCurrentVersionId = $this->nullableInt($parent->getAttribute('current_version_id'));

            if ($parentVersionIdOnChild !== null && $parentVersionIdOnChild !== $parentCurrentVersionId) {
                return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
            }

            if ($depth === 0) {
                $directParentTitle = $parent->title;
            }

            $cursor = $parent;
        }

        return ['valid' => false, 'inaccessible' => false, 'direct_parent_title' => null];
    }

    private function requireInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new LogicException("Expected integer for {$field}.");
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}

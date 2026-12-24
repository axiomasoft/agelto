<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Billing;

use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use ControLlm\Contracts\Billing\SpendScopeResolver;

/**
 * Resolves opaque per-document spend scope keys (`doc_ver:<id>`) for ControLlm budget accounting.
 */
final readonly class AgeltoSpendScopeResolver implements SpendScopeResolver
{
    public static function forDocumentVersion(?int $documentVersionId): ?string
    {
        return $documentVersionId !== null && $documentVersionId > 0
            ? DocumentSpendScope::forVersion($documentVersionId)->value
            : null;
    }

    public function resolveScopeKey(mixed $subject): ?string
    {
        if (is_int($subject)) {
            return self::forDocumentVersion($subject);
        }

        if (is_string($subject)) {
            return DocumentSpendScope::parse($subject)?->value;
        }

        if (is_object($subject)) {
            if (property_exists($subject, 'document_version_id') && is_int($subject->document_version_id)) {
                return self::forDocumentVersion($subject->document_version_id);
            }

            if (property_exists($subject, 'documentVersionId') && is_int($subject->documentVersionId)) {
                return self::forDocumentVersion($subject->documentVersionId);
            }
        }

        return null;
    }
}

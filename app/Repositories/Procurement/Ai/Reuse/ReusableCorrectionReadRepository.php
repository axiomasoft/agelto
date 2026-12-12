<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Reuse;

use App\Models\Procurement\Ai\Correction;
use ControLlm\Contracts\Prompts\ReusableCorrectionProvider;

/**
 * Читает переиспользуемые поправки оператора (`prc_ai_corrections.is_reusable = true`)
 * для включения в системную часть промта.
 */
final readonly class ReusableCorrectionReadRepository implements ReusableCorrectionProvider
{
    /**
     * @return list<string>
     */
    public function hintsForDocumentType(string $documentType): array
    {
        $rows = Correction::query()
            ->where('is_reusable', true)
            ->where('document_type', $documentType)
            ->orderBy('id')
            ->get(['field_path', 'hint', 'content']);

        $hints = [];
        $seen = [];

        foreach ($rows as $correction) {
            $text = trim((string) ($correction->hint ?? ''));
            if ($text === '') {
                $text = trim($correction->content);
            }

            if ($text === '') {
                continue;
            }

            $rawFieldPath = $correction->getAttribute('field_path');
            $fieldPath = is_string($rawFieldPath) ? trim($rawFieldPath) : '';
            $formatted = $fieldPath !== '' ? "[{$fieldPath}] {$text}" : $text;

            if (isset($seen[$formatted])) {
                continue;
            }

            $seen[$formatted] = true;
            $hints[] = $formatted;
        }

        return $hints;
    }
}

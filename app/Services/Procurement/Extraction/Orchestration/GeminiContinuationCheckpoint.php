<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

final class GeminiContinuationCheckpoint
{
    /** @return array{account: string, catalog_account_id?: ?string, model: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, scope: string, used_tokens?: ?int} */
    public static function decode(mixed $raw, string $stage): array
    {
        if (! $raw instanceof \stdClass
            || ! is_string($raw->account ?? null) || ! is_string($raw->model ?? null)
            || (property_exists($raw, 'predecessor_id') && $raw->predecessor_id !== null && ! is_string($raw->predecessor_id))
            || (property_exists($raw, 'catalog_account_id') && $raw->catalog_account_id !== null && ! is_string($raw->catalog_account_id))
            || (property_exists($raw, 'used_tokens') && $raw->used_tokens !== null && ! is_int($raw->used_tokens))
            || ! is_string($raw->interaction_id ?? null) || $raw->interaction_id === ''
            || ! is_bool($raw->document_bearing ?? null) || ! is_string($raw->scope ?? null)) {
            throw new \InvalidArgumentException("Invalid {$stage} gemini_continuation checkpoint.");
        }

        $predecessorId = property_exists($raw, 'predecessor_id') && is_string($raw->predecessor_id)
            ? $raw->predecessor_id
            : null;

        $decoded = [
            'account' => $raw->account,
            'model' => $raw->model,
            'predecessor_id' => $predecessorId,
            'interaction_id' => $raw->interaction_id,
            'document_bearing' => $raw->document_bearing,
            'scope' => $raw->scope,
        ];
        if (property_exists($raw, 'catalog_account_id')) {
            $decoded['catalog_account_id'] = is_string($raw->catalog_account_id) ? $raw->catalog_account_id : null;
        }
        if (property_exists($raw, 'used_tokens')) {
            $decoded['used_tokens'] = is_int($raw->used_tokens) ? $raw->used_tokens : null;
        }

        return $decoded;
    }
}

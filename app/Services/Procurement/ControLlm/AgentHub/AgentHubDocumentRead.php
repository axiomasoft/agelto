<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Str;

/** Check the last attempt's evidence only. A reference bundle cannot replace the original. */
final class AgentHubDocumentRead
{
    public static function required(PinnedLlmContext $context): bool
    {
        // ExecutionTargetSnapshot pairs CLI with subscription_quota and API with metered_api.
        return $context->provider === 'agenthub'
            && ($context->options['billing_mode'] ?? $context->billingMode) !== 'metered_api';
    }

    public static function rejection(?string $documentId, mixed $usage): ?string
    {
        if ($documentId === null || ! Str::isUuid($documentId)) {
            return 'missing_document_id';
        }
        if (! is_array($usage) || ! isset($usage['tool_calls_count'])) {
            return 'missing_tool_calls_count';
        }
        $count = $usage['tool_calls_count'];
        if (! is_int($count) || $count < 0) {
            return 'invalid_tool_calls_count';
        }
        if ($count === 0) {
            return 'zero_tool_calls';
        }

        $ids = $usage['read_attachment_ids'] ?? null;
        if ($ids === null) {
            return 'missing_read_attachment_ids';
        }
        if (! is_array($ids) || ! array_is_list($ids)) {
            return 'invalid_read_attachment_ids';
        }
        $seen = [];
        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                return 'invalid_read_attachment_ids';
            }
            $normalized = strtolower($id);
            if (isset($seen[$normalized])) {
                return 'invalid_read_attachment_ids';
            }
            $seen[$normalized] = true;
        }

        return isset($seen[strtolower($documentId)]) ? null : 'document_not_read';
    }
}

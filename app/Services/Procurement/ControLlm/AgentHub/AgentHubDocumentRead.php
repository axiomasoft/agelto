<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Enums\Llm\BillingMode;
use App\Enums\Llm\BuiltinProvider;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Str;

/** Check the last attempt's evidence only, accepting either the raw document or Agelto's confirmed reference bundle. */
final class AgentHubDocumentRead
{
    public static function required(PinnedLlmContext $context): bool
    {
        // ExecutionTargetSnapshot pairs CLI with subscription_quota and API with metered_api.
        return $context->provider === BuiltinProvider::AgentHub->value
            && ($context->options['billing_mode'] ?? $context->billingMode) !== BillingMode::MeteredApi->value;
    }

    /**
     * Resolves reading telemetry from the top-level receipt `usage`, falling back
     * to the last completed attempt's `usage` when top-level evidence is incomplete.
     *
     * @param  array<array-key, mixed>  $remote
     */
    public static function effectiveUsage(array $remote): mixed
    {
        $top = is_array($remote['usage'] ?? null) ? $remote['usage'] : null;
        $attemptUsage = self::lastCompletedAttemptUsage($remote['attempts'] ?? null);

        if ($top === null) {
            return $attemptUsage;
        }

        if ($attemptUsage === null) {
            return $top;
        }

        $hasTopReadIds = array_key_exists('read_attachment_ids', $top) && $top['read_attachment_ids'] !== null;
        $hasTopToolCalls = array_key_exists('tool_calls_count', $top) && $top['tool_calls_count'] !== null;

        if (! $hasTopReadIds && array_key_exists('read_attachment_ids', $attemptUsage) && $attemptUsage['read_attachment_ids'] !== null) {
            $top['read_attachment_ids'] = $attemptUsage['read_attachment_ids'];
        }
        if (! $hasTopToolCalls && array_key_exists('tool_calls_count', $attemptUsage) && $attemptUsage['tool_calls_count'] !== null) {
            $top['tool_calls_count'] = $attemptUsage['tool_calls_count'];
        }

        return $top;
    }

    /**
     * @param  array<array-key, mixed>  $remote
     */
    public static function rejectionFromReceipt(?string $documentId, array $remote, ?string $referenceFileId = null): ?string
    {
        return self::rejection($documentId, self::effectiveUsage($remote), $referenceFileId);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function lastCompletedAttemptUsage(mixed $attempts): ?array
    {
        if (! is_array($attempts) || $attempts === []) {
            return null;
        }

        $reversed = array_reverse($attempts);
        foreach ($reversed as $attempt) {
            if (! is_array($attempt) || ! is_array($attempt['usage'] ?? null)) {
                continue;
            }
            $rawStatus = $attempt['status'] ?? null;
            $status = is_string($rawStatus) ? strtoupper(trim($rawStatus)) : null;
            if ($status !== null && in_array($status, ['SUCCEEDED', 'COMPLETED'], true)) {
                return $attempt['usage'];
            }
        }

        foreach ($reversed as $attempt) {
            if (! is_array($attempt) || ! is_array($attempt['usage'] ?? null)) {
                continue;
            }
            if (($attempt['status'] ?? null) === null) {
                return $attempt['usage'];
            }
        }

        return null;
    }

    public static function rejection(?string $documentId, mixed $usage, ?string $referenceFileId = null): ?string
    {
        if ($documentId === null || ! Str::isUuid($documentId)) {
            return 'missing_document_id';
        }
        if (! is_array($usage)) {
            return 'missing_tool_calls_count';
        }
        $hasToolCallsCount = array_key_exists('tool_calls_count', $usage) && $usage['tool_calls_count'] !== null;
        if ($hasToolCallsCount) {
            $count = $usage['tool_calls_count'];
            if (! is_int($count) || $count < 0) {
                return 'invalid_tool_calls_count';
            }
            if ($count === 0) {
                return 'zero_tool_calls';
            }
        }

        $ids = $usage['read_attachment_ids'] ?? null;
        if ($ids === null) {
            return $hasToolCallsCount ? 'missing_read_attachment_ids' : 'missing_tool_calls_count';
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

        if (isset($seen[strtolower($documentId)])) {
            return null;
        }

        if ($referenceFileId !== null && Str::isUuid($referenceFileId) && isset($seen[strtolower($referenceFileId)])) {
            return null;
        }

        return 'document_not_read';
    }
}

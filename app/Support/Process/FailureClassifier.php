<?php

declare(strict_types=1);

namespace App\Support\Process;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Prepare\DocKitFailure;
use Illuminate\Support\Facades\Context;

/**
 * Диагностический классификатор отказов конвейера.
 *
 * Связывает типизированные перечисления {@see ClassifiedFailure} с scoped Laravel Context
 * внутри одного attempt и нормализует однозначные коды для AttemptFailureRepository.
 */
final class FailureClassifier
{
    public const array CONTEXT_KEYS = [
        'classified_failure',
        'classified_failure_node',
        'classified_failure_recovery',
    ];

    /** @return array{failure_code: string, failure_node: string, failure_recovery: string} */
    public static function describe(ClassifiedFailure $failure): array
    {
        return [
            'failure_code' => FailureNode::code($failure),
            'failure_node' => $failure->node()->value,
            'failure_recovery' => $failure->recovery()->value,
        ];
    }

    /** @return array{failure_code: string, failure_node: string, failure_recovery: string} */
    public static function record(ClassifiedFailure $failure): array
    {
        $described = self::describe($failure);

        try {
            Context::add([
                'classified_failure' => $described['failure_code'],
                'classified_failure_node' => $described['failure_node'],
                'classified_failure_recovery' => $described['failure_recovery'],
            ]);
        } catch (\Throwable) {
            // Диагностика не должна ломать выполнение стадии при отсутствии Context.
        }

        return $described;
    }

    public static function clear(): void
    {
        try {
            Context::forget(self::CONTEXT_KEYS);
        } catch (\Throwable) {
            // Диагностика не должна ломать выполнение стадии при отсутствии Context.
        }
    }

    /** @return array{failure_code: string, failure_node: string, failure_recovery: string}|null */
    public static function current(): ?array
    {
        try {
            $code = Context::get('classified_failure');
            $node = Context::get('classified_failure_node');
            $recovery = Context::get('classified_failure_recovery');
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($code) || ! is_string($node) || ! is_string($recovery)) {
            return null;
        }

        if (FailureNode::tryFrom($node) === null || FailureRecovery::tryFrom($recovery) === null) {
            return null;
        }

        if (preg_match('/^[a-z_]+\.[a-z0-9_]+$/D', $code) !== 1) {
            return null;
        }

        return [
            'failure_code' => $code,
            'failure_node' => $node,
            'failure_recovery' => $recovery,
        ];
    }

    public static function fromCode(string $code): ?ClassifiedFailure
    {
        $parts = explode('.', $code, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$node, $reason] = $parts;

        return match ($node) {
            FailureNode::Llm->value => LlmFailure::tryFrom($reason),
            FailureNode::Estimate->value => EstimatePipelineFailure::tryFrom($reason),
            FailureNode::Prepare->value => DocKitFailure::tryFrom($reason),
            FailureNode::Archive->value => ArchiveViolation::tryFrom($reason),
            FailureNode::DesktopWorker->value => DesktopTaskError::tryFrom($reason),
            default => null,
        };
    }

    public static function fromUnambiguousProcessReason(string $reasonCode): ?ClassifiedFailure
    {
        return LlmFailure::fromProcessReason($reasonCode)
            ?? EstimatePipelineFailure::fromProcessReason($reasonCode);
    }

    /** @return array{failure_code: string, failure_node: string, failure_recovery: string}|null */
    public static function resolveForAttempt(string $reasonCode): ?array
    {
        $current = self::current();
        if ($current !== null) {
            return $current;
        }

        $failure = self::fromCode($reasonCode) ?? self::fromUnambiguousProcessReason($reasonCode);

        return $failure !== null ? self::describe($failure) : null;
    }
}

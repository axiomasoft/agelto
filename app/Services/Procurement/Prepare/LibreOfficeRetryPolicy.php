<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Prepare\ToolFailed;

final class LibreOfficeRetryPolicy
{
    private const array BACKOFF_SECONDS = [30, 120, 600];

    /** Сохраняем вид сбоя без stderr с путями и содержимым документа. */
    public static function diagnostic(ToolFailed $failure): string
    {
        if ($failure->reason !== null) {
            return $failure->reason;
        }

        return match (true) {
            preg_match('/profile|userinstallation|user installation|initialization failed/i', $failure->getMessage()) === 1 => 'profile_error',
            ($failure->exitCode ?? 0) < 0, ($failure->exitCode ?? 0) >= 128 => 'process_crash',
            default => 'conversion_process_failed',
        };
    }

    public static function outcome(ToolFailed $failure, int $previous, DbInstant $now): StageDeferred|StageBlocked
    {
        if ($failure->reason === 'cancelled') {
            return new StageDeferred(DeferralReason::SliceExhausted, new RetryAt($now->value->modify('+1 second')));
        }

        // При таймауте супервизор тоже может завершить процесс через SIGKILL.
        if (in_array($failure->reason, ['memory_limit', 'cpu_limit', 'tmp_limit', 'nproc_limit', 'tool_output_limit', 'tool_stderr_limit'], true)
            || ($failure->reason !== 'page_timeout' && in_array($failure->exitCode, [-9, 137], true))) {
            return new StageBlocked(BlockedReason::ConverterPolicyIncompatible);
        }

        // Ненулевой exit, сбой профиля или отсутствие результата не доказывают дефект документа.
        $delay = self::BACKOFF_SECONDS[$previous] ?? null;
        if ($delay === null) {
            return new StageBlocked(BlockedReason::DeferralLimit);
        }

        return new StageDeferred(DeferralReason::ConverterUnavailable, new RetryAt($now->value->modify("+{$delay} seconds")));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Domain\Enums\ProviderSendDenial;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Admission\DemandWait;
use Proxyma\Domain\Admission\QueueLimits;
use Proxyma\Domain\Execution\RetryAt;

/** Правила допуска провайдера на границе Proxyma и ControLlm. */
final class ProviderAdmissionPolicy
{
    public static function transferMs(QueueLimits $limits, int $requestedMs, int $cleanupMs, string $rejection): int
    {
        if ($requestedMs < 1 || $cleanupMs < 0) {
            throw new AdmissionRejected($rejection);
        }
        // Билет должен покрыть выдачу разрешения, сам запрос и освобождение ресурсов.
        $usable = $limits->ticketTtlMs - $cleanupMs - 1_000;
        if ($usable < 1) {
            throw new AdmissionRejected($rejection);
        }

        return min($requestedMs, $usable);
    }

    /** Удерживать воркер можно только до известного момента снятия ограничения частоты. */
    public static function canWaitInline(DemandWait $wait): bool
    {
        return in_array($wait->reason, ['rate_wait', 'budget_wait'], true);
    }

    /** Просроченный срок нельзя использовать для повтора в тесном цикле. */
    public static function futureWait(DemandWait $wait, \DateTimeImmutable $now): DemandWait
    {
        return $wait->retryAt->isAfter($now)
            ? $wait
            : new DemandWait($wait->reason, new RetryAt($now->modify('+1 second')));
    }

    public static function deferred(DemandWait $wait, \DateTimeImmutable $now): SendClaimResult
    {
        // Пока освобождали резерв, момент повтора мог уже наступить.
        $wait = self::futureWait($wait, $now);
        $denial = match ($wait->reason) {
            'capacity_wait', 'fifo_predecessor', 'fifo_predecessor_wait', 'fifo_skip_bound', 'queue_full' => ProviderSendDenial::CapacityWait,
            'quota_window_wait', 'quota_exhausted' => ProviderSendDenial::Financial,
            'slice_exhausted', 'work_budget_exhausted' => ProviderSendDenial::SliceExhausted,
            default => ProviderSendDenial::RateLimit,
        };

        return new SendClaimResult(null, $denial, $wait->retryAt->value);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Enums\Procurement\Proxy\DemandWaitReason;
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
        return in_array(DemandWaitReason::tryFrom($wait->reason), [DemandWaitReason::RateWait, DemandWaitReason::BudgetWait], true);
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
        $denial = match (DemandWaitReason::tryFrom($wait->reason)) {
            DemandWaitReason::CapacityWait,
            DemandWaitReason::FifoPredecessor,
            DemandWaitReason::FifoPredecessorWait,
            DemandWaitReason::FifoSkipBound,
            DemandWaitReason::QueueFull => ProviderSendDenial::CapacityWait,
            DemandWaitReason::QuotaWindowWait, DemandWaitReason::QuotaExhausted => ProviderSendDenial::Financial,
            DemandWaitReason::SliceExhausted, DemandWaitReason::WorkBudgetExhausted => ProviderSendDenial::SliceExhausted,
            default => ProviderSendDenial::RateLimit,
        };

        return new SendClaimResult(null, $denial, $wait->retryAt->value);
    }
}

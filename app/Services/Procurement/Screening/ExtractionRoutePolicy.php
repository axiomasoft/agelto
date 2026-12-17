<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Exceptions\Procurement\Process\PublicationDeferred;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;

final class ExtractionRoutePolicy
{
    /** Ограничения, для которых SmartTargetResolver может вернуть срок восстановления. */
    private const array TEMPORARY = [
        'account_cooldown', 'target_cooldown', 'quota_group_cooldown',
        'quota_exhausted', 'account_status:quota_exhausted', 'target_unavailable:quota_exhausted',
        'quota_5h_headroom_low', 'quota_7d_headroom_low',
        'account_daily_budget_exceeded', 'global_daily_spend_cap_exceeded', 'ten_min_spend_guard_exceeded',
    ];

    public static function check(
        TargetSelectionRequest $request,
        ResolvedExecutionTarget|AllTargetsExhausted|null $result,
    ): ?ResolvedExecutionTarget {
        if ($result instanceof ResolvedExecutionTarget) {
            return $result;
        }

        // NoRoute не расходует бюджет повторов. Без совместимой цели OCR застрянет навсегда.
        if (($request->requiresRawPdfVision || $request->isScanned) && ! self::canRecover($result)) {
            throw new PublicationBlocked(BlockedReason::PdfExtractionRouteUnavailable);
        }
        if ($result === null) {
            return null;
        }

        throw new PublicationDeferred(
            reason: DeferralReason::NoRoute,
            retryAt: new RetryAt($result->nextRetryAt),
        );
    }

    private static function canRecover(?AllTargetsExhausted $result): bool
    {
        $rejections = $result?->diagnostics['rejections'] ?? [];

        return is_array($rejections) && array_any($rejections, static fn (mixed $rejection): bool => is_array($rejection)
            && in_array($rejection['reason'] ?? null, self::TEMPORARY, true));
    }
}

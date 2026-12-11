<?php

declare(strict_types=1);

namespace App\Notifications;

use ControLlm\Contracts\Events\LlmAlertNotifier;
use Carbon\CarbonImmutable;

/**
 * Telegram notifier for LLM routing exhaustion, Gemini Prepay 402 billing group pauses,
 * 10-minute / daily spend guard pauses, OpenAI billing reconciliation drift, and recoveries.
 */
final readonly class TelegramLlmAlertNotifier implements LlmAlertNotifier
{
    public const string ALL_ROUTES_EXHAUSTED_KEY = 'llm_all_routes_exhausted';

    public const string PREPAY_402_KEY_PREFIX = 'gemini_prepay_402_paused:';

    public function __construct(private PipelineAlert $alerts) {}

    public function notifyAllRoutesExhausted(
        array $accountSummaries,
        int $pendingDocuments,
        ?CarbonImmutable $nextRetryAt,
    ): void {
        $lines = [
            'Событие: llm_all_routes_exhausted (0 доступных целей исполнения).',
            'Ожидающих документов: '.$pendingDocuments,
            'Прогноз авто-восстановления: '.($nextRetryAt?->toIso8601String() ?? 'unknown'),
        ];

        if ($accountSummaries !== []) {
            $lines[] = 'Аккаунты:';
            foreach ($accountSummaries as $summary) {
                $lines[] = '• '.$summary;
            }
        }

        $this->alerts->notifyIncident(
            key: self::ALL_ROUTES_EXHAUSTED_KEY,
            title: 'Все LLM-маршруты исчерпаны (llm_all_routes_exhausted)',
            details: implode("\n", $lines),
            critical: true,
        );
    }

    public function notifyAllRoutesRecovered(string $resolvedLabel, string $modelKey, bool $force = false): void
    {
        $this->alerts->notifyResolved(
            key: self::ALL_ROUTES_EXHAUSTED_KEY,
            title: 'Парсинг смет возобновлён',
            details: sprintf('Активный маршрут восстановлен: %s (%s).', $resolvedLabel, $modelKey),
            force: $force,
        );
    }

    public function notifyBillingGroupPaused(
        string $billingGroupId,
        array $affectedLabels,
        string $reason,
    ): void {
        $details = sprintf(
            "Событие: gemini_prepay_402_paused\nГруппа биллинга: %s\nПричина: %s\nПриостановлены аккаунты: %s",
            $billingGroupId,
            $reason,
            implode(', ', $affectedLabels),
        );

        $this->alerts->notifyIncident(
            key: self::PREPAY_402_KEY_PREFIX.$billingGroupId,
            title: "Остановлена группа Gemini Prepay ({$billingGroupId})",
            details: $details,
            critical: true,
        );
    }

    public function notifyBillingGroupRecovered(
        string $billingGroupId,
        array $recoveredLabels,
        string $topUpUsd,
        string $actor,
    ): void {
        $details = sprintf(
            "Группа биллинга: %s\nПополнение: +$%s (оператор: %s)\nРазблокированы аккаунты: %s",
            $billingGroupId,
            $topUpUsd,
            $actor,
            implode(', ', $recoveredLabels),
        );

        $this->alerts->notifyResolved(
            key: self::PREPAY_402_KEY_PREFIX.$billingGroupId,
            title: "Возобновлена группа {$billingGroupId} после пополнения",
            details: $details,
            force: true,
        );
    }

    public function notifySpendGuardPaused(string $dedupKey, string $title, string $details): void
    {
        $this->alerts->notifyIncident(
            key: $dedupKey,
            title: $title,
            details: $details,
            critical: true,
        );
    }

    public function notifyBillingDriftWarning(
        string $accountId,
        string $accountLabel,
        string $driftPct,
        string $ledgerUsd,
        string $providerUsd,
    ): void {
        $this->alerts->notifyIncident(
            key: "billing_reconcile_drift:{$accountId}",
            title: "Расхождение биллинга OpenAI ({$accountLabel})",
            details: sprintf(
                'Дрейф %s%%: локальный леджер $%s vs OpenAI Costs API $%s.',
                $driftPct,
                $ledgerUsd,
                $providerUsd,
            ),
            critical: false,
        );
    }

    public function notifyLowBalance(
        string $accountId,
        string $accountLabel,
        string $remainingUsd,
        bool $critical,
    ): void {
        $level = $critical ? 'CRITICAL' : 'WARNING';
        $this->alerts->notifyIncident(
            key: "low_balance:{$accountId}:".($critical ? 'critical' : 'warn'),
            title: "[{$level}] Низкий остаток баланса {$accountLabel}",
            details: sprintf('Расчётный остаток депозита: $%s USD.', $remainingUsd),
            critical: $critical,
        );
    }

    public function notifyTopUpRecorded(
        string $accountLabel,
        string $topUpUsd,
        string $actor,
        string $currentStatus,
    ): void {
        $this->alerts->notifyInfo(
            title: "Зафиксировано пополнение баланса {$accountLabel}",
            details: sprintf(
                "Пополнение: +$%s (оператор: %s)\nТекущий статус аккаунта: %s.",
                $topUpUsd,
                $actor,
                $currentStatus,
            ),
        );
    }
}

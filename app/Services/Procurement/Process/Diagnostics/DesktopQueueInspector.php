<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Diagnostics;

use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Repositories\Procurement\BrowseHub\DesktopQueueReadRepository;

/**
 * Read-only диагностика очереди BrowseHub-задач (`bh_tasks` + `prc_browsehub_task_links`) в разрезе `task_kind`,
 * возраста ожидающих/загруженных задач, истёкших аренд и задач терминальных владельцев.
 *
 * @phpstan-type DesktopKindMetrics array{
 *     pending: int,
 *     leased: int,
 *     uploaded: int,
 *     consumed: int,
 *     failed: int,
 *     active_total: int,
 *     oldest_pending_age_seconds: int,
 *     expired_leases: int,
 *     oldest_uploaded_age_seconds: int,
 *     terminal_owner_active: int,
 *     avg_claims_completed: float,
 * }
 * @phpstan-type DesktopQueueReport array{
 *     pending: int,
 *     leased: int,
 *     uploaded: int,
 *     completed: int,
 *     failed: int,
 *     active_total: int,
 *     expired_leases: int,
 *     terminal_owner_active: int,
 *     by_kind: array<string, DesktopKindMetrics>,
 *     coverage_signals: array{observed_unverified_blocks: int, partial_detail_works: int},
 * }
 */
final readonly class DesktopQueueInspector
{
    public function __construct(private DesktopQueueReadRepository $diagnostics = new DesktopQueueReadRepository) {}

    /** @var list<string> */
    private const array KNOWN_KINDS = [TaskKind::Document->value, TaskKind::ListingCsv->value, TaskKind::DetailPart->value];

    /** @return DesktopQueueReport */
    public function inspect(): array
    {
        $byKind = [];
        foreach (self::KNOWN_KINDS as $kind) {
            $byKind[$kind] = self::emptyKindMetrics();
        }

        /** @var list<object{
         *     task_kind: mixed,
         *     pending: mixed,
         *     leased: mixed,
         *     uploaded: mixed,
         *     consumed: mixed,
         *     failed: mixed,
         *     oldest_pending_age_seconds: mixed,
         *     expired_leases: mixed,
         *     oldest_uploaded_age_seconds: mixed,
         *     terminal_owner_active: mixed,
         *     avg_claims_completed: mixed
         * }> $rows */
        $rows = $this->diagnostics->taskMetrics();

        $totals = [
            'pending' => 0,
            'leased' => 0,
            'uploaded' => 0,
            'completed' => 0,
            'failed' => 0,
            'active_total' => 0,
            'expired_leases' => 0,
            'terminal_owner_active' => 0,
        ];

        foreach ($rows as $row) {
            $kind = DiagnosticValues::stringValue($row->task_kind, 'desktop task_kind');
            $pending = DiagnosticValues::integerValue($row->pending, 'desktop pending');
            $leased = DiagnosticValues::integerValue($row->leased, 'desktop leased');
            $uploaded = DiagnosticValues::integerValue($row->uploaded, 'desktop uploaded');
            $consumed = DiagnosticValues::integerValue($row->consumed, 'desktop consumed');
            $failed = DiagnosticValues::integerValue($row->failed, 'desktop failed');
            $expiredLeases = DiagnosticValues::integerValue($row->expired_leases, 'desktop expired_leases');
            $terminalActive = DiagnosticValues::integerValue($row->terminal_owner_active, 'desktop terminal_owner_active');
            $oldestPending = max(0, (int) (is_numeric($row->oldest_pending_age_seconds) ? $row->oldest_pending_age_seconds : 0));
            $oldestUploaded = max(0, (int) (is_numeric($row->oldest_uploaded_age_seconds) ? $row->oldest_uploaded_age_seconds : 0));
            $avgClaims = round((float) (is_numeric($row->avg_claims_completed) ? $row->avg_claims_completed : 0.0), 2);
            $active = $pending + $leased + $uploaded;

            $byKind[$kind] = [
                'pending' => $pending,
                'leased' => $leased,
                'uploaded' => $uploaded,
                'consumed' => $consumed,
                'failed' => $failed,
                'active_total' => $active,
                'oldest_pending_age_seconds' => $oldestPending,
                'expired_leases' => $expiredLeases,
                'oldest_uploaded_age_seconds' => $oldestUploaded,
                'terminal_owner_active' => $terminalActive,
                'avg_claims_completed' => $avgClaims,
            ];

            $totals['pending'] += $pending;
            $totals['leased'] += $leased;
            $totals['uploaded'] += $uploaded;
            $totals['completed'] += $consumed;
            $totals['failed'] += $failed;
            $totals['active_total'] += $active;
            $totals['expired_leases'] += $expiredLeases;
            $totals['terminal_owner_active'] += $terminalActive;
        }

        return [
            ...$totals,
            'by_kind' => $byKind,
            'coverage_signals' => $this->diagnostics->coverageSignals(),
        ];
    }

    /**
     * @param  DesktopQueueReport|null  $report
     * @return array<string, string>
     */
    public function findings(?array $report = null): array
    {
        $report ??= $this->inspect();
        $findings = [];

        if ($report['terminal_owner_active'] > 0) {
            $findings['desktop_terminal_owner_tasks'] = sprintf(
                'В очереди BrowseHub есть %d активных задач с терминальным владельцем prc_process_work (проверьте ReconcileDaemon)',
                $report['terminal_owner_active'],
            );
        }

        foreach ($report['by_kind'] as $kind => $metrics) {
            if ($metrics['oldest_uploaded_age_seconds'] >= 900 && $metrics['uploaded'] > 0) {
                $findings['desktop_stale_uploaded_'.$kind] = sprintf(
                    'Desktop-задачи kind=%s ожидают подтверждения (uploaded=%d, старейшая=%dс)',
                    $kind,
                    $metrics['uploaded'],
                    $metrics['oldest_uploaded_age_seconds'],
                );
            }
        }

        return $findings;
    }

    /** @return DesktopKindMetrics */
    private static function emptyKindMetrics(): array
    {
        return [
            'pending' => 0,
            'leased' => 0,
            'uploaded' => 0,
            'consumed' => 0,
            'failed' => 0,
            'active_total' => 0,
            'oldest_pending_age_seconds' => 0,
            'expired_leases' => 0,
            'oldest_uploaded_age_seconds' => 0,
            'terminal_owner_active' => 0,
            'avg_claims_completed' => 0.0,
        ];
    }
}

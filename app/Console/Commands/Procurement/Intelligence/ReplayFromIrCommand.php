<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Intelligence;

use App\Repositories\Procurement\Intelligence\Ir\ReplayCandidateRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayRegistry;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayReport;
use App\Services\Procurement\Intelligence\Ir\Replay\RegionReplayPublication;
use App\Services\Procurement\Intelligence\Ir\Replay\ScheduleReplayAdapter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Воспроизводимый replay документов из `agelto_intel.intel_document_ir` без повторного скачивания
 * и без обращения к `prc_document_blobs` (IR0.2, S12 §1–§3).
 */
#[Description('Воспроизводимый replay документов из intel_document_ir (document-ir/1) без повторного скачивания')]
#[AsCommand(name: 'intel:replay:from-ir')]
#[Signature('intel:replay:from-ir
        {--scope=all : область replay (estimates|tech_spec|schedule|all, для --publish также contract_draft)}
        {--publish : выполнить локальные работы текущего проверенного плана регионов}
        {--actor-id= : оператор, от имени которого разрешена публикация}
        {--procurement-id= : ограничить одной закупкой (целое > 0)}
        {--kind-hint= : фильтр по kind_hint в outline}
        {--builder-version= : фильтр по builder_version в intel_document_ir}
        {--limit= : максимум кандидатов из prc_document_versions (целое > 0)}
        {--dry-run : только подсчёт и статистика без записей в БД}
        {--json : машинный вывод JSON}')]
final class ReplayFromIrCommand extends Command
{
    private const int MAX_REPORT_REASONS = 500;

    public function handle(
        ReplayCandidateRepository $candidates,
        DocumentIrStore $store,
        IrReplayRegistry $registry,
    ): int {
        try {
            $scope = strtolower(trim((string) ($this->option('scope') ?? IrReplayRegistry::SCOPE_ALL)));
            $actor = $this->parseOptionalPositiveInt('actor-id');
            $procurementId = $this->parseOptionalPositiveInt('procurement-id');
            $limit = $this->parseOptionalPositiveInt('limit');
            $kindHint = $this->parseOptionalString('kind-hint');
            $kindHint = $kindHint !== null ? strtolower($kindHint) : null;
            $builderVersion = $this->parseOptionalString('builder-version');
            $dryRun = (bool) $this->option('dry-run');
            if ($this->option('publish')) {
                if ($procurementId === null || $actor === null || $builderVersion !== null || $kindHint !== null
                    || ! in_array($scope, ['all', 'estimates', 'tech_spec', 'contract_draft'], true)) {
                    throw new InvalidArgumentException('Для --publish укажите одну закупку --procurement-id и оператора --actor-id. Допустимы --scope=all|estimates|tech_spec|contract_draft, --limit, --dry-run и --json.');
                }
                if (! $store->isEnabled() || ! config()->boolean('intel.ir.region_dispatch') || ! RegionReplayPublication::allowed($actor)) {
                    $this->error('Публикация областей недоступна.');

                    return self::FAILURE;
                }
                $result = app(RegionReplayPublication::class)->replay($actor, $procurementId, $scope, $limit ?? PHP_INT_MAX, $dryRun);
                $this->line(json_encode($result, JSON_THROW_ON_ERROR | ($this->option('json') ? 0 : JSON_PRETTY_PRINT)));

                return $result['errors'] === 0 ? self::SUCCESS : self::FAILURE;
            }
            if ($actor !== null) {
                throw new InvalidArgumentException('--actor-id применяется только вместе с --publish.');
            }
            $adapters = $scope === 'schedule' && config()->boolean('intel.ir.schedule_replay')
                ? [new ScheduleReplayAdapter] : $registry->resolve($scope);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        if (! $store->isEnabled()) {
            $this->error('Хранилище IR выключено.');

            return self::FAILURE;
        }
        $takedowns = app(IntelTakedownRepository::class);
        $totalCandidates = 0;
        $processed = 0;
        $skippedOcrLow = 0;
        $skippedRedacted = 0;
        $skippedMissingIr = 0;
        $skippedFiltered = 0;
        $skippedUnmatched = 0;
        $errors = 0;
        $reasons = [];
        $reviews = [];
        $counts = ['nonempty' => 0, 'empty' => 0, 'unavailable' => 0, 'with_gaps' => 0];

        /** @var array<string, int> $scopeProcessed */
        $scopeProcessed = [];
        /** @var array<string, int> $scopeUnmatched */
        $scopeUnmatched = [];
        /** @var array<string, int> $scopeErrors */
        $scopeErrors = [];
        foreach ($adapters as $adapter) {
            $scopeKey = $adapter->scope();
            $scopeProcessed[$scopeKey] = 0;
            $scopeUnmatched[$scopeKey] = 0;
            $scopeErrors[$scopeKey] = 0;
        }

        foreach ($candidates->cursorCandidates($procurementId, $limit) as $candidate) {
            $totalCandidates++;
            if ($takedowns->isTakedownActive($candidate->procurementId, $candidate->versionId)) {
                $skippedRedacted++;

                continue;
            }
            $header = $candidates->findIrHeader($candidate->contentSha256);

            if ($header === null) {
                $skippedMissingIr++;
                $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'skipped_missing_ir', 'missing_ir');

                continue;
            }

            if ($header['redacted_at'] !== null) {
                $skippedRedacted++;
                $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'skipped_redacted', 'redacted_152fz');

                continue;
            }

            if ($header['ocr_quality'] === DocumentIrEnvelope::OCR_LOW) {
                $skippedOcrLow++;
                $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'skipped_ocr_low', 'ocr_low');

                continue;
            }

            if ($builderVersion !== null && $header['builder_version'] !== $builderVersion) {
                $skippedFiltered++;

                continue;
            }

            if ($kindHint !== null && ! $this->outlineHasKindHint($header['outline'], $kindHint)) {
                $skippedFiltered++;

                continue;
            }

            try {
                $envelope = $store->get($candidate->contentSha256);
            } catch (Throwable $exception) {
                $errors++;
                $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'error', $exception::class);

                continue;
            }

            if ($envelope === null) {
                $freshHeader = $candidates->findIrHeader($candidate->contentSha256);
                if ($freshHeader !== null && $freshHeader['redacted_at'] !== null) {
                    $skippedRedacted++;
                    $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'skipped_redacted', 'redacted_152fz');
                } else {
                    $skippedMissingIr++;
                    $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'skipped_missing_ir', 'missing_ir');
                }

                continue;
            }

            $matchedAny = false;
            $errored = false;

            foreach ($adapters as $adapter) {
                $adapterScope = $adapter->scope();

                if (! $adapter->supports($envelope, $candidate)) {
                    $scopeUnmatched[$adapterScope] = ($scopeUnmatched[$adapterScope] ?? 0) + 1;

                    continue;
                }

                try {
                    $outcome = $adapter->replay($envelope, $candidate, $dryRun);
                } catch (Throwable $exception) {
                    $errored = true;
                    $errors++;
                    $scopeErrors[$adapterScope] = ($scopeErrors[$adapterScope] ?? 0) + 1;
                    $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'error', $adapterScope.': '.$exception::class);

                    continue;
                }

                if ($outcome->error) {
                    $errored = true;
                    $errors++;
                    $scopeErrors[$adapterScope] = ($scopeErrors[$adapterScope] ?? 0) + 1;
                    $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'error', "{$adapterScope}: ".($outcome->reason ?? 'adapter_error'));

                    continue;
                }

                if ($outcome->processed) {
                    $review = $outcome->metrics['review'] ?? null;
                    if (is_array($review)) {
                        $bucket = ! is_string($review['digest'] ?? null) ? 'unavailable'
                            : (($review['positions'] ?? 0) > 0 ? 'nonempty' : 'empty');
                        $counts[$bucket]++;
                        $counts['with_gaps'] += (int) (($review['gaps'] ?? 0) > 0);
                        if (count($reviews) < 100) {
                            $reviews[] = ['version_id' => $candidate->versionId, 'review' => $review,
                                'received_regions' => $outcome->metrics['received_regions'] ?? 0,
                                'pending_regions' => $outcome->metrics['pending_regions'] ?? 0];
                        }
                    }
                    $matchedAny = true;
                    $scopeProcessed[$adapterScope] = ($scopeProcessed[$adapterScope] ?? 0) + 1;
                } elseif ($outcome->reason !== null) {
                    $this->recordReason($reasons, $candidate->contentSha256, $candidate->versionId, 'skipped', "{$adapterScope}: {$outcome->reason}");
                }
            }

            if ($matchedAny) {
                $processed++;
            } elseif (! $errored) {
                $skippedUnmatched++;
            }
        }

        $byScope = [];
        foreach ($adapters as $adapter) {
            $scopeKey = $adapter->scope();
            $byScope[$scopeKey] = [
                'processed' => $scopeProcessed[$scopeKey] ?? 0,
                'unmatched' => $scopeUnmatched[$scopeKey] ?? 0,
                'errors' => $scopeErrors[$scopeKey] ?? 0,
            ];
        }

        $report = new IrReplayReport(
            scope: $scope,
            dryRun: $dryRun,
            candidates: $totalCandidates,
            processed: $processed,
            skippedOcrLow: $skippedOcrLow,
            skippedRedacted: $skippedRedacted,
            skippedMissingIr: $skippedMissingIr,
            skippedFiltered: $skippedFiltered,
            skippedUnmatched: $skippedUnmatched,
            errors: $errors,
            byScope: $byScope,
            reasons: $reasons,
        );

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report->toArray() + ['estimate_reviews' => $reviews, 'estimate_counts' => $counts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info(sprintf(
                'scope=%s dry_run=%s candidates=%d processed=%d skipped_ocr_low=%d skipped_redacted=%d skipped_missing_ir=%d skipped_filtered=%d skipped_unmatched=%d errors=%d',
                $report->scope,
                $report->dryRun ? 'true' : 'false',
                $report->candidates,
                $report->processed,
                $report->skippedOcrLow,
                $report->skippedRedacted,
                $report->skippedMissingIr,
                $report->skippedFiltered,
                $report->skippedUnmatched,
                $report->errors,
            ));
        }

        if (! $this->option('json') && isset($scopeProcessed['estimates'])) {
            $this->line(sprintf('estimates nonempty=%d empty=%d unavailable=%d with_gaps=%d',
                $counts['nonempty'], $counts['empty'], $counts['unavailable'], $counts['with_gaps']));
        }

        return $report->errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $outline
     */
    private function outlineHasKindHint(array $outline, string $expected): bool
    {
        foreach ($outline as $entry) {
            $hint = $entry['kind_hint'] ?? null;
            if (is_string($hint) && strtolower(trim($hint)) === $expected) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{content_sha256: string, version_id: int, status: string, reason: string}>  $reasons
     */
    private function recordReason(array &$reasons, string $sha, int $versionId, string $status, string $reason): void
    {
        if (count($reasons) >= self::MAX_REPORT_REASONS) {
            return;
        }

        $reasons[] = [
            'content_sha256' => $sha,
            'version_id' => $versionId,
            'status' => $status,
            'reason' => $reason,
        ];
    }

    private function parseOptionalPositiveInt(string $optionName): ?int
    {
        $raw = $this->option($optionName);
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || preg_match('/^[1-9]\d*$/D', $raw) !== 1 || (string) (int) $raw !== $raw) {
            throw new InvalidArgumentException("Опция --{$optionName} должна быть положительным целым числом.");
        }

        return (int) $raw;
    }

    private function parseOptionalString(string $optionName): ?string
    {
        $raw = $this->option($optionName);
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }
}

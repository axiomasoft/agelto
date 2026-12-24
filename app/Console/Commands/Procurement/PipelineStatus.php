<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Diagnostics\PipelineDiagnosticsRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Read-only снимок документов по стадиям и AI work по шагу и состоянию. Дополнительно
 * показывает причины unprocessable и borderline screening, ожидающий операторского решения.
 * Временные окна не применяются; возраст зависших работ проверяет `process:diagnostics`.
 */
#[Description('Показывает текущее состояние пайплайна документов и AI-анализа по всем стадиям')]
#[AsCommand(name: 'pipeline:status')]
#[Signature('pipeline:status')]
final class PipelineStatus extends Command
{
    public function __construct(private readonly PipelineDiagnosticsRepository $diagnostics)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Пайплайн EST-AI — состояние на '.now()->format('d.m.Y H:i:s'));
        $this->newLine();

        $this->printDocumentsStatus();
        $this->newLine();
        $this->printAnalysesStatus();
        $this->newLine();
        $this->printBlockedAndDeferredBreakdown();
        $this->newLine();
        $this->printUnprocessableBreakdown();
        $this->newLine();
        $this->printBorderlineCount();
        $this->printRuntimeBlockers();

        return self::SUCCESS;
    }

    private function printDocumentsStatus(): void
    {
        $this->line('<fg=yellow>Документы (prc_documents)</>');

        $rows = $this->diagnostics->documentTotals();

        $labels = [
            DocumentStatus::Discovered->value => 'Discovered',
            DocumentStatus::Downloaded->value => 'Downloaded',
            DocumentStatus::Expanded->value => 'Expanded',
            DocumentStatus::Prepared->value => 'Prepared',
            DocumentStatus::DeduplicatedSibling->value => 'DeduplicatedSibling',
            DocumentStatus::Unprocessable->value => 'Unprocessable',
        ];

        $tableRows = [];
        foreach ($labels as $value => $label) {
            $tableRows[] = [$label, $rows->get($value)->total ?? 0];
        }

        $this->table(['Статус', 'Количество'], $tableRows);
    }

    private function printAnalysesStatus(): void
    {
        $this->line('<fg=yellow>Документы и AI work (prc_process_work)</>');

        $rows = $this->diagnostics->stageTotals();

        $groups = [
            StageCode::Download->value => 'Download',
            StageCode::Prepare->value => 'Prepare',
            StageCode::Screening->value => 'Screening',
            StageCode::Extraction->value => 'Extraction',
            StageCode::Publication->value => 'Publication',
        ];

        $statuses = [];
        foreach (WorkState::cases() as $state) {
            $statuses[$state->value] = $state->value;
        }

        $tableRows = [];
        foreach ($groups as $stepValue => $stepLabel) {
            $tableRows[] = ["<fg=cyan>{$stepLabel}</>", ''];

            foreach ($statuses as $statusValue => $statusLabel) {
                $count = $rows
                    ->first(fn ($row): bool => $row->stage === $stepValue && $row->state === $statusValue)
                    ->total ?? 0;

                $tableRows[] = ["  {$statusLabel}", $count];
            }
        }

        $this->table(['Стадия / Статус', 'Количество'], $tableRows);
    }

    /**
     * `last_error` хранит `"unprocessable:{reason}: {detail}"` (единый формат ВСЕХ 4 сайтов
     * записи — `ArchiveStrategy`/`SpreadsheetStrategy`/`ScreeningProcessor`/
     * `ExtractionOrchestrator`); `split_part` вытаскивает токен причины без detail
     * (Postgres допускает `GROUP BY` по алиасу выходной колонки).
     */
    private function printUnprocessableBreakdown(): void
    {
        $rows = $this->diagnostics->unprocessableByReason();

        if ($rows->isEmpty()) {
            $this->line('Unprocessable: 0');

            return;
        }

        $this->line('<fg=yellow>Unprocessable по причине</>');
        $this->table(['Причина', 'Количество'], $rows->map(fn ($row): array => [$row->reason ?: '—', $row->total])->all());
    }

    private function printBorderlineCount(): void
    {
        $count = $this->diagnostics->borderline();

        $this->line("Borderline-скринингов (ждут оператора): {$count}");
    }

    private function printBlockedAndDeferredBreakdown(): void
    {
        $rows = $this->diagnostics->blockedAndDeferred();

        if ($rows->isEmpty()) {
            return;
        }

        $this->line('<fg=yellow>Заблокированные и отложенные работы по причине</>');
        $this->table(
            ['Стадия', 'Состояние', 'Причина', 'Количество'],
            $rows->map(static fn (\stdClass $row): array => [$row->stage, $row->state, $row->reason_code, $row->total])->all(),
        );
    }

    private function printRuntimeBlockers(): void
    {
        $paused = $this->diagnostics->pausedScopes();
        if ($paused !== []) {
            $this->warn('Приостановленные scopes: '.implode(', ', $paused));
        }

        $openPeriods = $this->diagnostics->openPeriods();
        $availablePeriods = $this->diagnostics->availablePeriods();
        $this->line("Активных LLM-бюджетных периодов: {$openPeriods} (с остатком лимита: {$availablePeriods})");
    }
}

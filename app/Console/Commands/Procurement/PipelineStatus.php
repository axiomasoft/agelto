<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

        $rows = Document::query()
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $labels = [
            DocumentStatus::Discovered->value => 'Discovered',
            DocumentStatus::Downloaded->value => 'Downloaded',
            DocumentStatus::Expanded->value => 'Expanded',
            DocumentStatus::Prepared->value => 'Prepared',
            DocumentStatus::Screened->value => 'Screened',
            DocumentStatus::Extracted->value => 'Extracted',
            DocumentStatus::Ignored->value => 'Ignored',
            DocumentStatus::DeduplicatedSibling->value => 'DeduplicatedSibling',
            DocumentStatus::Failed->value => 'Failed',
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

        $rows = DB::table('prc_process_work')->whereIn('stage', ['download', 'prepare', 'screening', 'extraction', 'publication'])
            ->selectRaw('stage, state, count(*) as total')
            ->groupBy('stage', 'state')
            ->get();

        $groups = [
            'download' => 'Download',
            'prepare' => 'Prepare',
            AnalysisStep::Screening->value => 'Screening',
            AnalysisStep::Extraction->value => 'Extraction',
            'publication' => 'Publication',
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
        $rows = Document::query()
            ->where('status', DocumentStatus::Unprocessable->value)
            ->toBase()
            ->selectRaw("split_part(last_error, ':', 2) as reason, count(*) as total")
            ->groupBy('reason')
            ->get();

        if ($rows->isEmpty()) {
            $this->line('Unprocessable: 0');

            return;
        }

        $this->line('<fg=yellow>Unprocessable по причине</>');
        $this->table(['Причина', 'Количество'], $rows->map(fn ($row): array => [$row->reason ?: '—', $row->total])->all());
    }

    private function printBorderlineCount(): void
    {
        $count = Analysis::query()
            ->where('step', AnalysisStep::Screening->value)
            ->whereRaw("result->'decision'->>'reason' = ?", [ScreeningDecisionReason::BorderlineConfidence->value])
            ->count();

        $this->line("Borderline-скринингов (ждут оператора): {$count}");
    }

    private function printBlockedAndDeferredBreakdown(): void
    {
        $rows = DB::table('prc_process_work')
            ->whereIn('stage', ['download', 'prepare', 'screening', 'extraction', 'publication'])
            ->whereIn('state', ['blocked', 'deferred'])
            ->selectRaw("stage, state, COALESCE(reason_code, 'none') as reason_code, count(*) as total")
            ->groupBy('stage', 'state', 'reason_code')
            ->orderByDesc('total')
            ->limit(15)
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $this->line('<fg=yellow>Заблокированные и отложенные работы по причине</>');
        $this->table(
            ['Стадия', 'Состояние', 'Причина', 'Количество'],
            $rows->map(static fn (object $row): array => [$row->stage, $row->state, $row->reason_code, $row->total])->all(),
        );
    }

    private function printRuntimeBlockers(): void
    {
        if (Schema::hasTable('prc_control_scopes')) {
            $paused = DB::table('prc_control_scopes')
                ->where('desired_mode', 'paused')
                ->where(static function (Builder $query): void {
                    $query->where('scope_key', 'system')
                        ->orWhere('scope_key', 'documents')
                        ->orWhere('scope_key', 'like', 'documents:%');
                })
                ->orderBy('scope_key')
                ->pluck('scope_key')
                ->filter(static fn (mixed $v): bool => is_string($v))
                ->values()
                ->all();
            if ($paused !== []) {
                $this->warn('Приостановленные scopes: '.implode(', ', $paused));
            }
        }

        if (Schema::hasTable('llm_budget_periods')) {
            $openPeriods = DB::table('llm_budget_periods')
                ->whereRaw('period_start <= clock_timestamp() AND period_end > clock_timestamp()')
                ->count();
            $availablePeriods = DB::table('llm_budget_periods')
                ->whereRaw('period_start <= clock_timestamp() AND period_end > clock_timestamp() AND (spent + reserved) < cap')
                ->count();
            $this->line("Активных LLM-бюджетных периодов: {$openPeriods} (с остатком лимита: {$availablePeriods})");
        }
    }
}

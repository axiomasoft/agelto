<?php

declare(strict_types=1);

namespace App\Console\Commands\Ops;

use App\Repositories\Llm\LlmAccountReadRepository;
use App\Services\Procurement\Proxyma\Budget\ProxymaBudgetGuard;
use App\Support\Database\SqlRow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Безопасное CLI-управление `pxm_budgets` с корреляционной валидацией («бегунками») и аудитом.
 * Исключает необходимость прямых SQL UPDATE в `pxm_budgets`.
 */
#[AsCommand(name: 'ops:budget')]
final class OpsBudgetCommand extends Command
{
    protected $signature = 'ops:budget
        {action : audit|set|presets}
        {scope? : scope_key из pxm_budgets (для action=set)}
        {--emission-us= : emission_interval_us (микросекунды)}
        {--burst= : burst}
        {--max-inflight= : max_inflight}
        {--preset= : пресет баланса из ops:budget presets}
        {--reason= : обязательная причина изменения для аудита}
        {--dry-run : только валидация без записи в БД}';

    protected $description = 'Аудит и валидируемое изменение бюджетов pxm_budgets с корреляционными ограничениями';

    public function handle(ProxymaBudgetGuard $guard, LlmAccountReadRepository $accounts): int
    {
        $action = trim((string) $this->argument('action'));

        return match ($action) {
            'presets' => $this->showPresets($guard, $accounts),
            'audit' => $this->audit($guard, $accounts),
            'set' => $this->setBudget($guard, $accounts),
            default => $this->invalidAction($action),
        };
    }

    private function showPresets(ProxymaBudgetGuard $guard, LlmAccountReadRepository $accounts): int
    {
        $concurrency = $accounts->maxAgentHubConcurrency();
        $rows = [];
        foreach ($guard->presets($concurrency) as $name => $preset) {
            $rows[] = [
                $name,
                $preset['emission_interval_us'],
                $preset['burst'],
                $preset['max_inflight'],
                $preset['description'],
            ];
        }
        $this->table(['Preset', 'emission_interval_us', 'burst', 'max_inflight', 'Описание'], $rows);

        return self::SUCCESS;
    }

    private function audit(ProxymaBudgetGuard $guard, LlmAccountReadRepository $accounts): int
    {
        $rows = DB::table('pxm_budgets')
            ->select(['scope_key', 'emission_interval_us', 'burst', 'max_inflight'])
            ->orderBy('scope_key')
            ->get();

        $byScope = [];
        foreach ($rows as $row) {
            $record = SqlRow::from($row);
            $byScope[$record->string('scope_key')] = $this->budgetValues($record);
        }

        $concurrency = $accounts->maxAgentHubConcurrency();
        $violations = 0;

        foreach ($byScope as $scopeKey => $budget) {
            $originKey = ProxymaBudgetGuard::originScopeKeyFor($scopeKey);
            $originBudget = $originKey !== null ? ($byScope[$originKey] ?? null) : null;
            $errors = $guard->validate(
                scopeKey: $scopeKey,
                emissionIntervalUs: $budget['emission_interval_us'],
                burst: $budget['burst'],
                maxInflight: $budget['max_inflight'],
                originBudget: $originBudget,
                accountMaxConcurrency: ProxymaBudgetGuard::isLocalScope($scopeKey) ? $concurrency : null,
            );
            foreach ($errors as $error) {
                $this->error($error);
                $violations++;
            }
        }

        if ($violations === 0) {
            $this->info('Аудит pxm_budgets пройден: нарушений корреляции не найдено (проверено записей: '.count($byScope).').');

            return self::SUCCESS;
        }

        $this->warn("Найдено нарушений: {$violations}. Исправьте через: php artisan ops:budget set <scope_key> ... --reason=\"...\"");

        return self::FAILURE;
    }

    private function setBudget(ProxymaBudgetGuard $guard, LlmAccountReadRepository $accounts): int
    {
        $scopeKey = trim((string) $this->argument('scope'));
        $reason = trim((string) $this->option('reason'));
        if ($scopeKey === '') {
            $this->error('Укажите scope_key из pxm_budgets.');

            return self::INVALID;
        }
        if ($reason === '') {
            $this->error('Укажите непустую причину изменения через --reason="..." для аудита.');

            return self::INVALID;
        }

        $existing = DB::table('pxm_budgets')->where('scope_key', $scopeKey)->first();
        if ($existing === null) {
            $this->error("Бюджет с scope_key '{$scopeKey}' не найден в pxm_budgets.");

            return self::FAILURE;
        }

        $before = $this->budgetValues(SqlRow::from($existing));
        $concurrency = ProxymaBudgetGuard::isLocalScope($scopeKey) ? $accounts->maxAgentHubConcurrency() : null;
        $presetName = $this->option('preset');

        if (is_string($presetName) && trim($presetName) !== '') {
            try {
                $preset = $guard->preset(trim($presetName), $concurrency);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::INVALID;
            }
            $emissionUs = $preset['emission_interval_us'];
            $burst = $preset['burst'];
            $maxInflight = $preset['max_inflight'];
        } else {
            $emissionUs = $this->intOption('emission-us', $before['emission_interval_us']);
            $burst = $this->intOption('burst', $before['burst']);
            $maxInflight = $this->intOption('max-inflight', $before['max_inflight']);
        }

        $originKey = ProxymaBudgetGuard::originScopeKeyFor($scopeKey);
        $originRow = $originKey !== null ? DB::table('pxm_budgets')->where('scope_key', $originKey)->first() : null;
        $originBudget = $originRow !== null ? $this->budgetValues(SqlRow::from($originRow)) : null;

        $errors = $guard->validate(
            scopeKey: $scopeKey,
            emissionIntervalUs: $emissionUs,
            burst: $burst,
            maxInflight: $maxInflight,
            originBudget: $originBudget,
            accountMaxConcurrency: $concurrency,
        );

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }

            return self::INVALID;
        }

        if ((bool) $this->option('dry-run')) {
            $this->info("[dry-run] Валидация пройдена для {$scopeKey}: emission_interval_us={$emissionUs}, burst={$burst}, max_inflight={$maxInflight}");

            return self::SUCCESS;
        }

        DB::table('pxm_budgets')
            ->where('scope_key', $scopeKey)
            ->update([
                'emission_interval_us' => $emissionUs,
                'burst' => $burst,
                'max_inflight' => $maxInflight,
                'updated_at' => now(),
            ]);

        Log::info('ops.budget.updated', [
            'scope_key' => $scopeKey,
            'before' => $before,
            'after' => [
                'emission_interval_us' => $emissionUs,
                'burst' => $burst,
                'max_inflight' => $maxInflight,
            ],
            'reason' => $reason,
        ]);

        $this->info("Обновлён бюджет {$scopeKey}: emission_interval_us={$emissionUs}, burst={$burst}, max_inflight={$maxInflight}");

        return self::SUCCESS;
    }

    private function intOption(string $name, int $fallback): int
    {
        $raw = $this->option($name);
        if ($raw === null || $raw === '') {
            return $fallback;
        }

        return (int) $raw;
    }

    /** @return array{emission_interval_us: int, burst: int, max_inflight: int} */
    private function budgetValues(SqlRow $row): array
    {
        return [
            'emission_interval_us' => $row->int('emission_interval_us'),
            'burst' => $row->int('burst'),
            'max_inflight' => $row->int('max_inflight'),
        ];
    }

    private function invalidAction(string $action): int
    {
        $this->error("Неизвестное действие '{$action}'. Допустимо: audit, set, presets.");

        return self::INVALID;
    }
}

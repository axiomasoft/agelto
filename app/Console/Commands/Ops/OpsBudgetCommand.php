<?php

declare(strict_types=1);

namespace App\Console\Commands\Ops;

use App\Services\Procurement\Proxyma\Budget\ProxymaBudgetGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
        {--preset= : пресет баланса (agenthub-local|eis-listing-safe|eis-detail-safe|eis-download-balanced)}
        {--reason= : обязательная причина изменения для аудита}
        {--dry-run : только валидация без записи в БД}';

    protected $description = 'Аудит и валидируемое изменение бюджетов pxm_budgets с корреляционными ограничениями';

    public function handle(ProxymaBudgetGuard $guard): int
    {
        $action = trim((string) $this->argument('action'));

        return match ($action) {
            'presets' => $this->showPresets($guard),
            'audit' => $this->audit($guard),
            'set' => $this->setBudget($guard),
            default => $this->invalidAction($action),
        };
    }

    private function showPresets(ProxymaBudgetGuard $guard): int
    {
        $concurrency = $this->resolveAgentHubConcurrency();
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

    private function audit(ProxymaBudgetGuard $guard): int
    {
        if (! Schema::hasTable('pxm_budgets')) {
            $this->error('Таблица pxm_budgets не найдена.');

            return self::FAILURE;
        }

        $rows = DB::table('pxm_budgets')
            ->select(['scope_key', 'emission_interval_us', 'burst', 'max_inflight'])
            ->orderBy('scope_key')
            ->get();

        $byScope = [];
        foreach ($rows as $row) {
            $byScope[(string) $row->scope_key] = [
                'emission_interval_us' => (int) $row->emission_interval_us,
                'burst' => (int) $row->burst,
                'max_inflight' => (int) $row->max_inflight,
            ];
        }

        $concurrency = $this->resolveAgentHubConcurrency();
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

    private function setBudget(ProxymaBudgetGuard $guard): int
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

        $concurrency = ProxymaBudgetGuard::isLocalScope($scopeKey) ? $this->resolveAgentHubConcurrency() : null;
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
            $emissionUs = $this->intOption('emission-us', (int) $existing->emission_interval_us);
            $burst = $this->intOption('burst', (int) $existing->burst);
            $maxInflight = $this->intOption('max-inflight', (int) $existing->max_inflight);
        }

        $originKey = ProxymaBudgetGuard::originScopeKeyFor($scopeKey);
        $originRow = $originKey !== null ? DB::table('pxm_budgets')->where('scope_key', $originKey)->first() : null;
        $originBudget = $originRow !== null ? [
            'emission_interval_us' => (int) $originRow->emission_interval_us,
            'burst' => (int) $originRow->burst,
            'max_inflight' => (int) $originRow->max_inflight,
        ] : null;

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
            'before' => [
                'emission_interval_us' => (int) $existing->emission_interval_us,
                'burst' => (int) $existing->burst,
                'max_inflight' => (int) $existing->max_inflight,
            ],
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

    private function resolveAgentHubConcurrency(): ?int
    {
        if (! Schema::hasTable('llm_execution_targets') || ! Schema::hasColumn('llm_execution_targets', 'max_concurrency')) {
            return null;
        }

        $max = DB::table('llm_execution_targets')
            ->where('is_active', true)
            ->max('max_concurrency');

        return is_numeric($max) && (int) $max > 0 ? (int) $max : null;
    }

    private function invalidAction(string $action): int
    {
        $this->error("Неизвестное действие '{$action}'. Допустимо: audit, set, presets.");

        return self::INVALID;
    }
}

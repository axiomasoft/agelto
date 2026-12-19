<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Services\Procurement\Analyzers\Estimate\Eval\EvalMetrics;
use Illuminate\Console\Command;

final readonly class LiveEstimateReport
{
    public function __construct(
        private EvalMetrics $evalMetrics,
        private EstimateParseProfile $profiles,
    ) {}

    /**
     * @param  array{uncached_input: int, cached_input: int, output: int, thinking: int}  $usageTotals
     * @param  list<array<string, mixed>>  $extractedEstimates
     * @param  array<string, mixed>|null  $verificationSummary
     */
    public function emitLiveSuccess(
        Command $console,
        string $sourcePath,
        string $format,
        AnalysisProviderConnection $connection,
        array $usageTotals,
        string $totalCost,
        array $extractedEstimates,
        ?string $defaultGoldPath,
        ?array $verificationSummary = null,
    ): int {
        $goldPath = $this->profiles->optionNullableString($console, 'gold') ?? $defaultGoldPath;
        $evalDiff = null;
        if ($goldPath !== null && is_file($goldPath)) {
            $goldRaw = json_decode((string) file_get_contents($goldPath), true);
            /** @var list<array<string, mixed>> $goldEstimates */
            $goldEstimates = is_array($goldRaw) && is_array($goldRaw['estimates'] ?? null) ? array_values(array_filter($goldRaw['estimates'], 'is_array')) : [];
            $evalDiff = $this->evalMetrics->compare($goldEstimates, $extractedEstimates);
        }

        $resultPayload = [
            'mode' => 'live',
            'source' => $sourcePath,
            'format' => $format,
            'provider' => $connection->context->provider,
            'model' => $connection->context->model,
            'usage' => $usageTotals,
            'settled_cost_usd' => $totalCost,
            'estimates' => $extractedEstimates,
            'verification' => $verificationSummary,
            'eval_diff' => $evalDiff,
        ];

        if ($console->option('json')) {
            $console->line(json_encode($resultPayload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }

        $console->info("estimate:parse [live] — settled {$totalCost} USD");
        $console->line('Tokens: uncached='.$usageTotals['uncached_input'].', cached='.$usageTotals['cached_input'].', output='.$usageTotals['output'].', thinking='.$usageTotals['thinking']);
        $console->line('Extracted estimates: '.count($extractedEstimates));
        if ($verificationSummary !== null) {
            $vStatus = is_string($verificationSummary['status'] ?? null) ? $verificationSummary['status'] : 'unknown';
            $vDiags = is_array($verificationSummary['diagnostics'] ?? null) ? count($verificationSummary['diagnostics']) : 0;
            $console->line("Arithmetic verification: {$vStatus} (diagnostics={$vDiags})");
        }
        if ($evalDiff !== null) {
            $console->line('EvalMetrics F1: '.$evalDiff['overall']['f1'].' (row_coverage='.$evalDiff['row_coverage'].')');
        }

        return Command::SUCCESS;
    }
}

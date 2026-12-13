<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Policy;

use App\Settings\AgeltoSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\Casts\FloatListCast;
use App\Settings\DocumentAcquisitionSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\PipelineConcurrencySettings;
use App\Support\Numbers\EstimateBcMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelSettings\Events\SavingSettings;

/**
 * Validates every `AgeltoSettings` instance prior to database persistence,
 * normalizes numeric list payloads, and enforces Horizon worker ceilings.
 */
final readonly class ValidateSavingSettings
{
    public function __construct(private ProcessLaneSettingsSynchronizer $synchronizer) {}

    public function handle(SavingSettings $event): void
    {
        if (! $event->settings instanceof AgeltoSettings) {
            return;
        }

        Validator::make($event->properties->all(), $event->settings::rules())->validate();

        if ($event->settings instanceof EstimateParsingSettings) {
            $this->validateEstimateParsingBounds($event->properties);
            $this->normalizeEstimateParsingProperties($event->properties);
        }

        if ($event->settings instanceof BudgetAndLimitsSettings) {
            $this->validateBudgetBounds($event->properties);
        }

        if ($event->settings instanceof DocumentAcquisitionSettings) {
            $this->validateAcquisitionBounds($event->properties);
        }

        if ($event->settings instanceof PipelineConcurrencySettings) {
            $this->synchronizer->validateAgainstHorizon($event->settings);
        }
    }

    /** @param Collection<string, mixed> $properties */
    private function validateEstimateParsingBounds(Collection $properties): void
    {
        $windowPages = $properties->get('api_window_pages');
        $overlapPages = $properties->get('api_window_overlap_pages');

        if (is_numeric($windowPages) && is_numeric($overlapPages) && (int) $overlapPages >= (int) $windowPages) {
            throw ValidationException::withMessages([
                'api_window_overlap_pages' => [
                    'Перекрытие окон (api_window_overlap_pages) должно быть строго меньше размера окна (api_window_pages).',
                ],
            ]);
        }
    }

    /** @param Collection<string, mixed> $properties */
    private function validateBudgetBounds(Collection $properties): void
    {
        $warn = $properties->get('low_balance_warn_usd');
        $critical = $properties->get('low_balance_critical_usd');

        if (! is_string($warn) || ! is_string($critical)) {
            return;
        }

        $warnNum = EstimateBcMath::parse($warn);
        $criticalNum = EstimateBcMath::parse($critical);
        if ($warnNum !== null && $criticalNum !== null && bccomp($criticalNum, $warnNum, 4) > 0) {
            throw ValidationException::withMessages([
                'low_balance_critical_usd' => [
                    'Критический порог остатка не может превышать порог предупреждения (low_balance_warn_usd).',
                ],
            ]);
        }
    }

    /** @param Collection<string, mixed> $properties */
    private function validateAcquisitionBounds(Collection $properties): void
    {
        $entryMb = $properties->get('archive_max_entry_mb');
        $totalMb = $properties->get('archive_max_total_mb');

        if (is_numeric($entryMb) && is_numeric($totalMb) && (int) $entryMb > (int) $totalMb) {
            throw ValidationException::withMessages([
                'archive_max_entry_mb' => [
                    'Лимит одного файла в архиве не может превышать общий лимит распаковки (archive_max_total_mb).',
                ],
            ]);
        }
    }

    /** @param Collection<string, mixed> $properties */
    private function normalizeEstimateParsingProperties(Collection $properties): void
    {
        $rates = $properties->get('allowed_vat_rates');
        if (! is_array($rates)) {
            return;
        }

        $properties->put('allowed_vat_rates', (new FloatListCast)->set($rates));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Policy;

use App\Settings\AgeltoSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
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
            $this->normalizeEstimateParsingProperties($event->properties);
        }

        if ($event->settings instanceof PipelineConcurrencySettings) {
            $this->synchronizer->validateAgainstHorizon($event->settings);
        }
    }

    /** @param Collection<string, mixed> $properties */
    private function normalizeEstimateParsingProperties(Collection $properties): void
    {
        $rates = $properties->get('allowed_vat_rates');
        if (! is_array($rates)) {
            return;
        }

        $normalized = array_map(
            static fn (mixed $rate): float => is_int($rate) || is_float($rate) || (is_string($rate) && is_numeric($rate))
                ? (float) $rate
                : throw new \InvalidArgumentException('allowed_vat_rates entries must be numeric.'),
            array_values($rates),
        );

        $properties->put('allowed_vat_rates', $normalized);
    }
}

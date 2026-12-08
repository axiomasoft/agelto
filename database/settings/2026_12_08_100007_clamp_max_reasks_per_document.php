<?php

declare(strict_types=1);

use App\Settings\EstimateParsingSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/** Databases seeded with the former default of 2 get the real ceiling of one repair call. */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->update(
            EstimateParsingSettings::group().'.max_reasks_per_document',
            static fn (mixed $value): int => is_int($value)
                ? max(0, min($value, EstimateParsingSettings::MAX_REASKS_PER_DOCUMENT_CEILING))
                : EstimateParsingSettings::MAX_REASKS_PER_DOCUMENT_CEILING,
        );
    }

    public function down(): void {}
};

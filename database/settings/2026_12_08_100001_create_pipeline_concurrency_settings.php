<?php

declare(strict_types=1);

use App\Settings\PipelineConcurrencySettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** @var array<string, mixed> */
    private const array DEFAULTS = [
        'auto_download_enabled' => true,
        'auto_analysis_enabled' => true,
        'download_max_parallel' => 4,
        'prepare_max_parallel' => 3,
        'analysis_max_parallel_documents' => 10,
        'publication_max_parallel' => 2,
        'max_concurrent_windows_per_document' => 2,
        'max_concurrent_candidates_per_document' => 5,
        'feeder_batch_limit' => 25,
    ];

    public function up(): void
    {
        $group = PipelineConcurrencySettings::group();

        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add("{$group}.{$name}", $value);
        }
    }

    public function down(): void
    {
        $group = PipelineConcurrencySettings::group();

        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("{$group}.{$name}");
        }
    }
};

<?php

declare(strict_types=1);

use App\Settings\DocumentAcquisitionSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** @var array<string, mixed> */
    private const array DEFAULTS = [
        'eis_download_transport_mode' => 'http_then_browser_fallback',
        'eis_download_route_profile' => 'eis-download',
        'eis_http_failures_before_browser_fallback' => 3,
        'eis_anubis_immediate_browser_fallback' => true,
        'desktop_download_lease_seconds' => 180,
        'download_max_mb' => 256,
        'archive_max_depth' => 3,
        'archive_max_files' => 200,
        'archive_max_total_mb' => 500,
        'archive_max_entry_mb' => 100,
        'archive_max_ratio' => 100,
        'archive_max_path_length' => 240,
        'prepare_max_ocr_pages' => 300,
        'prepare_ocr_languages' => 'rus+eng',
        'prepare_artifact_max_bytes' => 8388608,
        'prepare_quality_threshold' => 0.10,
        'skip_extensions' => ['sig', 'p7s', 'dwg', 'dxf', 'exe', 'dll', 'lnk'],
        'skip_filename_patterns' => ['desktop.ini', 'Thumbs.db', '.DS_Store', '__MACOSX/*'],
    ];

    public function up(): void
    {
        $group = DocumentAcquisitionSettings::group();

        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add("{$group}.{$name}", $value);
        }
    }

    public function down(): void
    {
        $group = DocumentAcquisitionSettings::group();

        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("{$group}.{$name}");
        }
    }
};

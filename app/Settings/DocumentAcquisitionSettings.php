<?php

declare(strict_types=1);

namespace App\Settings;

use App\Enums\Procurement\Document\DownloadTransportMode;

final class DocumentAcquisitionSettings extends AgeltoSettings
{
    public string $eis_download_transport_mode;

    public string $eis_download_route_profile;

    public int $eis_http_failures_before_browser_fallback;

    public bool $eis_anubis_immediate_browser_fallback;

    public int $desktop_download_lease_seconds;

    public int $download_max_mb;

    public int $archive_max_depth;

    public int $archive_max_files;

    public int $archive_max_total_mb;

    public int $archive_max_entry_mb;

    public int $archive_max_ratio;

    public int $archive_max_path_length;

    public int $prepare_max_ocr_pages;

    public string $prepare_ocr_languages;

    public int $prepare_artifact_max_bytes;

    public float $prepare_quality_threshold;

    /** @var list<string> */
    public array $skip_extensions;

    /** @var list<string> */
    public array $skip_filename_patterns;

    public static function group(): string
    {
        return 'document_acquisition';
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'eis_download_transport_mode' => ['required', 'string', 'in:'.implode(',', array_column(DownloadTransportMode::cases(), 'value'))],
            'eis_download_route_profile' => ['required', 'string', 'min:1', 'max:128'],
            'eis_http_failures_before_browser_fallback' => ['required', 'integer', 'min:1', 'max:10'],
            'eis_anubis_immediate_browser_fallback' => ['required', 'boolean'],
            'desktop_download_lease_seconds' => ['required', 'integer', 'min:60', 'max:600'],
            'download_max_mb' => ['required', 'integer', 'min:10', 'max:1024'],
            'archive_max_depth' => ['required', 'integer', 'min:1', 'max:5'],
            'archive_max_files' => ['required', 'integer', 'min:10', 'max:2000'],
            'archive_max_total_mb' => ['required', 'integer', 'min:50', 'max:2048'],
            'archive_max_entry_mb' => ['required', 'integer', 'min:10', 'max:512'],
            'archive_max_ratio' => ['required', 'integer', 'min:10', 'max:500'],
            'archive_max_path_length' => ['required', 'integer', 'min:64', 'max:1024'],
            'prepare_max_ocr_pages' => ['required', 'integer', 'min:10', 'max:1000'],
            'prepare_ocr_languages' => ['required', 'string', 'min:2', 'max:64'],
            'prepare_artifact_max_bytes' => ['required', 'integer', 'min:1048576', 'max:33554432'],
            'prepare_quality_threshold' => ['required', 'numeric', 'min:0', 'max:1.0'],
            'skip_extensions' => ['present', 'array', 'list'],
            'skip_extensions.*' => ['required', 'string'],
            'skip_filename_patterns' => ['present', 'array', 'list'],
            'skip_filename_patterns.*' => ['required', 'string'],
        ];
    }
}

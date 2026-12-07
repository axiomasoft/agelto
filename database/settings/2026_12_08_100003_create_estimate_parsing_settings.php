<?php

declare(strict_types=1);

use App\Settings\EstimateParsingSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** @var array<string, mixed> */
    private const array DEFAULTS = [
        'screening_preview_head_pages' => 4,
        'screening_preview_tail_pages' => 2,
        'screening_excel_preview_head_rows' => 30,
        'screening_excel_preview_tail_rows' => 25,
        'screening_confidence_low' => 0.40,
        'screening_confidence_high' => 0.75,
        'deterministic_native_enabled' => true,
        'hybrid_excel_mapper_enabled' => true,
        'enable_content_hash_reuse' => true,
        'enable_sibling_format_dedup' => true,
        'api_window_pages' => 10,
        'api_window_overlap_pages' => 1,
        'attached_dialogue_max_pages' => 120,
        'max_estimates_per_document' => 20,
        'pdf_vision_ocr_ratio_threshold' => 0.50,
        'default_vat_rate' => 0.22,
        'allowed_vat_rates' => [0.22, 0.20, 0.10, 0.07, 0.05, 0.00],
        'usn_compensation_nr_share' => '0.1712',
        'usn_compensation_sp_share' => '0.15',
        'usn_input_vat_rate' => '0.22',
        'nr_sp_rate_rounding_mode' => 'auto',
        'line_rounding_tolerance_rub' => '0.02',
        'line_rounding_tolerance_pct' => 0.001,
        'section_tolerance_pct' => 0.0005,
        'legacy_whole_ruble_mode' => false,
        'max_reasks_per_document' => 2,
        'reask_budget_cap_ratio' => 0.35,
    ];

    public function up(): void
    {
        $group = EstimateParsingSettings::group();

        foreach (self::DEFAULTS as $name => $value) {
            $this->migrator->add("{$group}.{$name}", $value);
        }
    }

    public function down(): void
    {
        $group = EstimateParsingSettings::group();

        foreach (array_keys(self::DEFAULTS) as $name) {
            $this->migrator->deleteIfExists("{$group}.{$name}");
        }
    }
};

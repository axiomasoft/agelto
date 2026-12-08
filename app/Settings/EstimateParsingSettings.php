<?php

declare(strict_types=1);

namespace App\Settings;

use App\Settings\Casts\FloatListCast;
use Spatie\LaravelSettings\SettingsCasts\SettingsCast;

final class EstimateParsingSettings extends AgeltoSettings
{
    /**
     * Hard ceiling for max_reasks_per_document: the repair ledger, call ordinals and
     * discovery checkpoints admit exactly one repair call per document.
     */
    public const int MAX_REASKS_PER_DOCUMENT_CEILING = 1;

    public int $screening_preview_head_pages;

    public int $screening_preview_tail_pages;

    public int $screening_excel_preview_head_rows;

    public int $screening_excel_preview_tail_rows;

    public float $screening_confidence_low;

    public float $screening_confidence_high;

    public bool $deterministic_native_enabled;

    public bool $hybrid_excel_mapper_enabled;

    public bool $enable_content_hash_reuse;

    public bool $enable_sibling_format_dedup;

    public int $api_window_pages;

    public int $api_window_overlap_pages;

    public int $attached_dialogue_max_pages;

    public int $max_estimates_per_document;

    public float $pdf_vision_ocr_ratio_threshold;

    public float $default_vat_rate;

    /** @var list<float> */
    public array $allowed_vat_rates;

    public string $usn_compensation_nr_share;

    public string $usn_compensation_sp_share;

    public string $usn_input_vat_rate;

    public string $nr_sp_rate_rounding_mode;

    public string $line_rounding_tolerance_rub;

    public float $line_rounding_tolerance_pct;

    public float $section_tolerance_pct;

    public bool $legacy_whole_ruble_mode;

    public int $max_reasks_per_document;

    public float $reask_budget_cap_ratio;

    public static function group(): string
    {
        return 'estimate_parsing';
    }

    /** @return array<string, class-string<SettingsCast>> */
    public static function casts(): array
    {
        return [
            'allowed_vat_rates' => FloatListCast::class,
        ];
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'screening_preview_head_pages' => ['required', 'integer', 'min:1', 'max:20'],
            'screening_preview_tail_pages' => ['required', 'integer', 'min:0', 'max:10'],
            'screening_excel_preview_head_rows' => ['required', 'integer', 'min:10', 'max:100'],
            'screening_excel_preview_tail_rows' => ['required', 'integer', 'min:5', 'max:100'],
            'screening_confidence_low' => ['required', 'numeric', 'min:0.05', 'max:0.95'],
            'screening_confidence_high' => ['required', 'numeric', 'gt:screening_confidence_low', 'max:0.99'],
            'deterministic_native_enabled' => ['required', 'boolean'],
            'hybrid_excel_mapper_enabled' => ['required', 'boolean'],
            'enable_content_hash_reuse' => ['required', 'boolean'],
            'enable_sibling_format_dedup' => ['required', 'boolean'],
            'api_window_pages' => ['required', 'integer', 'min:3', 'max:30'],
            'api_window_overlap_pages' => ['required', 'integer', 'min:0', 'max:3'],
            'attached_dialogue_max_pages' => ['required', 'integer', 'min:10', 'max:500'],
            'max_estimates_per_document' => ['required', 'integer', 'min:1', 'max:100'],
            'pdf_vision_ocr_ratio_threshold' => ['required', 'numeric', 'min:0.05', 'max:1.0'],
            'default_vat_rate' => ['required', 'numeric', 'min:0', 'max:0.30'],
            'allowed_vat_rates' => ['required', 'array', 'list', 'min:1'],
            'allowed_vat_rates.*' => ['required', 'numeric', 'min:0', 'max:0.30'],
            'usn_compensation_nr_share' => ['required', 'string', 'regex:/^0\.\d{1,6}$/'],
            'usn_compensation_sp_share' => ['required', 'string', 'regex:/^0\.\d{1,6}$/'],
            'usn_input_vat_rate' => ['required', 'string', 'regex:/^0\.\d{1,4}$/'],
            'nr_sp_rate_rounding_mode' => ['required', 'string', 'in:auto,integer,two_decimals,unrounded'],
            'line_rounding_tolerance_rub' => ['required', 'string', 'regex:/^\d+(\.\d{1,4})?$/'],
            'line_rounding_tolerance_pct' => ['required', 'numeric', 'min:0', 'max:0.05'],
            'section_tolerance_pct' => ['required', 'numeric', 'min:0', 'max:0.05'],
            'legacy_whole_ruble_mode' => ['required', 'boolean'],
            'max_reasks_per_document' => ['required', 'integer', 'min:0', 'max:'.self::MAX_REASKS_PER_DOCUMENT_CEILING],
            'reask_budget_cap_ratio' => ['required', 'numeric', 'min:0', 'max:1.0'],
        ];
    }
}

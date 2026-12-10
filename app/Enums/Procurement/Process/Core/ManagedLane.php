<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Core;

use App\Settings\PipelineConcurrencySettings;

/** Process lanes whose capacity follows a PipelineConcurrencySettings property. */
enum ManagedLane: string
{
    case Download = 'download';
    case Prepare = 'prepare';
    case Analysis = 'analysis';
    case AnalysisScreening = 'analysis.screening';
    case AnalysisExtraction = 'analysis.extraction';
    case Publication = 'publication';

    /** Settings property that sets this lane's running capacity. */
    public function settingsProperty(): string
    {
        return match ($this) {
            self::Download => 'download_max_parallel',
            self::Prepare => 'prepare_max_parallel',
            self::Analysis, self::AnalysisScreening => 'analysis_max_parallel_documents',
            self::AnalysisExtraction => 'extraction_max_parallel_documents',
            self::Publication => 'publication_max_parallel',
        };
    }

    public function maxOutstanding(PipelineConcurrencySettings $settings): int
    {
        $default = $this->maxRunning($settings) * 2;

        return $this === self::Download ? max($default, $settings->download_queue_depth) : $default;
    }

    public function lowWatermark(PipelineConcurrencySettings $settings): int
    {
        if ($this === self::Download && $settings->download_queue_depth > 0) {
            return $this->maxOutstanding($settings) - 1;
        }

        return $this->maxRunning($settings);
    }

    public function maxRunning(PipelineConcurrencySettings $settings): int
    {
        return match ($this) {
            self::Download => $settings->download_max_parallel,
            self::Prepare => $settings->prepare_max_parallel,
            self::Analysis, self::AnalysisScreening => $settings->analysis_max_parallel_documents,
            self::AnalysisExtraction => min($settings->analysis_max_parallel_documents, $settings->extraction_max_parallel_documents),
            self::Publication => $settings->publication_max_parallel,
        };
    }
}

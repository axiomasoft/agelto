<?php

declare(strict_types=1);

namespace App\Settings;

final class PipelineConcurrencySettings extends AgeltoSettings
{
    public bool $auto_download_enabled;

    public bool $auto_analysis_enabled;

    public int $download_max_parallel;

    public int $download_queue_depth;

    public int $prepare_max_parallel;

    public int $analysis_max_parallel_documents;

    public int $extraction_max_parallel_documents;

    public int $publication_max_parallel;

    public int $max_concurrent_windows_per_document;

    public int $max_concurrent_candidates_per_document;

    public int $feeder_batch_limit;

    public static function group(): string
    {
        return 'pipeline_concurrency';
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'auto_download_enabled' => ['required', 'boolean'],
            'auto_analysis_enabled' => ['required', 'boolean'],
            'download_max_parallel' => ['required', 'integer', 'min:1', 'max:16'],
            'download_queue_depth' => ['required', 'integer', 'min:0', 'max:100'],
            'prepare_max_parallel' => ['required', 'integer', 'min:1', 'max:12'],
            'analysis_max_parallel_documents' => ['required', 'integer', 'min:1', 'max:50'],
            'extraction_max_parallel_documents' => ['required', 'integer', 'min:1', 'max:32'],
            'publication_max_parallel' => ['required', 'integer', 'min:1', 'max:8'],
            'max_concurrent_windows_per_document' => ['required', 'integer', 'min:1', 'max:8'],
            'max_concurrent_candidates_per_document' => ['required', 'integer', 'min:1', 'max:10'],
            'feeder_batch_limit' => ['required', 'integer', 'min:5', 'max:200'],
        ];
    }
}

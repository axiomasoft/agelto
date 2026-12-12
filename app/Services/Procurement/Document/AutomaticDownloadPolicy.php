<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Settings\PipelineConcurrencySettings;
use Exception;
use Psr\Log\LoggerInterface;

final readonly class AutomaticDownloadPolicy
{
    public function __construct(private LoggerInterface $logger, private DocumentAccessReadRepository $reads = new DocumentAccessReadRepository) {}

    public function enabled(): bool
    {
        return $this->settings() !== null;
    }

    /** Bound source acquisition independently of polling frequency and download queue depth. */
    public function initialDemandLimit(): int
    {
        $settings = $this->settings();

        return $settings === null ? 0 : max(0, min(4, $settings->download_max_parallel,
            $settings->analysis_max_parallel_documents, $settings->feeder_batch_limit));
    }

    private function settings(): ?PipelineConcurrencySettings
    {
        try {
            // Resolve on each check so a later reconciliation can observe recovery.
            $settings = app(PipelineConcurrencySettings::class);

            return $settings->auto_download_enabled && $settings->auto_analysis_enabled
                && $this->reads->automaticDownloadEnabled() ? $settings : null;
        } catch (Exception $error) {
            $this->logger->warning('documents.automatic_download.settings_unavailable', [
                'exception_class' => $error::class,
            ]);

            return null;
        }
    }
}

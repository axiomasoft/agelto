<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Settings\PipelineConcurrencySettings;
use Exception;
use Psr\Log\LoggerInterface;

final readonly class AutomaticDownloadPolicy
{
    /** Cap primary transfers independently of lane size so the prepare/screening buffer cannot fund more downloads. */
    public const int INITIAL_TRANSFER_CAP = 4;

    public function __construct(private LoggerInterface $logger, private DocumentAccessReadRepository $reads = new DocumentAccessReadRepository) {}

    public function enabled(): bool
    {
        return $this->settings() !== null;
    }

    /** Extra slots for current versions in prepare/screening, never extra transfers. */
    public static function sourceBuffer(): int
    {
        $buffer = config()->integer('documents.backpressure.initial_source_buffer');
        if ($buffer < 0 || $buffer > 50) {
            throw new \InvalidArgumentException('Invalid documents.backpressure.initial_source_buffer');
        }

        return $buffer;
    }

    /** Bound source acquisition independently of polling frequency and download queue depth. */
    public function initialDemandLimit(bool $manual = false): int
    {
        $settings = $this->settings($manual);

        return $settings === null ? 0 : max(0, min(min(self::INITIAL_TRANSFER_CAP, $settings->download_max_parallel) + self::sourceBuffer(),
            $settings->analysis_max_parallel_documents, $settings->feeder_batch_limit));
    }

    private function settings(bool $manual = false): ?PipelineConcurrencySettings
    {
        try {
            // Resolve on each check so a later reconciliation can observe recovery.
            $settings = app(PipelineConcurrencySettings::class);

            // Operator requests share all capacity limits even when automatic analysis is off.
            if ($manual) {
                return $settings;
            }

            return $settings->auto_analysis_enabled
                && $this->reads->automaticDownloadEnabled() ? $settings : null;
        } catch (Exception $error) {
            $this->logger->warning('documents.automatic_download.settings_unavailable', [
                'exception_class' => $error::class,
            ]);

            return null;
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Settings\PipelineConcurrencySettings;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final readonly class AutomaticDownloadPolicy
{
    public function __construct(private LoggerInterface $logger) {}

    public function enabled(): bool
    {
        try {
            // Resolve on each check so a later reconciliation can observe recovery.
            return app(PipelineConcurrencySettings::class)->auto_download_enabled;
        } catch (MissingSettings|QueryException $error) {
            $this->logger->warning('documents.automatic_download.settings_unavailable', [
                'exception_class' => $error::class,
            ]);

            return false;
        }
    }
}

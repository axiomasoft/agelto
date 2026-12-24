<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Services\Procurement\Document\Download\FilestoreJsonErrorDetector;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use BrowseHub\Contracts\Challenges\PayloadValidator;
use BrowseHub\Domain\Dto\PayloadValidationResult;
use BrowseHub\Errors\BrowseHubErrorCode;
use BrowseHub\Infrastructure\Eloquent\Task;
use Override;

/**
 * Validates leading 8 KiB upload prefixes against Agelto's platform challenge detectors and HTML guards.
 */
final readonly class AgeltoPayloadValidator implements PayloadValidator
{
    public function __construct(private PlatformChallengeResolver $challenges) {}

    #[Override]
    public function validate(Task $task, string $prefix, string $detectedMime, bool $allowHtml): PayloadValidationResult
    {
        if ($prefix === '') {
            return PayloadValidationResult::rejected(
                BrowseHubErrorCode::UpstreamEmptyBody->wireCode(),
                'Empty upload payload.',
                'empty_body',
            );
        }

        $source = $task->namespace ?? $task->challenge_profile_key;
        $platform = is_string($source) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $source) === 1
            ? new PlatformCode($source)
            : null;

        if (! $allowHtml) {
            $baseMime = strtolower(trim(explode(';', $detectedMime)[0]));
            if (in_array($baseMime, ['text/html', 'application/xhtml+xml'], true)) {
                return PayloadValidationResult::rejected(
                    BrowseHubErrorCode::ChallengeOrHtmlPayload->wireCode(),
                    'Unexpected HTML payload rejected.',
                    'unexpected_html',
                );
            }

            $normalizedPrefix = str_starts_with($prefix, "\xEF\xBB\xBF") ? substr($prefix, 3) : $prefix;
            if (preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $normalizedPrefix) === 1) {
                return PayloadValidationResult::rejected(
                    BrowseHubErrorCode::ChallengeOrHtmlPayload->wireCode(),
                    'Unexpected HTML markup rejected.',
                    'unexpected_html',
                );
            }
        }

        if ($this->challenges->isChallengeHtml($prefix, $platform)) {
            return PayloadValidationResult::rejected(
                BrowseHubErrorCode::ChallengeBlocked->wireCode(),
                'Target blocked by challenge gate.',
                'challenge_required',
            );
        }

        // Для крупных HTML-карточек (>8 KiB) маркеры валидной карточки могут лежать за пределами префикса;
        // широкую проверку transient-текста («Регламентные работы» и т.п.) выполняет полный разбор после декодирования.
        $isTruncatedAllowedHtml = $allowHtml && strlen($prefix) >= 8192;
        if (! $isTruncatedAllowedHtml && $this->challenges->isTransientErrorHtml($prefix, $platform)) {
            return PayloadValidationResult::rejected(
                BrowseHubErrorCode::UpstreamErrorPage->wireCode(),
                'Upstream error page rejected.',
                DesktopTaskError::UpstreamErrorPage->value,
            );
        }

        if (in_array($task->consumer_key, [TaskKind::ListingCsv->consumerKey(), TaskKind::DetailPart->consumerKey()], true) && str_contains($prefix, "\0")) {
            return PayloadValidationResult::rejected(
                DesktopTaskError::InvalidCsvPayload->value,
                'Binary payload rejected for text acquisition task.',
                'invalid_text_payload',
            );
        }

        $filestoreError = FilestoreJsonErrorDetector::detect($prefix, $detectedMime);
        if ($filestoreError !== null) {
            return PayloadValidationResult::rejected(
                BrowseHubErrorCode::UpstreamErrorPage->wireCode(),
                'EIS filestore JSON error payload rejected.',
                $filestoreError['reasonCode'],
            );
        }

        return PayloadValidationResult::ok();
    }
}

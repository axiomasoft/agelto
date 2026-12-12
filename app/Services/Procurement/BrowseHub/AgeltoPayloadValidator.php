<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Dto\Procurement\Platform\Identity\PlatformCode;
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

            if (preg_match('/^\s*(?:<!doctype\s+html|<html|<head|<body|<form)\b/i', $prefix) === 1) {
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

        if ($this->challenges->isTransientErrorHtml($prefix, $platform)) {
            return PayloadValidationResult::rejected(
                BrowseHubErrorCode::UpstreamErrorPage->wireCode(),
                'Upstream error page rejected.',
                'upstream_error_page',
            );
        }

        if (in_array($task->consumer_key, ['agelto:listing_csv', 'agelto:detail_part'], true) && str_contains($prefix, "\0")) {
            return PayloadValidationResult::rejected(
                'invalid_csv_payload',
                'Binary payload rejected for text acquisition task.',
                'invalid_text_payload',
            );
        }

        return PayloadValidationResult::ok();
    }
}

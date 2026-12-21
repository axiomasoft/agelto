<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;

/**
 * Известные коды отказа задач desktop-worker (`prc_desktop_download_tasks.error_code`).
 *
 * Воркер присылает свой признак `retryable`, но старые сборки помечают повторяемым и
 * превышение `max_bytes`, и HTTP 404: постоянный отказ сервер не переочередит.
 * Неизвестный код (новый воркер, `http_5xx`) считается временным, чтобы не терять задачи.
 */
enum DesktopTaskError: string implements ClassifiedFailure
{
    // Постоянные: повтор скачает те же байты или упрётся в ту же политику.
    case MaxBytesExceeded = 'max_bytes_exceeded';
    case PayloadTooLarge = 'payload_too_large';
    case RedirectDisallowed = 'redirect_disallowed';
    case ProtectQuarantined = 'protect_quarantined';
    case Http404 = 'http_404';
    case Http410 = 'http_410';
    case LeaseAttemptsExhausted = 'lease_attempts_exhausted';
    case LeaseExpired = 'lease_expired';
    case OwnerTerminal = 'owner_terminal';
    case SupersededReading = 'superseded_reading';

    // Антибот и ограничение частоты: повтор только после паузы.
    case AnubisBlocked = 'anubis_blocked';
    case AnubisOrHtmlPayload = 'anubis_or_html_payload';
    case AntibotBlocked = 'antibot_blocked';
    case AntibotOrHtmlPayload = 'antibot_or_html_payload';
    case ChallengeBlocked = 'challenge_blocked';
    case ChallengeOrHtmlPayload = 'challenge_or_html_payload';
    case Http403 = 'http_403';
    case Http429 = 'http_429';

    // Временные: сбой браузера, сети, холодный кэш, неожиданный формат ответа.
    case SourceUnavailable = 'source_unavailable';
    case VarnishEmpty = 'varnish_empty';
    case UpstreamErrorPage = 'upstream_error_page';
    case UpstreamEmptyBody = 'upstream_empty_body';
    case InvalidCsvPayload = 'invalid_csv_payload';
    case FilestoreJsonError = 'filestore_json_error';

    public function node(): FailureNode
    {
        return FailureNode::DesktopWorker;
    }

    public function recovery(): FailureRecovery
    {
        return match ($this) {
            self::MaxBytesExceeded, self::PayloadTooLarge, self::RedirectDisallowed, self::ProtectQuarantined, self::Http404, self::Http410,
            self::LeaseAttemptsExhausted, self::LeaseExpired, self::OwnerTerminal, self::SupersededReading => FailureRecovery::Permanent,
            self::AnubisBlocked, self::AnubisOrHtmlPayload, self::AntibotBlocked, self::AntibotOrHtmlPayload,
            self::ChallengeBlocked, self::ChallengeOrHtmlPayload,
            self::Http403, self::Http429 => FailureRecovery::RetryAfterPause,
            self::SourceUnavailable, self::VarnishEmpty, self::UpstreamErrorPage, self::UpstreamEmptyBody,
            self::InvalidCsvPayload, self::FilestoreJsonError => FailureRecovery::Retry,
        };
    }

    public static function recoveryOf(string $errorCode): FailureRecovery
    {
        return self::tryFrom($errorCode)?->recovery() ?? FailureRecovery::Retry;
    }

    /** Признак воркера учитывается только для кодов, которые сервер не считает постоянными. */
    public static function shouldRequeue(string $errorCode, bool $workerRetryable): bool
    {
        return $workerRetryable && self::recoveryOf($errorCode)->retryable();
    }
}

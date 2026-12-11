<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

/**
 * Класс отказа задачи desktop-worker по её `error_code`.
 *
 * Единый словарь для сервера: воркер присылает свой признак `retryable`, но старые
 * версии воркера помечают повторяемым и превышение `max_bytes`, и HTTP 404.
 * Постоянный отказ сервер не переочередит независимо от этого признака.
 */
enum DesktopTaskFailureClass: string
{
    /** Повтор даст тот же результат: размер, политика, отсутствующий документ. */
    case Permanent = 'permanent';

    /** Антибот или ограничение частоты: повтор допустим, но с паузой. */
    case RateLimited = 'rate_limited';

    /** Сеть, сбой браузера, обрыв загрузки: повтор на следующей аренде. */
    case Transient = 'transient';

    private const array PERMANENT_CODES = [
        'max_bytes_exceeded',
        'redirect_disallowed',
        'protect_quarantined',
        'http_404',
        'http_410',
        'lease_attempts_exhausted',
    ];

    private const array RATE_LIMITED_CODES = [
        'anubis_blocked',
        'anubis_or_html_payload',
        'antibot_blocked',
        'antibot_or_html_payload',
        'http_403',
        'http_429',
    ];

    public static function of(string $errorCode): self
    {
        return match (true) {
            in_array($errorCode, self::PERMANENT_CODES, true) => self::Permanent,
            in_array($errorCode, self::RATE_LIMITED_CODES, true) => self::RateLimited,
            default => self::Transient,
        };
    }

    /** Признак воркера учитывается только для кодов, которые сервер не считает постоянными. */
    public static function shouldRequeue(string $errorCode, bool $workerRetryable): bool
    {
        return $workerRetryable && self::of($errorCode) !== self::Permanent;
    }
}

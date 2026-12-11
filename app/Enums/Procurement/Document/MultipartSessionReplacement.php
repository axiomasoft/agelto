<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

/** Почему multipart/start заменил сохранённую сессию прямой загрузки новой. */
enum MultipartSessionReplacement: string
{
    /** Подписи частей истекли, аренда той же попытки ещё активна. */
    case Expired = 'expired';
    /** Задача переарендована: сессия прошлой попытки больше не принадлежит станции. */
    case LeaseAttemptChanged = 'lease_attempt_changed';
}

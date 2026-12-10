<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Process;

/**
 * Временная недоступность чтения политики/словаря из БД (QueryException),
 * отличная от штатного отсутствия настроек при первом развёртывании (MissingSettings).
 */
final class PolicyUnavailableException extends \RuntimeException {}

<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Governance;

enum DaemonErrorCode: string
{
    case DatabaseUnavailable = 'database_unavailable';
    case TickFailed = 'tick_failed';
    case OutboxQuarantined = 'outbox_quarantined';
    case RedisPublishFailed = 'redis_publish_failed';
    case ReconcileCategoryFailed = 'reconcile_category_failed';
}

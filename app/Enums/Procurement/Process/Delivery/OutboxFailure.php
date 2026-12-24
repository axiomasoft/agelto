<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Delivery;

enum OutboxFailure: string
{
    case RelayStopped = 'relay_stopped';
    case RelayQuarantineFailed = 'relay_quarantine_failed';
    case RelayRouteFailed = 'relay_route_failed';
    case RedisPublishFailed = 'redis_publish_failed';
    case RelayMarkFailed = 'relay_mark_failed';
    case ProjectStopped = 'project_stopped';
    case ProjectionApplyFailed = 'projection_apply_failed';
    case ProjectionMaintenance = 'projection_maintenance';
    case FeedStopped = 'feed_stopped';
    case FeedTickFailed = 'feed_tick_failed';
}

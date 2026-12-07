<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Contracts;

use Closure;

/**
 * Optional extension of ReconcileCategory for categories performing bounded external/S3 I/O
 * that must renew the daemon heartbeat between items to prevent false DaemonHealth::Down.
 */
interface HeartbeatReconcileCategory extends ReconcileCategory
{
    /**
     * @param  (Closure(): void)|null  $heartbeat
     */
    public function reconcileWithHeartbeat(?Closure $heartbeat = null): int;
}

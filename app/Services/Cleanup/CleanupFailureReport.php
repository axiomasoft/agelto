<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Throwable;

final class CleanupFailureReport
{
    public static function record(string $handler, Throwable $error, ?ProcessUuid $blobId = null): void
    {
        $frame = null;
        $prefix = app_path().DIRECTORY_SEPARATOR;
        foreach ([['file' => $error->getFile(), 'line' => $error->getLine()], ...$error->getTrace()] as $entry) {
            if (isset($entry['file'], $entry['line']) && str_starts_with($entry['file'], $prefix)) {
                $frame = substr($entry['file'], strlen($prefix)).':'.$entry['line'];
                break;
            }
        }

        // Разрешённые сообщения вместо SQL, параметров исключения, путей и содержимого объектов.
        $message = match (true) {
            $error instanceof ToolCleanupUnconfirmed => $error->reason->value,
            $error instanceof AuthorizationDenied => 'permission_denied',
            $error instanceof QueryException => 'database_error',
            $error->getMessage() === 'Document deletion was not confirmed.' => 'deletion_unconfirmed',
            $error->getMessage() === 'Document representation eviction is disabled.' => 'eviction_disabled',
            default => 'unknown',
        };
        Log::error('cleanup.handler_failed', [
            'handler' => $handler, 'exception_class' => $error::class, 'message' => $message, 'frame' => $frame,
            ...($error instanceof ToolCleanupUnconfirmed ? [
                'reason' => $error->reason->value,
                'blob_id' => $blobId?->value,
                'supervisor_pid' => $error->supervisorPid,
                'marker_age_ms' => $error->markerAgeMs,
            ] : []),
            'fingerprint' => hash('sha256', implode('|', [$handler, $error::class, $message, $frame, $error->getCode()])),
        ]);
    }
}

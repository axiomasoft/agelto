<?php

declare(strict_types=1);

namespace App\Support\Telemetry;

use Illuminate\Log\Logger;
use Monolog\Handler\FallbackGroupHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Logger as MonologLogger;

/** CLI и воркер могут работать под разными UID. Оба выхода получают уже очищенную запись. */
final class DailyLogFallback
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! $monolog instanceof MonologLogger) {
            return;
        }

        $handlers = $monolog->getHandlers();
        foreach ($handlers as $index => $file) {
            if ($file instanceof RotatingFileHandler) {
                $stderr = new StreamHandler('php://stderr', $file->getLevel());
                $stderr->setFormatter($file->getFormatter());
                $handlers[$index] = new FallbackGroupHandler([$file, $stderr]);
            }
        }
        $monolog->setHandlers($handlers);
    }
}

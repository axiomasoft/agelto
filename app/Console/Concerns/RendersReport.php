<?php

declare(strict_types=1);

namespace App\Console\Concerns;

use App\Exceptions\Procurement\UnknownReportFormat;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Общие операции console reports: проверка `--format=json|md`, JSON rendering
 * и запись `--out` по пути относительно репозитория.
 */
trait RendersReport
{
    /**
     * @throws UnknownReportFormat
     */
    private function guardFormat(string $format): void
    {
        if (! in_array($format, ['json', 'md'], true)) {
            throw new UnknownReportFormat($format);
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function renderJson(array $report): string
    {
        return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private function writeArtifact(?string $out, string $rendered): void
    {
        if ($out === null) {
            return;
        }

        $path = base_path($out);
        File::ensureDirectoryExists(dirname($path));
        if (file_put_contents($path, $rendered) === false) {
            throw new RuntimeException(sprintf('Не удалось записать отчёт в %s.', $path));
        }
    }
}

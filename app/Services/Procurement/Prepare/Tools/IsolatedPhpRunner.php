<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Process\Execution\ExecutionContext;

/**
 * Единый исполнитель изолированных PHP-подпроцессов поверх {@see BoundedToolProcess}:
 * общие флаги безопасности (`allow_url_fopen=0`), лимит памяти, read-only каталоги
 * и безопасное чтение JSON-ответа из выходного файла.
 */
final readonly class IsolatedPhpRunner
{
    public function __construct(
        private BoundedToolProcess $tools = new BoundedToolProcess,
    ) {}

    /**
     * @param  list<string>  $arguments
     * @param  list<string>  $extraRoDirs
     */
    public function run(
        string $script,
        array $arguments,
        string $directory,
        float $deadline,
        string $memoryLimit = '256M',
        ?ExecutionContext $execution = null,
        ?string $phpBinary = null,
        int $tmpBytes = 1073741824,
        int $memoryBytes = BoundedToolProcess::DEFAULT_MEMORY_BYTES,
        int $cpuSeconds = 200,
        ?string $inputPath = null,
        int $maxOutputBytes = 8388608,
        bool $reportStderr = false,
        array $extraRoDirs = [],
        ?string $activeDirectory = null,
    ): string {
        $roDirs = array_values(array_unique(array_filter(
            [base_path('app'), base_path('vendor'), ...$extraRoDirs],
            static fn (string $dir): bool => $dir !== '' && is_dir($dir),
        )));

        $coverage = SubprocessCoverageBridge::prepare($directory, $script);
        $phpArgs = $coverage !== null ? $coverage['php_args'] : [];
        $effectiveScript = $coverage !== null ? $coverage['script'] : $script;

        try {
            $result = $this->tools->run(
                command: [
                    $phpBinary ?? PHP_BINARY,
                    '-d', 'allow_url_fopen=0',
                    '-d', "memory_limit={$memoryLimit}",
                    ...$phpArgs,
                    '-r', $effectiveScript,
                    '--',
                    base_path('vendor/autoload.php'),
                    ...$arguments,
                ],
                directory: $directory,
                execution: $execution,
                deadline: $deadline,
                tmpBytes: $tmpBytes,
                memoryBytes: $memoryBytes,
                cpuSeconds: $cpuSeconds,
                inputPath: $inputPath,
                maxOutputBytes: $maxOutputBytes,
                reportStderr: $reportStderr,
                roDirs: $roDirs,
                activeDirectory: $activeDirectory,
            );
        } finally {
            if ($coverage !== null) {
                if (isset($result)) {
                    SubprocessCoverageBridge::collect($coverage);
                } else {
                    @unlink($coverage['workspace_file']);
                }
                @unlink($coverage['workspace_file'].'.tmp');
            }
        }

        return $result;
    }

    /**
     * Безопасно читает и декодирует JSON-ответ, записанный изолированным PHP-подпроцессом.
     *
     * @param  positive-int  $maxBytes
     * @return array<array-key, mixed>|null
     */
    public static function readJsonFile(string $path, int $maxBytes = 16_777_216): ?array
    {
        if (is_link($path) || ! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents(filename: $path, length: max(1, $maxBytes) + 1);
        if (! is_string($raw) || strlen($raw) > $maxBytes) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}

<?php

declare(strict_types=1);

/**
 * Test-only namespace shims: временно возвращают нативную обёртку `file://` только на время
 * операций, требующих реального файлового дескриптора (`fsync()` в `ReceiptStore` и
 * `proc_open(..., ['file', ...])` в `IsolatedReadinessProcess`). Продакшен-код не меняется,
 * и `ReadCapture` у Pest остаётся активным для всех остальных чтений файлов в тесте.
 */

namespace ControLlm\Application\Execution {
    use Tests\Support\Tia\NativeFileHandles;

    /**
     * @param  resource|null  $context
     * @return resource|false
     */
    function fopen(string $filename, string $mode, bool $use_include_path = false, $context = null): mixed
    {
        return NativeFileHandles::withNativeHandles(
            static fn (): mixed => \fopen($filename, $mode, $use_include_path, $context),
        );
    }
}

namespace App\Services\Health {
    use Tests\Support\Tia\NativeFileHandles;

    /**
     * @param  list<string>|string  $command
     * @param  array<int, mixed>  $descriptor_spec
     * @param  array<int, resource>|null  $pipes
     * @param  array<string, string>|null  $env_vars
     * @param  array<string, mixed>|null  $options
     * @return resource|false
     */
    function proc_open(
        array|string $command,
        array $descriptor_spec,
        ?array &$pipes,
        ?string $cwd = null,
        ?array $env_vars = null,
        ?array $options = null,
    ): mixed {
        return NativeFileHandles::withNativeHandles(
            static function () use ($command, $descriptor_spec, &$pipes, $cwd, $env_vars, $options): mixed {
                return \proc_open($command, $descriptor_spec, $pipes, $cwd, $env_vars, $options);
            },
        );
    }
}

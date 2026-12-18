<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

final readonly class CleanupRegistry
{
    /** @return array<string,array{class:string,label:string,hint:string,defaults:array<array-key,mixed>}> */
    public function all(): array
    {
        $handlers = [];
        foreach (Config::array('cleanup.handlers') as $key => $handler) {
            if (! is_string($key) || ! is_array($handler) || ! is_string($handler['class'] ?? null)
                || ! is_string($handler['label'] ?? null) || ! is_string($handler['hint'] ?? null)) {
                throw new InvalidArgumentException('Некорректная регистрация обработчика очистки.');
            }
            $handlers[$key] = [
                'class' => $handler['class'],
                'label' => $handler['label'],
                'hint' => $handler['hint'],
                'defaults' => $handler,
            ];
        }

        return $handlers;
    }

    public function resolve(string $key): CleanupHandler
    {
        $definition = $this->all()[$key] ?? throw new InvalidArgumentException("Неизвестный обработчик {$key}");
        if (! is_subclass_of($definition['class'], CleanupHandler::class)) {
            throw new InvalidArgumentException($key);
        }
        $handler = app($definition['class']);

        return $handler instanceof CleanupHandler ? $handler : throw new InvalidArgumentException($key);
    }
}

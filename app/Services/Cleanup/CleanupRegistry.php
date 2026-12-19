<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use App\Enums\Cleanup\CleanupHandlerKey;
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

    /**
     * @param  list<CleanupHandlerKey|string>  $only
     * @return list<string>
     */
    public function keys(array $only = []): array
    {
        $registered = array_keys($this->all());
        if ($only === []) {
            return $registered;
        }

        $keys = array_map(static fn (CleanupHandlerKey|string $key): string => $key instanceof CleanupHandlerKey ? $key->value : $key, $only);
        if (array_diff($keys, $registered) !== []) {
            throw new InvalidArgumentException('Проверьте обработчик и лимит.');
        }

        return array_values(array_unique($keys));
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

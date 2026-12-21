<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

use InvalidArgumentException;

/**
 * Расширяемый реестр `IrReplayAdapter` для `intel:replay:from-ir` (IR0.2).
 */
final class IrReplayRegistry
{
    public const string SCOPE_ALL = 'all';

    /** @var array<string, IrReplayAdapter> */
    private array $adapters = [];

    /**
     * @param  null|iterable<IrReplayAdapter>  $adapters
     */
    public function __construct(?iterable $adapters = null)
    {
        $items = $adapters ?? [
            new EstimateIrReplayAdapter,
            new TechSpecIrReplayAdapter,
        ];

        foreach ($items as $adapter) {
            $this->register($adapter);
        }
    }

    public function register(IrReplayAdapter $adapter): self
    {
        $scope = strtolower(trim($adapter->scope()));
        if ($scope === '' || $scope === self::SCOPE_ALL || preg_match('/^[a-z0-9_]+$/D', $scope) !== 1) {
            throw new InvalidArgumentException("Некорректное имя области адаптера replay: '{$adapter->scope()}'.");
        }

        $this->adapters[$scope] = $adapter;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return array_keys($this->adapters);
    }

    /**
     * Возвращает список адаптеров для заданного `--scope` (`all` или конкретный код).
     * Выбрасывает `InvalidArgumentException` до любых обращений к БД при неизвестной области.
     *
     * @return list<IrReplayAdapter>
     */
    public function resolve(string $scope): array
    {
        $normalized = strtolower(trim($scope));
        if ($normalized === self::SCOPE_ALL) {
            return array_values($this->adapters);
        }

        if (! isset($this->adapters[$normalized])) {
            $allowed = implode('|', [...$this->scopes(), self::SCOPE_ALL]);
            throw new InvalidArgumentException("Неизвестное значение --scope='{$scope}'. Допустимые: {$allowed}.");
        }

        return [$this->adapters[$normalized]];
    }
}

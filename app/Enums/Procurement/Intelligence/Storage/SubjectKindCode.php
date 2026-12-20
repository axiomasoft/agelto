<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Storage;

use InvalidArgumentException;

/**
 * Стабильный SMALLINT-код типа субъекта в `agelto_intel` (S11 §2).
 */
enum SubjectKindCode: int
{
    case Procurement = 1;
    case WorkspaceProject = 2;
    case Contract = 3;

    /**
     * @return list<int>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): int => $case->value, self::cases());
    }

    public static function fromKey(string $key): self
    {
        return match ($key) {
            'procurement' => self::Procurement,
            'workspace_project' => self::WorkspaceProject,
            'contract' => self::Contract,
            default => throw new InvalidArgumentException("Неизвестный ключ SubjectKindCode: {$key}."),
        };
    }

    public function key(): string
    {
        return match ($this) {
            self::Procurement => 'procurement',
            self::WorkspaceProject => 'workspace_project',
            self::Contract => 'contract',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Procurement => 'Закупка',
            self::WorkspaceProject => 'Проект рабочего пространства',
            self::Contract => 'Контракт',
        };
    }
}

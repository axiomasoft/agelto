<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Storage;

use App\Repositories\Procurement\Intelligence\Storage\IntelCapabilitiesRepository;

/**
 * Автодетект установленных расширений PostgreSQL внешней БД `agelto_intel` (S11 §1).
 *
 * Позволяет использовать ускорители своего VDS PG 19 (`pg_textsearch` BM25, `vector` pgvector,
 * `pg_duckdb`, `pg_repack`) и безопасно возвращать `false` для отсутствующих расширений
 * в `agelto_core_test` и облачных Managed PG без исключений.
 */
final class IntelCapabilities
{
    /** @var array<string, true>|null */
    private ?array $installedMap = null;

    public function __construct(
        private readonly IntelCapabilitiesRepository $repository = new IntelCapabilitiesRepository,
    ) {}

    public function refresh(): void
    {
        $this->installedMap = null;
    }

    /**
     * @return list<string>
     */
    public function installedExtensions(): array
    {
        return array_keys($this->loadInstalledMap());
    }

    public function hasExtension(string $extension): bool
    {
        $name = strtolower(trim($extension));
        if ($name === '') {
            return false;
        }

        return isset($this->loadInstalledMap()[$name]);
    }

    public function hasPgCrypto(): bool
    {
        return $this->hasExtension('pgcrypto');
    }

    public function hasPgTrgm(): bool
    {
        return $this->hasExtension('pg_trgm');
    }

    public function hasPgPartman(): bool
    {
        return $this->hasExtension('pg_partman');
    }

    public function hasPgTextsearch(): bool
    {
        return $this->hasExtension('pg_textsearch');
    }

    public function hasBm25(): bool
    {
        return $this->hasPgTextsearch();
    }

    public function hasPgVector(): bool
    {
        return $this->hasExtension('vector');
    }

    public function hasPgDuckdb(): bool
    {
        return $this->hasExtension('pg_duckdb');
    }

    public function hasPgRepack(): bool
    {
        return $this->hasExtension('pg_repack');
    }

    /**
     * @return array{
     *     pgcrypto: bool,
     *     pg_trgm: bool,
     *     pg_partman: bool,
     *     pg_textsearch: bool,
     *     vector: bool,
     *     pg_duckdb: bool,
     *     pg_repack: bool
     * }
     */
    public function summary(): array
    {
        return [
            'pgcrypto' => $this->hasPgCrypto(),
            'pg_trgm' => $this->hasPgTrgm(),
            'pg_partman' => $this->hasPgPartman(),
            'pg_textsearch' => $this->hasPgTextsearch(),
            'vector' => $this->hasPgVector(),
            'pg_duckdb' => $this->hasPgDuckdb(),
            'pg_repack' => $this->hasPgRepack(),
        ];
    }

    /**
     * @return array<string, true>
     */
    private function loadInstalledMap(): array
    {
        if ($this->installedMap !== null) {
            return $this->installedMap;
        }

        $map = [];
        foreach ($this->repository->installedExtensions() as $extension) {
            $map[strtolower($extension)] = true;
        }
        ksort($map, SORT_STRING);

        return $this->installedMap = $map;
    }
}

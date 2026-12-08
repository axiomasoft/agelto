<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Procurement\Ai\GoldSource;
use App\Models\Procurement\Ai\Fixture;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Единственная точка персистентности `prc_ai_fixtures` — реестр эталонных ФАЙЛОВ.
 */
final readonly class FixtureStoreRepository
{
    private const string UPLOAD_LOCK_KEY = 'prc_ai_fixtures:upload';

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withUploadLock(Closure $callback): mixed
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::transactionLevel() > 0) {
                DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::UPLOAD_LOCK_KEY]);

                return $callback();
            }

            DB::selectOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [self::UPLOAD_LOCK_KEY]);

            try {
                return $callback();
            } finally {
                DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [self::UPLOAD_LOCK_KEY]);
            }
        }

        return Cache::lock(self::UPLOAD_LOCK_KEY, 30)->block(10, $callback);
    }

    public function findByCode(string $code): ?Fixture
    {
        return Fixture::query()->where('code', $code)->first();
    }

    public function findBySha256(string $sha256): ?Fixture
    {
        return Fixture::query()->where('sha256', $sha256)->first();
    }

    /**
     * Insert-only registration for new uploads; never overwrites an existing fixture code.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createNew(array $attributes): Fixture
    {
        return Fixture::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function storeOrUpdate(string $code, array $attributes): Fixture
    {
        return Fixture::query()->updateOrCreate(['code' => $code], $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Fixture $fixture, array $attributes): void
    {
        $fixture->update($attributes);
    }

    /**
     * @return Collection<int, Fixture>
     */
    public function all(): Collection
    {
        return Fixture::query()->get();
    }

    /**
     * Все эталоны в порядке кода, при непустом `$onlyCodes` — только перечисленные
     * (`estimate:gold:build`/`estimate:gold:import`).
     *
     * @param  list<string>  $onlyCodes
     * @return Collection<int, Fixture>
     */
    public function inCodeOrder(array $onlyCodes = []): Collection
    {
        $fixtures = $this->all()->sortBy(fn (Fixture $fixture): string => $fixture->code)->values();

        if ($onlyCodes !== []) {
            $fixtures = $fixtures->filter(fn (Fixture $fixture): bool => in_array($fixture->code, $onlyCodes, strict: true))->values();
        }

        return $fixtures;
    }

    /**
     * Пул `gold_source=deterministic` для правила разбиения `tune`/`holdout` (
     * `estimate:eval:run --write-splits`). Пять профильных полей живут в jsonb `type_profile` без
     * индексов (§6.4 document-type-axis.md) — предикат/сортировка/выборка идут через jsonb-путь.
     *
     * @return Collection<int, Fixture>
     */
    public function deterministicGoldPool(): Collection
    {
        return Fixture::query()
            ->where('type_profile->gold_source', GoldSource::Deterministic->value)
            ->orderByRaw("type_profile->>'form'")
            ->orderBy('code')
            ->get(['code', 'source_format', DB::raw("type_profile->>'form' as form")]);
    }

    /**
     * Эталоны по возрастанию `id`, начиная с `$fromId` — read-путь backfill'а дисков:
     * Eloquent cursor, память не растёт с объёмом.
     *
     * @return LazyCollection<int, Fixture>
     */
    public function fromId(int $fromId): LazyCollection
    {
        return Fixture::query()
            ->where('id', '>=', $fromId)
            ->orderBy('id')
            ->select(['id', 'disk', 'storage_path', 'sha256'])
            ->cursor();
    }

    /**
     * Точечная запись диска эталона по `id` — write-путь backfill'а, когда объект под рукой
     * только как примитив (id/disk/path/hash), не гидратированная модель.
     */
    public function updateDisk(int $id, string $disk): void
    {
        Fixture::query()->whereKey($id)->update(['disk' => $disk]);
    }
}

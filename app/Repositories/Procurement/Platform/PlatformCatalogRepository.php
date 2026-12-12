<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Platform;

use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final readonly class PlatformCatalogRepository
{
    public function requireCode(string $code): Platform
    {
        return Platform::query()->where('code', $code)->sole();
    }

    public function byCode(string $platformCode): ?Platform
    {
        return Platform::query()->where('code', trim($platformCode))->first();
    }

    public function registryWithPlatform(int $registryId): ?Registry
    {
        return Registry::query()->with('platform')->find($registryId);
    }

    /** @return array<int|string,string> */
    public function publicRegistries(): array
    {
        return Registry::query()
            ->whereHas('platform', fn (Builder $query): Builder => $query->where('is_public', true))
            ->orderBy('name')->pluck('name', 'id')
            ->map(self::optionName(...))
            ->all();
    }

    /** @return array<int|string,string> */
    public function publicPlatforms(): array
    {
        return Platform::query()->where('is_public', true)->orderBy('name')->pluck('name', 'id')
            ->map(self::optionName(...))
            ->all();
    }

    /** @return array<int|string,string> */
    public function platforms(): array
    {
        return Platform::query()->orderBy('name')->pluck('name', 'id')
            ->map(self::optionName(...))
            ->all();
    }

    public function name(int $id): mixed
    {
        return Platform::query()->whereKey($id)->value('name');
    }

    /** @param list<string> $codes
     * @param list<int> $ids
     * @return Collection<int,Platform> */
    public function scopeLabels(array $codes, array $ids): Collection
    {
        return Platform::query()
            ->where(static function (Builder $query) use ($codes, $ids): void {
                $query->whereIn('code', $codes);
                if ($ids !== []) {
                    $query->orWhereIn('id', $ids);
                }
            })
            ->get(['id', 'code', 'name']);
    }

    /** @return array<int|string,string> */
    public function search(?string $pattern, int $limit): array
    {
        $query = Platform::query()->orderBy('name')->orderBy('id');

        if ($pattern !== null) {
            $query->where(static function (Builder $builder) use ($pattern): void {
                $builder->where('name', 'ilike', $pattern)
                    ->orWhere('code', 'ilike', $pattern);
            });
        }

        return $query->limit($limit)->pluck('name', 'id')
            ->map(self::optionName(...))
            ->all();
    }

    private static function optionName(mixed $name): string
    {
        return is_string($name) ? $name : throw new \UnexpectedValueException('Ожидалось строковое имя площадки или реестра.');
    }
}

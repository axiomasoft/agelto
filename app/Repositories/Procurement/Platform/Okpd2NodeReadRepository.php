<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Platform;

use App\Models\Procurement\Platform\Okpd2Node;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final readonly class Okpd2NodeReadRepository
{
    /**
     * Карта «код → external_id» только для запрошенных кодов; ненайденные коды в результате
     * отсутствуют — отказ на нерезолвящийся код формирует вызывающий.
     *
     * @param  array<int, string>  $codes
     * @return array<string, string>
     */
    public function externalIds(int $platformId, array $codes): array
    {
        /** @var Collection<int, Okpd2Node> $nodes */
        $nodes = Okpd2Node::query()
            ->where('platform_id', $platformId)
            ->whereIn('code', $codes)
            ->get();

        return $nodes
            ->mapWithKeys(static fn (Okpd2Node $node): array => [$node->code => $node->external_id])
            ->all();
    }

    public function hasNodes(int $platformId): bool
    {
        return Okpd2Node::query()
            ->where('platform_id', $platformId)
            ->exists();
    }

    /**
     * Ограниченный набор начальных узлов площадки для раскрытия списка без загрузки всей таблицы.
     *
     * @return Collection<int, Okpd2Node>
     */
    public function initialNodes(int $platformId, int $limit = 50): Collection
    {
        return Okpd2Node::query()
            ->where('platform_id', $platformId)
            ->orderBy('code')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Серверный поиск узлов ОКПД2 по коду и названию с жёстким лимитом.
     *
     * @return Collection<int, Okpd2Node>
     */
    public function searchNodes(int $platformId, string $search, int $limit = 50): Collection
    {
        $needle = trim($search);
        if ($needle === '') {
            return $this->initialNodes($platformId, $limit);
        }

        $escaped = addcslashes($needle, '\\%_');
        $pattern = '%'.$escaped.'%';

        return Okpd2Node::query()
            ->where('platform_id', $platformId)
            ->where(static function (Builder $query) use ($pattern): void {
                $query->whereLike('code', $pattern, caseSensitive: false)
                    ->orWhereLike('name', $pattern, caseSensitive: false);
            })
            ->orderBy('code')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Точечная выборка узлов по списку кодов (для подписей выбранных опций и родительских групп).
     *
     * @param  list<string>  $codes
     * @return Collection<int, Okpd2Node>
     */
    public function byCodes(int $platformId, array $codes): Collection
    {
        $unique = array_values(array_unique(array_filter($codes, static fn (string $code): bool => $code !== '')));
        if ($unique === []) {
            return new Collection;
        }

        return Okpd2Node::query()
            ->where('platform_id', $platformId)
            ->whereIn('code', $unique)
            ->orderBy('code')
            ->get();
    }

    /**
     * Все узлы площадки, упорядоченные по коду.
     *
     * @return Collection<int, Okpd2Node>
     */
    public function selectableNodes(int $platformId): Collection
    {
        return Okpd2Node::query()
            ->where('platform_id', $platformId)
            ->orderBy('code')
            ->get();
    }
}

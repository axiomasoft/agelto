<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Publication;

use App\Repositories\Procurement\Process\Support\LedgerRow;

/** Переводит локальные ссылки одной сметы в ключи EstimateWriter до начала записи копии. */
final readonly class ReusedEstimateLinks
{
    /**
     * У разделов и подразделов общее пространство позиций. Родителем может быть только раздел.
     *
     * @param  list<LedgerRow>  $sections
     * @return array<int,int>|null
     */
    public static function sectionPositions(array $sections): ?array
    {
        $positions = $used = $roots = [];
        foreach ($sections as $section) {
            $id = $section->int('id');
            $position = $section->int('position');
            if (isset($used[$position])) {
                return null;
            }
            $used[$position] = true;
            $positions[$id] = $position;
            if ($section->nullableInt('parent_id') === null) {
                $roots[$id] = true;
            }
        }
        foreach ($sections as $section) {
            $parent = $section->nullableInt('parent_id');
            if ($parent !== null && ! isset($roots[$parent])) {
                return null;
            }
        }

        return $positions;
    }

    /**
     * У старых итогов могут быть заполнены только parent_id или только исходные ключи.
     * При противоречии нельзя выбирать родителя произвольно.
     *
     * @param  list<LedgerRow>  $totals
     * @return array<int,array{source_node_id:string,source_parent_node_id:?string}>|null
     */
    public static function totalNodes(array $totals): ?array
    {
        // Сначала резервируем все известные ключи, в том числе сохранённые только у потомка.
        $keyById = $idByKey = $parents = [];
        foreach ($totals as $total) {
            $id = $total->int('id');
            $parents[$id] = $total->nullableInt('parent_id');
            foreach (['source_node_id' => $id, 'source_parent_node_id' => $parents[$id]] as $column => $node) {
                $key = $total->nullableString($column);
                if ($key !== null && trim($key) === '') {
                    if ($column === 'source_parent_node_id') {
                        return null;
                    }

                    continue;
                }
                if ($node === null || $key === null) {
                    continue;
                }
                if ((isset($keyById[$node]) && $keyById[$node] !== $key)
                    || (isset($idByKey[$key]) && $idByKey[$key] !== $node)) {
                    return null;
                }
                $keyById[$node] = $key;
                $idByKey[$key] = $node;
            }
        }

        foreach ($totals as $total) {
            $id = $total->int('id');
            if (! array_key_exists($id, $parents)) {
                throw new \LogicException('Missing total parent mapping.');
            }
            $parentKey = $total->nullableString('source_parent_node_id');
            if ($parents[$id] === null && $parentKey !== null) {
                if (! isset($idByKey[$parentKey])) {
                    return null;
                }
                $parents[$id] = $idByKey[$parentKey];
            }
            if ($parents[$id] !== null && ! array_key_exists($parents[$id], $parents)) {
                return null;
            }
            if (! isset($keyById[$id])) {
                // Синтетический ключ не должен разрешать битую ссылку из исходного документа.
                $key = 'node_'.$id;
                for ($suffix = 1; isset($idByKey[$key]); $suffix++) {
                    $key = 'node_'.$id.'_'.$suffix;
                }
                $keyById[$id] = $key;
                $idByKey[$key] = $id;
            }
        }

        if (self::hasCycle($parents)) {
            return null;
        }

        $nodes = [];
        foreach ($parents as $id => $parent) {
            $nodes[$id] = [
                'source_node_id' => $keyById[$id] ?? throw new \LogicException('Missing source_node_id for reused total.'),
                'source_parent_node_id' => $parent === null
                    ? null
                    : ($keyById[$parent] ?? throw new \LogicException('Missing source_parent_node_id for reused total.')),
            ];
        }

        return $nodes;
    }

    /** @param  array<int, int|null>  $parents */
    private static function hasCycle(array $parents): bool
    {
        $visited = [];
        foreach (array_keys($parents) as $id) {
            // Повтор в своей цепочке означает цикл. Встреча с ранее проверенной цепочкой завершает обход.
            $cursor = $id;
            while ($cursor !== null && ! isset($visited[$cursor])) {
                $visited[$cursor] = $id;
                if (! array_key_exists($cursor, $parents)) {
                    throw new \LogicException('Missing total parent during cycle check.');
                }
                $cursor = $parents[$cursor];
            }
            if ($cursor !== null && isset($visited[$cursor]) && $visited[$cursor] === $id) {
                return true;
            }
        }

        return false;
    }
}

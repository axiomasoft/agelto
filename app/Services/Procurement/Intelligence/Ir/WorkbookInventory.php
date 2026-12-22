<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use UnexpectedValueException;

final class WorkbookInventory
{
    /**
     * Normalize in fixed order so a PostgreSQL JSONB round trip does not affect the digest.
     *
     * @return list<array{name:string,state:string,grid:?int,columns:list<int>,extra:list<array{int,int,string}>,formulas:list<array{int,int,string}>,truncated:bool}>
     */
    public static function normalize(mixed $sheets, int $count): array
    {
        if (! is_array($sheets) || ! array_is_list($sheets)) {
            throw new UnexpectedValueException('Invalid workbook inventory.');
        }
        $result = [];
        $seen = [];
        foreach ($sheets as $sheet) {
            if (! is_array($sheet) || ! is_string($sheet['name'] ?? null)
                || ! is_string($sheet['state'] ?? null) || ! is_bool($sheet['truncated'] ?? null)
                || ! is_array($sheet['columns'] ?? null) || ! array_is_list($sheet['columns'])
                || ! array_all($sheet['columns'], static fn (mixed $c): bool => is_int($c) && $c > 0 && $c <= 16384)) {
                throw new UnexpectedValueException('Invalid sheet inventory.');
            }
            $grid = $sheet['grid'] ?? null;
            if ($grid !== null) {
                if (! is_int($grid) || $grid < 1 || $grid > $count || isset($seen[$grid])) {
                    throw new UnexpectedValueException('Invalid sheet reference.');
                }
                $seen[$grid] = true;
            }
            $result[] = [
                'name' => $sheet['name'], 'state' => $sheet['state'], 'grid' => $grid, 'columns' => array_values(array_filter($sheet['columns'], 'is_int')),
                'extra' => self::cells($sheet['extra'] ?? null), 'formulas' => self::cells($sheet['formulas'] ?? null),
                'truncated' => $sheet['truncated'],
            ];
        }
        if (count($seen) !== $count) {
            throw new UnexpectedValueException('Incomplete sheet inventory.');
        }

        return $result;
    }

    /** @return list<array{int,int,string}> */
    private static function cells(mixed $cells): array
    {
        if (! is_array($cells) || ! array_is_list($cells) || count($cells) > 8192) {
            throw new UnexpectedValueException('Invalid supplemental cells.');
        }
        $result = [];
        foreach ($cells as $cell) {
            if (! is_array($cell) || ! is_int($cell[0] ?? null) || ! is_int($cell[1] ?? null)
                || $cell[0] < 1 || $cell[0] > 1048576 || $cell[1] < 1 || $cell[1] > 16384 || ! is_string($cell[2] ?? null)) {
                throw new UnexpectedValueException('Invalid cell address.');
            }
            $result[] = [$cell[0], $cell[1], $cell[2]];
        }

        return $result;
    }
}

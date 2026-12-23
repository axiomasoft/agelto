<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Workbook;

use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use RuntimeException;

/**
 * Physical coordinates only. An amount is an arithmetic observation, never
 * a payable item. A cached formula result is not proof the formula is valid.
 *
 * @phpstan-type Row array{sheet:int,row:int,kind:string,heading:int,header:bool,fields:array<string,string>}
 * @phpstan-type Fact array<string,string>
 * @phpstan-type Result array{sheet:int,first:string,last:string,issues:int,facts:list<Fact>,state:Row}
 */
final class WorkbookInspection
{
    /** @return Row */
    public static function initial(): array
    {
        return ['sheet' => 0, 'row' => 0, 'kind' => '', 'heading' => 0, 'header' => false, 'fields' => []];
    }

    /**
     * @param  list<string>  $strings
     * @param  Row  $state
     * @return Result
     */
    public static function inspect(string $bytes, string $scope, array $strings, array $state, bool $endSheet): array
    {
        $first = $last = '';
        $sheet = $issues = 0;
        $facts = [];
        foreach (explode("\n", rtrim($bytes, "\n")) as $record) {
            $cell = json_decode($record, true, 4, JSON_THROW_ON_ERROR);
            if (! is_array($cell) || count($cell) !== 7 || ! is_int($cell[0]) || ! is_string($cell[1])
                || ! preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $cell[1], $m) || ! is_string($cell[2])
                || ($cell[5] !== null && ! is_string($cell[5])) || ($sheet !== 0 && $sheet !== $cell[0])) {
                throw new RuntimeException('Invalid cell record.');
            }
            $sheet = $cell[0];
            $last = $cell[1];
            if ($first === '') {
                $first = $last;
            }
            if ($scope === 'formula') {
                if ($cell[4] !== null || $cell[2] === 'e') {
                    $status = match (true) {
                        $cell[2] === 'e' => 'cell_error',
                        $cell[5] === null || $cell[5] === '' => 'missing_cache',
                        is_string($cell[4]) && str_contains($cell[4], '[') => 'reference_review',
                        default => 'cached',
                    };
                    $issues += (int) ($status !== 'cached');
                    $facts[] = ['address' => "sheet:$sheet!$last", 'status' => $status, 'formula' => $cell[4] !== null ? '1' : '0',
                        'cache' => $cell[5] !== null && $cell[5] !== '' ? '1' : '0'];
                }

                continue;
            }
            $row = (int) $m[2];
            if ($sheet !== $state['sheet'] || $row !== $state['row']) {
                self::finishRow($state, $facts, $issues);
                if ($sheet !== $state['sheet']) {
                    $state = self::initial();
                }
                $state['sheet'] = $sheet;
                $state['row'] = $row;
                $state['fields'] = [];
            }
            if (! in_array($m[1], ['A', 'B', 'C', 'D', 'E', 'F'], true)) {
                continue;
            }
            $value = $cell[5] ?? '';
            if ($cell[2] === 's') {
                if (! ctype_digit($value) || ! isset($strings[(int) $value])) {
                    throw new RuntimeException('Invalid dictionary reference.');
                }
                $value = $strings[(int) $value];
            }
            // Persist only the minimum unfinished row, encrypted with the block.
            $state['fields'][$m[1]] = strlen($value) <= 512 ? trim($value) : '?';
        }
        if ($endSheet) {
            self::finishRow($state, $facts, $issues);
            $state = self::initial();
        }

        return compact('sheet', 'first', 'last', 'issues', 'facts', 'state');
    }

    /**
     * @param  Row  $state
     * @param  list<Fact>  $facts
     */
    private static function finishRow(array &$state, array &$facts, int &$issues): void
    {
        $cells = $state['fields'];
        $first = $cells['A'] ?? '';
        $heading = (new RegionPlanner)->heading($first);
        if ($heading !== null) {
            $state['kind'] = $heading;
            $state['heading'] = $state['row'];
            $state['header'] = false;

            return;
        }
        if (! in_array($state['kind'], ['estimate', 'tech_spec', 'specification'], true)) {
            return;
        }
        if (preg_match('/^(?:№(?: п\/п)?|номер)$/iuD', $first)) {
            $state['header'] = preg_match('/^(?:количество|объ[её]м)$/iuD', $cells['D'] ?? '') === 1
                && preg_match('/^цена$/iuD', $cells['E'] ?? '') === 1
                && preg_match('/^(?:сумма|стоимость)$/iuD', $cells['F'] ?? '') === 1;

            return;
        }
        if (! $state['header'] || ! preg_match('/^[1-9][0-9]{0,6}$/D', $first)) {
            return;
        }
        $n = $state['row'];
        $sheet = 'sheet:'.$state['sheet'].'!';
        $fact = ['address' => $sheet."D$n:F$n", 'source' => $sheet.'A'.$state['heading'], 'purpose' => $state['kind']];
        foreach (['D' => 'quantity', 'E' => 'price', 'F' => 'amount'] as $col => $field) {
            $literal = str_replace(',', '.', $cells[$col] ?? '');
            if (! preg_match('/^-?[0-9]{1,18}(?:\.[0-9]{1,14})?$/D', $literal) || ! is_numeric($literal)) {
                $issues++;
                $facts[] = $fact + ['status' => 'invalid_number'];

                return;
            }
            $fact[$field] = $literal;
        }
        $ok = bccomp(bcmul($fact['quantity'], $fact['price'], 28), $fact['amount'], 28) === 0;
        $issues += (int) ! $ok;
        $facts[] = $fact + ['status' => $ok ? 'exact_product' : 'product_mismatch'];
    }
}

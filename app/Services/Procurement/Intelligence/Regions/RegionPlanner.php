<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\GridAddresses;

/**
 * Only anchored headings start a new hypothesis. Ordinary references to an estimate
 * in the body of a contract do not transfer ownership of any rows.
 *
 * @phpstan-type Region array{analyzer:string,addresses:list<string>,evidence:string,text:string}
 * @phpstan-type Row array{index:int,width:int,text:string}
 */
final class RegionPlanner
{
    public const string VERSION = 'regions/4';

    private const array HEADINGS = [
        'estimate' => '(?:локальн(?:ая|ый)\h+)?(?:смета|сметный расч[её]т(?:\.\h*базисно-индексный метод)?|лср)',
        'tech_spec' => '(?:техническое задание|тз|требования к (?:выполнению работ|товару))',
        'contract_draft' => '(?:проект (?:договора|контракта)|договор|контракт)',
        'specification' => 'спецификация',
        'schedule' => '(?:календарный\h+)?график(?:\h+(?:выполнения\h+работ|поставки|платежей))?',
        'act' => '(?:акт выполненных работ|кс-2|кс-3)',
        'vor' => 'ведомость объ[её]мов работ',
        'protocol' => 'протокол',
        'drawing' => 'черт[её]ж',
    ];

    /** @return list<Region> */
    public function plan(DocumentIrEnvelope $ir): array
    {
        $regions = [];
        $active = null;
        $budget = 8388608;
        $links = $this->dependencies($ir);
        $tables = $owners = [];
        foreach ($ir->parts as $i => $part) {
            $sheet = $part['source_sheet'] ?? null;
            $page = $part['page'] ?? null;
            if (! is_int($sheet) && ! is_int($page)) {
                continue;
            }
            $grid = is_int($sheet);
            $partName = $grid ? "sheet:$sheet" : 'page:'.(int) $page;
            if ($grid) {
                $active = null;
            }
            $rows = [];
            $header = null;
            foreach ($ir->sourceRows($i) as $number => $cells) {
                if ($cells === []) {
                    continue;
                }
                $line = implode("\t", array_map(static fn (string $cell): string => str_replace(
                    ['\\', "\r", "\n", "\t"], ['\\\\', '\r', '\n', '\t'], $cell), $cells));
                $budget -= strlen($line) + 64;
                if ($budget < 0 || count($regions) >= 128) {
                    return [['analyzer' => 'unknown', 'evidence' => 'plan_limit', 'addresses' => [$partName], 'text' => "[$partName]"]];
                }
                $type = $this->heading(reset($cells));
                if ($type !== null) {
                    if ($rows !== []) {
                        $this->append($regions, $active, $partName, $grid, $rows);
                        $rows = [];
                    }
                    $active = count($regions);
                    $regions[] = ['analyzer' => $type, 'addresses' => [], 'evidence' => 'heading', 'text' => ''];
                    $header = null;
                }
                $row = ['index' => $number, 'width' => max(array_keys($cells)), 'text' => $line];
                if ($grid && preg_match('/наименование/iu', $line) && preg_match('/количество|объ[её]м/iu', $line)) {
                    $header = $row;
                } elseif ($header !== null && isset($links['targets'][$partName][$number])) {
                    $tables[$partName][$number] = [$header, $row];
                }
                if ($active !== null && (isset($links['sources'][$partName][$number]) || isset($links['targets'][$partName][$number]))) {
                    $owners[$partName][$number] = $active;
                }
                $rows[] = $row;
            }
            if ($grid && $active === null && $rows !== [] && str_starts_with($rows[0]['text'], '№')) {
                $form = CurrentPriceEstimate::read($ir, $i);
                if ($form !== null) {
                    $regions[] = $form['region'];
                    if (! preg_match('/:L([1-9][0-9]*)$/D', $form['region']['addresses'][1] ?? '', $match)) {
                        throw new \LogicException('Invalid current price table boundary.');
                    }
                    $last = (int) $match[1];
                    $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['index'] > $last));
                }
            }
            if ($rows !== []) {
                $this->append($regions, $active, $partName, $grid, $rows);
            }
        }
        // A local formula can share source evidence. Do not create another payable item.
        $shared = [];
        foreach ($links['edges'] as [$source, $rowNumber, $target, $targetRow]) {
            $key = $owners[$source][$rowNumber] ?? null;
            $rows = $tables[$target][$targetRow] ?? null;
            if ($key === null || ($regions[$key]['analyzer'] ?? null) !== 'estimate' || $rows === null
                || ($owners[$target][$targetRow] ?? null) === $key || isset($shared[$key][$target][$targetRow])) {
                continue;
            }
            $budget -= strlen($rows[0]['text']) + strlen($rows[1]['text']) + 128;
            if ($budget < 0) {
                return [['analyzer' => 'unknown', 'evidence' => 'plan_limit', 'addresses' => [$source], 'text' => "[$source]"]];
            }
            $shared[$key][$target][$targetRow] = true;
            $regions[$key]['evidence'] = 'heading_and_reference';
            $this->append($regions, $key, $target, true, $rows);
        }

        return $regions;
    }

    public function heading(string $line): ?string
    {
        if (preg_match('/^\h*проект\h+(?:договора|контракта)\.\h+(?:заказчик|исполнитель|подрядчик)\b/iu', $line)) {
            return 'contract_draft';
        }
        foreach (self::HEADINGS as $type => $pattern) {
            if (preg_match('/^\h*'.$pattern.'(?:\h*[№#:.-]?\h*\d[\d.\/-]*)?\h*:?\h*$/iuD', $line)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @param  list<Region>  $regions
     * @param  non-empty-list<Row>  $rows
     */
    private function append(array &$regions, ?int $key, string $part, bool $grid, array $rows): void
    {
        if ($key === null) {
            $key = count($regions);
            $regions[] = ['analyzer' => 'unknown', 'addresses' => [], 'evidence' => 'no_heading', 'text' => ''];
        }
        if (! isset($regions[$key])) {
            throw new \LogicException('Missing region for source rows.');
        }
        if ($grid) {
            $end = self::column(max(array_column($rows, 'width'))).end($rows)['index'];
            $regions[$key]['addresses'][] = $part.'!A'.$rows[0]['index'].':'.$end;
        }
        foreach ($rows as $row) {
            $index = $row['index'];
            $address = $grid ? "$part!A$index:".self::column($row['width']).$index : "$part/block:$index";
            if (! $grid) {
                $regions[$key]['addresses'][] = $address;
            }
            $regions[$key]['text'] .= '['.$address.'] '.$row['text']."\n";
        }
    }

    public static function column(int $number): string
    {
        return GridAddresses::column($number);
    }

    /** @return array{sources:array<string,array<int,true>>,targets:array<string,array<int,true>>,edges:list<array{string,int,string,int}>} */
    private function dependencies(DocumentIrEnvelope $ir): array
    {
        $sheets = $ir->meta['source_sheets'] ?? [];
        $names = $sources = $targets = $edges = [];
        if (is_array($sheets) && array_is_list($sheets)) {
            foreach ($sheets as $i => $sheet) {
                if (is_array($sheet) && is_string($sheet['name'] ?? null)) {
                    $names[$sheet['name']] = 'sheet:'.($i + 1);
                }
            }
            foreach ($sheets as $i => $sheet) {
                if (! is_array($sheet) || ! is_array($sheet['formulas'] ?? null)) {
                    continue;
                }
                foreach ($sheet['formulas'] as $formula) {
                    if (is_array($formula) && is_int($formula[0] ?? null) && is_string($formula[2] ?? null)
                        && preg_match("/^='?([^'!\\[\\]]+)'?!\\x24?[A-Z]{1,3}\\x24?([1-9][0-9]*)$/uD", $formula[2], $match)
                        && isset($names[$match[1]]) && count($edges) < 256) {
                        $target = $names[$match[1]];
                        $sources['sheet:'.($i + 1)][$formula[0]] = true;
                        $targets[$target][(int) $match[2]] = true;
                        $edges[] = ['sheet:'.($i + 1), $formula[0], $target, (int) $match[2]];
                    }
                }
            }
        }

        return compact('sources', 'targets', 'edges');
    }
}

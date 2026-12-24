<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Extraction\Orchestration\ReferenceBundle;
use Illuminate\Support\Facades\Storage;

/** Читает закреплённое представление старой работы. Подмена версии меняет хеш запроса. */
final class PreparedReference
{
    public static function loadPreparedReferenceText(
        int $documentVersionId,
        ?int $startPage = null,
        ?int $endPage = null,
        ?int $representationId = null,
        ?string $expectedHash = null,
    ): ?string {
        if (($representationId === null) !== ($expectedHash === null)) {
            throw new \InvalidArgumentException('Reference identity and hash must be supplied together.');
        }
        $row = AnalysisInputRepository::preparedReference($documentVersionId, $representationId);
        if ($row === null) {
            return null;
        }
        $disk = $row->nullableString('disk') ?? 'local';
        $path = $row->nullableString('storage_path');
        if ($path === null || $path === '') {
            return null;
        }
        $content = Storage::disk($disk)->get($path);
        if (! is_string($content) || trim($content) === '') {
            return null;
        }

        if ($expectedHash !== null && ($row->nullableString('hash') !== $expectedHash
            || $row->nullableInt('size_bytes') !== strlen($content)
            || ! hash_equals($expectedHash, hash('sha256', $content)))) {
            return null;
        }
        $kind = $row->nullableString('kind');
        if ($kind === RepresentationKind::StructuredXml->value) {
            return self::compactStructuredXmlReference($content);
        }

        if ($kind === RepresentationKind::Text->value && $startPage !== null && $endPage !== null) {
            return ReferenceBundle::sliceOcrTextByPageRange($content, $startPage, $endPage);
        }

        return $content;
    }

    /**
     * Converts a verbose `structured_xml` representation JSON (GSFX / GGE / ARPS or generic JSON)
     * into a compact, lossless TSV/flat text digest for `agelto_reference.txt`.
     * Falls back to minified stripped JSON or trimmed plain text for unknown shapes.
     */
    public static function compactStructuredXmlReference(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        try {
            $decoded = json_decode($trimmed, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $trimmed;
        }

        if (! is_array($decoded)) {
            return $trimmed;
        }

        if (is_array($decoded['chapters'] ?? null)) {
            return self::formatGsfxDigest($decoded);
        }

        if (is_array($decoded['items'] ?? null)) {
            return self::formatTabularXmlDigest($decoded);
        }

        $stripped = self::stripEmptyJsonValues($decoded);

        return json_encode($stripped, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $trimmed;
    }

    /** @param array<mixed, mixed> $doc */
    private static function formatGsfxDigest(array $doc): string
    {
        $lines = ['# STRUCTURED_XML_DIGEST format=gsfx'];

        if (is_array($doc['passport'] ?? null)) {
            $kv = self::compactScalarKv($doc['passport']);
            if ($kv !== '') {
                $lines[] = '# PASSPORT '.$kv;
            }
        }

        /** @var array<string, true> $usedWorkTypes */
        $usedWorkTypes = [];
        /** @var array<string, true> $usedIndices */
        $usedIndices = [];
        $posLines = [];

        $walk = static function (array $chapters, string $prefix) use (&$walk, &$posLines, &$usedWorkTypes, &$usedIndices): void {
            foreach ($chapters as $chIdx => $chapter) {
                if (! is_array($chapter)) {
                    continue;
                }
                $chPath = $prefix === '' ? (string) ($chIdx + 1) : $prefix.'.'.($chIdx + 1);
                $caption = self::tsvCell($chapter['caption'] ?? '');
                $posLines[] = '## SECTION '.$chPath.($caption !== '' ? ' '.$caption : '');

                $positions = is_array($chapter['positions'] ?? null) ? $chapter['positions'] : [];
                foreach ($positions as $pIdx => $pos) {
                    if (! is_array($pos)) {
                        continue;
                    }
                    $wtId = self::tsvCell($pos['work_type_id'] ?? '');
                    if ($wtId !== '') {
                        $usedWorkTypes[$wtId] = true;
                    }
                    $idxCode = self::tsvCell($pos['index_code'] ?? '');
                    if ($idxCode !== '' && $idxCode !== '_') {
                        $usedIndices[$idxCode] = true;
                    }
                    if (is_array($pos['indices'] ?? null)) {
                        foreach ($pos['indices'] as $ic) {
                            $s = self::tsvCell($ic);
                            if ($s !== '') {
                                $usedIndices[$s] = true;
                            }
                        }
                    }

                    $extra = [];
                    if ($wtId !== '') {
                        $extra[] = 'wt='.$wtId;
                    }
                    if ($idxCode !== '' && $idxCode !== '_') {
                        $extra[] = 'idx='.$idxCode;
                    }
                    if (is_array($pos['price_base_parts'] ?? null)) {
                        $pbp = self::compactScalarKv($pos['price_base_parts']);
                        if ($pbp !== '') {
                            $extra[] = 'pb_parts={'.$pbp.'}';
                        }
                    }
                    if (is_array($pos['price_curr_parts'] ?? null)) {
                        $pcp = self::compactScalarKv($pos['price_curr_parts']);
                        if ($pcp !== '') {
                            $extra[] = 'pc_parts={'.$pcp.'}';
                        }
                    }
                    if (is_array($pos['coefficients'] ?? null) && $pos['coefficients'] !== []) {
                        $extra[] = 'coeff='.self::compactInlineJson($pos['coefficients']);
                    }

                    $loc = 'xml:gsfx:ch:'.$chPath.':p:'.($pIdx + 1);
                    $posLines[] = rtrim(implode("\t", [
                        $loc,
                        self::tsvCell($pos['number'] ?? ''),
                        self::tsvCell($pos['code'] ?? ''),
                        self::tsvCell($pos['name'] ?? ''),
                        self::tsvCell($pos['unit'] ?? ''),
                        self::tsvCell($pos['quantity'] ?? ''),
                        self::tsvCell($pos['price_base'] ?? ''),
                        self::tsvCell($pos['price_curr'] ?? ''),
                        implode(' ', $extra),
                    ]), "\t");

                    $resources = is_array($pos['resources'] ?? null) ? $pos['resources'] : [];
                    foreach ($resources as $res) {
                        if (! is_array($res)) {
                            continue;
                        }
                        $rIdx = self::tsvCell($res['index_code'] ?? '');
                        if ($rIdx !== '') {
                            $usedIndices[$rIdx] = true;
                        }
                        $rExtra = [];
                        if ($rIdx !== '') {
                            $rExtra[] = 'idx='.$rIdx;
                        }
                        if (is_array($res['tzm2022'] ?? null)) {
                            $tzm = self::compactScalarKv($res['tzm2022']);
                            if ($tzm !== '') {
                                $rExtra[] = 'tzm={'.$tzm.'}';
                            }
                        }
                        $posLines[] = rtrim(implode("\t", [
                            '  R',
                            self::tsvCell($res['resource_type'] ?? ''),
                            self::tsvCell($res['code'] ?? ''),
                            self::tsvCell($res['name'] ?? ''),
                            self::tsvCell($res['unit'] ?? ''),
                            self::tsvCell($res['quantity'] ?? ''),
                            self::tsvCell($res['price_base'] ?? ''),
                            self::tsvCell($res['price_curr'] ?? ''),
                            implode(' ', $rExtra),
                        ]), "\t");
                    }
                }

                if (is_array($chapter['chapters'] ?? null) && $chapter['chapters'] !== []) {
                    $walk($chapter['chapters'], $chPath);
                }
            }
        };

        $walk(is_array($doc['chapters'] ?? null) ? $doc['chapters'] : [], '');

        if ($usedWorkTypes !== [] && is_array($doc['work_type_groups'] ?? null)) {
            $wtLines = [];
            foreach ($doc['work_type_groups'] as $group) {
                if (! is_array($group) || ! is_array($group['work_types'] ?? null)) {
                    continue;
                }
                foreach ($group['work_types'] as $wt) {
                    if (! is_array($wt)) {
                        continue;
                    }
                    $id = self::tsvCell($wt['id'] ?? '');
                    if ($id === '' || ! isset($usedWorkTypes[$id])) {
                        continue;
                    }
                    $wtLines[] = implode("\t", [
                        $id,
                        self::tsvCell($wt['caption'] ?? ''),
                        'nr='.self::tsvCell($wt['nacl_curr'] ?? $wt['nacl'] ?? ''),
                        'sp='.self::tsvCell($wt['plan_curr'] ?? $wt['plan'] ?? ''),
                    ]);
                }
            }
            if ($wtLines !== []) {
                $lines[] = "# WORK_TYPES id\tcaption\tnr\tsp";
                array_push($lines, ...$wtLines);
            }
        }

        if ($usedIndices !== [] && is_array($doc['index_catalog'] ?? null)) {
            $idxLines = [];
            foreach (['positions', 'resources'] as $bucket) {
                if (! is_array($doc['index_catalog'][$bucket] ?? null)) {
                    continue;
                }
                foreach ($doc['index_catalog'][$bucket] as $code => $entry) {
                    $codeStr = (string) $code;
                    if (! isset($usedIndices[$codeStr]) || ! is_array($entry)) {
                        continue;
                    }
                    $kv = self::compactScalarKv($entry, ['code', 'caption']);
                    if ($kv !== '') {
                        $idxLines[] = $codeStr."\t".$kv;
                    }
                }
            }
            if ($idxLines !== []) {
                $lines[] = "# INDICES code\tvalues";
                array_push($lines, ...array_values(array_unique($idxLines)));
            }
        }

        if (is_array($doc['coefficients'] ?? null) && $doc['coefficients'] !== []) {
            $lines[] = '# COEFFICIENTS '.self::compactInlineJson($doc['coefficients']);
        }

        $lines[] = "# POSITIONS loc\tpos\tcode\tname\tunit\tqty\tprice_base\tprice_curr\textra";
        array_push($lines, ...$posLines);

        if (is_array($doc['add_zatr_glavas'] ?? null)) {
            $azLines = [];
            foreach ($doc['add_zatr_glavas'] as $az) {
                if (! is_array($az) || ! is_array($az['items'] ?? null) || $az['items'] === []) {
                    continue;
                }
                $azLines[] = 'glava='.self::tsvCell($az['glava'] ?? '')."\t".self::compactInlineJson($az['items']);
            }
            if ($azLines !== []) {
                $lines[] = '# ADD_ZATR';
                array_push($lines, ...$azLines);
            }
        }

        return implode("\n", $lines);
    }

    /** @param array<mixed, mixed> $doc */
    private static function formatTabularXmlDigest(array $doc): string
    {
        $family = is_string($doc['schema_family'] ?? null) ? $doc['schema_family'] : 'structured_xml';
        $prefix = str_starts_with($family, 'gge') ? 'xml:gge' : 'xml:arps';

        $headerParts = ['format='.$family];
        foreach (['schema_version', 'guid'] as $k) {
            $v = self::tsvCell($doc[$k] ?? '');
            if ($v !== '') {
                $headerParts[] = $k.'='.$v;
            }
        }
        $lines = ['# STRUCTURED_XML_DIGEST '.implode(' ', $headerParts)];

        if (is_array($doc['passport'] ?? null)) {
            $kv = self::compactScalarKv($doc['passport']);
            if ($kv !== '') {
                $lines[] = '# PASSPORT '.$kv;
            }
        }

        $rawSections = is_array($doc['sections'] ?? null) ? $doc['sections'] : [];
        if ($rawSections !== []) {
            $lines[] = "# SECTIONS idx\tnum\tname\tprices";
            foreach ($rawSections as $sIdx => $sec) {
                if (! is_array($sec)) {
                    continue;
                }
                $prices = is_array($sec['section_price'] ?? null) ? self::compactScalarKv($sec['section_price']) : '';
                $lines[] = rtrim(implode("\t", [
                    (string) $sIdx,
                    self::tsvCell($sec['num'] ?? ''),
                    self::tsvCell($sec['name'] ?? ''),
                    $prices,
                ]), "\t");
            }
        }

        $lines[] = "# ITEMS loc\tkind\tpos\tcode\tname\tunit\tqty\tprice_base\tprice_curr\toverhead\tprofit\textra";
        $lastSectionKey = null;
        $rawItems = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        foreach ($rawItems as $iIdx => $item) {
            if (! is_array($item)) {
                continue;
            }
            $secIdx = is_int($item['section_index'] ?? null) ? (string) $item['section_index'] : '';
            $secNum = self::tsvCell($item['section_num'] ?? '');
            $secName = self::tsvCell($item['section_name'] ?? '');
            $secKey = $secIdx.'|'.$secNum.'|'.$secName;
            if ($secKey !== '||' && $secKey !== $lastSectionKey) {
                $label = trim(($secNum !== '' ? $secNum.'. ' : '').$secName);
                $lines[] = '## SECTION '.($secIdx !== '' ? $secIdx : '-').($label !== '' ? ' '.$label : '');
                $lastSectionKey = $secKey;
            }

            $itemPrefix = self::tsvCell($item['prefix'] ?? '');
            $itemCode = self::tsvCell($item['code'] ?? '');
            $fullCode = ($itemPrefix !== '' && $itemCode !== '' && ! str_starts_with($itemCode, $itemPrefix))
                ? $itemPrefix.' '.$itemCode
                : ($itemCode !== '' ? $itemCode : $itemPrefix);

            $qty = self::tsvCell($item['quantity_total'] ?? $item['quantity'] ?? '');
            $priceBase = self::tsvCell($item['price_base'] ?? '');
            $priceCurr = self::tsvCell($item['price_cur'] ?? $item['price_curr'] ?? $item['total_direct_cost'] ?? '');
            $overhead = self::tsvCell($item['overheads_price_cur'] ?? $item['overhead'] ?? '');
            $profit = self::tsvCell($item['profits_price_cur'] ?? $item['profit'] ?? '');

            $extra = [];
            if (($item['is_deductible'] ?? false) === true) {
                $extra[] = 'ded=1';
            }
            foreach ([
                'quantity_formula' => 'qf',
                'direct_cost' => 'dc',
                'labor_costs' => 'lc',
                'machinist_labor_costs' => 'mlc',
                'labor_workers' => 'lw',
                'labor_machinists' => 'lm',
                'node_seq' => 'seq',
                'parent_seq' => 'pseq',
                'depth' => 'depth',
            ] as $field => $short) {
                $val = self::tsvCell($item[$field] ?? '');
                if ($val !== '') {
                    $extra[] = $short.'='.$val;
                }
            }

            $loc = $prefix.':sec:'.($secIdx !== '' ? $secIdx : '0').':item:'.($iIdx + 1);
            $lines[] = rtrim(implode("\t", [
                $loc,
                self::tsvCell($item['kind'] ?? 'item'),
                self::tsvCell($item['num'] ?? ''),
                $fullCode,
                self::tsvCell($item['name'] ?? ''),
                self::tsvCell($item['unit'] ?? ''),
                $qty,
                $priceBase,
                $priceCurr,
                $overhead,
                $profit,
                implode(' ', $extra),
            ]), "\t");

            $resources = is_array($item['resources'] ?? null) ? $item['resources'] : [];
            foreach ($resources as $res) {
                if (! is_array($res)) {
                    continue;
                }
                $rExtra = [];
                if (($res['is_deductible'] ?? false) === true) {
                    $rExtra[] = 'ded=1';
                }
                foreach ([
                    'price_per_unit_base' => 'ppub',
                    'price_per_unit_cur' => 'ppuc',
                    'transport_cost' => 'tc',
                    'zsr_cost' => 'zc',
                    'quantity_formula' => 'qf',
                ] as $rField => $rShort) {
                    $rVal = self::tsvCell($res[$rField] ?? '');
                    if ($rVal !== '') {
                        $rExtra[] = $rShort.'='.$rVal;
                    }
                }
                $lines[] = rtrim(implode("\t", [
                    '  R',
                    self::tsvCell($res['resource_type'] ?? ''),
                    self::tsvCell($res['num'] ?? ''),
                    self::tsvCell($res['code'] ?? ''),
                    self::tsvCell($res['name'] ?? ''),
                    self::tsvCell($res['unit'] ?? ''),
                    self::tsvCell($res['quantity_total'] ?? $res['quantity'] ?? ''),
                    self::tsvCell($res['price_base'] ?? ''),
                    self::tsvCell($res['price_cur'] ?? $res['price_curr'] ?? ''),
                    implode(' ', $rExtra),
                ]), "\t");
            }
        }

        foreach (['totals', 'summary'] as $tailKey) {
            if (is_array($doc[$tailKey] ?? null) && $doc[$tailKey] !== []) {
                $lines[] = '# '.strtoupper($tailKey).' '.self::compactInlineJson($doc[$tailKey]);
            }
        }

        return implode("\n", $lines);
    }

    private static function tsvCell(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return '';
        }
        $str = trim((string) $value);
        if ($str === '') {
            return '';
        }

        return preg_replace('/[\t\r\n]+/', ' ', $str) ?? $str;
    }

    /**
     * @param  array<mixed, mixed>  $map
     * @param  list<string>  $skipKeys
     */
    private static function compactScalarKv(array $map, array $skipKeys = []): string
    {
        $parts = [];
        foreach ($map as $k => $v) {
            if (! is_string($k) || in_array($k, $skipKeys, true)) {
                continue;
            }
            $cell = self::tsvCell($v);
            if ($cell !== '') {
                $parts[] = $k.'='.$cell;
            }
        }

        return implode(' ', $parts);
    }

    private static function compactInlineJson(mixed $value): string
    {
        $encoded = json_encode(self::stripEmptyJsonValues($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? (preg_replace('/[\t\r\n]+/', ' ', $encoded) ?? $encoded) : '';
    }

    private static function stripEmptyJsonValues(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $cleaned = self::stripEmptyJsonValues($item);
                if ($cleaned !== null && $cleaned !== '' && $cleaned !== []) {
                    $out[] = $cleaned;
                }
            }

            return $out;
        }
        $out = [];
        foreach ($value as $k => $v) {
            if ($k === 'unmapped') {
                continue;
            }
            $cleaned = self::stripEmptyJsonValues($v);
            if ($cleaned !== null && $cleaned !== '' && $cleaned !== []) {
                $out[$k] = $cleaned;
            }
        }

        return $out;
    }
}

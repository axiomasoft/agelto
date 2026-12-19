<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Support\Numbers\EstimateBcMath;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Deterministically hydrates Compact Wire Format (Short-Key Sparse JSON v3, -61% output tokens)
 * into the canonical `agelto_attached_estimate_result.v2` structure used by EstimateArithmeticVerifier
 * and EstimateMaterializationRepository. Canonical v2 payloads pass through unchanged.
 */
final class WireToCanonicalHydrator
{
    /** @var array<string, string> */
    private const array ROW_TYPE_MAP = [
        'S' => 'section_header',
        'SH' => 'section_header',
        'SS' => 'subsection_header',
        'P' => 'item',
        'I' => 'item',
        'R' => 'item',
        'M' => 'item',
        'E' => 'item',
        'T' => 'subtotal',
        'ST' => 'subtotal',
        'SM' => 'summary_row',
        'section_header' => 'section_header',
        'subsection_header' => 'subsection_header',
        'item' => 'item',
        'subtotal' => 'subtotal',
        'summary_row' => 'summary_row',
    ];

    /** @var array<string, string> */
    private const array RESOURCE_TYPE_MAP = [
        'L' => 'labor',
        'M' => 'machine',
        'MT' => 'material',
        'E' => 'equipment',
        'O' => 'overhead',
        'X' => 'other',
        'labor' => 'labor',
        'machine' => 'machine',
        'material' => 'material',
        'equipment' => 'equipment',
        'overhead' => 'overhead',
        'other' => 'other',
    ];

    /** @var array<string, string> */
    private const array TOTAL_KIND_MAP = [
        'dc' => 'direct_costs',
        'lb' => 'labor',
        'ms' => 'machinist_salary',
        'mt' => 'materials',
        'mc' => 'machines',
        'eq' => 'equipment',
        'oh' => 'overhead',
        'pr' => 'profit',
        'lm' => 'limited',
        'cr' => 'contingency_reserve',
        'snv' => 'subtotal_no_vat',
        'ivc' => 'input_vat_compensation',
        'swc' => 'subtotal_with_compensation',
        'vat' => 'vat',
        'gt' => 'grand_total',
        'ri' => 'returnable_informational',
        'add' => 'additional',
        'oth' => 'other',
    ];

    public static function hydrateRawJsonIfCompact(string $raw): string
    {
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $raw;
        }

        // Unwrap optional multi-document v3 envelope `{schema_version, document_type, payload: {...}}`.
        if (isset($decoded['payload']) && is_array($decoded['payload']) && ! isset($decoded['estimates']) && ! isset($decoded['e'])) {
            $decoded = $decoded['payload'];
        }

        if (isset($decoded['estimates']) && is_array($decoded['estimates'])) {
            return CanonicalJson::encode(self::normalizeCanonicalIndexValues($decoded));
        }

        if (! isset($decoded['e']) || ! is_array($decoded['e'])) {
            return $raw;
        }

        $hydrated = self::normalizeCanonicalIndexValues(self::hydrateCompact(self::stringKeyed($decoded)));

        return CanonicalJson::encode($hydrated);
    }

    /**
     * @param  array<string, mixed>  $compact
     * @return array{estimates: list<array<string, mixed>>}
     */
    public static function hydrateCompact(array $compact): array
    {
        $estimates = [];
        $rawEstimates = is_array($compact['e'] ?? null) ? array_values($compact['e']) : [];

        foreach ($rawEstimates as $idx => $est) {
            if (! is_array($est)) {
                continue;
            }
            $defaultSheet = is_string($est['sh'] ?? null) ? $est['sh'] : null;
            $defaultPage = is_int($est['pg'] ?? null) ? $est['pg'] : null;
            $pp = is_array($est['pp'] ?? null) ? self::stringKeyed($est['pp']) : [];
            $rawRows = is_array($est['r'] ?? null) ? array_values($est['r']) : [];
            $rawTotals = is_array($est['tt'] ?? null) ? array_values($est['tt']) : [];

            $canonicalEst = [
                'ordinal' => is_int($est['o'] ?? null) ? $est['o'] : ($idx + 1),
                'estimate_number' => self::nullableString($est['en'] ?? null),
                'currency' => is_string($est['cur'] ?? null) && $est['cur'] !== '' ? $est['cur'] : 'RUB',
                'source_sheet_name' => $defaultSheet,
                'source_row_start' => is_int($est['rs'] ?? null) ? $est['rs'] : null,
                'source_row_end' => is_int($est['re'] ?? null) ? $est['re'] : null,
                'source_page_start' => is_int($est['ps'] ?? null) ? $est['ps'] : $defaultPage,
                'source_page_end' => is_int($est['pe'] ?? null) ? $est['pe'] : $defaultPage,
                'total_amount' => self::nullableString($est['ta'] ?? null),
                'passport' => self::hydratePassport($pp),
                'rows' => self::hydrateRows($rawRows, $defaultSheet, $defaultPage),
                'totals' => self::hydrateTotals($rawTotals, $defaultSheet, $defaultPage),
            ];

            $estimates[] = $canonicalEst;
        }

        return ['estimates' => $estimates];
    }

    /**
     * @param  array<string, mixed>  $pp
     * @return array<string, mixed>
     */
    private static function hydratePassport(array $pp): array
    {
        return [
            'estimate_type' => self::nullableString($pp['et'] ?? $pp['estimate_type'] ?? null),
            'reference' => self::nullableString($pp['ref'] ?? $pp['reference'] ?? null),
            'target' => self::nullableString($pp['tg'] ?? $pp['target'] ?? null),
            'form_variant' => self::nullableString($pp['fv'] ?? $pp['form_variant'] ?? null),
            'calc_method' => self::nullableString($pp['cm'] ?? $pp['calc_method'] ?? null),
            'tax_regime' => self::nullableString($pp['tr'] ?? $pp['tax_regime'] ?? null),
            'vat_rate' => self::nullableString($pp['vr'] ?? $pp['vat_rate'] ?? null),
            'input_vat_compensation_amount' => self::nullableString($pp['ivc'] ?? $pp['input_vat_compensation_amount'] ?? null),
            'base_year' => self::nullableInt($pp['by'] ?? $pp['base_year'] ?? null),
            'price_level' => self::nullableString($pp['pl'] ?? $pp['price_level'] ?? null),
            'regulatory_base' => self::nullableString($pp['rb'] ?? $pp['regulatory_base'] ?? null),
            'regulatory_amendments' => self::nullableString($pp['ra'] ?? $pp['regulatory_amendments'] ?? null),
            'frsn_date' => self::nullableString($pp['fd'] ?? $pp['frsn_date'] ?? null),
            'index_letter' => self::nullableString($pp['il'] ?? $pp['index_letter'] ?? null),
            'estimate_guid' => self::nullableString($pp['guid'] ?? $pp['estimate_guid'] ?? null),
            'object_name' => self::nullableString($pp['obj'] ?? $pp['object_name'] ?? null),
            'address' => self::nullableString($pp['addr'] ?? $pp['address'] ?? null),
            'software' => self::nullableString($pp['sw'] ?? $pp['software'] ?? null),
            'document_number' => self::nullableString($pp['dn'] ?? $pp['document_number'] ?? null),
            'document_date' => self::nullableString($pp['dd'] ?? $pp['document_date'] ?? null),
            'period_start' => self::nullableString($pp['ps'] ?? $pp['period_start'] ?? null),
            'period_end' => self::nullableString($pp['pe'] ?? $pp['period_end'] ?? null),
            'contract_number' => self::nullableString($pp['cn'] ?? $pp['contract_number'] ?? null),
            'contract_date' => self::nullableString($pp['cd'] ?? $pp['contract_date'] ?? null),
            'labor_hours_workers' => self::nullableString($pp['lhw'] ?? $pp['labor_hours_workers'] ?? null),
            'labor_hours_machinists' => self::nullableString($pp['lhm'] ?? $pp['labor_hours_machinists'] ?? null),
            'unit_scale_rub' => in_array($pp['us'] ?? $pp['unit_scale_rub'] ?? 1, [1000, '1000'], true) ? 1000 : 1,
            'rows_expected' => self::nullableInt($pp['re'] ?? $pp['rows_expected'] ?? null),
        ];
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private static function hydrateRows(array $rows, ?string $defaultSheet, ?int $defaultPage): array
    {
        $out = [];
        foreach ($rows as $idx => $rawRow) {
            if (! is_array($rawRow)) {
                continue;
            }
            $row = self::stringKeyed($rawRow);
            $rawType = is_string($row['t'] ?? null) ? $row['t'] : 'item';
            $rowType = self::ROW_TYPE_MAP[$rawType] ?? 'item';
            $loc = self::resolveLocation($row, $defaultSheet, $defaultPage, $idx + 1);

            $canonicalRow = [
                'row_index' => is_int($row['i'] ?? null) ? $row['i'] : ($idx + 1),
                'row_type' => $rowType,
                'source_position_number' => self::nullableString($row['p'] ?? null),
                'code' => self::nullableString($row['c'] ?? null),
                'name' => is_string($row['n'] ?? null) ? $row['n'] : '',
                'unit' => self::nullableString($row['u'] ?? null),
                'quantity' => self::nullableString($row['q'] ?? null),
                'is_deductible' => (bool) ($row['dd'] ?? false),
                'unit_price_base' => self::nullableString($row['ub'] ?? null),
                'unit_price_curr' => self::nullableString($row['cu'] ?? null),
                'index_code' => self::nullableString($row['ic'] ?? null),
                'index_value' => self::nullableString($row['iv'] ?? null),
                'total_price_base' => self::nullableString($row['tb'] ?? null),
                'total_price_curr' => self::nullableString($row['ct'] ?? null),
                'work_type_name' => self::nullableString($row['wt'] ?? null),
                'vor_formula' => self::nullableString($row['vf'] ?? $row['qf'] ?? null),
                'vor_project_link' => self::nullableString($row['vl'] ?? null),
                'equipment_costs' => self::hydrateEquipmentCosts($row['eq'] ?? null, $row),
                'modifiers' => self::hydrateModifiers($row['md'] ?? null),
                'ks3_amounts' => self::hydrateKs3($row['ks3'] ?? null),
                'quality' => self::hydrateQuality($row['ql'] ?? null),
                'source_location' => $loc,
                'resources' => self::hydrateResources($row['rs'] ?? null),
            ];

            // Optional extended fields present in canonical v2 schema (FOT/NR/SP).
            foreach ([
                'ft' => 'fot_curr',
                'nrb' => 'nr_rate_base',
                'nrc' => 'nr_coeff',
                'nr' => 'nr_rate_applied',
                'nt' => 'nr_amount',
                'spb' => 'sp_rate_base',
                'spc' => 'sp_coeff',
                'sr' => 'sp_rate_applied',
                'st' => 'sp_amount',
            ] as $short => $full) {
                if (array_key_exists($short, $row) && $row[$short] !== null) {
                    $canonicalRow[$full] = self::nullableString($row[$short]);
                }
            }
            if (is_int($row['nrt'] ?? null)) {
                $canonicalRow['nr_table_item'] = $row['nrt'];
            }

            $out[] = $canonicalRow;
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $totals
     * @return list<array<string, mixed>>
     */
    private static function hydrateTotals(array $totals, ?string $defaultSheet, ?int $defaultPage): array
    {
        $out = [];
        foreach ($totals as $idx => $rawNode) {
            if (! is_array($rawNode)) {
                continue;
            }
            $node = self::stringKeyed($rawNode);
            $rawKind = self::nullableString($node['k'] ?? $node['kind'] ?? null);
            $kind = $rawKind !== null ? (self::TOTAL_KIND_MAP[$rawKind] ?? $rawKind) : null;
            $out[] = [
                'node_id' => is_string($node['id'] ?? null) ? $node['id'] : 't'.($idx + 1),
                'parent_id' => self::nullableString($node['pid'] ?? null),
                'label' => self::stringOrEmpty($node['l'] ?? $node['label'] ?? null),
                'kind' => $kind,
                'rate' => self::nullableString($node['rt'] ?? $node['rate'] ?? null),
                'value' => self::nullableString($node['v'] ?? $node['value'] ?? null),
                'chapter_number' => self::nullableInt($node['ch'] ?? $node['chapter_number'] ?? null),
                'source_location' => self::resolveLocation($node, $defaultSheet, $defaultPage, $idx + 1),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function resolveLocation(array $row, ?string $defaultSheet, ?int $defaultPage, int $fallbackLine): string
    {
        if (is_string($row['loc'] ?? null) && $row['loc'] !== '') {
            return $row['loc'];
        }
        $sheet = is_string($row['sh'] ?? null) ? $row['sh'] : $defaultSheet;
        $line = is_int($row['ln'] ?? null) ? $row['ln'] : $fallbackLine;
        if ($sheet !== null && $sheet !== '') {
            return "sheet:{$sheet}:row:{$line}";
        }
        $page = is_int($row['pg'] ?? null) ? $row['pg'] : ($defaultPage ?? 1);

        return "page:{$page}:line:{$line}";
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{transport_cost: ?string, zsr_cost: ?string}|null
     */
    private static function hydrateEquipmentCosts(mixed $eq, array $row): ?array
    {
        if (is_array($eq)) {
            return [
                'transport_cost' => self::nullableString($eq['tc'] ?? $eq['transport_cost'] ?? null),
                'zsr_cost' => self::nullableString($eq['zc'] ?? $eq['zsr_cost'] ?? null),
            ];
        }
        if (isset($row['tc']) || isset($row['zc'])) {
            return [
                'transport_cost' => self::nullableString($row['tc'] ?? null),
                'zsr_cost' => self::nullableString($row['zc'] ?? null),
            ];
        }

        return null;
    }

    /** @return list<array{code: ?string, value: string, kind: ?string}> */
    private static function hydrateModifiers(mixed $mods): array
    {
        if (! is_array($mods)) {
            return [];
        }
        $out = [];
        foreach ($mods as $m) {
            if (! is_array($m)) {
                continue;
            }
            if (array_is_list($m)) {
                // Tuple form: [code, value, kind?]
                $val = self::nullableString($m[1] ?? null);
                if ($val === null) {
                    continue;
                }
                $out[] = [
                    'code' => self::nullableString($m[0] ?? null),
                    'value' => $val,
                    'kind' => self::nullableString($m[2] ?? null),
                ];
            } else {
                $val = self::nullableString($m['v'] ?? $m['value'] ?? null);
                if ($val === null) {
                    continue;
                }
                $out[] = [
                    'code' => self::nullableString($m['c'] ?? $m['code'] ?? null),
                    'value' => $val,
                    'kind' => self::nullableString($m['k'] ?? $m['kind'] ?? null),
                ];
            }
        }

        return $out;
    }

    /** @return array{since_start: ?string, since_year_start: ?string, reporting_period: ?string}|null */
    private static function hydrateKs3(mixed $ks3): ?array
    {
        if (! is_array($ks3)) {
            return null;
        }
        if (array_is_list($ks3)) {
            return [
                'since_start' => self::nullableString($ks3[0] ?? null),
                'since_year_start' => self::nullableString($ks3[1] ?? null),
                'reporting_period' => self::nullableString($ks3[2] ?? null),
            ];
        }

        return [
            'since_start' => self::nullableString($ks3['ss'] ?? $ks3['since_start'] ?? null),
            'since_year_start' => self::nullableString($ks3['sy'] ?? $ks3['since_year_start'] ?? null),
            'reporting_period' => self::nullableString($ks3['rp'] ?? $ks3['reporting_period'] ?? null),
        ];
    }

    /** @return array{reason: string, fields: list<string>}|null */
    private static function hydrateQuality(mixed $ql): ?array
    {
        if (! is_array($ql)) {
            return null;
        }
        $rawFields = $ql['f'] ?? $ql['fields'] ?? null;
        $fields = [];
        if (is_array($rawFields)) {
            foreach ($rawFields as $field) {
                if (is_string($field)) {
                    $fields[] = $field;
                }
            }
        }

        return [
            'reason' => 'unreadable',
            'fields' => $fields,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function hydrateResources(mixed $resources): array
    {
        if (! is_array($resources)) {
            return [];
        }
        $out = [];
        foreach ($resources as $res) {
            if (! is_array($res)) {
                continue;
            }
            if (array_is_list($res)) {
                // Tuple: [type, code, name, unit, qty, price_curr, price_base?, is_deductible?]
                $rawType = is_string($res[0] ?? null) ? $res[0] : 'material';
                $out[] = [
                    'resource_type' => self::RESOURCE_TYPE_MAP[$rawType] ?? 'other',
                    'code' => self::nullableString($res[1] ?? null),
                    'name' => is_string($res[2] ?? null) ? $res[2] : '',
                    'unit' => self::nullableString($res[3] ?? null),
                    'quantity' => self::nullableString($res[4] ?? null),
                    'is_deductible' => (bool) ($res[7] ?? false),
                    'price_base' => self::nullableString($res[6] ?? null),
                    'price_curr' => self::nullableString($res[5] ?? null),
                    'index_code' => null,
                    'index_value' => null,
                    'transport_cost' => null,
                    'zsr_cost' => null,
                ];
            } else {
                $rawTypeVal = $res['rt'] ?? $res['resource_type'] ?? null;
                $rawType = is_string($rawTypeVal) ? $rawTypeVal : 'material';
                $out[] = [
                    'resource_type' => self::RESOURCE_TYPE_MAP[$rawType] ?? 'other',
                    'code' => self::nullableString($res['c'] ?? $res['code'] ?? null),
                    'name' => self::stringOrEmpty($res['n'] ?? $res['name'] ?? null),
                    'unit' => self::nullableString($res['u'] ?? $res['unit'] ?? null),
                    'quantity' => self::nullableString($res['q'] ?? $res['quantity'] ?? null),
                    'is_deductible' => (bool) ($res['dd'] ?? $res['is_deductible'] ?? false),
                    'price_base' => self::nullableString($res['pb'] ?? $res['price_base'] ?? null),
                    'price_curr' => self::nullableString($res['pc'] ?? $res['price_curr'] ?? null),
                    'index_code' => self::nullableString($res['ic'] ?? $res['index_code'] ?? null),
                    'index_value' => self::nullableString($res['iv'] ?? $res['index_value'] ?? null),
                    'transport_cost' => self::nullableString($res['tc'] ?? $res['transport_cost'] ?? null),
                    'zsr_cost' => self::nullableString($res['zc'] ?? $res['zsr_cost'] ?? null),
                ];
            }
        }

        return $out;
    }

    /**
     * Normalizes composite БИМ `index_value` strings (e.g. `"32.15; 14.87; 7.94"` for ОТ; ЭМ; МР)
     * across both canonical v2 and hydrated compact v3 payloads: single comma-decimals are normalized
     * to dot-decimals, while multi-value / non-numeric index strings are preserved in `index_code`
     * with `index_value` cleared to `null` so numeric DB columns and contract validation never reject
     * valid element-wise БИМ estimates.
     *
     * @param  array<mixed, mixed>  $payload
     * @return array<mixed, mixed>
     */
    private static function normalizeCanonicalIndexValues(array $payload): array
    {
        if (! isset($payload['estimates']) || ! is_array($payload['estimates'])) {
            return $payload;
        }

        foreach ($payload['estimates'] as $estIdx => $estimate) {
            if (! is_array($estimate) || ! isset($estimate['rows']) || ! is_array($estimate['rows'])) {
                continue;
            }
            $rows = $estimate['rows'];
            foreach ($rows as $rowIdx => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $row = self::normalizeIndexPair($row);
                if (isset($row['resources']) && is_array($row['resources'])) {
                    foreach ($row['resources'] as $resIdx => $resource) {
                        if (is_array($resource)) {
                            $row['resources'][$resIdx] = self::normalizeIndexPair($resource);
                        }
                    }
                }
                $rows[$rowIdx] = $row;
            }
            $estimate['rows'] = $rows;
            $payload['estimates'][$estIdx] = $estimate;
        }

        return $payload;
    }

    /**
     * @param  array<mixed, mixed>  $entry
     * @return array<mixed, mixed>
     */
    private static function normalizeIndexPair(array $entry): array
    {
        if (! array_key_exists('index_value', $entry) || ! is_string($entry['index_value'])) {
            return $entry;
        }

        $trimmed = trim($entry['index_value']);
        if ($trimmed === '') {
            $entry['index_value'] = null;

            return $entry;
        }

        if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $trimmed) === 1) {
            $entry['index_value'] = $trimmed;

            return $entry;
        }

        if (preg_match('/^-?[0-9]+,[0-9]+$/D', $trimmed) === 1) {
            $entry['index_value'] = str_replace(',', '.', $trimmed);

            return $entry;
        }

        // Composite or descriptive index (e.g. "32.15; 14.87; 7.94" or "ОТ=32.15 / ЭМ=14.87"):
        // preserve the raw text in `index_code` and clear the scalar numeric `index_value`.
        $existingCode = is_string($entry['index_code'] ?? null) ? trim($entry['index_code']) : '';
        if ($existingCode === '') {
            $entry['index_code'] = $trimmed;
        } elseif (! str_contains($existingCode, $trimmed)) {
            $entry['index_code'] = $existingCode.' ('.$trimmed.')';
        }
        $entry['index_value'] = null;

        return $entry;
    }

    /**
     * @param  array<mixed, mixed>  $map
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function stringOrEmpty(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }

            // Фиксированный `%.10F` печатал двоичный хвост крупных сумм
            // (12345678901.23 → «12345678901.2299995422»). Общее правило
            // ограничивает запись 15 значащими цифрами, как в Excel и Rust-ките.
            return EstimateBcMath::floatText($value);
        }

        return null;
    }
}

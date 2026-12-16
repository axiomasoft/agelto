<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Numbers\DecimalNormalizer;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic inspector that distinguishes 12-column 421/пр BIM (Прил. № 2) vs
 * 12-column 421/пр RIM (Прил. № 3) where columns 9, 10, 11 swap roles, and also
 * handles 11-column МДС 81-35 merged headers, col 6<->7 swaps, and 2-story cells (04 §3.2.2).
 *
 * All arithmetic runs strictly in PHP 8.6 BCMath (zero floats, zero eval()).
 */
final class Column10SwapInspector
{
    public const string REASON_SWAP_CORRECTED = 'column10_swap_corrected';

    public const string REASON_AMBIGUOUS_ARITHMETIC = 'column10_ambiguous_arithmetic';

    public const string REASON_HEADER_ARITHMETIC_CONFLICT = 'column10_header_arithmetic_conflict';

    public const string REASON_MDS_COL6_COL7_SWAPPED = 'mds_col6_col7_swapped';

    private const int MAX_SAMPLED_ROWS = 10;

    /** @var numeric-string */
    private const string ARITHMETIC_TOLERANCE = '0.02';

    /** @var list<string> */
    private const array DEFAULT_BIM_COL9_SIGNATURES = ['коэффициент', 'коэф'];

    /** @var list<string> */
    private const array DEFAULT_RIM_COL9_SIGNATURES = ['индекс', 'госр'];

    /** @var list<string> */
    private const array DEFAULT_RIM_COL10_SIGNATURES = ['текущем', 'текущ', 'на единицу', 'на ед.', 'на ед'];

    /** @var list<string> */
    private array $bimCol9Signatures;

    /** @var list<string> */
    private array $rimCol9Signatures;

    /** @var list<string> */
    private array $rimCol10Signatures;

    /**
     * @param  list<string>|null  $bimCol9Signatures
     * @param  list<string>|null  $rimCol9Signatures
     * @param  list<string>|null  $rimCol10Signatures
     */
    public function __construct(
        private readonly ?ParsingDictionaryRepository $dictionaries = null,
        ?array $bimCol9Signatures = null,
        ?array $rimCol9Signatures = null,
        ?array $rimCol10Signatures = null,
    ) {
        if ($bimCol9Signatures === null || $rimCol9Signatures === null || $rimCol10Signatures === null) {
            [$dbBim9, $dbRim9, $dbRim10] = $this->loadSignatureRules();
            $bimCol9Signatures ??= $dbBim9;
            $rimCol9Signatures ??= $dbRim9;
            $rimCol10Signatures ??= $dbRim10;
        }

        $this->bimCol9Signatures = $this->normalizeSignatures($bimCol9Signatures);
        $this->rimCol9Signatures = $this->normalizeSignatures($rimCol9Signatures);
        $this->rimCol10Signatures = $this->normalizeSignatures($rimCol10Signatures);
    }

    /**
     * Flattens 2-3 merged header rows per column into `"parent | child"` strings,
     * collapsing vertically repeated merge anchor text.
     *
     * @param  list<list<string>>  $headerRows
     * @return list<string>
     */
    public static function flattenMergedHeaders(array $headerRows): array
    {
        if ($headerRows === []) {
            return [];
        }

        $maxCols = 0;
        foreach ($headerRows as $row) {
            $count = count($row);
            if ($count > $maxCols) {
                $maxCols = $count;
            }
        }

        $merged = [];
        for ($col = 0; $col < $maxCols; $col++) {
            $parts = [];
            $lastLower = null;

            foreach ($headerRows as $row) {
                $raw = $row[$col] ?? '';
                $clean = trim((string) preg_replace('/\s+/u', ' ', $raw));
                if ($clean === '') {
                    continue;
                }

                $lower = mb_strtolower($clean, 'UTF-8');
                if ($lower === $lastLower) {
                    continue;
                }

                $parts[] = $clean;
                $lastLower = $lower;
            }

            $merged[] = implode(' | ', $parts);
        }

        return $merged;
    }

    /**
     * Inspects a 12-column grid BEFORE or WITHOUT `column_mapper` using:
     * - Rule 1 (col 9 merged header signature)
     * - Rule 2 (col 10 merged header signature)
     * - Rule 3 (BCMath arithmetic invariant on first 10 numeric rows, tolerance <= 0.02).
     *
     * @param  list<string>  $mergedHeaders
     * @param  list<list<string>>  $dataRows
     */
    public function inspect12ColumnGrid(
        array $mergedHeaders,
        array $dataRows,
        int $offset = 0,
        ?int $col7Index = null,
        ?int $col8Index = null,
        ?int $col9Index = null,
        ?int $col10Index = null,
        ?int $col11Index = null,
        ?int $col12Index = null,
    ): Column10InspectionResult {
        $c7 = $col7Index ?? ($offset + 6);
        $c8 = $col8Index ?? ($offset + 7);
        $c9 = $col9Index ?? ($offset + 8);
        $c10 = $col10Index ?? ($offset + 9);
        $c11 = $col11Index ?? ($offset + 10);
        $c12 = $col12Index ?? ($offset + 11);

        $headerVoteCol9 = $this->voteCol9Header($mergedHeaders[$c9] ?? '');
        $headerVoteCol10 = $this->voteCol10Header($mergedHeaders[$c10] ?? '');

        $sampled = 0;
        $bimMatches = 0;
        $bimTotalBasedMatches = 0;
        $bimUnitIndexedMatches = 0;
        $rimMatches = 0;

        foreach ($dataRows as $cells) {
            if ($sampled >= self::MAX_SAMPLED_ROWS) {
                break;
            }

            $rawCol8 = $cells[$c8] ?? '';
            $qty = $this->parseNumeric($cells[$c7] ?? '');
            $col8Val = $this->parseNumeric($rawCol8);
            $rawCol9 = $cells[$c9] ?? '';
            $col10Val = $this->parseNumeric($cells[$c10] ?? '');
            $rawCol11 = $cells[$c11] ?? '';
            $col12Val = $this->parseNumeric($cells[$c12] ?? '');

            if ($qty === null || $col10Val === null || $col12Val === null) {
                continue;
            }

            // Skip completely zero rows — they satisfy every multiplicative identity trivially.
            if (bccomp($qty, '0', 6) === 0 && bccomp($col10Val, '0', 4) === 0 && bccomp($col12Val, '0', 4) === 0) {
                continue;
            }

            // Skip column numbering rows like [..., 7, 8, 9, 10, 11, 12]
            if ($this->isNumberingSample($qty, $col8Val, $rawCol9, $col10Val, $rawCol11, $col12Val)) {
                continue;
            }

            $sampled++;

            [$matchesBimTotalBased, $matchesBimUnitIndexed, $matchesRim] = $this->evaluateRowArithmetic(
                qty: $qty,
                col8Val: $col8Val,
                rawCol9: $rawCol9,
                col10Val: $col10Val,
                rawCol11: $rawCol11,
                col12Val: $col12Val,
                rawCol8: $rawCol8,
            );

            if ($matchesBimTotalBased) {
                $bimTotalBasedMatches++;
            }
            if ($matchesBimUnitIndexed) {
                $bimUnitIndexedMatches++;
            }
            if ($matchesBimTotalBased || $matchesBimUnitIndexed) {
                $bimMatches++;
            }
            if ($matchesRim) {
                $rimMatches++;
            }
        }

        return $this->decide12ColumnOutcome(
            sampled: $sampled,
            bimMatches: $bimMatches,
            rimMatches: $rimMatches,
            headerVoteCol9: $headerVoteCol9,
            headerVoteCol10: $headerVoteCol10,
            bimTotalBasedMatches: $bimTotalBasedMatches,
            bimUnitIndexedMatches: $bimUnitIndexedMatches,
        );
    }

    /**
     * Runs AFTER `column_mapper` on a sheet mapping, detecting BIM<->RIM swaps on cols 9/10/11
     * (force-swapping and logging `column10_swap_corrected`) or flagging unresolved ambiguity
     * (`ambiguous = true`) for auto-escalation. Also detects 11-col МДС 81-35 col 6<->7 swaps.
     *
     * @param  list<string>  $mergedHeaders
     * @param  list<list<string>>  $dataRows
     */
    public function inspectAndCorrectSheet(
        ColumnMapperSheet $sheet,
        array $mergedHeaders,
        array $dataRows,
    ): Column10InspectionResult {
        if (! $sheet->is_estimate_sheet) {
            return new Column10InspectionResult(
                detectedVariant: $sheet->form_variant,
                detectedCalcMethod: $sheet->calc_method,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: 0,
                bimMatches: 0,
                rimMatches: 0,
                correctedSheet: $sheet,
            );
        }

        if ($sheet->form_variant === EstimateFormVariant::Mds8135_11Col) {
            $offset = $sheet->columns->position_no ?? 0;
            $mds = $this->inspectMds11ColHeaders($mergedHeaders, $offset);

            return new Column10InspectionResult(
                detectedVariant: EstimateFormVariant::Mds8135_11Col,
                detectedCalcMethod: $sheet->calc_method ?? CalcMethod::BaseIndex,
                swapCorrected: false,
                ambiguous: false,
                reason: $mds['swapped'] ? self::REASON_MDS_COL6_COL7_SWAPPED : null,
                sampledRows: 0,
                bimMatches: 0,
                rimMatches: 0,
                mdsCols6And7Swapped: $mds['swapped'],
                correctedSheet: $sheet,
            );
        }

        $indices = $this->resolve12ColumnIndices($sheet);
        if ($indices === null) {
            return new Column10InspectionResult(
                detectedVariant: $sheet->form_variant,
                detectedCalcMethod: $sheet->calc_method,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: 0,
                bimMatches: 0,
                rimMatches: 0,
                correctedSheet: $sheet,
            );
        }

        [$c7, $c8, $c9, $c10, $c11, $c12] = $indices;

        $base = $this->inspect12ColumnGrid(
            mergedHeaders: $mergedHeaders,
            dataRows: $dataRows,
            offset: max(0, $c7 - 6),
            col7Index: $c7,
            col8Index: $c8,
            col9Index: $c9,
            col10Index: $c10,
            col11Index: $c11,
            col12Index: $c12,
        );

        if ($base->ambiguous || $base->detectedVariant === null) {
            return $base;
        }

        $targetVariant = $base->detectedVariant;
        $targetMethod = $base->detectedCalcMethod ?? ($targetVariant === EstimateFormVariant::Rim421_12Col ? CalcMethod::ResourceIndex : CalcMethod::BaseIndex);
        $targetBimLayout = $base->detectedBimLayout ?? 'total_based';

        $needsSwap = $this->sheetNeeds12ColCorrection($sheet, $targetVariant, $c8, $c9, $c10, $c11, $targetBimLayout);

        if (! $needsSwap) {
            return new Column10InspectionResult(
                detectedVariant: $targetVariant,
                detectedCalcMethod: $targetMethod,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: $base->sampledRows,
                bimMatches: $base->bimMatches,
                rimMatches: $base->rimMatches,
                headerVoteCol9: $base->headerVoteCol9,
                headerVoteCol10: $base->headerVoteCol10,
                correctedSheet: $sheet,
                detectedBimLayout: $base->detectedBimLayout,
            );
        }

        if ($targetVariant === EstimateFormVariant::Bim421_12Col && $targetBimLayout === 'unit_indexed') {
            $correctedColumns = $sheet->columns->withOverrides([
                'unit_price_base' => $c9,
                'index_value' => $c10,
                'unit_price_curr' => $c11,
                'total_price_curr' => $sheet->columns->total_price_curr ?? $c12,
                'total_price_base' => in_array($sheet->columns->total_price_base, [$c9, $c10, $c11], true) ? null : $sheet->columns->total_price_base,
                'cost_coefficients' => $c8,
            ]);
        } elseif ($targetVariant === EstimateFormVariant::Bim421_12Col) {
            $correctedColumns = $sheet->columns->withOverrides([
                'unit_price_base' => in_array($sheet->columns->unit_price_base, [$c9, $c10, $c11], true) ? $c8 : ($sheet->columns->unit_price_base ?? $c8),
                'cost_coefficients' => $c9,
                'total_price_base' => $c10,
                'index_value' => $c11,
                'unit_price_curr' => null,
                'total_price_curr' => $sheet->columns->total_price_curr ?? $c12,
            ]);
        } else {
            $correctedColumns = $sheet->columns->withOverrides([
                'unit_price_base' => in_array($sheet->columns->unit_price_base, [$c9, $c10, $c11], true) ? $c8 : ($sheet->columns->unit_price_base ?? $c8),
                'index_value' => $c9,
                'unit_price_curr' => $c10,
                'cost_coefficients' => $c11,
                'total_price_base' => null,
                'total_price_curr' => $sheet->columns->total_price_curr ?? $c12,
            ]);
        }

        $correctedSheet = $sheet->withCorrectedMapping(
            formVariant: $targetVariant,
            calcMethod: $targetMethod,
            columns: $correctedColumns,
        );

        $this->logSwapCorrection($sheet, $correctedSheet, $base);

        return new Column10InspectionResult(
            detectedVariant: $targetVariant,
            detectedCalcMethod: $targetMethod,
            swapCorrected: true,
            ambiguous: false,
            reason: self::REASON_SWAP_CORRECTED,
            sampledRows: $base->sampledRows,
            bimMatches: $base->bimMatches,
            rimMatches: $base->rimMatches,
            headerVoteCol9: $base->headerVoteCol9,
            headerVoteCol10: $base->headerVoteCol10,
            correctedSheet: $correctedSheet,
            detectedBimLayout: $base->detectedBimLayout,
        );
    }

    /**
     * Inspects 11-column МДС 81-35 merged headers to detect col 6 <-> col 7 swap
     * (standard: col 6 = ЭМ / в т.ч. ОТм, col 7 = ОТ; swapped: col 6 = ОТ, col 7 = ЭМ / в т.ч. ОТм).
     *
     * @param  list<string>  $mergedHeaders
     * @return array{swapped: bool, col6_role: string, col7_role: string}
     */
    public function inspectMds11ColHeaders(array $mergedHeaders, int $offset = 0): array
    {
        $h6 = mb_strtolower($mergedHeaders[$offset + 5] ?? '', 'UTF-8');
        $h7 = mb_strtolower($mergedHeaders[$offset + 6] ?? '', 'UTF-8');

        $isMachine = static fn (string $h): bool => str_contains($h, 'машин')
            || str_contains($h, 'эксплуат')
            || str_contains($h, 'экспл.')
            || str_contains($h, 'экспл.маш')
            || preg_match('/\b(?:эм|зпм|отм)\b/u', $h) === 1;
        $isLaborOnly = static fn (string $h): bool => ! $isMachine($h) && (
            str_contains($h, 'оплат')
            || str_contains($h, 'труда')
            || str_contains($h, 'з/п')
            || str_contains($h, 'зарплат')
            || str_contains($h, 'заработн')
            || preg_match('/\b(?:от|зп)\b/u', $h) === 1
        );

        $swapped = $isLaborOnly($h6) && $isMachine($h7);

        return [
            'swapped' => $swapped,
            'col6_role' => $swapped ? 'unit_labor' : 'unit_machines_and_machinist',
            'col7_role' => $swapped ? 'unit_machines_and_machinist' : 'unit_labor',
        ];
    }

    /**
     * Splits 2-story newline cells in 11-column МДС 81-35 (cols 6/7/10 ЭМ/ЗПМ, col 11 чел.-ч).
     *
     * @return array{top: numeric-string|null, bottom: numeric-string|null}
     */
    public static function splitTwoStoryCell(string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($raw));
        if ($normalized === '') {
            return ['top' => null, 'bottom' => null];
        }

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $normalized)),
            static fn (string $line): bool => $line !== '',
        ));

        if ($lines === []) {
            return ['top' => null, 'bottom' => null];
        }

        $top = DecimalNormalizer::normalize($lines[0], allowLeadingDot: true);
        $bottom = isset($lines[1]) ? DecimalNormalizer::normalize($lines[1], allowLeadingDot: true) : null;

        return ['top' => $top, 'bottom' => $bottom];
    }

    /**
     * Splits combined col 4 ("Количество и ед. изм.") of 11-column МДС 81-35.
     * Supports `"100 м2\n2,5"`, `"2,5\n100 м2"`, `"15 шт"`, `"1 250,5 м3"`.
     *
     * @return array{quantity: numeric-string|null, unit: ?string}
     */
    public static function splitQuantityAndUnit(string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($raw));
        if ($normalized === '') {
            return ['quantity' => null, 'unit' => null];
        }

        // Case 1: 2-story newline cell ("100 м2\n2,5" or "2,5\n100 м2")
        if (str_contains($normalized, "\n")) {
            $lines = array_values(array_filter(
                array_map('trim', explode("\n", $normalized)),
                static fn (string $line): bool => $line !== '',
            ));
            if (count($lines) >= 2) {
                $firstNum = DecimalNormalizer::normalize($lines[0], allowLeadingDot: true);
                $secondNum = DecimalNormalizer::normalize($lines[1], allowLeadingDot: true);

                if ($firstNum !== null && $secondNum === null) {
                    return ['quantity' => $firstNum, 'unit' => $lines[1]];
                }
                if ($secondNum !== null && $firstNum === null) {
                    return ['quantity' => $secondNum, 'unit' => $lines[0]];
                }
            }
        }

        // Case 2: Pure numeric value without unit
        $pureNumber = DecimalNormalizer::normalize($normalized, allowLeadingDot: true);
        if ($pureNumber !== null) {
            return ['quantity' => $pureNumber, 'unit' => null];
        }

        // Case 3: Leading number followed by unit ("15 шт", "1 250,5 м3", "2,5 100 м2")
        if (preg_match('/^([+-]?\d(?:[\d \x{00A0}\x{202F}]*\d)?(?:[.,]\d+)?)\s+(.+)$/u', $normalized, $matches) === 1) {
            $qty = DecimalNormalizer::normalize($matches[1], allowLeadingDot: true);
            $unit = trim($matches[2]);
            if ($qty !== null && $unit !== '') {
                return ['quantity' => $qty, 'unit' => $unit];
            }
        }

        // Case 4: Unit followed by trailing number ("м3 10,5")
        if (preg_match('/^(.+?)\s+([+-]?\d(?:[\d \x{00A0}\x{202F}]*\d)?(?:[.,]\d+)?)$/u', $normalized, $matches) === 1) {
            $qty = DecimalNormalizer::normalize($matches[2], allowLeadingDot: true);
            $unit = trim($matches[1]);
            if ($qty !== null && $unit !== '') {
                return ['quantity' => $qty, 'unit' => $unit];
            }
        }

        return ['quantity' => null, 'unit' => $normalized];
    }

    /**
     * Parses a scalar or compound multiplicative coefficient cell (e.g. `"1,15"`, `"1.15 * 1.25"`,
     * `"К=1,15\nК=1,2"`) strictly via BCMath (zero floats, zero eval()).
     *
     * @return numeric-string|null
     */
    public static function parseMultiplier(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '-' || $trimmed === '—' || $trimmed === '–' || str_starts_with($trimmed, '=')) {
            return null;
        }

        $direct = DecimalNormalizer::normalize($trimmed, allowLeadingDot: true);
        if ($direct !== null) {
            return $direct;
        }

        // Normalize multiplication sign × and Cyrillic х/Х between numeric/coeff tokens without corrupting words.
        $cleaned = str_replace('×', '*', $trimmed);
        $cleaned = (string) preg_replace('/(?<=[\d.,])\s*[хХ]\s*(?=[+-]?[\d.,]|[КкKk]\s*=)/u', '*', $cleaned);
        $lines = preg_split('/\R+/u', $cleaned);
        if (! is_array($lines)) {
            return null;
        }

        $product = null;
        foreach ($lines as $line) {
            $trimmedLine = trim($line);
            if ($trimmedLine === '') {
                continue;
            }

            $factors = preg_split('/[*;]/u', $trimmedLine);
            if (! is_array($factors)) {
                return null;
            }

            foreach ($factors as $factor) {
                $token = trim($factor);
                if ($token === '') {
                    return null;
                }
                if (preg_match('/^(?:[КкKk][а-яА-Яa-zA-Z0-9_]*\s*=\s*)?([+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)(?:[eE][+-]?\d+)?)$/u', $token, $m) !== 1) {
                    return null;
                }
                $num = DecimalNormalizer::normalize($m[1], allowLeadingDot: true);
                if ($num === null) {
                    return null;
                }
                $product = $product === null ? $num : bcmul($product, $num, 6);
            }
        }

        return $product;
    }

    /**
     * @param  numeric-string  $qty
     * @param  numeric-string|null  $col8Val
     * @param  numeric-string  $col10Val
     * @param  numeric-string  $col12Val
     * @return array{0: bool, 1: bool, 2: bool} [bimTotalBased, bimUnitIndexed, rim]
     */
    private function evaluateRowArithmetic(
        string $qty,
        ?string $col8Val,
        string $rawCol9,
        string $col10Val,
        string $rawCol11,
        string $col12Val,
        string $rawCol8 = '',
    ): array {
        $col8Blank = self::isBlankOrDash($rawCol8);
        $col8Coeff = $col8Blank ? '1' : self::parseMultiplier($rawCol8);
        $col9Blank = self::isBlankOrDash($rawCol9);
        $col11Blank = self::isBlankOrDash($rawCol11);

        $col9Coeff = $col9Blank ? '1' : self::parseMultiplier($rawCol9);
        $col9Numeric = $col9Blank ? '1' : $this->parseNumeric($rawCol9);
        $col9ExplicitNumeric = $col9Blank ? null : $this->parseNumeric($rawCol9);
        $col11Numeric = $col11Blank ? '1' : $this->parseNumeric($rawCol11);
        $col11ExplicitNumeric = $col11Blank ? null : $this->parseNumeric($rawCol11);
        $col11Coeff = $col11Blank ? '1' : self::parseMultiplier($rawCol11);

        // Canonical unit-indexed 12-col BIM (Прил. 2):
        // col8 = cost_coefficients (optional, defaults to 1), col9 = unit base,
        // col10 = conversion index, col11 = unit current (= col9 * col10),
        // col12 = total current (= qty * col8 * col11 = qty * col8 * col9 * col10).
        $matchesBimUnitIndexed = $col8Coeff !== null
            && $col9ExplicitNumeric !== null
            && $col11ExplicitNumeric !== null
            && $this->withinTolerance(bcmul($col9ExplicitNumeric, $col10Val, 6), $col11ExplicitNumeric)
            && $this->withinTolerance(bcmul(bcmul($qty, $col8Coeff, 6), $col11ExplicitNumeric, 6), $col12Val)
            && $this->withinTolerance(bcmul(bcmul(bcmul($qty, $col8Coeff, 6), $col9ExplicitNumeric, 6), $col10Val, 6), $col12Val);

        if ($col8Val !== null) {
            // Full 12-col row (cols 7..12 populated):
            // BIM (Прил. 2 total-based): col7 * col8 * (col9 ?? 1) ≈ col10  AND  col10 * (col11 ?? 1) ≈ col12
            $matchesBimTotalBased = $col9Coeff !== null
                && $col11Numeric !== null
                && $this->withinTolerance(bcmul(bcmul($qty, $col8Val, 6), $col9Coeff, 6), $col10Val)
                && $this->withinTolerance(bcmul($col10Val, $col11Numeric, 6), $col12Val);

            // RIM (Прил. 3): col8 * (col9 ?? 1) ≈ col10  AND  col7 * col10 * (col11 ?? 1) ≈ col12
            $matchesRim = $col9Numeric !== null
                && $col11Coeff !== null
                && $this->withinTolerance(bcmul($col8Val, $col9Numeric, 6), $col10Val)
                && $this->withinTolerance(bcmul(bcmul($qty, $col10Val, 6), $col11Coeff, 6), $col12Val);

            return [$matchesBimTotalBased, $matchesBimUnitIndexed, $matchesRim];
        }

        // Partial row without col 8 (e.g. ФГИС ЦС / КА direct current price in RIM, or canonical unit-indexed BIM without col 8):
        // Total-based BIM requires explicit index in col11; RIM checks col7 * col10 * (col11 ?? 1) ≈ col12.
        $matchesBimTotalBased = ! $matchesBimUnitIndexed
            && $col11ExplicitNumeric !== null
            && $this->withinTolerance(bcmul($col10Val, $col11ExplicitNumeric, 6), $col12Val);
        $matchesRim = $col11Coeff !== null
            && $this->withinTolerance(bcmul(bcmul($qty, $col10Val, 6), $col11Coeff, 6), $col12Val);

        return [$matchesBimTotalBased, $matchesBimUnitIndexed, $matchesRim];
    }

    private static function isBlankOrDash(string $raw): bool
    {
        $trimmed = trim($raw);

        return $trimmed === '' || $trimmed === '-' || $trimmed === '—' || $trimmed === '–';
    }

    private function decide12ColumnOutcome(
        int $sampled,
        int $bimMatches,
        int $rimMatches,
        ?EstimateFormVariant $headerVoteCol9,
        ?EstimateFormVariant $headerVoteCol10,
        int $bimTotalBasedMatches = 0,
        int $bimUnitIndexedMatches = 0,
    ): Column10InspectionResult {
        $bimStrong = $sampled > 0 && ($bimMatches * 100 >= $sampled * 80);
        $rimStrong = $sampled > 0 && ($rimMatches * 100 >= $sampled * 80);
        $bimWeak = $sampled === 0 || ($bimMatches * 100 < $sampled * 50);
        $rimWeak = $sampled === 0 || ($rimMatches * 100 < $sampled * 50);
        $winningBimLayout = $bimUnitIndexedMatches > $bimTotalBasedMatches ? 'unit_indexed' : 'total_based';

        // Rule 3 ambiguity: < 50% on BOTH schemes when numeric rows were sampled -> escalate
        if ($sampled > 0 && $bimWeak && $rimWeak) {
            return new Column10InspectionResult(
                detectedVariant: null,
                detectedCalcMethod: null,
                swapCorrected: false,
                ambiguous: true,
                reason: self::REASON_AMBIGUOUS_ARITHMETIC,
                sampledRows: $sampled,
                bimMatches: $bimMatches,
                rimMatches: $rimMatches,
                headerVoteCol9: $headerVoteCol9,
                headerVoteCol10: $headerVoteCol10,
            );
        }

        // Unambiguous strong arithmetic winner (>= 80% on one scheme, < 80% on the other)
        if ($bimStrong && ! $rimStrong) {
            return new Column10InspectionResult(
                detectedVariant: EstimateFormVariant::Bim421_12Col,
                detectedCalcMethod: CalcMethod::BaseIndex,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: $sampled,
                bimMatches: $bimMatches,
                rimMatches: $rimMatches,
                headerVoteCol9: $headerVoteCol9,
                headerVoteCol10: $headerVoteCol10,
                detectedBimLayout: $winningBimLayout,
            );
        }

        if ($rimStrong && ! $bimStrong) {
            return new Column10InspectionResult(
                detectedVariant: EstimateFormVariant::Rim421_12Col,
                detectedCalcMethod: CalcMethod::ResourceIndex,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: $sampled,
                bimMatches: $bimMatches,
                rimMatches: $rimMatches,
                headerVoteCol9: $headerVoteCol9,
                headerVoteCol10: $headerVoteCol10,
            );
        }

        // Tie-breaker via Rules 1 & 2 header votes (covers qty=1 degenerate rows, 50-79% rows, or 0 sampled rows)
        $bimHeaderVotes = ($headerVoteCol9 === EstimateFormVariant::Bim421_12Col ? 1 : 0)
            + ($headerVoteCol10 === EstimateFormVariant::Bim421_12Col ? 1 : 0);
        $rimHeaderVotes = ($headerVoteCol9 === EstimateFormVariant::Rim421_12Col ? 1 : 0)
            + ($headerVoteCol10 === EstimateFormVariant::Rim421_12Col ? 1 : 0);

        if ($bimHeaderVotes > $rimHeaderVotes && ($sampled === 0 || ! $bimWeak)) {
            return new Column10InspectionResult(
                detectedVariant: EstimateFormVariant::Bim421_12Col,
                detectedCalcMethod: CalcMethod::BaseIndex,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: $sampled,
                bimMatches: $bimMatches,
                rimMatches: $rimMatches,
                headerVoteCol9: $headerVoteCol9,
                headerVoteCol10: $headerVoteCol10,
                detectedBimLayout: $winningBimLayout,
            );
        }

        if ($rimHeaderVotes > $bimHeaderVotes && ($sampled === 0 || ! $rimWeak)) {
            return new Column10InspectionResult(
                detectedVariant: EstimateFormVariant::Rim421_12Col,
                detectedCalcMethod: CalcMethod::ResourceIndex,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: $sampled,
                bimMatches: $bimMatches,
                rimMatches: $rimMatches,
                headerVoteCol9: $headerVoteCol9,
                headerVoteCol10: $headerVoteCol10,
            );
        }

        // Moderate arithmetic winner with clear separation (50-79% vs < 50%)
        if ($sampled > 0 && ! $bimWeak && $rimWeak) {
            return new Column10InspectionResult(
                detectedVariant: EstimateFormVariant::Bim421_12Col,
                detectedCalcMethod: CalcMethod::BaseIndex,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: $sampled,
                bimMatches: $bimMatches,
                rimMatches: $rimMatches,
                headerVoteCol9: $headerVoteCol9,
                headerVoteCol10: $headerVoteCol10,
                detectedBimLayout: $winningBimLayout,
            );
        }

        if ($sampled > 0 && ! $rimWeak && $bimWeak) {
            return new Column10InspectionResult(
                detectedVariant: EstimateFormVariant::Rim421_12Col,
                detectedCalcMethod: CalcMethod::ResourceIndex,
                swapCorrected: false,
                ambiguous: false,
                reason: null,
                sampledRows: $sampled,
                bimMatches: $bimMatches,
                rimMatches: $rimMatches,
                headerVoteCol9: $headerVoteCol9,
                headerVoteCol10: $headerVoteCol10,
            );
        }

        return new Column10InspectionResult(
            detectedVariant: null,
            detectedCalcMethod: null,
            swapCorrected: false,
            ambiguous: true,
            reason: self::REASON_HEADER_ARITHMETIC_CONFLICT,
            sampledRows: $sampled,
            bimMatches: $bimMatches,
            rimMatches: $rimMatches,
            headerVoteCol9: $headerVoteCol9,
            headerVoteCol10: $headerVoteCol10,
        );
    }

    /**
     * Resolves 0-based indices for cols 7..12 of a 12-column BIM/RIM sheet from ColumnMapperSheet.
     * Returns null when the sheet is not a 12-column BIM/RIM layout (e.g. КС-2, КС-3, ВОР, 10-col resource).
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int}|null
     */
    private function resolve12ColumnIndices(ColumnMapperSheet $sheet): ?array
    {
        $is12ColVariant = in_array($sheet->form_variant, [
            EstimateFormVariant::Bim421_12Col,
            EstimateFormVariant::Rim421_12Col,
        ], true);

        $cols = $sheet->columns;
        $has12ColSpan = $cols->quantity !== null
            && $cols->total_price_curr !== null
            && ($cols->total_price_curr - $cols->quantity) === 5;
        $has12ColShape = $has12ColSpan
            || ($cols->quantity !== null
                && $cols->unit_price_base !== null
                && $cols->total_price_curr !== null
                && in_array($cols->total_price_curr - $cols->unit_price_base, [3, 4], true));

        if (! $is12ColVariant && ! $has12ColShape) {
            return null;
        }

        if ($has12ColSpan) {
            $c7 = $cols->quantity;

            return [$c7, $c7 + 1, $c7 + 2, $c7 + 3, $c7 + 4, $cols->total_price_curr];
        }

        if ($cols->unit_price_base !== null && $cols->total_price_curr !== null && ($cols->total_price_curr - $cols->unit_price_base) === 3) {
            $c9 = $cols->unit_price_base;

            return [$cols->quantity ?? ($c9 - 2), $c9 - 1, $c9, $c9 + 1, $c9 + 2, $cols->total_price_curr];
        }

        $c8 = $cols->unit_price_base ?? (($cols->position_no ?? 0) + 7);
        $c7 = $cols->quantity ?? ($c8 - 1);
        $c12 = $cols->total_price_curr ?? ($c8 + 4);

        if (($c12 - $c8) === 4) {
            return [$c7, $c8, $c8 + 1, $c8 + 2, $c8 + 3, $c12];
        }

        // Non-contiguous explicit columns
        $c9 = $sheet->form_variant === EstimateFormVariant::Rim421_12Col
            ? ($cols->index_value ?? ($c8 + 1))
            : ($cols->cost_coefficients ?? ($c8 + 1));
        $c10 = $sheet->form_variant === EstimateFormVariant::Rim421_12Col
            ? ($cols->unit_price_curr ?? ($c8 + 2))
            : ($cols->total_price_base ?? ($c8 + 2));
        $c11 = $sheet->form_variant === EstimateFormVariant::Rim421_12Col
            ? ($cols->cost_coefficients ?? ($c8 + 3))
            : ($cols->index_value ?? ($c8 + 3));

        return [$c7, $c8, $c9, $c10, $c11, $c12];
    }

    private function sheetNeeds12ColCorrection(
        ColumnMapperSheet $sheet,
        EstimateFormVariant $targetVariant,
        int $c8,
        int $c9,
        int $c10,
        int $c11,
        string $targetBimLayout = 'total_based',
    ): bool {
        $cols = $sheet->columns;

        if ($targetVariant === EstimateFormVariant::Bim421_12Col) {
            if ($targetBimLayout === 'unit_indexed') {
                return $sheet->form_variant !== EstimateFormVariant::Bim421_12Col
                    || $sheet->calc_method !== CalcMethod::BaseIndex
                    || $cols->unit_price_base !== $c9
                    || $cols->index_value !== $c10
                    || $cols->unit_price_curr !== $c11
                    || $cols->cost_coefficients !== $c8
                    || in_array($cols->total_price_base, [$c9, $c10, $c11], true);
            }

            return $sheet->form_variant !== EstimateFormVariant::Bim421_12Col
                || $sheet->calc_method !== CalcMethod::BaseIndex
                || $cols->total_price_base !== $c10
                || $cols->unit_price_curr === $c10
                || $cols->cost_coefficients !== $c9
                || $cols->index_value !== $c11;
        }

        return $sheet->form_variant !== EstimateFormVariant::Rim421_12Col
            || $sheet->calc_method !== CalcMethod::ResourceIndex
            || $cols->unit_price_curr !== $c10
            || $cols->total_price_base === $c10
            || $cols->index_value !== $c9
            || $cols->cost_coefficients !== $c11;
    }

    private function voteCol9Header(string $header): ?EstimateFormVariant
    {
        $lower = mb_strtolower(trim($header), 'UTF-8');
        if ($lower === '') {
            return null;
        }

        $isBimUnitBase = str_contains($lower, 'базисн')
            && (str_contains($lower, 'единиц') || str_contains($lower, 'на ед') || str_contains($lower, 'ед.'))
            && ! $this->containsAny($lower, $this->rimCol9Signatures);
        $isBim = $this->containsAny($lower, $this->bimCol9Signatures) || $isBimUnitBase;
        $isRim = $this->containsAny($lower, $this->rimCol9Signatures);

        if ($isBim && ! $isRim) {
            return EstimateFormVariant::Bim421_12Col;
        }
        if ($isRim && ! $isBim) {
            return EstimateFormVariant::Rim421_12Col;
        }

        return null;
    }

    private function voteCol10Header(string $header): ?EstimateFormVariant
    {
        $lower = mb_strtolower(trim($header), 'UTF-8');
        if ($lower === '') {
            return null;
        }

        $isRim = $this->containsAny($lower, $this->rimCol10Signatures);
        $isBim = (str_contains($lower, 'всего') || (str_contains($lower, 'индекс') && ! str_contains($lower, 'госр'))) && ! $isRim;

        if ($isRim && ! $isBim) {
            return EstimateFormVariant::Rim421_12Col;
        }
        if ($isBim) {
            return EstimateFormVariant::Bim421_12Col;
        }

        return null;
    }

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $actual
     */
    private function withinTolerance(string $expected, string $actual): bool
    {
        $diff = bcsub($expected, $actual, 4);
        if (bccomp($diff, '0', 4) < 0) {
            $diff = bcsub('0', $diff, 4);
        }

        return bccomp($diff, self::ARITHMETIC_TOLERANCE, 4) <= 0;
    }

    /**
     * @param  numeric-string  $qty
     * @param  numeric-string|null  $col8
     * @param  numeric-string  $col10
     * @param  numeric-string  $col12
     */
    private function isNumberingSample(
        string $qty,
        ?string $col8,
        string $rawCol9,
        string $col10,
        string $rawCol11,
        string $col12,
    ): bool {
        return bccomp($qty, '7', 4) === 0
            && $col8 !== null && bccomp($col8, '8', 4) === 0
            && ($c9 = $this->parseNumeric($rawCol9)) !== null && bccomp($c9, '9', 4) === 0
            && bccomp($col10, '10', 4) === 0
            && ($c11 = $this->parseNumeric($rawCol11)) !== null && bccomp($c11, '11', 4) === 0
            && bccomp($col12, '12', 4) === 0;
    }

    /**
     * @return numeric-string|null
     */
    private function parseNumeric(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return null;
        }

        return DecimalNormalizer::normalize($trimmed, allowLeadingDot: true);
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $signatures
     * @return list<string>
     */
    private function normalizeSignatures(array $signatures): array
    {
        $normalized = [];
        foreach ($signatures as $sig) {
            $s = mb_strtolower(trim($sig), 'UTF-8');
            if ($s !== '') {
                $normalized[] = $s;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private function loadSignatureRules(): array
    {
        $repo = $this->resolveDictionaryRepository();
        if ($repo === null) {
            return [
                self::DEFAULT_BIM_COL9_SIGNATURES,
                self::DEFAULT_RIM_COL9_SIGNATURES,
                self::DEFAULT_RIM_COL10_SIGNATURES,
            ];
        }

        try {
            $aliases = $repo->aliasesMap('spreadsheet_row_patterns');

            return [
                $aliases['bim_12col_col9_signature'] ?? self::DEFAULT_BIM_COL9_SIGNATURES,
                $aliases['rim_12col_col9_signature'] ?? self::DEFAULT_RIM_COL9_SIGNATURES,
                $aliases['rim_12col_col10_signature'] ?? self::DEFAULT_RIM_COL10_SIGNATURES,
            ];
        } catch (\Throwable) {
            return [
                self::DEFAULT_BIM_COL9_SIGNATURES,
                self::DEFAULT_RIM_COL9_SIGNATURES,
                self::DEFAULT_RIM_COL10_SIGNATURES,
            ];
        }
    }

    private function resolveDictionaryRepository(): ?ParsingDictionaryRepository
    {
        if ($this->dictionaries !== null) {
            return $this->dictionaries;
        }

        if (DB::getFacadeRoot() === null) {
            return null;
        }

        try {
            $container = Container::getInstance();

            return $container->bound(ParsingDictionaryRepository::class)
                ? $container->make(ParsingDictionaryRepository::class)
                : new ParsingDictionaryRepository;
        } catch (\Throwable) {
            return null;
        }
    }

    private function logSwapCorrection(
        ColumnMapperSheet $original,
        ColumnMapperSheet $corrected,
        Column10InspectionResult $inspection,
    ): void {
        try {
            ProcessLog::deliveryWarning(self::REASON_SWAP_CORRECTED, [
                'sheet_name' => $original->sheet_name,
                'original_form_variant' => $original->form_variant?->value,
                'corrected_form_variant' => $corrected->form_variant?->value,
                'original_calc_method' => $original->calc_method?->value,
                'corrected_calc_method' => $corrected->calc_method?->value,
                'sampled_rows' => $inspection->sampledRows,
                'bim_matches' => $inspection->bimMatches,
                'rim_matches' => $inspection->rimMatches,
                'header_vote_col9' => $inspection->headerVoteCol9?->value,
                'header_vote_col10' => $inspection->headerVoteCol10?->value,
            ]);
        } catch (\Throwable) {
            // Standalone unit tests without Laravel logging container.
        }
    }
}

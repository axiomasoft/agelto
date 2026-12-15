<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Arps;

use App\Support\Numbers\DecimalNormalizer;
use RuntimeException;

/**
 * @phpstan-type ArpsItem array{
 *     record_type: string, line_num: ?string, code: ?string, unit: ?string, name: ?string,
 *     direct_cost: ?string, workers_salary: ?string, machines_cost: ?string,
 *     machinist_salary: ?string, materials_cost: ?string, labor_workers: ?string,
 *     labor_machinists: ?string, quantity: ?string, subordinate_flag: ?string,
 *     total_direct_cost: ?string, total_fot: ?string,
 *     section_index: ?int, section_num: mixed, section_name: mixed,
 *     coefficients: list<array<string, mixed>>, resources: list<array<string, mixed>>,
 *     comments: list<string>, fields: list<string>
 * }
 */
final class Arps110Parser
{
    private const int MAX_LINE_BYTES = 65536;

    private const int MONEY_SCALE = 2;

    private const int INTERMEDIATE_SCALE = 10;

    private const int QUANTITY_SCALE = 6;

    /**
     * @return array{
     *     passport: array<string, mixed>,
     *     sections: list<array<string, mixed>>,
     *     items: list<ArpsItem>,
     *     limited_costs: list<array<string, mixed>>,
     *     warnings: list<array{code: string, record_type: string, line: int}>
     * }
     */
    public function parse(string $filePath): array
    {
        if (str_contains($filePath, '://') || ($realPath = realpath($filePath)) === false || ! is_file($realPath)) {
            throw new RuntimeException('ARPS input must be a local file.');
        }

        $handle = fopen($realPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot open ARPS input.');
        }

        /** @var array<string, mixed> $passport */
        $passport = [];
        /** @var list<array<string, mixed>> $sections */
        $sections = [];
        /** @var list<ArpsItem> $items */
        $items = [];
        /** @var list<array<string, mixed>> $limitedCosts */
        $limitedCosts = [];
        /** @var list<array{code: string, record_type: string, line: int}> $warnings */
        $warnings = [];
        /** @var list<string> $leadingComments */
        $leadingComments = [];

        $encoding = null;
        $currentSection = null;
        /** @var ArpsItem|null $currentItem */
        $currentItem = null;
        $activeResourceQuantity = null;
        $lastRecordTarget = null;
        $lineNumber = 0;

        try {
            [$encoding, $bufferedLines, $lineNumber] = $this->detectEncodingFromStream($handle);

            foreach ($bufferedLines as $bufferedRaw) {
                $this->processRawLine(
                    rawLine: $bufferedRaw['raw'],
                    lineNumber: $bufferedRaw['line'],
                    encoding: $encoding,
                    passport: $passport,
                    sections: $sections,
                    items: $items,
                    limitedCosts: $limitedCosts,
                    warnings: $warnings,
                    leadingComments: $leadingComments,
                    currentSection: $currentSection,
                    currentItem: $currentItem,
                    activeResourceQuantity: $activeResourceQuantity,
                    lastRecordTarget: $lastRecordTarget,
                );
            }

            while (($rawLine = fgets($handle, self::MAX_LINE_BYTES + 1)) !== false) {
                $lineNumber++;
                if (strlen($rawLine) === self::MAX_LINE_BYTES && ! str_ends_with($rawLine, "\n") && ! feof($handle)) {
                    throw new RuntimeException('ARPS line exceeds the size limit.');
                }
                if (trim($rawLine) === '') {
                    continue;
                }

                $this->processRawLine(
                    rawLine: $rawLine,
                    lineNumber: $lineNumber,
                    encoding: $encoding,
                    passport: $passport,
                    sections: $sections,
                    items: $items,
                    limitedCosts: $limitedCosts,
                    warnings: $warnings,
                    leadingComments: $leadingComments,
                    currentSection: $currentSection,
                    currentItem: $currentItem,
                    activeResourceQuantity: $activeResourceQuantity,
                    lastRecordTarget: $lastRecordTarget,
                );
            }

            if (! feof($handle)) {
                throw new RuntimeException('Cannot finish reading ARPS input.');
            }
            if ($currentItem !== null) {
                $items[] = $currentItem;
            }
        } finally {
            fclose($handle);
        }

        if ($leadingComments !== [] && ! isset($passport['comments'])) {
            $passport['comments'] = $leadingComments;
        }

        return [
            'passport' => $passport,
            'sections' => $sections,
            'items' => $items,
            'limited_costs' => $limitedCosts,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  resource  $handle
     * @return array{0: string, 1: list<array{line: int, raw: string}>, 2: int}
     */
    private function detectEncodingFromStream(mixed $handle): array
    {
        $buffered = [];
        $lineNumber = 0;

        while (($rawLine = fgets($handle, self::MAX_LINE_BYTES + 1)) !== false) {
            $lineNumber++;
            if (strlen($rawLine) === self::MAX_LINE_BYTES && ! str_ends_with($rawLine, "\n") && ! feof($handle)) {
                throw new RuntimeException('ARPS line exceeds the size limit.');
            }
            if (trim($rawLine) === '') {
                continue;
            }

            $buffered[] = ['line' => $lineNumber, 'raw' => $rawLine];
            $encoding = $this->matchSignatureEncoding($rawLine);
            if ($encoding !== null) {
                return [$encoding, $buffered, $lineNumber];
            }

            // Allow leading 0# comment lines before the 1#АРПС 1.10# signature line.
            if (str_starts_with(ltrim($rawLine, "\xEF\xBB\xBF "), '0#')) {
                continue;
            }

            throw new RuntimeException('ARPS 1.10 signature is missing.');
        }

        throw new RuntimeException('ARPS signature is missing.');
    }

    private function matchSignatureEncoding(string $rawLine): ?string
    {
        $utf8 = ltrim($rawLine, "\xEF\xBB\xBF");
        $signature = '1#АРПС 1.10#';
        if (str_starts_with($utf8, $signature) && mb_check_encoding($utf8, 'UTF-8')) {
            return 'UTF-8';
        }
        foreach (['Windows-1251', 'CP866'] as $encoding) {
            $encodedSig = mb_convert_encoding($signature, $encoding, 'UTF-8');
            if (str_starts_with($rawLine, $encodedSig)) {
                return $encoding;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $passport
     * @param  list<array<string, mixed>>  $sections
     * @param  list<ArpsItem>  $items
     * @param  list<array<string, mixed>>  $limitedCosts
     * @param  list<array{code: string, record_type: string, line: int}>  $warnings
     * @param  list<string>  $leadingComments
     * @param  array<string, mixed>|null  $currentSection
     * @param  ArpsItem|null  $currentItem
     */
    private function processRawLine(
        string $rawLine,
        int $lineNumber,
        string $encoding,
        array &$passport,
        array &$sections,
        array &$items,
        array &$limitedCosts,
        array &$warnings,
        array &$leadingComments,
        ?array &$currentSection,
        ?array &$currentItem,
        ?string &$activeResourceQuantity,
        ?string &$lastRecordTarget,
    ): void {
        $line = $this->decode($rawLine, $encoding);
        $fields = explode('#', rtrim($line, "\r\n"));
        $type = $fields[0];

        if ($type === '0') {
            $commentText = implode('#', array_slice($fields, 1));
            if ($lastRecordTarget === 'item' && $currentItem !== null) {
                $currentItem['comments'][] = $commentText;
            } elseif ($lastRecordTarget === 'section' && $sections !== []) {
                $lastIdx = count($sections) - 1;
                $existingComments = is_array($sections[$lastIdx]['comments'] ?? null) ? $sections[$lastIdx]['comments'] : [];
                $existingComments[] = $commentText;
                $sections[$lastIdx]['comments'] = $existingComments;
            } elseif ($lastRecordTarget === 'limited' && $limitedCosts !== []) {
                $lastIdx = count($limitedCosts) - 1;
                $existingComments = is_array($limitedCosts[$lastIdx]['comments'] ?? null) ? $limitedCosts[$lastIdx]['comments'] : [];
                $existingComments[] = $commentText;
                $limitedCosts[$lastIdx]['comments'] = $existingComments;
            } else {
                $leadingComments[] = $commentText;
            }

            return;
        }

        if ($type === '1') {
            $passport['software'] = $this->nullableField($fields, 2);
            $passport['software_version'] = $this->nullableField($fields, 3);
            $lastRecordTarget = 'passport';

            return;
        }

        if ($type === '3') {
            $passport = array_merge($passport, $this->parsePassport($fields, $leadingComments));
            $leadingComments = [];
            $lastRecordTarget = 'passport';

            return;
        }

        if ($type === '10') {
            if ($currentItem !== null) {
                $items[] = $currentItem;
                $currentItem = null;
                $activeResourceQuantity = null;
            }
            $sectionIndex = count($sections);
            $sectionRecord = [
                'level' => $fields[1] ?? null,
                'num' => $fields[2] ?? null,
                'name' => $fields[3] ?? null,
                'comments' => [],
                'fields' => $fields,
            ];
            $sections[] = $sectionRecord;
            $currentSection = [...$sectionRecord, 'index' => $sectionIndex];
            $lastRecordTarget = 'section';

            return;
        }

        if ($type === '20') {
            if ($currentItem !== null && $this->isExplicitSubordinate($fields)) {
                $sub = $this->subordinatePosition($fields, $currentItem);
                $currentItem['resources'][] = $sub;
                $subQty = $sub['quantity'] ?? null;
                $activeResourceQuantity = (is_string($subQty) && trim($subQty) !== '') ? $subQty : $currentItem['quantity'];
                $lastRecordTarget = 'item';

                return;
            }
            if ($currentItem !== null) {
                $items[] = $currentItem;
            }
            $currentItem = $this->position($fields, $currentSection);
            $activeResourceQuantity = $currentItem['quantity'];
            $lastRecordTarget = 'item';

            return;
        }

        if ($type === '25') {
            if ($currentItem === null) {
                throw new RuntimeException('ARPS subordinate record has no current position.');
            }
            $currentItem['coefficients'][] = [
                'record_type' => '25',
                'amendment_type' => $fields[1] ?? null,
                'code' => $fields[2] ?? null,
                'name' => $fields[4] ?? ($fields[3] ?? null),
                'fields' => $fields,
            ];
            $lastRecordTarget = 'item';

            return;
        }

        if ($type === '30') {
            if ($currentItem === null) {
                throw new RuntimeException('ARPS subordinate record has no current position.');
            }
            $resource = $this->resourceRecord($fields, $activeResourceQuantity ?? $currentItem['quantity']);
            if ($resource['incomplete_arps_resources']) {
                $warnings[] = [
                    'code' => 'incomplete_arps_resources',
                    'record_type' => '30',
                    'line' => $lineNumber,
                ];
            }
            $currentItem['resources'][] = $resource;
            $lastRecordTarget = 'item';

            return;
        }

        if ($type === '50') {
            if ($currentItem !== null) {
                $items[] = $currentItem;
                $currentItem = null;
                $activeResourceQuantity = null;
            }
            $limitedCosts[] = [
                'record_type' => '50',
                'name' => $fields[1] ?? null,
                'comments' => [],
                'fields' => $fields,
            ];
            $lastRecordTarget = 'limited';

            return;
        }

        // Non-standard extension record types (e.g., 40 or 2 from ARPS 2.0/vendor exports) are skipped with a warning.
        $warnings[] = [
            'code' => 'non_standard_record_type',
            'record_type' => $type,
            'line' => $lineNumber,
        ];
    }

    private function decode(string $rawLine, string $encoding): string
    {
        if ($encoding === 'UTF-8') {
            if (! mb_check_encoding($rawLine, 'UTF-8')) {
                throw new RuntimeException('Invalid ARPS UTF-8 line.');
            }

            return ltrim($rawLine, "\xEF\xBB\xBF");
        }

        $decoded = mb_convert_encoding($rawLine, 'UTF-8', $encoding);
        if ($decoded === false) {
            throw new RuntimeException('Cannot decode ARPS line.');
        }

        return $decoded;
    }

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $comments
     * @return array<string, mixed>
     */
    private function parsePassport(array $fields, array $comments): array
    {
        return [
            'contract' => $this->nullableField($fields, 1),
            'object' => $this->nullableField($fields, 2),
            'address' => $this->nullableField($fields, 3),
            'doc_num' => $this->nullableField($fields, 4),
            'doc_name' => $this->nullableField($fields, 5),
            'total_cost' => DecimalNormalizer::normalize($fields[14] ?? null, allowLeadingDot: true),
            'price_level' => $this->nullableField($fields, 15),
            'period' => $this->nullableField($fields, 16),
            'construction' => $this->nullableField($fields, 17),
            'stage' => $this->nullableField($fields, 18),
            'basis' => $this->nullableField($fields, 19),
            'snb' => $this->nullableField($fields, 20),
            'comments' => $comments,
            'fields' => $fields,
        ];
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, mixed>|null  $section
     * @return ArpsItem
     */
    private function position(array $fields, ?array $section): array
    {
        $quantityRaw = $fields[26] ?? null;
        $quantityNorm = DecimalNormalizer::normalize($quantityRaw, allowLeadingDot: true);
        $directNorm = DecimalNormalizer::normalize($fields[15] ?? null, allowLeadingDot: true);
        $workersNorm = DecimalNormalizer::normalize($fields[16] ?? null, allowLeadingDot: true);
        $machinistNorm = DecimalNormalizer::normalize($fields[18] ?? null, allowLeadingDot: true);

        $totalDirect = ($quantityNorm !== null && $directNorm !== null)
            ? bcround(bcmul($directNorm, $quantityNorm, self::INTERMEDIATE_SCALE), self::MONEY_SCALE)
            : null;

        $totalFot = null;
        if ($quantityNorm !== null && ($workersNorm !== null || $machinistNorm !== null)) {
            $unitFot = bcadd($workersNorm ?? '0', $machinistNorm ?? '0', self::INTERMEDIATE_SCALE);
            $totalFot = bcround(bcmul($unitFot, $quantityNorm, self::INTERMEDIATE_SCALE), self::MONEY_SCALE);
        }

        return [
            'record_type' => '20',
            'line_num' => $fields[1] ?? null,
            'code' => $fields[2] ?? null,
            'unit' => $fields[3] ?? null,
            'name' => $fields[4] ?? null,
            'direct_cost' => $fields[15] ?? null,
            'workers_salary' => $fields[16] ?? null,
            'machines_cost' => $fields[17] ?? null,
            'machinist_salary' => $fields[18] ?? null,
            'materials_cost' => $fields[19] ?? null,
            'labor_workers' => $fields[23] ?? null,
            'labor_machinists' => $fields[24] ?? null,
            'quantity' => $quantityRaw,
            'subordinate_flag' => $fields[27] ?? null,
            'total_direct_cost' => $totalDirect,
            'total_fot' => $totalFot,
            'section_index' => is_int($section['index'] ?? null) ? $section['index'] : null,
            'section_num' => $section['num'] ?? null,
            'section_name' => $section['name'] ?? null,
            'coefficients' => [],
            'resources' => [],
            'comments' => [],
            'fields' => $fields,
        ];
    }

    /**
     * @param  list<string>  $fields
     * @param  ArpsItem  $parent
     * @return array<string, mixed>
     */
    private function subordinatePosition(array $fields, array $parent): array
    {
        $rawQty = $fields[26] ?? null;
        $subFlag = $fields[27] ?? null;
        $resolvedQty = $rawQty;

        if ($this->emptyOrZero((string) $rawQty) && ! $this->emptyOrZero((string) $subFlag)) {
            $normSub = DecimalNormalizer::normalize($subFlag, allowLeadingDot: true);
            $normParent = DecimalNormalizer::normalize($parent['quantity'], allowLeadingDot: true);
            if ($normSub !== null && $normParent !== null) {
                $resolvedQty = bcmul($normSub, $normParent, self::QUANTITY_SCALE);
            }
        }

        return [
            'record_type' => '20',
            'line_num' => $fields[1] ?? null,
            'code' => $fields[2] ?? null,
            'unit' => $fields[3] ?? null,
            'name' => $fields[4] ?? null,
            'direct_cost' => $fields[15] ?? null,
            'workers_salary' => $fields[16] ?? null,
            'machines_cost' => $fields[17] ?? null,
            'machinist_salary' => $fields[18] ?? null,
            'materials_cost' => $fields[19] ?? null,
            'quantity' => $resolvedQty,
            'subordinate_flag' => $subFlag,
            'fields' => $fields,
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return array{
     *     record_type: '30',
     *     code: ?string,
     *     unit: ?string,
     *     name: ?string,
     *     resource_type: ?string,
     *     norm: ?string,
     *     price_norm: ?string,
     *     price_fact: ?string,
     *     price_local: ?string,
     *     unit_price: numeric-string|null,
     *     quantity_total: numeric-string|null,
     *     cost_total: numeric-string|null,
     *     incomplete_arps_resources: bool,
     *     fields: list<string>
     * }
     */
    private function resourceRecord(array $fields, ?string $parentQuantity): array
    {
        $normConsumption = DecimalNormalizer::normalize($fields[5] ?? null, allowLeadingDot: true);
        $normParentQty = DecimalNormalizer::normalize($parentQuantity, allowLeadingDot: true);

        $priceLocal = DecimalNormalizer::normalize($fields[8] ?? null, allowLeadingDot: true);
        $priceFact = DecimalNormalizer::normalize($fields[7] ?? null, allowLeadingDot: true);
        $priceNorm = DecimalNormalizer::normalize($fields[6] ?? null, allowLeadingDot: true);

        $unitPrice = $this->firstNonZeroDecimal([$priceLocal, $priceFact, $priceNorm]);
        $incompletePrices = $unitPrice === null;

        $quantityTotal = ($normConsumption !== null && $normParentQty !== null)
            ? bcmul($normConsumption, $normParentQty, self::INTERMEDIATE_SCALE)
            : null;
        $costTotal = ($quantityTotal !== null && $unitPrice !== null)
            ? bcround(bcmul($quantityTotal, $unitPrice, self::INTERMEDIATE_SCALE), self::MONEY_SCALE)
            : null;

        return [
            'record_type' => '30',
            'code' => $fields[1] ?? null,
            'unit' => $fields[2] ?? null,
            'name' => $fields[3] ?? null,
            'resource_type' => $fields[4] ?? null,
            'norm' => $fields[5] ?? null,
            'price_norm' => $fields[6] ?? null,
            'price_fact' => $fields[7] ?? null,
            'price_local' => $fields[8] ?? null,
            'unit_price' => $unitPrice,
            'quantity_total' => $quantityTotal,
            'cost_total' => $costTotal,
            'incomplete_arps_resources' => $incompletePrices,
            'fields' => $fields,
        ];
    }

    /** @param list<string> $fields */
    private function isExplicitSubordinate(array $fields): bool
    {
        return ! $this->emptyOrZero($fields[27] ?? '');
    }

    /**
     * @param  list<?numeric-string>  $candidates
     * @return numeric-string|null
     */
    private function firstNonZeroDecimal(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && bccomp($candidate, '0', self::INTERMEDIATE_SCALE) !== 0) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param list<string> $fields */
    private function nullableField(array $fields, int $index): ?string
    {
        $value = $fields[$index] ?? null;

        return $value !== null && $value !== '' ? $value : null;
    }

    private function emptyOrZero(string $value): bool
    {
        $value = trim($value);

        return $value === '' || preg_match('/^[+-]?0+(?:[.,]0+)?$/D', $value) === 1;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Procurement\Parsing\Primitives\SelectorChain;
use App\Dto\Procurement\Parsing\Rules\CardDomRule;
use App\Enums\Telemetry\LogChannel;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\DomCrawler\Crawler;

final readonly class CardDomHelper
{
    public const string XML_UNEXPECTED_SCHEMA_METRIC = 'metrics:eis_xml_unexpected_schema';

    public const string KTRU_CHARACTERISTICS_SCHEMA = 'ktru-characteristics/1';

    /**
     * @param  array<string, mixed>  $context
     */
    public static function logWarning(string $message, array $context = []): void
    {
        LogChannel::Platforms->warning($message, $context);
        if (($context['alert_signal'] ?? null) === 'eis_xml_unexpected_schema') {
            self::incrementMetric(self::XML_UNEXPECTED_SCHEMA_METRIC);
        }
    }

    private static function incrementMetric(string $key): void
    {
        try {
            if (app()->bound('cache')) {
                Cache::increment($key);
            }
        } catch (\Throwable) {
        }
    }

    public static function firstMatching(Crawler $scope, ?SelectorChain $chain, string $defaultCss): Crawler
    {
        if ($chain !== null) {
            foreach ($chain->selectors as $selector) {
                $matched = $scope->filter($selector->selector);
                if ($matched->count() > 0) {
                    return $matched;
                }
            }

            return new Crawler;
        }

        return $scope->filter($defaultCss);
    }

    /** @param string|list<string> $terms */
    public static function findSection(Crawler $crawler, string|array $terms, ?CardDomRule $rule = null): ?Crawler
    {
        foreach (is_array($terms) ? $terms : [$terms] as $term) {
            if ($term === '') {
                continue;
            }
            $section = self::titleSection($crawler, $term, $rule);
            if ($section !== null) {
                return $section;
            }
        }

        return null;
    }

    public static function titleSection(Crawler $crawler, string $term, ?CardDomRule $rule = null): ?Crawler
    {
        $labelSelectors = $rule?->labelSelectors !== null ? $rule->labelSelectors->selectors : ['span.section__title'];
        try {
            foreach ($labelSelectors as $selector) {
                $selectorStr = is_string($selector) ? $selector : $selector->selector;
                $title = $crawler
                    ->filter($selectorStr)
                    ->reduce(static fn (Crawler $span): bool => trim($span->text()) === $term);

                if ($title->count() > 0) {
                    $section = $title->ancestors()->first();

                    return $section->count() > 0 ? $section : null;
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function infoNode(Crawler $section, ?CardDomRule $rule = null): ?Crawler
    {
        $valueSelectors = $rule?->valueSelectors !== null ? $rule->valueSelectors->selectors : ['span.section__info'];
        foreach ($valueSelectors as $selector) {
            $selectorStr = is_string($selector) ? $selector : $selector->selector;
            $info = $section->filter($selectorStr)->first();
            if ($info->count() > 0) {
                return $info;
            }
        }

        return null;
    }

    public static function readDefinitionValue(Crawler $crawler, string $term, ?CardDomRule $rule = null): ?string
    {
        $section = self::titleSection($crawler, $term, $rule);
        $info = $section !== null ? self::infoNode($section, $rule) : null;

        if ($info === null) {
            return null;
        }

        $value = trim($info->text());

        return $value !== '' ? $value : null;
    }

    public static function readDefinitionLink(Crawler $crawler, string $term, ?CardDomRule $rule = null): ?string
    {
        $section = self::titleSection($crawler, $term, $rule);
        $info = $section !== null ? self::infoNode($section, $rule) : null;
        $link = $info?->filter('a');

        return $link !== null && $link->count() > 0 ? $link->attr('href') : null;
    }

    public static function normalizeWhitespace(string $value): string
    {
        return trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $value) ?? $value);
    }

    public static function normalizeAmount(string $rawAmount): ?string
    {
        if ($rawAmount === '') {
            return null;
        }

        $normalized = preg_replace('/[\s\x{00A0}]+/u', '', $rawAmount);
        $normalized = str_replace(',', '.', (string) $normalized);

        return is_numeric($normalized) ? $normalized : null;
    }

    public static function normalizeMoney(string $text): ?string
    {
        $amount = self::normalizeAmount(preg_replace('/\s*(?:₽|руб\.?|RUB)\s*$/ui', '', $text) ?? $text);
        if ($amount === null) {
            return null;
        }
        if (preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $amount) === 1) {
            return $amount;
        }
        if (is_numeric($amount) && preg_match('/^\d{1,16}\.\d{3,}$/D', $amount) === 1) {
            $rounded = bcround($amount, 2, \RoundingMode::HalfAwayFromZero);

            return preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $rounded) === 1 ? $rounded : null;
        }

        return null;
    }

    public static function extractInn(string $text): ?string
    {
        if (preg_match('/\bИНН\s*:?\s*(\d{12}|\d{10})(?!\d)/ui', $text, $match) === 1) {
            return $match[1];
        }

        return preg_match('/(?<!\d)(\d{12}|\d{10})(?!\d)/u', $text, $match) === 1 ? $match[1] : null;
    }

    public static function warnIfBlockInfoSuppressed(Crawler $crawler, string $message): void
    {
        $sections = $crawler->filter('section.blockInfo__section')->count();

        if ($sections > 0) {
            self::logWarning($message, [
                'sections' => $sections,
            ]);
        }
    }

    public static function parseFiscalYear(string $header): ?int
    {
        $normalized = self::normalizeWhitespace($header);
        if (preg_match('/(\d{4})\s*год/u', $normalized, $matches) === 1) {
            return (int) $matches[1];
        }
        if (preg_match('/^(20\d{2})$/', $normalized, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    public static function itemTables(Crawler $crawler): Crawler
    {
        return $crawler->filter('div#positionKTRU table.tableBlock')
            ->reduce(static fn (Crawler $table): bool => $table->ancestors()
                ->reduce(static fn (Crawler $ancestor): bool => $ancestor->nodeName() === 'table')
                ->count() === 0);
    }

    public static function itemRows(Crawler $table): Crawler
    {
        if ($table->count() === 0) {
            return $table;
        }

        return $table->children('tbody')->children('tr')->reduce(
            static fn (Crawler $row): bool => self::isItemRow($row),
        );
    }

    public static function isItemRow(Crawler $row): bool
    {
        if (preg_match('/(?:^|\s)truInfo_[A-Za-z0-9_-]*(?:\s|$)/', (string) $row->attr('class')) === 1) {
            return false;
        }

        if ($row->children()->count() === 0) {
            return false;
        }

        $cells = $row->children('td');

        if ($cells->count() === 1
            && trim($cells->text()) === ''
            && preg_match('/(?:^|\s)pt-0(?:\s|$)/', (string) $cells->attr('class')) === 1) {
            return false;
        }

        if ($cells->count() === 1 && $cells->first()->filter('table')->count() > 0) {
            foreach ($cells->first()->filter('table') as $tableNode) {
                if (self::isCharacteristicTable(new Crawler($tableNode))) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function expectedItemCount(Crawler $tables): ?int
    {
        if ($tables->count() === 0) {
            return null;
        }

        $expected = 0;
        foreach ($tables as $node) {
            $table = new Crawler($node);
            $total = $table->children('tfoot')->filter('.tableBlock__resultTitle');
            if ($total->count() !== 1 || preg_match('/^(?:Итого|Начальная\s+сумма\s+цен\s+единиц\s+товара,\s*работы,\s*услуги)\s*\((\d+)\s+запис(?:ь|и|ей)\)\s*:/u',
                self::normalizeWhitespace($total->text()), $match) !== 1) {
                return null;
            }

            $tableCount = (int) $match[1];
            if (self::itemRows($table)->count() !== $tableCount) {
                return null;
            }
            $expected += $tableCount;
        }

        return $expected;
    }

    /** @param string|list<string> $financingTerm */
    public static function hasCompleteCommonInfoContainer(
        Crawler $crawler,
        string|array $financingTerm,
        int $parsedFinancingRows,
        int $parsedItems,
    ): bool {
        $itemTable = self::itemTables($crawler);
        $itemRows = self::itemRows($itemTable);
        $expectedItems = self::expectedItemCount($itemTable);
        $financingTable = self::findSection($crawler, $financingTerm)?->filter('table.tableBlock')->first();
        $financingHeaders = self::financingHeaderTexts($financingTable);
        $dataRows = $financingTable?->filter('tr')->reduce(static fn (Crawler $tr): bool => $tr->filter('th')->count() === 0 && $tr->filter('td')->count() > 0);
        $financingDataRows = $dataRows?->count() ?? 0;

        $yearIndices = [];
        foreach ($financingHeaders as $index => $header) {
            if (self::parseFiscalYear($header) !== null) {
                $yearIndices[] = $index;
            }
        }
        $expectedFinancingRows = 0;
        if ($dataRows !== null) {
            foreach ($dataRows as $rowNode) {
                $cells = (new Crawler($rowNode))->filter('td')->each(static fn (Crawler $td): string => trim($td->text()));
                foreach ($yearIndices as $index) {
                    if (! array_key_exists($index, $cells) || ! in_array($cells[$index], ['', '-', '—'], true)) {
                        $expectedFinancingRows++;
                    }
                }
            }
        }

        if ($crawler->filter('section.blockInfo__section')->count() === 0
            || $itemTable->count() === 0
            || $itemRows->count() !== $parsedItems
            || $expectedItems === null
            || $expectedItems !== $parsedItems
            || $financingTable === null
            || $financingTable->count() === 0
            || $financingDataRows < 1
            || $yearIndices === []
            || $expectedFinancingRows !== $parsedFinancingRows) {
            self::logWarning('Вкладка common-info не подтверждает полный snapshot', [
                'block_sections' => $crawler->filter('section.blockInfo__section')->count(),
                'item_tables' => $itemTable->count(),
                'item_rows' => $itemRows->count(),
                'parsed_items' => $parsedItems,
                'expected_items' => $expectedItems,
                'financing_tables' => $financingTable?->count() ?? 0,
                'financing_data_rows' => $financingDataRows,
                'financing_year_columns' => count($yearIndices),
                'expected_financing_rows' => $expectedFinancingRows,
                'parsed_financing_rows' => $parsedFinancingRows,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Извлекает заголовки последней строки шапки таблицы финансирования (устойчиво к многострочному thead).
     *
     * @return list<string>
     */
    public static function financingHeaderTexts(?Crawler $table): array
    {
        if ($table === null || $table->count() === 0) {
            return [];
        }
        $headerRows = $table->filter('tr')->reduce(static fn (Crawler $tr): bool => $tr->filter('th')->count() > 0);
        if ($headerRows->count() === 0) {
            return [];
        }

        return $headerRows->last()->filter('th')->each(static fn (Crawler $th): string => trim($th->text()));
    }

    /**
     * @return array{ikz?: string, ikz_year?: int, ikz_customer_code?: string, ikz_plan_number?: string, ikz_plangraph_number?: string, ikz_okpd_class?: string, ikz_okpd_subclass?: string, ikz_okpd_group?: string, ikz_kvr?: string}
     */
    public static function parseIkz(Crawler $crawler, string $term, int $expectedLength = 36): array
    {
        // Joint purchases may carry several customer-specific IKZs.
        $labels = $crawler->filter('span.section__title')
            ->reduce(static fn (Crawler $span): bool => trim($span->text()) === $term);
        $values = $labels->each(static function (Crawler $label): ?string {
            $section = $label->ancestors()->first();

            return $section->count() === 1 ? self::infoNode($section)?->text() : null;
        });
        if ($values === [] || count(array_unique($values)) !== 1) {
            return [];
        }

        return EisIkzParser::parseStrict($values[0], $expectedLength) ?? [];
    }

    public static function parseBooleanFlag(?string $raw): ?bool
    {
        if ($raw === null) {
            return null;
        }
        $normalized = mb_strtolower(self::normalizeWhitespace($raw));
        if ($normalized === '') {
            return null;
        }
        if (preg_match('/^(?:не\s+требуется|не\s+установлен[оа]?|не\s+применяется|нет|отсутствует|false|0)$/u', $normalized) === 1) {
            return false;
        }
        if (preg_match('/^(?:требуется|установлен[оа]?|применяется|да|true|1)$/u', $normalized) === 1) {
            return true;
        }

        return null;
    }

    public static function parsePercent(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $normalized = self::normalizeWhitespace($raw);
        if ($normalized === '') {
            return null;
        }
        if (preg_match('/(\d{1,3}(?:[.,]\d{1,4})?)\s*%/u', $normalized, $match) === 1) {
            $value = str_replace(',', '.', $match[1]);
        } else {
            $candidate = str_replace(',', '.', str_replace(' ', '', $normalized));
            if (preg_match('/^\d{1,3}(?:\.\d{1,4})?$/D', $candidate) !== 1) {
                return null;
            }
            $value = $candidate;
        }
        if (! is_numeric($value) || bccomp($value, '0', 4) < 0 || bccomp($value, '100', 4) > 0) {
            return null;
        }

        return bcround($value, 2, \RoundingMode::HalfAwayFromZero);
    }

    /**
     * @return list<string>|null
     */
    public static function parseSectionList(Crawler $crawler, string $term): ?array
    {
        $section = self::titleSection($crawler, $term);
        if ($section === null) {
            return null;
        }
        $info = self::infoNode($section);
        $scope = $info ?? $section;

        $items = [];
        $listNodes = $scope->filter('li');
        if ($listNodes->count() > 0) {
            foreach ($listNodes as $node) {
                $text = self::normalizeWhitespace($node->textContent);
                if ($text !== '') {
                    $items[] = $text;
                }
            }
        } elseif ($info !== null) {
            $text = self::normalizeWhitespace($info->text());
            if ($text !== '') {
                $items[] = $text;
            }
        }

        return $items === [] ? null : array_values(array_unique($items));
    }

    /**
     * @return array{name?: string, url?: string}
     */
    public static function parseEtp(Crawler $crawler, string $nameTerm, string $urlTerm): array
    {
        return array_filter([
            'name' => self::readDefinitionValue($crawler, $nameTerm),
            'url' => self::readDefinitionLink($crawler, $urlTerm),
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * @return array{name?: string, email?: string}
     */
    public static function parseContactPerson(Crawler $crawler, string $nameTerm, string $emailTerm): array
    {
        return array_filter([
            'name' => self::readDefinitionValue($crawler, $nameTerm),
            'email' => self::readDefinitionValue($crawler, $emailTerm),
        ], static fn (?string $value): bool => $value !== null);
    }

    public static function classifierScheme(?string $okpd2Code, ?string $ktruCode): string
    {
        return match (true) {
            $okpd2Code !== null => 'okpd2',
            $ktruCode !== null => 'ktru',
            default => 'unknown',
        };
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    public static function splitClassifierCode(string $rawCode): array
    {
        if ($rawCode === '') {
            return [null, null];
        }

        // A dash inside a list or an unknown identifier cannot establish an OKPD2 parent.
        if (preg_match('/^([0-9]{2}(?:\.[0-9]{1,3}){1,3})-[0-9]{8}$/D', $rawCode, $match) === 1) {
            return [$match[1], $rawCode];
        }

        return [$rawCode, null];
    }

    public static function normalizeCharacteristicNumber(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $normalized = preg_replace('/[\s\x{00A0}]+/u', '', trim($raw));
        if (! is_string($normalized) || $normalized === '') {
            return null;
        }

        $normalized = str_replace(',', '.', $normalized);
        if (str_starts_with($normalized, '+')) {
            $normalized = substr($normalized, 1);
        }

        if (preg_match('/^-?\d+(?:\.\d+)?$/D', $normalized) !== 1) {
            return null;
        }

        if (str_contains($normalized, '.')) {
            $normalized = rtrim(rtrim($normalized, '0'), '.');
        }

        if ($normalized === '-0' || $normalized === '') {
            return '0';
        }

        return $normalized;
    }

    public static function parseCharacteristicValueType(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $normalized = mb_strtolower(self::normalizeWhitespace($raw));
        if ($normalized === '') {
            return null;
        }

        return match (true) {
            $normalized === '1' || $normalized === 'qualitative' || str_contains($normalized, 'качеств') => 'qualitative',
            $normalized === '2' || $normalized === 'quantitative' || str_contains($normalized, 'количеств') => 'quantitative',
            default => null,
        };
    }

    public static function parseCharacteristicMandatory(?string $raw): ?bool
    {
        if ($raw === null) {
            return null;
        }

        $normalized = mb_strtolower(self::normalizeWhitespace($raw));
        if ($normalized === '') {
            return null;
        }

        if (preg_match('/(?:не\s*обязательн|^2$)/u', $normalized) === 1) {
            return false;
        }

        if (preg_match('/(?:обязательн|^[13]$)/u', $normalized) === 1) {
            return true;
        }

        return self::parseBooleanFlag($normalized);
    }

    public static function parseCharacteristicMathInclusivity(?string $raw): ?bool
    {
        if ($raw === null) {
            return null;
        }

        $normalized = mb_strtolower(self::normalizeWhitespace($raw));
        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            'greaterorequal', 'lessorequal', '>=', '<=', '≥', '≤', 'true', '1', 'да' => true,
            'greater', 'less', '>', '<', 'false', '0', 'нет' => false,
            default => null,
        };
    }

    /**
     * @return array{
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     * }
     */
    public static function parseCharacteristicValueExpression(string $raw): array
    {
        $text = self::normalizeWhitespace($raw);
        $result = [
            'values' => [],
            'min' => null,
            'min_inclusive' => null,
            'max' => null,
            'max_inclusive' => null,
        ];

        if ($text === '' || in_array($text, ['-', '—', '–'], true)) {
            return $result;
        }

        $num = '([+-]?\d+(?:[\s\x{00a0}]\d{3})*(?:[.,]\d+)?)';

        // Interval bracket notation: [15,6; 17,3], (10; 20], [10, 20)
        if (preg_match('/^([\[\(])\s*'.$num.'\s*[;,]\s*'.$num.'\s*([\]\)])$/u', $text, $match) === 1) {
            $min = self::normalizeCharacteristicNumber($match[2]);
            $max = self::normalizeCharacteristicNumber($match[3]);
            if ($min !== null && $max !== null) {
                return self::mergeCharacteristicBounds(
                    $result,
                    $min,
                    $match[1] === '[',
                    $max,
                    $match[4] === ']',
                );
            }
        }

        // Russian range "от X до Y"
        if (preg_match('/^от\s+'.$num.'\s+до\s+'.$num.'$/ui', $text, $match) === 1) {
            $min = self::normalizeCharacteristicNumber($match[1]);
            $max = self::normalizeCharacteristicNumber($match[2]);
            if ($min !== null && $max !== null) {
                return self::mergeCharacteristicBounds($result, $min, true, $max, true);
            }
        }

        // Chained inequality: "15,6 ≤ x ≤ 17,3" or "15.6 < x <= 17.3"
        if (preg_match('/^'.$num.'\s*(<=|≤|<)\s*[a-zа-яё]\s*(<=|≤|<)\s*'.$num.'$/ui', $text, $match) === 1) {
            $min = self::normalizeCharacteristicNumber($match[1]);
            $max = self::normalizeCharacteristicNumber($match[4]);
            if ($min !== null && $max !== null) {
                return self::mergeCharacteristicBounds(
                    $result,
                    $min,
                    $match[2] !== '<',
                    $max,
                    $match[3] !== '<',
                );
            }
        }

        // Split compound bound expressions joined by " и " or ";"
        $parts = preg_split('/\s+и\s+|\s*;\s*/ui', $text);
        if (is_array($parts) && count($parts) > 1) {
            $allBounds = true;
            $candidate = $result;
            foreach ($parts as $part) {
                $bound = self::parseSingleBoundExpression(trim($part));
                if ($bound === null) {
                    $allBounds = false;
                    break;
                }
                $candidate = self::mergeCharacteristicBounds(
                    $candidate,
                    $bound['min'],
                    $bound['min_inclusive'],
                    $bound['max'],
                    $bound['max_inclusive'],
                );
            }
            if ($allBounds) {
                return $candidate;
            }
        }

        $singleBound = self::parseSingleBoundExpression($text);
        if ($singleBound !== null) {
            return self::mergeCharacteristicBounds(
                $result,
                $singleBound['min'],
                $singleBound['min_inclusive'],
                $singleBound['max'],
                $singleBound['max_inclusive'],
            );
        }

        $result['values'][] = $text;

        return $result;
    }

    /**
     * @param  array{
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     * }  $target
     * @return array{
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     * }
     */
    public static function mergeCharacteristicBounds(
        array $target,
        ?string $min,
        ?bool $minInclusive,
        ?string $max,
        ?bool $maxInclusive,
    ): array {
        if ($min !== null && is_numeric($min)) {
            if ($target['min'] === null || ! is_numeric($target['min'])) {
                $target['min'] = $min;
                $target['min_inclusive'] = $minInclusive;
            } else {
                $cmp = bccomp($min, $target['min'], 6);
                if ($cmp < 0) {
                    $target['min'] = $min;
                    $target['min_inclusive'] = $minInclusive;
                } elseif ($cmp === 0 && $minInclusive === true) {
                    $target['min_inclusive'] = true;
                } elseif ($cmp === 0 && $target['min_inclusive'] === null) {
                    $target['min_inclusive'] = $minInclusive;
                }
            }
        }

        if ($max !== null && is_numeric($max)) {
            if ($target['max'] === null || ! is_numeric($target['max'])) {
                $target['max'] = $max;
                $target['max_inclusive'] = $maxInclusive;
            } else {
                $cmp = bccomp($max, $target['max'], 6);
                if ($cmp > 0) {
                    $target['max'] = $max;
                    $target['max_inclusive'] = $maxInclusive;
                } elseif ($cmp === 0 && $maxInclusive === true) {
                    $target['max_inclusive'] = true;
                } elseif ($cmp === 0 && $target['max_inclusive'] === null) {
                    $target['max_inclusive'] = $maxInclusive;
                }
            }
        }

        return $target;
    }

    /**
     * @param  list<array{
     *     code?: string|null,
     *     name: string,
     *     value_type?: string|null,
     *     values?: list<string>,
     *     min?: string|null,
     *     min_inclusive?: bool|null,
     *     max?: string|null,
     *     max_inclusive?: bool|null,
     *     unit?: string|null,
     *     mandatory?: bool|null,
     *     filling_instruction?: string|null,
     * }>  $characteristics
     */
    public static function encodeKtruCharacteristics(array $characteristics): ?string
    {
        if ($characteristics === []) {
            return null;
        }

        $normalized = [];
        $seen = [];

        foreach ($characteristics as $entry) {
            $name = self::normalizeWhitespace($entry['name']);
            if ($name === '') {
                continue;
            }

            $codeRaw = isset($entry['code']) ? self::normalizeWhitespace($entry['code']) : '';
            $code = ($codeRaw !== '' && ! in_array($codeRaw, ['-', '—', '–'], true)) ? $codeRaw : null;

            $unitRaw = isset($entry['unit']) ? self::normalizeWhitespace($entry['unit']) : '';
            $unit = ($unitRaw !== '' && ! in_array($unitRaw, ['-', '—', '–'], true)) ? $unitRaw : null;

            $instructionRaw = isset($entry['filling_instruction']) ? self::normalizeWhitespace($entry['filling_instruction']) : '';
            $fillingInstruction = ($instructionRaw !== '' && ! in_array($instructionRaw, ['-', '—', '–'], true)) ? $instructionRaw : null;

            $min = self::normalizeCharacteristicNumber($entry['min'] ?? null);
            $minInclusive = $min !== null ? ($entry['min_inclusive'] ?? null) : null;

            $max = self::normalizeCharacteristicNumber($entry['max'] ?? null);
            $maxInclusive = $max !== null ? ($entry['max_inclusive'] ?? null) : null;

            $values = [];
            foreach ($entry['values'] ?? [] as $val) {
                $cleanVal = self::normalizeWhitespace($val);
                if ($cleanVal !== '' && ! in_array($cleanVal, ['-', '—', '–'], true)) {
                    $values[] = $cleanVal;
                }
            }
            $values = array_values(array_unique($values));
            usort($values, static fn (string $a, string $b): int => strnatcmp($a, $b));

            $explicitType = self::parseCharacteristicValueType($entry['value_type'] ?? null);
            $valueType = $explicitType ?? match (true) {
                $min !== null || $max !== null || $unit !== null => 'quantitative',
                $values !== [] => 'qualitative',
                default => 'unknown',
            };

            $item = [
                'code' => $code,
                'name' => $name,
                'value_type' => $valueType,
                'values' => $values,
                'min' => $min,
                'min_inclusive' => $minInclusive,
                'max' => $max,
                'max_inclusive' => $maxInclusive,
                'unit' => $unit,
                'mandatory' => $entry['mandatory'] ?? null,
                'filling_instruction' => $fillingInstruction,
            ];

            $signature = json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (isset($seen[$signature])) {
                continue;
            }
            $seen[$signature] = true;
            $normalized[] = $item;
        }

        if ($normalized === []) {
            return null;
        }

        usort($normalized, static fn (array $a, array $b): int => [
            $a['code'] === null ? 1 : 0,
            $a['code'] ?? '',
            $a['name'],
            $a['unit'] ?? '',
            $a['min'] ?? '',
            $a['max'] ?? '',
        ] <=> [
            $b['code'] === null ? 1 : 0,
            $b['code'] ?? '',
            $b['name'],
            $b['unit'] ?? '',
            $b['min'] ?? '',
            $b['max'] ?? '',
        ]);

        return json_encode(
            [
                'schema' => self::KTRU_CHARACTERISTICS_SCHEMA,
                'items' => $normalized,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /**
     * Извлекает характеристики КТРУ/ОКПД2 из служебных строк `truInfo_*` (вложенные таблицы и плоские строки с colspan/rowspan).
     *
     * @param  list<\DOMElement>  $detailRows
     * @return list<array{
     *     code: string|null,
     *     name: string,
     *     value_type: string|null,
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     *     unit: string|null,
     *     mandatory: bool|null,
     *     filling_instruction: string|null,
     * }>
     */
    public static function extractHtmlKtruCharacteristics(array $detailRows): array
    {
        if ($detailRows === []) {
            return [];
        }

        $extracted = [];
        $flatRows = [];

        foreach ($detailRows as $rowEl) {
            $rowCrawler = new Crawler($rowEl);
            $nestedTables = $rowCrawler->filter('table')->reduce(
                static fn (Crawler $table): bool => $table->ancestors()
                    ->reduce(static fn (Crawler $ancestor): bool => $ancestor->getNode(0) === $rowEl || $ancestor->nodeName() === 'table')
                    ->first()
                    ->getNode(0) === $rowEl,
            );

            $consumedNested = false;
            foreach ($nestedTables as $tableNode) {
                if (! $tableNode instanceof \DOMElement) {
                    continue;
                }
                $tableRows = self::directTableRows(new Crawler($tableNode));
                $parsed = self::parseCharacteristicRowGroup($tableRows);
                if ($parsed !== []) {
                    array_push($extracted, ...$parsed);
                    $consumedNested = true;
                } elseif (self::isCharacteristicTable(new Crawler($tableNode))) {
                    $consumedNested = true;
                }
            }

            if (! $consumedNested) {
                $flatRows[] = $rowEl;
            }
        }

        if ($flatRows !== []) {
            array_push($extracted, ...self::parseCharacteristicRowGroup($flatRows));
        }

        return $extracted;
    }

    /**
     * @return array{min: string|null, min_inclusive: bool|null, max: string|null, max_inclusive: bool|null}|null
     */
    private static function parseSingleBoundExpression(string $text): ?array
    {
        $num = '([+-]?\d+(?:[\s\x{00a0}]\d{3})*(?:[.,]\d+)?)';

        if (preg_match('/^(?:>=|≥|не\s+менее|от)\s*'.$num.'$/ui', $text, $match) === 1) {
            $min = self::normalizeCharacteristicNumber($match[1]);

            return $min !== null ? ['min' => $min, 'min_inclusive' => true, 'max' => null, 'max_inclusive' => null] : null;
        }

        if (preg_match('/^(?:>|более|свыше|больше)\s*'.$num.'$/ui', $text, $match) === 1) {
            $min = self::normalizeCharacteristicNumber($match[1]);

            return $min !== null ? ['min' => $min, 'min_inclusive' => false, 'max' => null, 'max_inclusive' => null] : null;
        }

        if (preg_match('/^(?:<=|≤|не\s+более|до)\s*'.$num.'$/ui', $text, $match) === 1) {
            $max = self::normalizeCharacteristicNumber($match[1]);

            return $max !== null ? ['min' => null, 'min_inclusive' => null, 'max' => $max, 'max_inclusive' => true] : null;
        }

        if (preg_match('/^(?:<|менее|меньше)\s*'.$num.'$/ui', $text, $match) === 1) {
            $max = self::normalizeCharacteristicNumber($match[1]);

            return $max !== null ? ['min' => null, 'min_inclusive' => null, 'max' => $max, 'max_inclusive' => false] : null;
        }

        return null;
    }

    private static function isCharacteristicTable(Crawler $table): bool
    {
        foreach (self::directTableRows($table) as $rowEl) {
            $cells = self::rowCells($rowEl);
            if ($cells === []) {
                continue;
            }
            $gridRow = [];
            $col = 0;
            foreach ($cells as $cell) {
                $gridRow[$col] = $cell;
                $col += $cell['colspan'];
            }
            if (self::detectCharacteristicHeaderMap($gridRow) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<\DOMElement>
     */
    private static function directTableRows(Crawler $table): array
    {
        $tableNode = $table->getNode(0);
        if (! $tableNode instanceof \DOMElement) {
            return [];
        }

        $rows = [];
        foreach ($tableNode->childNodes as $child) {
            if (! $child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            if ($tag === 'tr') {
                $rows[] = $child;
            } elseif (in_array($tag, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($child->childNodes as $grandChild) {
                    if ($grandChild instanceof \DOMElement && strtolower($grandChild->nodeName) === 'tr') {
                        $rows[] = $grandChild;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * @param  list<\DOMElement>  $rowElements
     * @return list<array{
     *     code: string|null,
     *     name: string,
     *     value_type: string|null,
     *     values: list<string>,
     *     min: string|null,
     *     min_inclusive: bool|null,
     *     max: string|null,
     *     max_inclusive: bool|null,
     *     unit: string|null,
     *     mandatory: bool|null,
     *     filling_instruction: string|null,
     * }>
     */
    private static function parseCharacteristicRowGroup(array $rowElements): array
    {
        if ($rowElements === []) {
            return [];
        }

        /** @var array<int, array{remaining: int, cell: array{text: string, lines: list<string>, isHeader: bool, colspan: int, rowspan: int}}> $activeSpans */
        $activeSpans = [];
        /** @var array<string, int>|null $headerMap */
        $headerMap = null;
        /** @var array<string, array{code: string|null, name: string, value_type: string|null, values: list<string>, min: string|null, min_inclusive: bool|null, max: string|null, max_inclusive: bool|null, unit: string|null, mandatory: bool|null, filling_instruction: string|null}> $byKey */
        $byKey = [];
        $lastKey = null;

        foreach ($rowElements as $rowEl) {
            $rawCells = self::rowCells($rowEl);
            if ($rawCells === []) {
                continue;
            }

            /** @var array<int, array{text: string, lines: list<string>, isHeader: bool, colspan: int, rowspan: int}> $gridRow */
            $gridRow = [];
            $occupied = [];
            foreach ($activeSpans as $spanCol => $span) {
                $gridRow[$spanCol] = $span['cell'];
                $occupied[$spanCol] = true;
                if ($span['remaining'] <= 1) {
                    unset($activeSpans[$spanCol]);
                } else {
                    $activeSpans[$spanCol]['remaining']--;
                }
            }

            $col = 0;
            foreach ($rawCells as $cell) {
                while (isset($occupied[$col])) {
                    $col++;
                }
                $gridRow[$col] = $cell;
                for ($c = $col; $c < $col + $cell['colspan']; $c++) {
                    $occupied[$c] = true;
                    if ($cell['rowspan'] > 1) {
                        $activeSpans[$c] = [
                            'remaining' => $cell['rowspan'] - 1,
                            'cell' => $cell,
                        ];
                    }
                }
                $col += $cell['colspan'];
            }

            $detectedMap = self::detectCharacteristicHeaderMap($gridRow);
            if ($detectedMap !== null) {
                $headerMap = $detectedMap;
                $lastKey = null;

                continue;
            }

            if ($headerMap === null) {
                continue;
            }

            // A new non-characteristic section header (e.g., customer breakdown) ends the characteristics table.
            $headerCellCount = 0;
            $nonEmptyCount = 0;
            foreach ($rawCells as $cell) {
                if ($cell['text'] !== '') {
                    $nonEmptyCount++;
                    if ($cell['isHeader']) {
                        $headerCellCount++;
                    }
                }
            }
            if ($nonEmptyCount > 0 && $headerCellCount === $nonEmptyCount) {
                $headerMap = null;
                $lastKey = null;

                continue;
            }

            $nameCell = $gridRow[$headerMap['name']] ?? null;
            $valueCell = $gridRow[$headerMap['value']] ?? null;
            $codeCell = isset($headerMap['code']) ? ($gridRow[$headerMap['code']] ?? null) : null;
            $unitCell = isset($headerMap['unit']) ? ($gridRow[$headerMap['unit']] ?? null) : null;
            $typeCell = isset($headerMap['value_type']) ? ($gridRow[$headerMap['value_type']] ?? null) : null;
            $mandatoryCell = isset($headerMap['mandatory']) ? ($gridRow[$headerMap['mandatory']] ?? null) : null;
            $instructionCell = isset($headerMap['filling_instruction']) ? ($gridRow[$headerMap['filling_instruction']] ?? null) : null;

            $name = $nameCell !== null ? $nameCell['text'] : '';
            $rowCodeAttr = trim($rowEl->getAttribute('data-characteristic-code') ?: $rowEl->getAttribute('data-code'));
            $codeRaw = $codeCell !== null && $codeCell['text'] !== '' ? $codeCell['text'] : $rowCodeAttr;
            $code = ($codeRaw !== '' && ! in_array($codeRaw, ['-', '—', '–'], true)) ? $codeRaw : null;

            if ($name === '' && $lastKey !== null && $valueCell !== null && $valueCell['lines'] !== []) {
                $key = $lastKey;
            } elseif ($name !== '') {
                $key = ($code ?? '').'|'.$name;
                $lastKey = $key;
                if (! isset($byKey[$key])) {
                    $byKey[$key] = [
                        'code' => $code,
                        'name' => $name,
                        'value_type' => null,
                        'values' => [],
                        'min' => null,
                        'min_inclusive' => null,
                        'max' => null,
                        'max_inclusive' => null,
                        'unit' => null,
                        'mandatory' => null,
                        'filling_instruction' => null,
                    ];
                }
            } else {
                continue;
            }

            $entry = $byKey[$key];

            if ($valueCell !== null) {
                $bounds = [
                    'values' => $entry['values'],
                    'min' => $entry['min'],
                    'min_inclusive' => $entry['min_inclusive'],
                    'max' => $entry['max'],
                    'max_inclusive' => $entry['max_inclusive'],
                ];
                foreach ($valueCell['lines'] as $line) {
                    $parsedExpr = self::parseCharacteristicValueExpression($line);
                    $bounds = self::mergeCharacteristicBounds(
                        $bounds,
                        $parsedExpr['min'],
                        $parsedExpr['min_inclusive'],
                        $parsedExpr['max'],
                        $parsedExpr['max_inclusive'],
                    );
                    array_push($bounds['values'], ...$parsedExpr['values']);
                }
                $entry['values'] = $bounds['values'];
                $entry['min'] = $bounds['min'];
                $entry['min_inclusive'] = $bounds['min_inclusive'];
                $entry['max'] = $bounds['max'];
                $entry['max_inclusive'] = $bounds['max_inclusive'];
            }

            if ($entry['unit'] === null && $unitCell !== null && $unitCell['text'] !== '' && ! in_array($unitCell['text'], ['-', '—', '–'], true)) {
                $entry['unit'] = $unitCell['text'];
            }
            if ($entry['value_type'] === null && $typeCell !== null) {
                $entry['value_type'] = self::parseCharacteristicValueType($typeCell['text']);
            }
            if ($entry['mandatory'] === null && $mandatoryCell !== null) {
                $entry['mandatory'] = self::parseCharacteristicMandatory($mandatoryCell['text']);
            }
            if ($entry['filling_instruction'] === null && $instructionCell !== null && $instructionCell['text'] !== '' && ! in_array($instructionCell['text'], ['-', '—', '–'], true)) {
                $entry['filling_instruction'] = $instructionCell['text'];
            }

            $byKey[$key] = $entry;
        }

        return array_values($byKey);
    }

    /**
     * @param  array<int, array{text: string, lines: list<string>, isHeader: bool, colspan: int, rowspan: int}>  $gridRow
     * @return array<string, int>|null
     */
    private static function detectCharacteristicHeaderMap(array $gridRow): ?array
    {
        $map = [];
        foreach ($gridRow as $col => $cell) {
            $label = mb_strtolower($cell['text']);
            if ($label === '') {
                continue;
            }
            if (str_contains($label, 'инструкц') || str_contains($label, 'заполнен')) {
                $map['filling_instruction'] ??= $col;
            } elseif (str_contains($label, 'единиц') || str_contains($label, 'ед. изм') || str_contains($label, 'ед.изм') || str_contains($label, 'океи')) {
                $map['unit'] ??= $col;
            } elseif (str_contains($label, 'тип характеристик')) {
                $map['value_type'] ??= $col;
            } elseif (str_contains($label, 'обязательн') || str_contains($label, 'вид характеристик')) {
                $map['mandatory'] ??= $col;
            } elseif (str_contains($label, 'код характеристик') || $label === 'код') {
                $map['code'] ??= $col;
            } elseif (str_contains($label, 'значен')) {
                $map['value'] ??= $col;
            } elseif (str_contains($label, 'наименование характеристик')
                || str_contains($label, 'наименование показател')
                || $label === 'характеристика'
                || $label === 'показатель') {
                $map['name'] ??= $col;
            }
        }

        return isset($map['name'], $map['value']) ? $map : null;
    }

    /**
     * @return list<array{text: string, lines: list<string>, isHeader: bool, colspan: int, rowspan: int}>
     */
    private static function rowCells(\DOMElement $rowEl): array
    {
        $cells = [];
        foreach ($rowEl->childNodes as $child) {
            if (! $child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            if ($tag !== 'td' && $tag !== 'th') {
                continue;
            }
            $colspan = max(1, min(20, (int) ($child->getAttribute('colspan') ?: 1)));
            $rowspan = max(1, min(50, (int) ($child->getAttribute('rowspan') ?: 1)));
            $class = $child->getAttribute('class');
            $isHeader = $tag === 'th' || preg_match('/(?:^|\s)tableBlock__col_header(?:\s|$)/', $class) === 1;
            $lines = self::extractCellLines($child);
            $text = self::normalizeWhitespace(implode(' ', $lines));

            $cells[] = [
                'text' => $text,
                'lines' => $lines,
                'isHeader' => $isHeader,
                'colspan' => $colspan,
                'rowspan' => $rowspan,
            ];
        }

        return $cells;
    }

    /**
     * @return list<string>
     */
    public static function extractCellLines(\DOMElement $cell): array
    {
        $lines = [];
        $buffer = '';

        $flush = static function () use (&$buffer, &$lines): void {
            $clean = self::normalizeWhitespace($buffer);
            if ($clean !== '') {
                $lines[] = $clean;
            }
            $buffer = '';
        };

        $walk = static function (\DOMNode $node) use (&$walk, &$buffer, $flush): void {
            if ($node instanceof \DOMText) {
                $buffer .= $node->wholeText;

                return;
            }
            if (! $node instanceof \DOMElement) {
                return;
            }
            $tag = strtolower($node->nodeName);
            if ($tag === 'br') {
                $flush();

                return;
            }
            $isBlock = in_array($tag, ['p', 'div', 'li', 'tr'], true);
            if ($isBlock) {
                $flush();
            }
            foreach ($node->childNodes as $child) {
                $walk($child);
            }
            if ($isBlock) {
                $flush();
            }
        };

        foreach ($cell->childNodes as $child) {
            $walk($child);
        }
        $flush();

        return $lines;
    }
}

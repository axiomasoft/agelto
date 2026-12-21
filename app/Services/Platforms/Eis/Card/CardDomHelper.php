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

        return $table->children('tbody')->children('tr')->reduce(static function (Crawler $row): bool {
            if (preg_match('/(?:^|\s)truInfo_\d*(?:\s|$)/', (string) $row->attr('class')) === 1) {
                return false;
            }

            if ($row->children()->count() === 0) {
                return false;
            }

            $cells = $row->children('td');

            return ! ($cells->count() === 1
                && trim($cells->text()) === ''
                && preg_match('/(?:^|\s)pt-0(?:\s|$)/', (string) $cells->attr('class')) === 1);
        });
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
        $ikz = self::readDefinitionValue($crawler, $term);

        return EisIkzParser::parseStrict($ikz, $expectedLength) ?? [];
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

        if (! str_contains($rawCode, '-')) {
            return [$rawCode, null];
        }

        $okpd2Prefix = strstr($rawCode, '-', before_needle: true);

        return [$okpd2Prefix !== false && $okpd2Prefix !== '' ? $okpd2Prefix : null, $rawCode];
    }
}

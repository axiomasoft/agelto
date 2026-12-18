<?php

declare(strict_types=1);

namespace App\Services\Procurement\Estimate\Presentation;

use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Models\Procurement\Estimate\Item;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class EstimateQuality
{
    private const int MAX_RAW_FIELD_ENTRIES = 40;

    private const int MAX_RAW_FIELD_DEPTH = 5;

    private const int MAX_RAW_VALUE_CHARS = 300;

    private const int MAX_OFFERS = 20;

    /**
     * Оператор различает происхождение пометки по подписям «не прочитано моделью»
     * и «нашла проверка сметы».
     *
     * @return list<string>
     */
    public static function lines(Item $record): array
    {
        $quality = $record->quality;

        if ($quality === null) {
            return [];
        }

        $lines = [];

        $model = $quality->get('model');

        if (is_array($model)) {
            $reasonValue = $model['reason'] ?? null;

            if (is_string($reasonValue) && $reasonValue !== '') {
                $reasonLabel = RowQualityReason::tryFrom($reasonValue)?->label() ?? $reasonValue;
                $fields = collect(self::stringList($model['fields'] ?? null))
                    ->map(static fn (string $field): string => EstimateRow::fieldLabel($field))
                    ->implode(', ');

                $lines[] = $fields !== ''
                    ? "Не прочитано моделью: {$reasonLabel} ({$fields})"
                    : "Не прочитано моделью: {$reasonLabel}";
            }
        }

        $validator = $quality->get('validator');

        if (is_array($validator)) {
            $reasons = collect(self::stringList($validator['reasons'] ?? null))
                ->filter(static fn (string $reason): bool => $reason !== '')
                ->map(static fn (string $reason): string => RowQualityReason::tryFrom($reason)?->label() ?? $reason)
                ->implode(', ');

            $notes = array_values(array_filter(
                self::stringList($validator['notes'] ?? null),
                static fn (string $note): bool => trim($note) !== '',
            ));

            if ($reasons !== '' && $notes !== []) {
                $lines[] = "Нашла проверка сметы: {$reasons} — ".implode('; ', $notes);
            } elseif ($reasons !== '') {
                $lines[] = "Нашла проверка сметы: {$reasons}";
            } elseif ($notes !== []) {
                $lines[] = 'Нашла проверка сметы: '.implode('; ', $notes);
            }
        }

        return $lines;
    }

    /**
     * Карта проблемных полей из `quality.model.fields` для подсветки ячеек в таблице сметы.
     *
     * @return array<string, string>
     */
    public static function problemFieldMap(Item $record): array
    {
        $quality = $record->quality;
        if (! $quality instanceof Collection) {
            return [];
        }

        $model = $quality->get('model');
        if (! is_array($model)) {
            return [];
        }

        $reasonValue = $model['reason'] ?? null;
        $reasonLabel = is_string($reasonValue) && $reasonValue !== ''
            ? (RowQualityReason::tryFrom($reasonValue)?->label() ?? $reasonValue)
            : 'Требует проверки';

        $map = [];
        foreach (self::stringList($model['fields'] ?? null) as $field) {
            $trimmed = trim($field);
            if ($trimmed !== '') {
                $map[$trimmed] = EstimateRow::fieldLabel($trimmed).': '.$reasonLabel;
            }
        }

        return $map;
    }

    /** @return list<string> */
    public static function problemFieldLabels(Item $record): array
    {
        $labels = [];
        foreach (array_keys(self::problemFieldMap($record)) as $field) {
            $labels[] = EstimateRow::fieldLabel($field);
        }

        return array_values(array_unique($labels));
    }

    /**
     * Различает отсутствующее значение (`null`), пустую строку (`empty`), ноль (`zero`) и обычное значение (`value`).
     */
    public static function cellState(string|int|null $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if ($value === '') {
            return 'empty';
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return 'empty';
        }
        if (preg_match('/^-?0+(?:[.,]0+)?$/', $trimmed) === 1) {
            return 'zero';
        }

        return 'value';
    }

    /**
     * @return array{state: string, text: string, title: ?string}
     */
    public static function numericCell(string|int|null $value, int $minFraction = 0): array
    {
        $state = self::cellState($value);

        return match ($state) {
            'null' => ['state' => 'null', 'text' => '—', 'title' => 'Значение отсутствует (NULL)'],
            'empty' => ['state' => 'empty', 'text' => '(пусто)', 'title' => 'Пустая строка в источнике'],
            'zero' => ['state' => 'zero', 'text' => EstimateNumber::format($value, $minFraction), 'title' => 'Нулевое значение'],
            default => ['state' => 'value', 'text' => EstimateNumber::format($value, $minFraction), 'title' => null],
        };
    }

    /**
     * @return array{state: string, text: string, title: ?string}
     */
    public static function textCell(?string $value): array
    {
        if ($value === null) {
            return ['state' => 'null', 'text' => '—', 'title' => 'Значение отсутствует (NULL)'];
        }
        if (trim($value) === '') {
            return ['state' => 'empty', 'text' => '(пусто)', 'title' => 'Пустая строка в источнике'];
        }

        return ['state' => 'value', 'text' => $value, 'title' => null];
    }

    public static function sourceLocation(Item $record): ?string
    {
        $raw = $record->getAttribute('analysis_provenance');
        $map = self::decodeProvenance($raw);
        if ($map === null) {
            return null;
        }

        $location = $map['source_location'] ?? null;
        if (! is_string($location)) {
            return null;
        }

        $trimmed = trim($location);

        return $trimmed !== '' ? Str::limit($trimmed, 240) : null;
    }

    /** @return array<string, string> */
    public static function rawFields(Item $record): array
    {
        $attrs = self::attributesArray($record);
        $raw = $attrs['raw_fields'] ?? null;
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $out = [];
        self::flattenScalarMap($raw, '', 0, $out);

        return $out;
    }

    /** @return array<string, string> */
    public static function marketPrices(Item $record): array
    {
        $attrs = self::attributesArray($record);
        if ($attrs === []) {
            return [];
        }

        $result = [];
        foreach ([
            'supplier_name' => 'Поставщик',
            'inn' => 'ИНН',
            'kpp' => 'КПП',
            'offer_date' => 'Дата КП',
        ] as $key => $label) {
            $val = $attrs[$key] ?? null;
            if (is_string($val) && trim($val) !== '') {
                $result[$label] = Str::limit(trim($val), self::MAX_RAW_VALUE_CHARS);
            }
        }

        $prices = $attrs['prices'] ?? null;
        if (is_array($prices)) {
            foreach ([
                'estimate_without_vat' => 'Сметная цена без НДС',
                'offer_without_vat' => 'Цена КП без НДС',
                'offer_with_vat' => 'Цена КП с НДС',
                'price_cur' => 'Текущая цена (источник)',
                'price_base' => 'Базовая цена (источник)',
            ] as $priceKey => $label) {
                $formatted = self::formatScalarPrice($prices[$priceKey] ?? null);
                if ($formatted !== null) {
                    $result[$label] = $formatted;
                }
            }
        }

        return $result;
    }

    /**
     * @return list<array{
     *     supplier: string,
     *     inn_kpp: string,
     *     offer_date: string,
     *     winner: string,
     *     estimate_without_vat: string,
     *     offer_without_vat: string,
     *     offer_with_vat: string,
     *     price_cur: string,
     *     price_base: string,
     *     transport_cost: string,
     *     zsr_cost: string,
     *     is_winner: bool,
     *     raw_summary: string
     * }>
     */
    public static function offers(Item $record): array
    {
        $attrs = self::attributesArray($record);
        $rawOffers = $attrs['offers'] ?? null;
        if (! is_array($rawOffers) || $rawOffers === []) {
            return [];
        }

        $winnerIndex = is_int($attrs['winner_offer_index'] ?? null) ? $attrs['winner_offer_index'] : null;
        $offers = [];

        foreach (array_slice(array_values($rawOffers), 0, self::MAX_OFFERS) as $index => $offer) {
            if (! is_array($offer)) {
                continue;
            }

            $supplier = self::nonEmptyText($offer['supplier_name'] ?? null)
                ?? self::nonEmptyText($offer['name'] ?? null)
                ?? 'Поставщик #'.($index + 1);
            $inn = self::nonEmptyText($offer['inn'] ?? null);
            $kpp = self::nonEmptyText($offer['kpp'] ?? null);
            $innKpp = implode(' / ', array_filter([$inn, $kpp], static fn (?string $v): bool => $v !== null));

            $winnerFlag = $offer['winner'] ?? null;
            $isWinner = $winnerFlag === true || ($winnerFlag !== false && $winnerIndex === $index);
            $winnerText = match (true) {
                $isWinner => 'Да',
                $winnerFlag === false => 'Нет',
                default => '—',
            };

            $rawSummary = '';
            if (is_array($offer['raw_fields'] ?? null) && $offer['raw_fields'] !== []) {
                $flatOfferRaw = [];
                self::flattenScalarMap($offer['raw_fields'], '', 0, $flatOfferRaw, 6);
                $parts = [];
                foreach ($flatOfferRaw as $k => $v) {
                    $parts[] = "{$k}: {$v}";
                }
                $rawSummary = implode('; ', $parts);
            }

            $offers[] = [
                'supplier' => Str::limit($supplier, 160),
                'inn_kpp' => $innKpp !== '' ? $innKpp : '—',
                'offer_date' => self::nonEmptyText($offer['offer_date'] ?? null) ?? '—',
                'winner' => $winnerText,
                'estimate_without_vat' => self::formatScalarPrice($offer['estimate_without_vat'] ?? null) ?? '—',
                'offer_without_vat' => self::formatScalarPrice($offer['offer_without_vat'] ?? null) ?? '—',
                'offer_with_vat' => self::formatScalarPrice($offer['offer_with_vat'] ?? null) ?? '—',
                'price_cur' => self::formatScalarPrice($offer['price_cur'] ?? null) ?? '—',
                'price_base' => self::formatScalarPrice($offer['price_base'] ?? null) ?? '—',
                'transport_cost' => self::formatScalarPrice($offer['transport_cost'] ?? null) ?? '—',
                'zsr_cost' => self::formatScalarPrice($offer['zsr_cost'] ?? null) ?? '—',
                'is_winner' => $isWinner,
                'raw_summary' => $rawSummary,
            ];
        }

        return $offers;
    }

    public static function hasRawDetails(Item $record): bool
    {
        if (self::sourceLocation($record) !== null) {
            return true;
        }

        $attrs = self::attributesArray($record);
        if ($attrs === []) {
            return false;
        }

        if ((is_array($attrs['raw_fields'] ?? null) && $attrs['raw_fields'] !== [])
            || (is_array($attrs['offers'] ?? null) && $attrs['offers'] !== [])
            || (is_array($attrs['prices'] ?? null) && $attrs['prices'] !== [])) {
            return true;
        }

        foreach (['supplier_name', 'inn', 'kpp', 'offer_date'] as $key) {
            if (is_string($attrs[$key] ?? null) && trim($attrs[$key]) !== '') {
                return true;
            }
        }

        return false;
    }

    /** @return array<array-key, mixed> */
    private static function attributesArray(Item $record): array
    {
        $raw = $record->getAttribute('attributes');
        if ($raw instanceof Arrayable) {
            return $raw->toArray();
        }
        if (is_array($raw)) {
            return $raw;
        }

        return [];
    }

    /** @return array<array-key, mixed>|null */
    private static function decodeProvenance(mixed $raw): ?array
    {
        if ($raw instanceof Arrayable) {
            return $raw->toArray();
        }
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @param  array<string, string>  $out
     */
    private static function flattenScalarMap(
        array $source,
        string $prefix,
        int $depth,
        array &$out,
        int $limit = self::MAX_RAW_FIELD_ENTRIES,
    ): void {
        if ($depth > self::MAX_RAW_FIELD_DEPTH || count($out) >= $limit) {
            return;
        }

        foreach ($source as $key => $value) {
            if (count($out) >= $limit) {
                $out['…'] = "Показаны первые {$limit} полей";

                return;
            }

            $keyStr = is_int($key) ? '['.$key.']' : trim((string) $key);
            if ($keyStr === '') {
                continue;
            }

            $path = match (true) {
                $prefix === '' => $keyStr,
                is_int($key) => $prefix.$keyStr,
                default => $prefix.'.'.$keyStr,
            };

            if (is_array($value)) {
                if ($value !== []) {
                    self::flattenScalarMap($value, $path, $depth + 1, $out, $limit);
                }

                continue;
            }

            $formatted = match (true) {
                is_bool($value) => $value ? 'Да' : 'Нет',
                is_int($value), is_float($value) => (string) $value,
                is_string($value) && trim($value) !== '' => Str::limit(trim($value), self::MAX_RAW_VALUE_CHARS),
                default => null,
            };

            if ($formatted !== null) {
                $out[$path] = $formatted;
            }
        }
    }

    private static function formatScalarPrice(mixed $value): ?string
    {
        if (is_int($value)) {
            return EstimateNumber::format($value, 2);
        }
        if (is_float($value)) {
            $normalized = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

            return EstimateNumber::format($normalized === '' ? '0' : $normalized, 2);
        }
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed) === 1) {
            return EstimateNumber::format($trimmed, 2);
        }

        return Str::limit($trimmed, self::MAX_RAW_VALUE_CHARS);
    }

    private static function nonEmptyText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $entry) {
            if (is_string($entry)) {
                $result[] = $entry;
            }
        }

        return $result;
    }
}

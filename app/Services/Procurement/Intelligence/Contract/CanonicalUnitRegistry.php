<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Contract;

use App\Support\Numbers\DecimalNormalizer;
use App\Support\Numbers\UnitNormalizer;

/**
 * Статический stateless-реестр канонических единиц измерения ОКЕИ / SI (S02, S03).
 *
 * Покрывает ~50 базовых единиц ОКЕИ/SI, реальные алиасы из `prc_estimate_resources`,
 * `prc_estimate_items` и `prc_items`, масштабные префиксы (`10/100/1000`, `тыс.`, `сто`),
 * ЕИС-нотацию `;^...` и составные единицы расхода (`м³/ч` -> `113_PER_356`) строго на BCMath.
 *
 * Для неизвестных и мусорных строк возвращает `null` без эвристических догадок.
 */
final class CanonicalUnitRegistry
{
    /**
     * @var array<string, numeric-string>
     */
    private const array WORD_SCALES = [
        'десять' => '10',
        'дес' => '10',
        'сто' => '100',
        'тыс' => '1000',
        'тысяча' => '1000',
        'тысячи' => '1000',
        'тысяч' => '1000',
        'млн' => '1000000',
        'миллион' => '1000000',
        'миллиона' => '1000000',
        'миллионов' => '1000000',
    ];

    /**
     * @var list<CanonicalUnit>|null
     */
    private static ?array $units = null;

    /**
     * @var array<string, CanonicalUnit>|null
     */
    private static ?array $byCode = null;

    /**
     * @var array<int, CanonicalUnit>|null
     */
    private static ?array $byId = null;

    /**
     * @var array<string, CanonicalUnit>|null
     */
    private static ?array $byAlias = null;

    /**
     * @return list<CanonicalUnit>
     */
    public function all(): array
    {
        self::boot();

        /** @var list<CanonicalUnit> $units */
        $units = self::$units;

        return $units;
    }

    public function findByCode(string $canonicalUnitCode): ?CanonicalUnit
    {
        self::boot();

        return self::$byCode[$canonicalUnitCode] ?? null;
    }

    public function findById(int $unitId): ?CanonicalUnit
    {
        self::boot();

        return self::$byId[$unitId] ?? null;
    }

    public function resolve(?string $unitRaw): ?CanonicalUnit
    {
        return $this->resolveWithScale($unitRaw)['unit'];
    }

    /**
     * Разбирает строку единицы измерения с выделением масштаба и базовой единицы.
     *
     * @return array{unit: ?CanonicalUnit, scale_multiplier: numeric-string, unit_base: ?string}
     */
    public function resolveWithScale(?string $unitRaw): array
    {
        self::boot();

        if ($unitRaw === null) {
            return [
                'unit' => null,
                'scale_multiplier' => '1',
                'unit_base' => null,
            ];
        }

        $candidate = self::stripEisAnnotation($unitRaw);
        if ($candidate === '') {
            return [
                'unit' => null,
                'scale_multiplier' => '1',
                'unit_base' => null,
            ];
        }

        $directMatch = self::lookupAlias($candidate);
        if ($directMatch !== null) {
            return [
                'unit' => $directMatch,
                'scale_multiplier' => '1',
                'unit_base' => $candidate,
            ];
        }

        // 1. Числовой масштабный префикс (10/100/1000/1 000/0,5 и т.п.) через UnitNormalizer (BCMath).
        $numericSplit = UnitNormalizer::normalize($candidate);
        $numericBase = $numericSplit['unit_base'];
        if ($numericBase !== null && $numericBase !== $candidate) {
            $matched = self::lookupAlias($numericBase);
            if ($matched !== null) {
                return [
                    'unit' => $matched,
                    'scale_multiplier' => $numericSplit['unit_multiplier'],
                    'unit_base' => $numericBase,
                ];
            }

            // Комбинация числа и словесного префикса не предполагается; при нераспознанном остатке — null.
        }

        // 2. Словесный масштабный префикс (`тыс. руб.`, `Сто штук`, `Тысяча квадратных метров`).
        $wordSplit = self::splitWordScale($candidate);
        if ($wordSplit !== null) {
            $matched = self::lookupAlias($wordSplit['unit_base']);
            if ($matched !== null) {
                return [
                    'unit' => $matched,
                    'scale_multiplier' => $wordSplit['scale_multiplier'],
                    'unit_base' => $wordSplit['unit_base'],
                ];
            }
        }

        return [
            'unit' => null,
            'scale_multiplier' => '1',
            'unit_base' => null,
        ];
    }

    /**
     * Нормализует только единицу измерения без числового значения.
     */
    public function normalizeUnit(?string $unitRaw): NormalizedQuantity
    {
        $raw = $unitRaw ?? '';
        $resolved = $this->resolveWithScale($unitRaw);
        $unit = $resolved['unit'];

        return new NormalizedQuantity(
            rawValue: null,
            normalizedValue: null,
            unitRaw: $raw,
            unitBase: $resolved['unit_base'],
            scaleMultiplier: $resolved['scale_multiplier'],
            canonicalUnit: $unit,
            canonicalUnitCode: $unit?->canonicalUnitCode,
            unitId: $unit !== null ? $unit->unitId : 0,
            dimension: $unit?->dimension,
            baseSiUnit: $unit?->baseSiUnit,
            valueInCanonicalUnit: null,
            valueSi: null,
        );
    }

    /**
     * Нормализует пару `(value, unitRaw)` в каноническую единицу и SI строго через BCMath.
     */
    public function normalize(string $value, ?string $unitRaw, int $scale = 6): NormalizedQuantity
    {
        $raw = $unitRaw ?? '';
        $normalizedValue = DecimalNormalizer::normalize($value);
        $resolved = $this->resolveWithScale($unitRaw);
        $unit = $resolved['unit'];
        $scaleMultiplier = $resolved['scale_multiplier'];

        if ($unit === null || $normalizedValue === null) {
            return new NormalizedQuantity(
                rawValue: $value,
                normalizedValue: $normalizedValue,
                unitRaw: $raw,
                unitBase: $resolved['unit_base'],
                scaleMultiplier: $scaleMultiplier,
                canonicalUnit: $unit,
                canonicalUnitCode: $unit?->canonicalUnitCode,
                unitId: $unit !== null ? $unit->unitId : 0,
                dimension: $unit?->dimension,
                baseSiUnit: $unit?->baseSiUnit,
                valueInCanonicalUnit: null,
                valueSi: null,
            );
        }

        $scaledScale = max(
            $scale,
            self::decimalPlaces($normalizedValue) + self::decimalPlaces($scaleMultiplier),
        );
        $valueInCanonical = CanonicalUnit::trimTrailingZeros(
            bcmul($normalizedValue, $scaleMultiplier, $scaledScale),
        );
        $valueSi = $unit->convertToSi($valueInCanonical, $scale);

        return new NormalizedQuantity(
            rawValue: $value,
            normalizedValue: $normalizedValue,
            unitRaw: $raw,
            unitBase: $resolved['unit_base'],
            scaleMultiplier: $scaleMultiplier,
            canonicalUnit: $unit,
            canonicalUnitCode: $unit->canonicalUnitCode,
            unitId: $unit->unitId,
            dimension: $unit->dimension,
            baseSiUnit: $unit->baseSiUnit,
            valueInCanonicalUnit: $valueInCanonical,
            valueSi: $valueSi,
        );
    }

    /**
     * Конвертирует значение между двумя совместимыми единицами одной размерности строго в BCMath.
     *
     * @return numeric-string|null
     */
    public function convert(string $value, string $fromUnitRaw, string $toUnitCode, int $scale = 6): ?string
    {
        $normalized = $this->normalize($value, $fromUnitRaw, max($scale + 6, 12));
        $target = $this->findByCode($toUnitCode);

        if (
            $normalized->canonicalUnit === null
            || $normalized->valueSi === null
            || $target === null
            || ! $normalized->canonicalUnit->isCompatibleWith($target)
        ) {
            return null;
        }

        return $target->convertFromSi($normalized->valueSi, $scale);
    }

    private static function stripEisAnnotation(string $unitRaw): string
    {
        $trimmed = self::trimUnicodeSpaces($unitRaw);
        if ($trimmed === '') {
            return '';
        }

        $markerPos = strpos($trimmed, ';^');
        if ($markerPos !== false) {
            $trimmed = self::trimUnicodeSpaces(substr($trimmed, 0, $markerPos));
        }

        return $trimmed;
    }

    /**
     * @return array{scale_multiplier: numeric-string, unit_base: string}|null
     */
    private static function splitWordScale(string $candidate): ?array
    {
        if (preg_match('/^([а-яёА-ЯЁ]+)\.?[\s\x{00A0}\x{202F}]+(.+)$/u', $candidate, $matches) !== 1) {
            if (preg_match('/^(тыс|млн)\.([^\s\d].*)$/iu', $candidate, $dotMatches) !== 1) {
                return null;
            }

            $prefix = mb_strtolower($dotMatches[1], 'UTF-8');
            $rest = self::trimUnicodeSpaces($dotMatches[2]);
            $factor = self::WORD_SCALES[$prefix] ?? null;

            return $factor !== null && $rest !== ''
                ? ['scale_multiplier' => $factor, 'unit_base' => $rest]
                : null;
        }

        $prefix = str_replace('ё', 'е', mb_strtolower($matches[1], 'UTF-8'));
        $rest = self::trimUnicodeSpaces($matches[2]);
        $factor = self::WORD_SCALES[$prefix] ?? null;

        if ($factor === null || $rest === '') {
            return null;
        }

        return [
            'scale_multiplier' => $factor,
            'unit_base' => $rest,
        ];
    }

    private static function lookupAlias(string $raw): ?CanonicalUnit
    {
        $key = self::canonicalAliasKey($raw);
        if ($key === '') {
            return null;
        }

        return self::$byAlias[$key] ?? null;
    }

    private static function canonicalAliasKey(string $raw): string
    {
        $value = self::trimUnicodeSpaces($raw);
        if ($value === '') {
            return '';
        }

        $value = mb_strtolower($value, 'UTF-8');
        $value = str_replace(
            ['²', '³', 'ё', '·', '∗', '×', '—', '–', '−', "\u{00A0}", "\u{202F}"],
            ['2', '3', 'е', '*', '*', '*', '-', '-', '-', ' ', ' '],
            $value,
        );
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        $value = (string) preg_replace('/\s*\/\s*/u', '/', $value);
        $value = rtrim($value, '.');

        return trim($value);
    }

    private static function trimUnicodeSpaces(string $value): string
    {
        return (string) preg_replace('/^[\s\x{00A0}\x{202F}]+|[\s\x{00A0}\x{202F}]+$/u', '', $value);
    }

    private static function decimalPlaces(string $numeric): int
    {
        $dotPos = strpos($numeric, '.');

        return $dotPos === false ? 0 : strlen($numeric) - $dotPos - 1;
    }

    private static function boot(): void
    {
        if (self::$units !== null) {
            return;
        }

        $definitions = self::definitions();
        $byCode = [];
        $byId = [];
        $byAlias = [];

        foreach ($definitions as $unit) {
            $byCode[$unit->canonicalUnitCode] = $unit;
            $byId[$unit->unitId] = $unit;

            foreach ($unit->aliases as $alias) {
                $key = self::canonicalAliasKey($alias);
                if ($key !== '') {
                    $byAlias[$key] = $unit;
                }
            }
        }

        self::$units = $definitions;
        self::$byCode = $byCode;
        self::$byId = $byId;
        self::$byAlias = $byAlias;
    }

    /**
     * Статический справочник из 54 базовых единиц ОКЕИ / SI.
     *
     * @return list<CanonicalUnit>
     */
    private static function definitions(): array
    {
        return [
            // Длина (length, base: m)
            new CanonicalUnit(1, '003', 'Миллиметр', 'length', 'm', '0.001', ['мм', 'mm', 'миллиметр', 'миллиметра', 'миллиметров']),
            new CanonicalUnit(2, '004', 'Сантиметр', 'length', 'm', '0.01', ['см', 'cm', 'сантиметр', 'сантиметра', 'сантиметров']),
            new CanonicalUnit(3, '005', 'Дециметр', 'length', 'm', '0.1', ['дм', 'dm', 'дециметр', 'дециметра', 'дециметров']),
            new CanonicalUnit(4, '006', 'Метр', 'length', 'm', '1', ['м', 'm', 'метр', 'метра', 'метров']),
            new CanonicalUnit(5, '008', 'Километр', 'length', 'm', '1000', ['км', 'km', 'километр', 'километра', 'километров']),
            new CanonicalUnit(6, '018', 'Погонный метр', 'length', 'm', '1', [
                'п.м', 'п. м', 'пм', 'пог.м', 'пог. м', 'пог м', 'м.п', 'м. п', 'м/п', 'мп',
                'погонный метр', 'погонного метра', 'погонных метров', 'метр погонный',
            ]),

            // Площадь (area, base: m2)
            new CanonicalUnit(7, '050', 'Квадратный миллиметр', 'area', 'm2', '0.000001', ['мм2', 'mm2', 'кв.мм', 'кв. мм', 'квадратный миллиметр']),
            new CanonicalUnit(8, '051', 'Квадратный сантиметр', 'area', 'm2', '0.0001', ['см2', 'cm2', 'кв.см', 'кв. см', 'квадратный сантиметр']),
            new CanonicalUnit(9, '053', 'Квадратный дециметр', 'area', 'm2', '0.01', ['дм2', 'dm2', 'кв.дм', 'кв. дм', 'квадратный дециметр']),
            new CanonicalUnit(10, '055', 'Квадратный метр', 'area', 'm2', '1', [
                'м2', 'm2', 'кв.м', 'кв. м', 'кв м',
                'квадратный метр', 'квадратного метра', 'квадратных метров', 'квадратный метр общей площади',
            ]),
            new CanonicalUnit(11, '109', 'Ар', 'area', 'm2', '100', ['ар', 'ар (100 м2)', 'сотка']),
            new CanonicalUnit(12, '059', 'Гектар', 'area', 'm2', '10000', ['га', 'ha', 'гектар', 'гектара', 'гектаров']),
            new CanonicalUnit(13, '061', 'Квадратный километр', 'area', 'm2', '1000000', ['км2', 'km2', 'кв.км', 'кв. км', 'квадратный километр']),

            // Объём (volume, base: m3)
            new CanonicalUnit(14, '110', 'Кубический миллиметр', 'volume', 'm3', '0.000000001', ['мм3', 'mm3', 'куб.мм', 'кубический миллиметр']),
            new CanonicalUnit(15, '111', 'Миллилитр', 'volume', 'm3', '0.000001', ['мл', 'ml', 'см3', 'cm3', 'куб.см', 'миллилитр', 'миллилитров', 'кубический сантиметр']),
            new CanonicalUnit(16, '112', 'Литр', 'volume', 'm3', '0.001', ['л', 'l', 'дм3', 'dm3', 'литр', 'литра', 'литров', 'кубический дециметр']),
            new CanonicalUnit(17, '113', 'Кубический метр', 'volume', 'm3', '1', [
                'м3', 'm3', 'куб.м', 'куб. м', 'куб м',
                'кубический метр', 'кубического метра', 'кубических метров',
            ]),

            // Масса (mass, base: kg)
            new CanonicalUnit(18, '161', 'Миллиграмм', 'mass', 'kg', '0.000001', ['мг', 'mg', 'миллиграмм', 'миллиграммов']),
            new CanonicalUnit(19, '163', 'Грамм', 'mass', 'kg', '0.001', ['г', 'гр', 'g', 'грамм', 'грамма', 'граммов']),
            new CanonicalUnit(20, '166', 'Килограмм', 'mass', 'kg', '1', ['кг', 'kg', 'килограмм', 'килограмма', 'килограммов']),
            new CanonicalUnit(21, '206', 'Центнер', 'mass', 'kg', '100', ['ц', 'центнер', 'центнера', 'центнеров']),
            new CanonicalUnit(22, '168', 'Тонна', 'mass', 'kg', '1000', [
                'т', 'тн', 't', 'тонна', 'тонны', 'тонн', 'т груза', 'тн груза', 'тонна груза',
            ]),

            // Время (time, base: s)
            new CanonicalUnit(23, '354', 'Секунда', 'time', 's', '1', ['с', 'сек', 's', 'sec', 'секунда', 'секунды', 'секунд']),
            new CanonicalUnit(24, '355', 'Минута', 'time', 's', '60', ['мин', 'min', 'минута', 'минуты', 'минут']),
            new CanonicalUnit(25, '356', 'Час', 'time', 's', '3600', ['ч', 'час', 'h', 'hr', 'часа', 'часов']),
            new CanonicalUnit(26, '359', 'Сутки', 'time', 's', '86400', ['сут', 'сутки', 'суток', 'день', 'дн', 'дня', 'дней', 'day']),
            new CanonicalUnit(27, '360', 'Неделя', 'time', 's', '604800', ['нед', 'неделя', 'недели', 'недель', 'week']),
            new CanonicalUnit(28, '362', 'Месяц', 'time', 's', '2592000', ['мес', 'месяц', 'месяца', 'месяцев', 'month']),
            new CanonicalUnit(29, '366', 'Год', 'time', 's', '31536000', ['год', 'года', 'лет', 'year']),

            // Трудозатраты и эксплуатация машин (из prc_estimate_resources и prc_items)
            new CanonicalUnit(30, '539', 'Человеко-час', 'labor_time', 'man_s', '3600', [
                'чел.-ч', 'чел-ч', 'чел.ч', 'чел ч', 'чел.-час', 'чел-час', 'чел.час', 'чел час',
                'человеко-час', 'человеко-часа', 'человеко-часов', 'человекочас', 'человек в час',
            ]),
            new CanonicalUnit(31, '9501', 'Машино-час', 'machinery_time', 'machine_s', '3600', [
                'маш.час', 'маш.-ч', 'маш-ч', 'маш.ч', 'маш ч', 'маш.-час', 'маш-час', 'маш час',
                'машино-час', 'машино-часа', 'машино-часов', 'машиночас',
                'вагоно (машино)-час', 'вагоно-машино-час',
            ]),

            // Счётные и упаковочные единицы
            new CanonicalUnit(32, '796', 'Штука', 'count', 'pcs', '1', ['шт', 'pcs', 'pc', 'штука', 'штуки', 'штук']),
            new CanonicalUnit(33, '642', 'Единица', 'count', 'pcs', '1', ['ед', 'единица', 'единицы', 'единиц', 'unit']),
            new CanonicalUnit(34, '715', 'Пара', 'count', 'pcs', '2', ['пара', 'пары', 'пар', 'пара (2 шт.)', 'пара (2 шт)', 'pair']),
            new CanonicalUnit(35, '839', 'Комплект', 'package', 'set', '1', ['компл', 'комплект', 'комплекта', 'комплектов', 'к-т', 'к-кт', 'set']),
            new CanonicalUnit(36, '778', 'Упаковка', 'package', 'pack', '1', ['упак', 'уп', 'упаковка', 'упаковки', 'упаковок', 'pack']),
            new CanonicalUnit(37, '736', 'Рулон', 'package', 'roll', '1', ['рул', 'рулон', 'рулона', 'рулонов', 'roll']),
            new CanonicalUnit(38, '876', 'Условная единица', 'conventional', 'conv_unit', '1', [
                'усл. ед', 'усл.ед', 'усл ед', 'у.е', 'условная единица', 'условной единицы', 'условных единиц',
            ]),

            // Мощность, энергия, электричество, частота
            new CanonicalUnit(39, '212', 'Ватт', 'power', 'W', '1', ['вт', 'w', 'ватт']),
            new CanonicalUnit(40, '214', 'Киловатт', 'power', 'W', '1000', ['квт', 'kw', 'киловатт']),
            new CanonicalUnit(41, '215', 'Мегаватт', 'power', 'W', '1000000', ['мвт', 'mw', 'мегаватт']),
            new CanonicalUnit(42, '271', 'Джоуль', 'energy', 'J', '1', ['дж', 'j', 'джоуль', 'джоулей']),
            new CanonicalUnit(43, '245', 'Киловатт-час', 'energy', 'J', '3600000', [
                'квт-ч', 'квт*ч', 'квт.ч', 'квт ч', 'квт/ч', 'kwh', 'kw*h', 'киловатт-час', 'киловатт час',
            ]),
            new CanonicalUnit(44, '233', 'Гигакалория', 'energy', 'J', '4186800000', ['гкал', 'gcal', 'гигакалория', 'гигакалорий']),
            new CanonicalUnit(45, '260', 'Ампер', 'electric_current', 'A', '1', ['а', 'a', 'ампер']),
            new CanonicalUnit(46, '222', 'Вольт', 'voltage', 'V', '1', ['в', 'v', 'вольт']),
            new CanonicalUnit(47, '223', 'Киловольт', 'voltage', 'V', '1000', ['кв', 'kv', 'киловольт']),
            new CanonicalUnit(48, '290', 'Герц', 'frequency', 'Hz', '1', ['гц', 'hz', 'герц']),

            // Давление (pressure, base: Pa)
            new CanonicalUnit(49, '294', 'Паскаль', 'pressure', 'Pa', '1', ['па', 'pa', 'паскаль']),
            new CanonicalUnit(50, '297', 'Килопаскаль', 'pressure', 'Pa', '1000', ['кпа', 'kpa', 'килопаскаль']),
            new CanonicalUnit(51, '298', 'Мегапаскаль', 'pressure', 'Pa', '1000000', ['мпа', 'mpa', 'мегапаскаль']),
            new CanonicalUnit(52, '309', 'Бар', 'pressure', 'Pa', '100000', ['бар', 'bar']),
            new CanonicalUnit(53, '300', 'Физическая атмосфера', 'pressure', 'Pa', '101325', ['атм', 'atm', 'атмосфера', 'физическая атмосфера']),

            // Температура (temperature, base: degC)
            new CanonicalUnit(54, '280', 'Градус Цельсия', 'temperature', 'degC', '1', [
                '°c', '°с', 'град. c', 'град. с', 'град c', 'град с', 'градус цельсия', 'градусов цельсия',
            ]),

            // Объёмный расход (volumetric_flow, base: m3/s)
            new CanonicalUnit(
                55,
                '113_PER_356',
                'Кубический метр в час',
                'volumetric_flow',
                'm3/s',
                '0.000277777778',
                [
                    'м3/ч', 'м3/час', 'куб.м/ч', 'куб. м/ч', 'куб.м/час', 'куб. м/час',
                    'm3/h', 'm3/hr', 'кубический метр в час', 'кубических метров в час',
                ],
                '1',
                '3600',
            ),
            new CanonicalUnit(56, '113_PER_354', 'Кубический метр в секунду', 'volumetric_flow', 'm3/s', '1', [
                'м3/с', 'м3/сек', 'куб.м/с', 'куб. м/с', 'm3/s', 'кубический метр в секунду',
            ]),
            new CanonicalUnit(57, '112_PER_354', 'Литр в секунду', 'volumetric_flow', 'm3/s', '0.001', [
                'л/с', 'л/сек', 'l/s', 'литр в секунду', 'литров в секунду',
            ]),
            new CanonicalUnit(
                58,
                '112_PER_355',
                'Литр в минуту',
                'volumetric_flow',
                'm3/s',
                '0.000016666667',
                ['л/мин', 'l/min', 'литр в минуту', 'литров в минуту'],
                '1',
                '60000',
            ),
            new CanonicalUnit(
                59,
                '112_PER_356',
                'Литр в час',
                'volumetric_flow',
                'm3/s',
                '0.000000277778',
                ['л/ч', 'л/час', 'l/h', 'литр в час', 'литров в час'],
                '1',
                '3600000',
            ),

            // Скорость (speed, base: m/s)
            new CanonicalUnit(60, '328', 'Метр в секунду', 'speed', 'm/s', '1', ['м/с', 'м/сек', 'm/s', 'метр в секунду']),
            new CanonicalUnit(
                61,
                '333',
                'Километр в час',
                'speed',
                'm/s',
                '0.277777777778',
                ['км/ч', 'км/час', 'km/h', 'километр в час'],
                '1000',
                '3600',
            ),

            // Доли и валюта
            new CanonicalUnit(62, '744', 'Процент', 'ratio', 'ratio', '0.01', ['%', 'проц', 'процент', 'процента', 'процентов']),
            new CanonicalUnit(63, '383', 'Рубль', 'currency', 'RUB', '1', ['руб', '₽', 'rub', 'рубль', 'рубля', 'рублей']),
        ];
    }
}

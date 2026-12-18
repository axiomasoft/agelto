<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Classification;

use App\Repositories\Llm\ParsingDictionaryRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

final class ParsingDictionaries implements ClassificationRules
{
    /** @var array<string, list<string>> */
    private const array DEFAULT_ROW_PATTERNS = [
        'summary' => [
            '(?:итого|всего)\s+по\s+(?:смете|акту)',
            'всего\s+с\s+(?:учетом\s+)?ндс',
            '^\s*(?:в\s+т\.?\s*ч\.?\s*)?ндс\b',
            'компенсаци[яи]\s+(?:затрат\s+на\s+уплату\s+|входного\s+)?ндс',
            'итого\s+с\s+(?:учетом\s+)?компенсаци',
            'резерв\s+средств\s+на\s+непредвиден',
            'лимитирован\w*\s+затрат',
            'временн\w*\s+здани',
            'зимн\w*\s+удорожан',
        ],
        'returnable_row' => [
            'возвратн(?:ые|ых)\s+сумм',
            'возврат\s+материалов',
        ],
        'subtotal' => [
            '(?:итого|всего)\s+по\s+(?:(?:под)?разделу|главе)',
            '^\s*итого\b',
            '^\s*всего\b',
        ],
        'section' => ['^\s*(?:раздел|глава)\b'],
        'subsection' => ['^\s*подраздел\b'],
        'cost_element' => [
            'накладные\s+расходы',
            'сметная\s+прибыль',
            '^\s*НР\b',
            '^\s*СП\b',
            '^\s*ФОТ\b',
        ],
        'equipment_row' => ['\bоборудован\w*', '\bЗСР\b', 'заготовительно-складск'],
        'deductible_row' => ['\bисключ\w*', '\bзамена\b', 'за\s+минусом'],
        'resource' => ['\b(?:ресурс|материал|машин|труд|перевозк)\w*', '^\s*ТЦ_'],
    ];

    /**
     * Ordered fallback aligned with `resources/estimates/ai/dictionaries/estimate_total_labels.json`.
     *
     * @var list<array{canonical_key: string, sort_order: int, aliases: list<string>}>
     */
    private const array DEFAULT_TOTAL_LABELS = [
        ['canonical_key' => 'grand_total', 'sort_order' => 10, 'aliases' => ['всего по смете', 'итого по смете с ндс', 'всего с ндс', 'всего по смете с учетом ндс', 'всего по смете (ндс не облагается)', 'всего по акту с ндс', 'итого с учетом ндс', 'всего за отчетный период', 'всего по форме', 'всего по акту', 'всего к оплате', 'всего сметная стоимость', 'всего по сметному расчету', 'всего по сводному сметному расчету']],
        ['canonical_key' => 'subtotal_with_compensation', 'sort_order' => 15, 'aliases' => ['итого с учетом компенсации ндс при усн', 'итого с компенсацией ндс', 'всего с учетом компенсации ндс']],
        ['canonical_key' => 'subtotal_no_vat', 'sort_order' => 20, 'aliases' => ['итого по смете', 'итого без ндс', 'итого по разделам', 'всего без ндс', 'итого по позициям', 'сумма позиций', 'итого по смете без ндс']],
        ['canonical_key' => 'section_subtotal', 'sort_order' => 25, 'aliases' => ['итого по разделу', 'всего по разделу', 'итого по подразделу', 'всего по подразделу', 'итого по главе', 'всего по главе']],
        ['canonical_key' => 'input_vat_compensation', 'sort_order' => 30, 'aliases' => ['компенсация ндс при усн', 'компенсация затрат на уплату ндс при применении усн', 'компенсация затрат на уплату ндс', 'компенсация входного ндс', 'возмещение затрат по уплате ндс при усн']],
        ['canonical_key' => 'vat_standard_22', 'sort_order' => 35, 'aliases' => ['ндс 22%', 'ндс (22%)', 'в том числе ндс 22%', 'в т.ч. ндс 22%', 'налог на добавленную стоимость 22%']],
        ['canonical_key' => 'vat_transitional_20', 'sort_order' => 40, 'aliases' => ['ндс 20%', 'ндс (20%)', 'в том числе ндс 20%', 'в т.ч. ндс 20%']],
        ['canonical_key' => 'vat_reduced_10', 'sort_order' => 45, 'aliases' => ['ндс 10%', 'ндс (10%)', 'в том числе ндс 10%']],
        ['canonical_key' => 'vat_usn_5', 'sort_order' => 50, 'aliases' => ['ндс 5%', 'ндс (5%)', 'ндс по ставке 5%', 'в том числе ндс 5%']],
        ['canonical_key' => 'vat_usn_7', 'sort_order' => 55, 'aliases' => ['ндс 7%', 'ндс (7%)', 'ндс по ставке 7%', 'в том числе ндс 7%']],
        ['canonical_key' => 'vat', 'sort_order' => 60, 'aliases' => ['ндс', 'в том числе ндс', 'в т.ч. ндс', 'налог на добавленную стоимость']],
        ['canonical_key' => 'returnable_informational', 'sort_order' => 65, 'aliases' => ['возвратные суммы', 'в том числе возвратные суммы', 'возврат материалов', 'за итогом: возвратные суммы', 'справочно: возвратные суммы']],
        ['canonical_key' => 'direct_costs', 'sort_order' => 70, 'aliases' => ['итого прямые затраты', 'прямые затраты', 'всего прямые затраты']],
        ['canonical_key' => 'labor', 'sort_order' => 75, 'aliases' => ['оплата труда рабочих', 'фонд оплаты труда', 'фот', 'в том числе оплата труда', 'озп']],
        ['canonical_key' => 'machinist_salary', 'sort_order' => 78, 'aliases' => ['оплата труда машинистов', 'в том числе оплата труда машинистов', 'зпм', 'отм']],
        ['canonical_key' => 'machines', 'sort_order' => 80, 'aliases' => ['эксплуатация машин', 'эксплуатация машин и механизмов', 'эм без зпм']],
        ['canonical_key' => 'materials', 'sort_order' => 85, 'aliases' => ['материалы', 'материальные ресурсы', 'итого материалы']],
        ['canonical_key' => 'equipment', 'sort_order' => 88, 'aliases' => ['оборудование', 'итого оборудование', 'стоимость оборудования']],
        ['canonical_key' => 'overhead', 'sort_order' => 90, 'aliases' => ['итого накладные расходы', 'накладные расходы', 'всего нр', 'итого нр']],
        ['canonical_key' => 'profit', 'sort_order' => 95, 'aliases' => ['итого сметная прибыль', 'сметная прибыль', 'всего сп', 'итого сп']],
        ['canonical_key' => 'contingency_reserve', 'sort_order' => 98, 'aliases' => ['резерв средств на непредвиденные работы и затраты', 'непредвиденные затраты', 'непредвиденные расходы']],
        ['canonical_key' => 'limited', 'sort_order' => 100, 'aliases' => ['временные здания и сооружения', 'зимнее удорожание', 'лимитированные затраты', 'прочие работы и затраты']],
    ];

    /** @var array<string, list<string>> */
    private const array DEFAULT_RESOURCE_TYPES = [
        'equipment' => ['оборудование', 'об', 'поставка оборудования', 'инженерное оборудование', 'технологическое оборудование', 'зср', 'заготовительно-складские расходы', 'equipment'],
        'labor' => ['зп', 'от', 'озп', 'зпм', 'отм', 'трудозатраты', 'чел.час', 'чел.-ч', 'оплата труда рабочих', 'оплата труда машинистов'],
        'machine' => ['эм', 'эм без зпм', 'маш.час', 'маш.-ч', 'машины и механизмы', 'эксплуатация машин', 'фсэм', 'mch'],
        'material' => ['мат', 'материалы', 'материальные ресурсы', 'фссц', 'фсбц', 'тц_', 'mat'],
        'overhead' => ['нр', 'сп', 'накладные расходы', 'сметная прибыль', 'прибыль'],
        'other' => ['перевозка грузов', 'дополнительная перевозка', 'погрузочно-разгрузочные работы', 'прр', 'фссцпг', 'шефмонтаж', 'прочие затраты'],
    ];

    /**
     * Exact prior stock snapshots that may still exist in previously seeded databases.
     *
     * @var array<string, list<list<string>>>
     */
    private const array LEGACY_ROW_PATTERNS = [
        'section' => [
            ['^\s*раздел\b'],
        ],
        'subtotal' => [
            ['(?:итого|всего)\s+по\s+(?:под)?разделу', '^\s*итого\b'],
        ],
    ];

    /**
     * @var array<string, list<list<string>>>
     */
    private const array LEGACY_TOTAL_ALIASES = [
        'section_subtotal' => [
            ['итого по разделу', 'всего по разделу', 'итого по подразделу', 'всего по подразделу'],
        ],
        'grand_total' => [
            ['всего по смете', 'итого по смете с ндс', 'всего с ндс', 'всего по смете с учетом ндс', 'всего по смете (ндс не облагается)', 'всего по акту с ндс', 'итого с учетом ндс'],
        ],
    ];

    /** @var array<string, list<string>>|null */
    private ?array $rowPatternsCache = null;

    /** @var array<string, list<non-empty-string>>|null */
    private ?array $compiledRowPatternsCache = null;

    /** @var list<array{canonical_key: string, sort_order: int, aliases: list<string>}>|null */
    private ?array $totalLabelsCache = null;

    /** @var array<string, list<string>>|null */
    private ?array $resourceTypesCache = null;

    public function __construct(private readonly ?ParsingDictionaryRepository $dictionaries = null) {}

    /**
     * @return array<string, list<non-empty-string>>
     */
    public function compiledRowPatterns(): array
    {
        if ($this->compiledRowPatternsCache !== null) {
            return $this->compiledRowPatternsCache;
        }

        $compiled = [];
        foreach ($this->rowPatterns() as $group => $patterns) {
            $groupCompiled = [];
            foreach ($patterns as $pattern) {
                if ($pattern === '') {
                    continue;
                }
                $escaped = preg_replace('/(?<!\\\\)\//', '\\/', $pattern);
                $regex = '/'.(is_string($escaped) ? $escaped : $pattern).'/iu';
                if (@preg_match($regex, '') !== false) {
                    $groupCompiled[] = $regex;
                }
            }
            $compiled[$group] = $groupCompiled;
        }

        return $this->compiledRowPatternsCache = $compiled;
    }

    /**
     * @return array<string, list<string>>
     */
    private function rowPatterns(): array
    {
        if ($this->rowPatternsCache !== null) {
            return $this->rowPatternsCache;
        }

        $repo = $this->resolveDictionaryRepository();
        if ($repo !== null) {
            try {
                $aliases = $repo->aliasesMap('spreadsheet_row_patterns');
                if ($aliases !== []) {
                    $merged = self::DEFAULT_ROW_PATTERNS;
                    foreach ($aliases as $key => $patterns) {
                        if ($patterns === []) {
                            continue;
                        }
                        $legacySets = self::LEGACY_ROW_PATTERNS[$key] ?? [];
                        if ($legacySets !== [] && in_array($patterns, $legacySets, true) && isset(self::DEFAULT_ROW_PATTERNS[$key])) {
                            $merged[$key] = self::DEFAULT_ROW_PATTERNS[$key];
                        } else {
                            // Словарь расширяет встроенные паттерны, но не отключает их: засеянный
                            // spreadsheet_row_patterns отстаёт от кода (нет «^всего», резерва,
                            // лимитированных и зимних затрат), и такие строки концовки иначе
                            // становились фиктивными позициями с деньгами.
                            $merged[$key] = array_values(array_unique([...(self::DEFAULT_ROW_PATTERNS[$key] ?? []), ...$patterns]));
                        }
                    }

                    return $this->rowPatternsCache = $merged;
                }
            } catch (\Throwable) {
            }
        }

        return $this->rowPatternsCache = self::DEFAULT_ROW_PATTERNS;
    }

    /**
     * @return list<array{canonical_key: string, sort_order: int, aliases: list<string>}>
     */
    public function totalLabels(): array
    {
        if ($this->totalLabelsCache !== null) {
            return $this->totalLabelsCache;
        }

        $repo = $this->resolveDictionaryRepository();
        if ($repo !== null) {
            try {
                $dict = $repo->findByCode('estimate_total_labels');
                if ($dict !== null && $dict['entries'] !== []) {
                    $defaultAliasesByKey = [];
                    foreach (self::DEFAULT_TOTAL_LABELS as $stockEntry) {
                        $defaultAliasesByKey[$stockEntry['canonical_key']] = $stockEntry['aliases'];
                    }

                    $entries = [];
                    foreach ($dict['entries'] as $entry) {
                        $key = $entry['canonical_key'];
                        $aliases = $entry['aliases'];
                        $legacySets = self::LEGACY_TOTAL_ALIASES[$key] ?? [];
                        if ($legacySets !== [] && in_array($aliases, $legacySets, true) && isset($defaultAliasesByKey[$key])) {
                            $aliases = $defaultAliasesByKey[$key];
                        }
                        $entries[] = [
                            'canonical_key' => $key,
                            'sort_order' => $entry['sort_order'],
                            'aliases' => $aliases,
                        ];
                    }

                    return $this->totalLabelsCache = $entries;
                }
            } catch (\Throwable) {
            }
        }

        return $this->totalLabelsCache = self::DEFAULT_TOTAL_LABELS;
    }

    /**
     * @return array<string, list<string>>
     */
    public function resourceTypes(): array
    {
        if ($this->resourceTypesCache !== null) {
            return $this->resourceTypesCache;
        }

        $repo = $this->resolveDictionaryRepository();
        if ($repo !== null) {
            try {
                $aliases = $repo->aliasesMap('estimate_resource_types');
                if ($aliases !== []) {
                    return $this->resourceTypesCache = $aliases;
                }
            } catch (\Throwable) {
            }
        }

        return $this->resourceTypesCache = self::DEFAULT_RESOURCE_TYPES;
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
}

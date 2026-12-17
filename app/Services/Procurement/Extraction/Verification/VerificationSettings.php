<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Settings\EstimateParsingSettings;
use App\Support\Numbers\EstimateBcMath;
use Throwable;

/**
 * @phpstan-type VerifierConfig array{
 *     line_rounding_tolerance_rub: numeric-string,
 *     line_rounding_tolerance_pct: numeric-string,
 *     section_tolerance_pct: numeric-string,
 *     legacy_whole_ruble_mode: bool,
 *     nr_sp_rate_rounding_mode: string,
 *     usn_compensation_nr_share: numeric-string,
 *     usn_compensation_sp_share: numeric-string,
 *     usn_input_vat_rate: numeric-string,
 *     override_coeff_tol_rub: ?numeric-string,
 *     override_section_tol_rub: ?numeric-string,
 * }
 */
final readonly class VerificationSettings
{
    /** @var array<string, list<string>> Встроенный fallback канонического словаря `estimate_total_labels`. */
    private const array DEFAULT_TOTAL_LABEL_ALIASES = [
        'grand_total' => [
            'всего по смете',
            'итого по смете с ндс',
            'итого по смете (с ндс)',
            'итого с ндс',
            'всего с ндс',
            'всего по смете с учетом ндс',
            'всего по смете (ндс не облагается)',
            'всего по акту с ндс',
            'итого с учетом ндс',
        ],
        'subtotal_with_compensation' => [
            'итого с учетом компенсации ндс при усн',
            'итого с компенсацией ндс',
            'всего с учетом компенсации ндс',
        ],
        'subtotal_no_vat' => [
            'итого по смете',
            'итого без ндс',
            'итого по разделам',
            'всего без ндс',
            'итого по позициям',
            'сумма позиций',
            'итого по смете без ндс',
        ],
        'section_subtotal' => [
            'итого по разделу',
            'всего по разделу',
            'итого по подразделу',
            'всего по подразделу',
        ],
        'input_vat_compensation' => [
            'компенсация ндс при усн',
            'компенсация затрат на уплату ндс при применении усн',
            'компенсация затрат на уплату ндс',
            'компенсация входного ндс',
            'возмещение затрат по уплате ндс при усн',
        ],
        'vat_standard_22' => ['ндс 22%', 'ндс (22%)', 'в том числе ндс 22%', 'в т.ч. ндс 22%', 'налог на добавленную стоимость 22%'],
        'vat_transitional_20' => ['ндс 20%', 'ндс (20%)', 'в том числе ндс 20%', 'в т.ч. ндс 20%'],
        'vat_reduced_10' => ['ндс 10%', 'ндс (10%)', 'в том числе ндс 10%'],
        'vat_usn_5' => ['ндс 5%', 'ндс (5%)', 'ндс по ставке 5%', 'в том числе ндс 5%'],
        'vat_usn_7' => ['ндс 7%', 'ндс (7%)', 'ндс по ставке 7%', 'в том числе ндс 7%'],
        'vat' => ['ндс', 'в том числе ндс', 'в т.ч. ндс', 'налог на добавленную стоимость'],
        'returnable_informational' => [
            'возвратные суммы',
            'в том числе возвратные суммы',
            'возврат материалов',
            'за итогом: возвратные суммы',
            'справочно: возвратные суммы',
        ],
        'direct_costs' => ['итого прямые затраты', 'прямые затраты', 'всего прямые затраты'],
        'labor' => ['оплата труда рабочих', 'фонд оплаты труда', 'фот', 'в том числе оплата труда', 'озп'],
        'machinist_salary' => ['оплата труда машинистов', 'в том числе оплата труда машинистов', 'зпм', 'отм'],
        'machines' => ['эксплуатация машин', 'эксплуатация машин и механизмов', 'эм без зпм'],
        'materials' => ['материалы', 'материальные ресурсы', 'итого материалы'],
        'equipment' => ['оборудование', 'итого оборудование', 'стоимость оборудования'],
        'overhead' => ['итого накладные расходы', 'накладные расходы', 'всего нр', 'итого нр'],
        'profit' => ['итого сметная прибыль', 'сметная прибыль', 'всего сп', 'итого сп'],
        'contingency_reserve' => ['резерв средств на непредвиденные работы и затраты', 'непредвиденные затраты', 'непредвиденные расходы'],
        'limited' => ['временные здания и сооружения', 'зимнее удорожание', 'лимитированные затраты', 'прочие работы и затраты'],
    ];

    public function __construct(
        private ?EstimateParsingSettings $settings,
        private ?ParsingDictionaryRepository $dictionaries,
    ) {}

    /** @return VerifierConfig */
    public function resolveConfig(VerificationContext $ctx): array
    {
        $rawSettings = $this->readSettingsSnapshot();

        $lineTolRub = EstimateBcMath::parse($ctx->overrideLineToleranceRub)
            ?? EstimateBcMath::parse($rawSettings['line_rounding_tolerance_rub'])
            ?? '0.02';

        $lineTolPct = $ctx->overrideLineToleranceRub !== null
            ? '0'
            : (EstimateBcMath::fromScalar($rawSettings['line_rounding_tolerance_pct']) ?? '0.001');

        $sectionTolPct = EstimateBcMath::fromScalar($rawSettings['section_tolerance_pct']) ?? '0.0005';

        $nrShare = EstimateBcMath::parse($rawSettings['usn_compensation_nr_share']) ?? '0.1712';
        $spShare = EstimateBcMath::parse($rawSettings['usn_compensation_sp_share']) ?? '0.15';
        $usnInputVat = EstimateBcMath::parse($rawSettings['usn_input_vat_rate']) ?? '0.22';

        return [
            'line_rounding_tolerance_rub' => $lineTolRub,
            'line_rounding_tolerance_pct' => $lineTolPct,
            'section_tolerance_pct' => $sectionTolPct,
            'legacy_whole_ruble_mode' => $rawSettings['legacy_whole_ruble_mode'],
            'nr_sp_rate_rounding_mode' => $rawSettings['nr_sp_rate_rounding_mode'],
            'usn_compensation_nr_share' => $nrShare,
            'usn_compensation_sp_share' => $spShare,
            'usn_input_vat_rate' => $usnInputVat,
            'override_coeff_tol_rub' => EstimateBcMath::parse($ctx->overrideCoefficientToleranceRub),
            'override_section_tol_rub' => EstimateBcMath::parse($ctx->overrideSectionToleranceRub),
        ];
    }

    /**
     * @return array{
     *     line_rounding_tolerance_rub: ?string,
     *     line_rounding_tolerance_pct: ?float,
     *     section_tolerance_pct: ?float,
     *     legacy_whole_ruble_mode: bool,
     *     nr_sp_rate_rounding_mode: string,
     *     usn_compensation_nr_share: ?string,
     *     usn_compensation_sp_share: ?string,
     *     usn_input_vat_rate: ?string,
     * }
     */
    private function readSettingsSnapshot(): array
    {
        $defaults = [
            'line_rounding_tolerance_rub' => null,
            'line_rounding_tolerance_pct' => null,
            'section_tolerance_pct' => null,
            'legacy_whole_ruble_mode' => false,
            'nr_sp_rate_rounding_mode' => 'auto',
            'usn_compensation_nr_share' => null,
            'usn_compensation_sp_share' => null,
            'usn_input_vat_rate' => null,
        ];

        $settings = $this->settings;
        if ($settings === null && function_exists('app')) {
            try {
                $settings = app(EstimateParsingSettings::class);
            } catch (Throwable) {
                return $defaults;
            }
        }

        if ($settings === null) {
            return $defaults;
        }

        try {
            $data = $settings->toArray();

            return [
                'line_rounding_tolerance_rub' => is_string($data['line_rounding_tolerance_rub'] ?? null) ? $data['line_rounding_tolerance_rub'] : null,
                'line_rounding_tolerance_pct' => is_float($data['line_rounding_tolerance_pct'] ?? null) ? $data['line_rounding_tolerance_pct'] : (is_int($data['line_rounding_tolerance_pct'] ?? null) ? (float) $data['line_rounding_tolerance_pct'] : null),
                'section_tolerance_pct' => is_float($data['section_tolerance_pct'] ?? null) ? $data['section_tolerance_pct'] : (is_int($data['section_tolerance_pct'] ?? null) ? (float) $data['section_tolerance_pct'] : null),
                'legacy_whole_ruble_mode' => (bool) ($data['legacy_whole_ruble_mode'] ?? false),
                'nr_sp_rate_rounding_mode' => is_string($data['nr_sp_rate_rounding_mode'] ?? null) ? $data['nr_sp_rate_rounding_mode'] : 'auto',
                'usn_compensation_nr_share' => is_string($data['usn_compensation_nr_share'] ?? null) ? $data['usn_compensation_nr_share'] : null,
                'usn_compensation_sp_share' => is_string($data['usn_compensation_sp_share'] ?? null) ? $data['usn_compensation_sp_share'] : null,
                'usn_input_vat_rate' => is_string($data['usn_input_vat_rate'] ?? null) ? $data['usn_input_vat_rate'] : null,
            ];
        } catch (Throwable) {
            return $defaults;
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public function resolveTotalLabelAliases(): array
    {
        $repo = $this->dictionaries;
        if ($repo === null && function_exists('app')) {
            try {
                $repo = app(ParsingDictionaryRepository::class);
            } catch (Throwable) {
                $repo = null;
            }
        }

        if ($repo !== null) {
            try {
                $fromDb = $repo->aliasesMap('estimate_total_labels');
                if ($fromDb !== []) {
                    return array_merge(self::DEFAULT_TOTAL_LABEL_ALIASES, $fromDb);
                }
            } catch (Throwable) {
                // Pure unit-test context without DB/Redis falls back cleanly to canonical defaults.
            }
        }

        return self::DEFAULT_TOTAL_LABEL_ALIASES;
    }
}

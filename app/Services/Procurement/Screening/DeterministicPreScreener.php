<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Enums\Procurement\Ai\AiDocumentType;

/**
 * $0 deterministic pre-screener executed before heavy OCR / LLM screening.
 * Enforces a strict 100% Recall Guardrail: any document containing estimate/VOR/KS/KAC cues
 * or numeric table patterns ALWAYS passes through to LLM screening.
 */
final readonly class DeterministicPreScreener
{
    /** @var list<string> */
    private const array ESTIMATE_GUARDRAIL_MARKERS = [
        'локальный сметный', 'локальная смета', 'лср', 'сводный сметный', 'объектная смета',
        'ведомость объемов', 'ведомость объёмов', 'quantitytakeoff', '421/пр', 'мдс 81-35',
        'гэсн', 'фер', 'тер', 'тсн', 'фгис цс', 'фсбц', 'фссц', 'тц_',
        'кс-2', 'кс-3', 'окуд 0322005', 'окуд 0322001', 'конъюнктурный анализ',
        'гранд-смета', 'smeta.ru', 'сметная стоимость', 'накладные расходы', 'сметная прибыль',
        'дефектная ведомость', 'коммерческая смета', 'расчет стоимости', 'расчёт стоимости',
    ];

    /** @var array<string, list<string>> */
    private const array NON_ESTIMATE_RULES = [
        'protocol' => [
            'протокол подведения итогов',
            'протокол рассмотрения заявок',
            'протокол разногласий',
            'протокол оценки и сопоставления',
        ],
        'contract_draft' => [
            'проект государственного контракта',
            'проект муниципального контракта',
            'проект договора подряда',
            'государственный контракт №',
            'муниципальный контракт №',
        ],
        'unknown' => [
            'акт освидетельствования скрытых работ',
            'аоср',
            'информационная карта аукциона',
            'извещение о проведении электронного аукциона',
            'требования к содержанию и составу заявки',
        ],
    ];

    /**
     * Evaluates filename + extracted head text (e.g. first page / manifest) at $0 cost.
     *
     * @return array{skip_llm: bool, document_type: ?AiDocumentType, reason: string, matched_guardrail: ?string}
     */
    public function evaluate(
        string $filename,
        string $sampleText,
        bool $isLikelyScan = false,
        bool $hasNumericTable = false,
    ): array {
        // Scans without reliable text layer MUST NOT be rejected deterministically.
        if ($isLikelyScan) {
            return [
                'skip_llm' => false,
                'document_type' => null,
                'reason' => 'scan_requires_vision_or_ocr',
                'matched_guardrail' => null,
            ];
        }

        $corpus = mb_strtolower($filename."\n".$sampleText, 'UTF-8');

        // 100% Recall Guardrail: any estimate/VOR/KS/KAC marker unconditionally forwards to LLM/native track.
        foreach (self::ESTIMATE_GUARDRAIL_MARKERS as $marker) {
            if (str_contains($corpus, $marker)) {
                return [
                    'skip_llm' => false,
                    'document_type' => null,
                    'reason' => 'estimate_guardrail_hit',
                    'matched_guardrail' => $marker,
                ];
            }
        }

        // Numeric table structure without clear non-estimate header also passes through safely.
        if ($hasNumericTable) {
            return [
                'skip_llm' => false,
                'document_type' => null,
                'reason' => 'numeric_table_guardrail',
                'matched_guardrail' => 'numeric_table',
            ];
        }

        foreach (self::NON_ESTIMATE_RULES as $typeKey => $patterns) {
            foreach ($patterns as $pattern) {
                if (str_contains($corpus, $pattern)) {
                    $type = AiDocumentType::from($typeKey);

                    return [
                        'skip_llm' => true,
                        'document_type' => $type,
                        'reason' => 'deterministic_non_estimate:'.$pattern,
                        'matched_guardrail' => null,
                    ];
                }
            }
        }

        return [
            'skip_llm' => false,
            'document_type' => null,
            'reason' => 'ambiguous_requires_llm_screening',
            'matched_guardrail' => null,
        ];
    }
}

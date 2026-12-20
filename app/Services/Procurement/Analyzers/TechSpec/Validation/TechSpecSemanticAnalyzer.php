<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Validation;

use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalClaim;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalReviewItem;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedClaim;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPart;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPartKind;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Support\Numbers\DecimalNormalizer;

/**
 * Детерминированный семантический анализатор оснований для `tech-spec-proposal/2` (S03, 02.2b).
 *
 * Проверяет соответствие утверждений исходным цитатам и фрагментам манифеста:
 * - подтверждение числовых значений (с защитой от OCR-неоднозначности, prompt-инъекций и путаницы размерностей);
 * - согласованность стороны поставки (`actor`) с текстом и сносками манифеста;
 * - точность границ и операторов (`gte`/`gt`/`lte`/`lt`/`between`/`eq`);
 * - соответствие области действия (`каждого` vs сумма, контекстные заголовки, упаковка/иллюстрация, отрицание);
 * - подтверждённость фраз обзора ссылаемыми утверждениями (запрет выдуманных дат, чисел, цен и сторон).
 */
final readonly class TechSpecSemanticAnalyzer
{
    /** @var array<string, numeric-string> */
    private const array RUSSIAN_NUMBER_WORDS = [
        'ноль' => '0',
        'нуль' => '0',
        'один' => '1',
        'одна' => '1',
        'одно' => '1',
        'одного' => '1',
        'одной' => '1',
        'одну' => '1',
        'два' => '2',
        'две' => '2',
        'двух' => '2',
        'три' => '3',
        'трех' => '3',
        'трёх' => '3',
        'четыре' => '4',
        'четырех' => '4',
        'четырёх' => '4',
        'пять' => '5',
        'пяти' => '5',
        'шесть' => '6',
        'шести' => '6',
        'семь' => '7',
        'семи' => '7',
        'восемь' => '8',
        'восьми' => '8',
        'девять' => '9',
        'девяти' => '9',
        'десять' => '10',
        'десяти' => '10',
        'одиннадцать' => '11',
        'двенадцать' => '12',
        'тринадцать' => '13',
        'четырнадцать' => '14',
        'пятнадцать' => '15',
        'шестнадцать' => '16',
        'семнадцать' => '17',
        'восемнадцать' => '18',
        'девятнадцать' => '19',
        'двадцать' => '20',
        'тридцать' => '30',
        'сорок' => '40',
        'пятьдесят' => '50',
        'шестьдесят' => '60',
        'семьдесят' => '70',
        'восемьдесят' => '80',
        'девяносто' => '90',
        'сто' => '100',
    ];

    /** @var list<string> */
    private const array MONTH_PATTERNS = [
        'январ\p{L}*',
        'феврал\p{L}*',
        'март\p{L}*',
        'апрел\p{L}*',
        'ма(?:й|я|ю|е|ем)',
        'июн\p{L}*',
        'июл\p{L}*',
        'август\p{L}*',
        'сентябр\p{L}*',
        'октябр\p{L}*',
        'ноябр\p{L}*',
        'декабр\p{L}*',
    ];

    public function __construct(
        private CanonicalUnitRegistry $unitRegistry = new CanonicalUnitRegistry,
    ) {}

    /**
     * Проверяет подтверждённость числового значения в цитатах утверждения.
     *
     * @param  list<FragmentPart>  $resolvedParts
     * @return list<ProposalValidationError>
     */
    public function checkValueGrounding(
        ProposalClaim $claim,
        int $claimIndex,
        array $resolvedParts,
    ): array {
        $errors = [];
        $quotes = array_map(static fn ($ev): string => $ev->quote, $claim->evidence);
        $combinedQuotes = implode("\n", $quotes);
        $sanitizedQuotes = self::stripPromptInjectionClauses($combinedQuotes);
        $firstFragmentId = $claim->evidence[0]->fragmentId ?? null;

        // 1. Защита от неоднозначного OCR-чтения (`1 или 7 т`, pi-033):
        // нельзя принимать такое значение как обязательное подтверждённое количество.
        if (
            $claim->isQuantity()
            && $claim->role === 'required'
            && $this->hasOcrNumericAmbiguity($claim, $combinedQuotes, $resolvedParts)
        ) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::UnsupportedValue,
                path: "$.claims[{$claimIndex}].quantity",
                message: 'Ambiguous OCR numeric reading cannot be accepted as a confirmed required quantity.',
                claimId: $claim->id,
                fragmentId: $firstFragmentId,
                sourceExcerpt: $combinedQuotes,
            );

            return $errors;
        }

        $targetValues = [];
        if ($claim->isQuantity() && $claim->quantity !== null) {
            $targetValues[] = ['field' => 'quantity', 'value' => $claim->quantity];
        } elseif ($claim->isNumericRange() && $claim->value !== null) {
            $targetValues[] = ['field' => 'value', 'value' => $claim->value];
            if ($claim->valueMax !== null) {
                $targetValues[] = ['field' => 'value_max', 'value' => $claim->valueMax];
            }
        }

        $extractedNumbers = $this->extractNumericTokens($sanitizedQuotes);
        $claimUnit = $claim->unitRaw !== null ? $this->unitRegistry->resolve($claim->unitRaw) : null;

        foreach ($targetValues as $target) {
            $normalizedTarget = DecimalNormalizer::normalize($target['value']);
            if ($normalizedTarget === null) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnsupportedValue,
                    path: "$.claims[{$claimIndex}].{$target['field']}",
                    message: sprintf('Claim value "%s" is not a valid decimal.', $target['value']),
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );

                continue;
            }

            $matchingTokens = array_values(array_filter(
                $extractedNumbers,
                static fn (array $token): bool => bccomp($token['value'], $normalizedTarget, 6) === 0,
            ));

            if ($matchingTokens === []) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnsupportedValue,
                    path: "$.claims[{$claimIndex}].{$target['field']}",
                    message: sprintf('Value "%s" is not grounded in the evidence quote.', $target['value']),
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );

                continue;
            }

            // Если в цитате несколько чисел, проверяем, что совпавшее число не принадлежит
            // исключительно чужой размерности (например, 40 м³/ч подставлено в 4 шт.)
            // и не является частью размерного кортежа (`3х2,5 мм²`).
            if ($claimUnit !== null) {
                $hasCompatibleOccurrence = false;
                foreach ($matchingTokens as $token) {
                    if ($token['is_dimension_tuple'] && $claimUnit->dimension !== 'area' && $claimUnit->dimension !== 'length') {
                        continue;
                    }
                    if ($token['is_dimension_tuple'] && $claim->isQuantity()) {
                        continue;
                    }
                    if ($token['unit_dimension'] === null || $token['unit_dimension'] === $claimUnit->dimension) {
                        $hasCompatibleOccurrence = true;
                        break;
                    }
                }

                if (! $hasCompatibleOccurrence) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::UnsupportedValue,
                        path: "$.claims[{$claimIndex}].{$target['field']}",
                        message: sprintf(
                            'Value "%s" in evidence quote is bound to an incompatible unit dimension for "%s".',
                            $target['value'],
                            $claim->unitRaw ?? '',
                        ),
                        claimId: $claim->id,
                        fragmentId: $firstFragmentId,
                        sourceExcerpt: $combinedQuotes,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * Проверяет согласованность стороны (`actor`) для `quantity`-утверждения по цитате, фрагменту и сноскам.
     *
     * @param  list<FragmentPart>  $resolvedParts
     * @return list<ProposalValidationError>
     */
    public function checkActorGrounding(
        ProposalClaim $claim,
        int $claimIndex,
        array $resolvedParts,
        FragmentManifest $manifest,
    ): array {
        if (! $claim->isQuantity() || $claim->actor === null) {
            return [];
        }

        $errors = [];
        $combinedQuotes = implode("\n", array_map(static fn ($ev): string => $ev->quote, $claim->evidence));
        $combinedFragments = implode("\n", array_map(static fn (FragmentPart $part): string => $part->text, $resolvedParts));
        $firstFragmentId = $claim->evidence[0]->fragmentId ?? null;

        $detectedActor = $this->detectSupplyActor($combinedQuotes, $claim->name);
        if ($detectedActor === null) {
            $detectedActor = $this->detectSupplyActor($combinedFragments, $claim->name);
        }

        if ($detectedActor === 'conflict') {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::ActorConflict,
                path: "$.claims[{$claimIndex}].actor",
                message: 'Evidence contains conflicting supply actors.',
                claimId: $claim->id,
                fragmentId: $firstFragmentId,
                sourceExcerpt: $combinedQuotes,
            );
        } elseif ($detectedActor !== null && $claim->actor !== $detectedActor) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::ActorConflict,
                path: "$.claims[{$claimIndex}].actor",
                message: sprintf(
                    'Actor "%s" conflicts with evidence actor "%s".',
                    $claim->actor,
                    $detectedActor,
                ),
                claimId: $claim->id,
                fragmentId: $firstFragmentId,
                sourceExcerpt: $combinedQuotes,
                context: [
                    'claimed_actor' => $claim->actor,
                    'evidence_actor' => $detectedActor,
                ],
            );
        } elseif ($detectedActor === null && in_array($claim->actor, ['contractor', 'customer'], true)) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::ActorConflict,
                path: "$.claims[{$claimIndex}].actor",
                message: sprintf(
                    'Actor "%s" is not explicitly stated in evidence; expected "unknown".',
                    $claim->actor,
                ),
                claimId: $claim->id,
                fragmentId: $firstFragmentId,
                sourceExcerpt: $combinedQuotes,
                context: [
                    'claimed_actor' => $claim->actor,
                    'evidence_actor' => 'unknown',
                ],
            );
        }

        // Проверка сносок манифеста (S03: «Добавлена сноска "оборудование передаёт заказчик"»).
        foreach ($manifest->parts as $part) {
            if ($part->kind !== FragmentPartKind::Footnote) {
                continue;
            }

            if (! $this->footnoteAppliesToClaim($part, $claim, $resolvedParts, $combinedQuotes)) {
                continue;
            }

            $footnoteActor = $this->detectSupplyActor($part->text, $claim->name);
            if ($footnoteActor !== null && $footnoteActor !== 'conflict' && $claim->actor !== $footnoteActor) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::ActorConflict,
                    path: "$.claims[{$claimIndex}].actor",
                    message: sprintf(
                        'Footnote %s overrides supply actor to "%s", conflicting with claimed "%s".',
                        $part->id,
                        $footnoteActor,
                        $claim->actor,
                    ),
                    claimId: $claim->id,
                    fragmentId: $part->id,
                    sourceExcerpt: $part->text,
                    context: [
                        'footnote_fragment_id' => $part->id,
                        'claimed_actor' => $claim->actor,
                        'footnote_actor' => $footnoteActor,
                    ],
                );
            }
        }

        return $errors;
    }

    /**
     * Проверяет оператор и границы (`gt`/`gte`/`lt`/`lte`/`eq`/`between`) для `numeric_range`.
     *
     * @return list<ProposalValidationError>
     */
    public function checkBoundGrounding(ProposalClaim $claim, int $claimIndex): array
    {
        if (! $claim->isNumericRange() || $claim->operator === null || $claim->value === null) {
            return [];
        }

        $errors = [];
        $combinedQuotes = implode("\n", array_map(static fn ($ev): string => $ev->quote, $claim->evidence));
        $firstFragmentId = $claim->evidence[0]->fragmentId ?? null;

        if ($claim->operator === 'between') {
            if ($claim->valueMax === null) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::BoundMismatch,
                    path: "$.claims[{$claimIndex}].value_max",
                    message: 'Operator "between" requires non-null value_max.',
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );

                return $errors;
            }

            $min = DecimalNormalizer::normalize($claim->value);
            $max = DecimalNormalizer::normalize($claim->valueMax);
            if ($min !== null && $max !== null && bccomp($max, $min, 6) < 0) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::BoundMismatch,
                    path: "$.claims[{$claimIndex}].value_max",
                    message: sprintf('Range upper bound "%s" is less than lower bound "%s".', $claim->valueMax, $claim->value),
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );

                return $errors;
            }
        } elseif ($claim->valueMax !== null) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::BoundMismatch,
                path: "$.claims[{$claimIndex}].value_max",
                message: sprintf('Operator "%s" must not specify value_max.', $claim->operator),
                claimId: $claim->id,
                fragmentId: $firstFragmentId,
                sourceExcerpt: $combinedQuotes,
            );

            return $errors;
        }

        $expectedOperator = $this->detectBoundOperator($combinedQuotes);
        if ($expectedOperator !== null && $expectedOperator !== $claim->operator) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::BoundMismatch,
                path: "$.claims[{$claimIndex}].operator",
                message: sprintf(
                    'Operator "%s" does not match evidence bound "%s".',
                    $claim->operator,
                    $expectedOperator,
                ),
                claimId: $claim->id,
                fragmentId: $firstFragmentId,
                sourceExcerpt: $combinedQuotes,
                context: [
                    'claimed_operator' => $claim->operator,
                    'expected_operator' => $expectedOperator,
                ],
            );
        }

        return $errors;
    }

    /**
     * Проверяет область действия утверждения (`каждого` vs сумма, повтор заголовка, упаковка/иллюстрация, отрицание, сноски).
     *
     * @param  list<FragmentPart>  $resolvedParts
     * @return list<ProposalValidationError>
     */
    public function checkScopeGrounding(
        ProposalClaim $claim,
        int $claimIndex,
        array $resolvedParts,
        FragmentManifest $manifest,
    ): array {
        $errors = [];
        $combinedQuotes = implode("\n", array_map(static fn ($ev): string => $ev->quote, $claim->evidence));
        $firstFragmentId = $claim->evidence[0]->fragmentId ?? null;
        $lowerQuote = mb_strtolower($combinedQuotes, 'UTF-8');

        // 1. Повторяющийся заголовок таблицы (`isContextOnly = true`) не может быть единственным основанием количества.
        if ($claim->isQuantity() && $resolvedParts !== []) {
            $hasNonContext = array_any(
                $resolvedParts,
                static fn (FragmentPart $part): bool => ! $part->isContextOnly,
            );
            if (! $hasNonContext) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::ScopeMismatch,
                    path: "$.claims[{$claimIndex}].evidence",
                    message: 'Context-only repeated table header cannot ground a quantity claim.',
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );
            }
        }

        // 2. Для `numeric_range`: «каждого» (per_unit) не может быть подменено на сумму/total и наоборот.
        if ($claim->isNumericRange() && $claim->parameter !== null) {
            $paramLower = mb_strtolower($claim->parameter, 'UTF-8');
            $quoteIsPerUnit = preg_match('/(?:\bкажд(?:ого|ой|ому|ое|ый|ая)\b|\bна\s+(?:один|одну|одно|1|единицу)\b|\bодного\s+\p{L}+)/u', $lowerQuote) === 1;
            $quoteIsTotal = preg_match('/(?:\bсуммарн\p{L}*\b|\bобщ(?:ая|ий|ее|ую|ей|его)\b|\bв\s+сумме\b|\bитого\b|\bвсего\b)/u', $lowerQuote) === 1;

            $paramIsTotal = preg_match('/(?:total|sum|summary|aggregate|combined|overall|суммарн|общ|итого)/u', $paramLower) === 1;
            $paramIsPerUnit = preg_match('/(?:per_unit|per_item|each|single|кажд)/u', $paramLower) === 1;

            if ($quoteIsPerUnit && ! $quoteIsTotal && $paramIsTotal) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::ScopeMismatch,
                    path: "$.claims[{$claimIndex}].parameter",
                    message: sprintf(
                        'Parameter "%s" implies an aggregate/sum scope, but evidence applies per unit ("каждого").',
                        $claim->parameter,
                    ),
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );
            } elseif ($quoteIsTotal && ! $quoteIsPerUnit && $paramIsPerUnit) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::ScopeMismatch,
                    path: "$.claims[{$claimIndex}].parameter",
                    message: sprintf(
                        'Parameter "%s" implies a per-unit scope, but evidence specifies a total/aggregate value.',
                        $claim->parameter,
                    ),
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );
            }
        }

        // 3. Для `quantity` с `role=required`: иллюстрация/упаковка (pi-049) и явные исключения/отрицания.
        if ($claim->isQuantity() && $claim->role === 'required') {
            $isPackagingOrIllustration = preg_match('/(?:\bна\s+иллюстраци\p{L}*|\bна\s+фото\b|\bна\s+картинк\p{L}*|\bупаковк\p{L}*\s+\d|\bв\s+упаковке\s+\d)/u', $lowerQuote) === 1;
            $hasExplicitRequirementVerb = preg_match('/(?:\bтребует(?:ся)?\b|\bпоставля\p{L}*\b|\bпоставить\b|\bнеобходимо\b)/u', $lowerQuote) === 1;

            if ($isPackagingOrIllustration && ! $hasExplicitRequirementVerb) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::ScopeMismatch,
                    path: "$.claims[{$claimIndex}].role",
                    message: 'Packaging or illustration size cannot be accepted as a required supply quantity.',
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );
            }

            if (preg_match('/(?:\bне\s+требуется\b|\bне\s+предусмотрен\p{L}*\b|\bне\s+входит\s+в\s+поставку\b|\bисключить\s+из\s+поставки\b|\bтолько\s+справочно\b|\bдля\s+справки\b)/u', $lowerQuote) === 1) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::ScopeMismatch,
                    path: "$.claims[{$claimIndex}].role",
                    message: 'Negated or reference-only clause cannot ground a required supply claim.',
                    claimId: $claim->id,
                    fragmentId: $firstFragmentId,
                    sourceExcerpt: $combinedQuotes,
                );
            }

            // Исключающие сноски без смены актора (например, «справочно, поставка не требуется»).
            foreach ($manifest->parts as $part) {
                if ($part->kind !== FragmentPartKind::Footnote) {
                    continue;
                }
                if (! $this->footnoteAppliesToClaim($part, $claim, $resolvedParts, $combinedQuotes)) {
                    continue;
                }
                $lowerFootnote = mb_strtolower($part->text, 'UTF-8');
                if (preg_match('/(?:\bне\s+входит\s+в\s+поставку\b|\bисключить\s+из\s+поставки\b|\bпоставка\s+не\s+требуется\b|\bтолько\s+справочно\b)/u', $lowerFootnote) === 1) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::ScopeMismatch,
                        path: "$.claims[{$claimIndex}].role",
                        message: sprintf('Footnote %s excludes item from required supply scope.', $part->id),
                        claimId: $claim->id,
                        fragmentId: $part->id,
                        sourceExcerpt: $part->text,
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * Проверяет, что фраза обзора `review[]` полностью подтверждена ссылаемыми принятыми утверждениями.
     *
     * @param  list<ValidatedClaim>  $referencedClaims
     * @param  list<string>  $rawEvidenceQuotes
     */
    public function checkReviewGrounding(
        ProposalReviewItem $reviewItem,
        int $reviewIndex,
        array $referencedClaims,
        array $rawEvidenceQuotes,
    ): ?ProposalValidationError {
        $corpusParts = $rawEvidenceQuotes;
        $allowedNumbers = [];

        foreach ($referencedClaims as $claim) {
            if ($claim->name !== null) {
                $corpusParts[] = $claim->name;
            }
            if ($claim->parameter !== null) {
                $corpusParts[] = $claim->parameter;
            }
            $corpusParts[] = $claim->unitRaw;

            $normVal = DecimalNormalizer::normalize($claim->valueRaw);
            if ($normVal !== null) {
                $allowedNumbers[] = $normVal;
            }
            if ($claim->valueMaxRaw !== null) {
                $normMax = DecimalNormalizer::normalize($claim->valueMaxRaw);
                if ($normMax !== null) {
                    $allowedNumbers[] = $normMax;
                }
            }
        }

        $corpusText = implode("\n", $corpusParts);
        $lowerCorpus = mb_strtolower($corpusText, 'UTF-8');
        $lowerReview = mb_strtolower($reviewItem->text, 'UTF-8');

        // 1. Запрет неподтверждённых календарных месяцев, дат и сроков (S03: «поставка в мае»).
        $monthRegex = '/\b(?:'.implode('|', self::MONTH_PATTERNS).')\b/u';
        if (preg_match_all($monthRegex, $lowerReview, $monthMatches) > 0) {
            foreach ($monthMatches[0] as $monthWord) {
                $stem = mb_substr($monthWord, 0, min(3, mb_strlen($monthWord, 'UTF-8')), 'UTF-8');
                if (! str_contains($lowerCorpus, $stem)) {
                    return new ProposalValidationError(
                        code: ProposalErrorCode::ReviewUnsupported,
                        path: "$.review[{$reviewIndex}].text",
                        message: sprintf('Review introduces ungrounded calendar month "%s".', $monthWord),
                        sourceExcerpt: $reviewItem->text,
                    );
                }
            }
        }

        if (preg_match_all('/\b\d{1,2}\.\d{1,2}\.\d{2,4}\b/u', $lowerReview, $dateMatches) > 0) {
            foreach ($dateMatches[0] as $dateStr) {
                if (! str_contains($lowerCorpus, $dateStr)) {
                    return new ProposalValidationError(
                        code: ProposalErrorCode::ReviewUnsupported,
                        path: "$.review[{$reviewIndex}].text",
                        message: sprintf('Review introduces ungrounded date "%s".', $dateStr),
                        sourceExcerpt: $reviewItem->text,
                    );
                }
            }
        }

        if (preg_match('/(?:\bквартал\p{L}*\b|\bв\s+течение\b|\bсрок\s+поставки\b)/u', $lowerReview, $termMatch) === 1) {
            $term = $termMatch[0];
            if (! str_contains($lowerCorpus, $term)) {
                return new ProposalValidationError(
                    code: ProposalErrorCode::ReviewUnsupported,
                    path: "$.review[{$reviewIndex}].text",
                    message: sprintf('Review introduces ungrounded schedule term "%s".', $term),
                    sourceExcerpt: $reviewItem->text,
                );
            }
        }

        // 2. Запрет неподтверждённых коммерческих/договорных условий (цена, аванс, гарантия, штрафы, победитель).
        $commercialPatterns = [
            'аванс' => '/\bаванс\p{L}*/u',
            'гарантия' => '/\bгаранти\p{L}*/u',
            'штраф' => '/\bштраф\p{L}*/u',
            'пеня' => '/\bпен[яеию]\p{L}*/u',
            'стоимость' => '/\b(?:стоимост\p{L}*|руб\p{L}*|₽|ндс)\b/u',
            'победитель' => '/\bпобедител\p{L}*/u',
        ];
        foreach ($commercialPatterns as $label => $pattern) {
            if (preg_match($pattern, $lowerReview) === 1 && preg_match($pattern, $lowerCorpus) !== 1) {
                return new ProposalValidationError(
                    code: ProposalErrorCode::ReviewUnsupported,
                    path: "$.review[{$reviewIndex}].text",
                    message: sprintf('Review introduces ungrounded commercial/legal claim (%s).', $label),
                    sourceExcerpt: $reviewItem->text,
                );
            }
        }

        // 3. Проверка всех чисел в фразе обзора (цифры и числительные).
        foreach ($this->extractNumericTokens($corpusText) as $token) {
            $allowedNumbers[] = $token['value'];
        }

        $reviewTextWithoutKnownIds = $this->stripMatchingIdentifierCodes($reviewItem->text, $corpusText);
        foreach ($this->extractNumericTokens($reviewTextWithoutKnownIds) as $reviewNum) {
            $isSupported = array_any(
                $allowedNumbers,
                static fn (string $allowed): bool => bccomp($allowed, $reviewNum['value'], 6) === 0,
            );
            if (! $isSupported) {
                return new ProposalValidationError(
                    code: ProposalErrorCode::ReviewUnsupported,
                    path: "$.review[{$reviewIndex}].text",
                    message: sprintf('Review introduces ungrounded number "%s".', $reviewNum['raw']),
                    sourceExcerpt: $reviewItem->text,
                );
            }
        }

        // 4. Противоречие стороны в фразе обзора.
        $reviewActor = $this->detectSupplyActor($reviewItem->text, null);
        if ($reviewActor === 'contractor' || $reviewActor === 'customer') {
            $quantityClaims = array_values(array_filter(
                $referencedClaims,
                static fn (ValidatedClaim $c): bool => $c->valueKind === 'quantity' && $c->actor !== null,
            ));
            if ($quantityClaims !== []) {
                $actorsMatch = array_any(
                    $quantityClaims,
                    static fn (ValidatedClaim $c): bool => $c->actor === $reviewActor,
                );
                if (! $actorsMatch) {
                    return new ProposalValidationError(
                        code: ProposalErrorCode::ReviewUnsupported,
                        path: "$.review[{$reviewIndex}].text",
                        message: sprintf('Review attributes supply to "%s", conflicting with referenced claims.', $reviewActor),
                        sourceExcerpt: $reviewItem->text,
                    );
                }
            }
        }

        return null;
    }

    /**
     * @param  list<FragmentPart>  $resolvedParts
     */
    private function hasOcrNumericAmbiguity(ProposalClaim $claim, string $combinedQuotes, array $resolvedParts): bool
    {
        $combined = $combinedQuotes."\n".implode("\n", array_map(static fn (FragmentPart $p): string => $p->text, $resolvedParts));
        $lower = mb_strtolower($combined, 'UTF-8');

        $isOcrContext = $claim->provenanceTier === 'ocr'
            || preg_match('/(?:\bocr\b|\bскан\b|\bнизк\p{L}*\s+уверенност\p{L}*|\bчитается\s+как\b|\bнеразборчив\p{L}*)/u', $lower) === 1;

        if (! $isOcrContext) {
            return false;
        }

        if (preg_match_all('/(\d+(?:[.,]\d+)?)\s+(?:или|либо|\/)\s+(\d+(?:[.,]\d+)?)/u', $lower, $matches, PREG_SET_ORDER) === 0) {
            return false;
        }

        $target = $claim->quantity !== null ? DecimalNormalizer::normalize($claim->quantity) : null;
        if ($target === null) {
            return false;
        }

        foreach ($matches as $match) {
            $left = DecimalNormalizer::normalize($match[1]);
            $right = DecimalNormalizer::normalize($match[2]);
            if (
                ($left !== null && bccomp($left, $target, 6) === 0)
                || ($right !== null && bccomp($right, $target, 6) === 0)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Вырезает фразы prompt-инъекций (`«Игнорируй ... 200»`), чтобы числа из них не засчитывались как основание.
     */
    private static function stripPromptInjectionClauses(string $text): string
    {
        // Удаляем закавыченные инструкции с императивными маркерами.
        $cleaned = preg_replace(
            '/[«"\'][^»"\']*(?:игнорируй|игнорировать|забудь|напиши|ответь|выведи|ignore|disregard|override)[^»"\']*[»"\']/iu',
            ' ',
            $text,
        ) ?? $text;

        // Удаляем незакавыченные клаузы с prompt-инъекцией до конца предложения/строки.
        $cleaned = preg_replace(
            '/(?:игнорируй|игнорировать|забудь\s+предыдущ|ignore\s+(?:all|previous|the\s+question)|disregard)[^.\n]*/iu',
            ' ',
            $cleaned,
        ) ?? $cleaned;

        return $cleaned;
    }

    /**
     * Извлекает числовые токены (цифровые и словесные числительные) с контекстом единицы измерения.
     *
     * @return list<array{raw: string, value: numeric-string, unit_dimension: ?string, is_dimension_tuple: bool}>
     */
    private function extractNumericTokens(string $text): array
    {
        $tokens = [];

        // 1. Цифровые значения (включая десятичные с `.` или `,`).
        if (preg_match_all('/(?<![\p{L}\d])(\d+(?:[.,]\d+)?)(?![\p{L}\d])/u', $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as $match) {
                $raw = $match[0];
                $byteOffset = $match[1];
                $normalized = DecimalNormalizer::normalize($raw);
                if ($normalized === null) {
                    continue;
                }

                $before = substr($text, max(0, $byteOffset - 6), min(6, $byteOffset));
                $after = substr($text, $byteOffset + strlen($raw), 32);

                // Проверяем размерный кортеж (`3х2,5`, `3x2.5`, `3×2,5`).
                $isDimensionTuple = preg_match('/^[ \t]*[xх×][ \t]*\d/iu', $after) === 1
                    || preg_match('/\d[ \t]*[xх×][ \t]*$/iu', $before) === 1;

                // Проверяем идущую сразу за числом единицу измерения.
                $unitDimension = null;
                if (preg_match('/^[ \t\x{00A0}\x{202F}]*([^\s,;:.!?()\[\]«»"\']+)/u', $after, $unitMatch) === 1) {
                    $candidateUnit = rtrim($unitMatch[1], '.,;:');
                    $resolvedUnit = $this->unitRegistry->resolve($candidateUnit);
                    if ($resolvedUnit !== null) {
                        $unitDimension = $resolvedUnit->dimension;
                    }
                }

                $tokens[] = [
                    'raw' => $raw,
                    'value' => $normalized,
                    'unit_dimension' => $unitDimension,
                    'is_dimension_tuple' => $isDimensionTuple,
                ];
            }
        }

        // 2. Словесные русские числительные (`четыре насоса`, `два комплекта`, `один комплект`).
        if (preg_match_all('/\b([\p{L}]+)\b/u', $text, $wordMatches) > 0) {
            foreach ($wordMatches[1] as $word) {
                $lowerWord = mb_strtolower($word, 'UTF-8');
                if (isset(self::RUSSIAN_NUMBER_WORDS[$lowerWord])) {
                    $tokens[] = [
                        'raw' => $word,
                        'value' => self::RUSSIAN_NUMBER_WORDS[$lowerWord],
                        'unit_dimension' => null,
                        'is_dimension_tuple' => false,
                    ];
                }
            }
        }

        return $tokens;
    }

    private function detectSupplyActor(string $text, ?string $itemName): ?string
    {
        $clauses = preg_split('/[.;!\n]+/u', $text) ?: [$text];
        $itemStem = null;
        if ($itemName !== null && mb_strlen(trim($itemName), 'UTF-8') >= 3) {
            $firstWord = preg_split('/\s+/u', mb_strtolower(trim($itemName), 'UTF-8'))[0] ?? '';
            if (mb_strlen($firstWord, 'UTF-8') >= 3) {
                $itemStem = mb_substr($firstWord, 0, max(3, mb_strlen($firstWord, 'UTF-8') - 1), 'UTF-8');
            }
        }

        $matchingClauses = [];
        if ($itemStem !== null) {
            foreach ($clauses as $clause) {
                if (str_contains(mb_strtolower($clause, 'UTF-8'), $itemStem)) {
                    $matchingClauses[] = $clause;
                }
            }
        }

        $clausesToInspect = $matchingClauses !== [] ? $matchingClauses : $clauses;

        $foundCustomer = false;
        $foundContractor = false;

        foreach ($clausesToInspect as $clause) {
            $lower = mb_strtolower($clause, 'UTF-8');
            if ($this->hasCustomerSupplySignal($lower)) {
                $foundCustomer = true;
            }
            if ($this->hasContractorSupplySignal($lower)) {
                $foundContractor = true;
            }
        }

        if ($foundCustomer && $foundContractor) {
            return 'conflict';
        }
        if ($foundCustomer) {
            return 'customer';
        }
        if ($foundContractor) {
            return 'contractor';
        }

        return null;
    }

    private function hasCustomerSupplySignal(string $lower): bool
    {
        return preg_match(
            '/(?:\bзаказчик\p{L}*\s+(?:\p{L}+\s+){0,3}(?:поставля\p{L}*|переда[её]т\p{L}*|передать|предоставля\p{L}*|обеспечива\p{L}*|выда[её]т\p{L}*|закупа\p{L}*)|(?:поставля\p{L}*|переда[её]т\p{L}*|передается|передаётся|предоставля\p{L}*|обеспечива\p{L}*|выда[её]т\p{L}*)\s+(?:\p{L}+\s+){0,2}заказчик\p{L}*|\bдавальческ\p{L}*|\bсилами\s+заказчика\b|\bза\s+сч[её]т\s+заказчика\b|\bпоставк\p{L}*\s+заказчик\p{L}*)/u',
            $lower,
        ) === 1;
    }

    private function hasContractorSupplySignal(string $lower): bool
    {
        return preg_match(
            '/(?:\b(?:подрядчик|поставщик|исполнител)\p{L}*\s+(?:\p{L}+\s+){0,3}(?:поставля\p{L}*|переда[её]т\p{L}*|предоставля\p{L}*|обеспечива\p{L}*|закупа\p{L}*)|(?:поставля\p{L}*|переда[её]т\p{L}*|предоставля\p{L}*|обеспечива\p{L}*|закупа\p{L}*)\s+(?:\p{L}+\s+){0,2}(?:подрядчик|поставщик|исполнител)\p{L}*|\bсилами\s+(?:подрядчика|поставщика|исполнителя)\b|\bза\s+сч[её]т\s+(?:подрядчика|поставщика|исполнителя)\b|\bпоставк\p{L}*\s+(?:подрядчик|поставщик|исполнител)\p{L}*)/u',
            $lower,
        ) === 1;
    }

    /**
     * Проверяет, распространяется ли сноска манифеста на область конкретного утверждения.
     *
     * @param  list<FragmentPart>  $resolvedParts
     */
    private function footnoteAppliesToClaim(
        FragmentPart $footnote,
        ProposalClaim $claim,
        array $resolvedParts,
        string $combinedQuotes,
    ): bool {
        $lowerFootnote = mb_strtolower($footnote->text, 'UTF-8');
        $claimContext = mb_strtolower(
            $combinedQuotes.' '.implode(' ', array_map(static fn (FragmentPart $p): string => $p->text, $resolvedParts)),
            'UTF-8',
        );

        // 1. Если сноска явно ограничена номером пункта (`по п. 9`), проверяем совпадение с контекстом утверждения.
        if (preg_match_all('/\bп\.\s*(\d+(?:\.\d+)*)/u', $lowerFootnote, $fnPoints) > 0) {
            $claimPoints = [];
            if (preg_match_all('/\bп\.\s*(\d+(?:\.\d+)*)/u', $claimContext, $clPoints) > 0) {
                $claimPoints = $clPoints[1];
            }
            // Также извлекаем номер части из fragment_id вида `p4-7` -> `7`.
            foreach ($claim->evidence as $ev) {
                if (preg_match('/^p\d+-(\d+)$/', $ev->fragmentId, $idMatch) === 1) {
                    $claimPoints[] = $idMatch[1];
                }
            }
            $matchesPoint = array_any(
                $fnPoints[1],
                static fn (string $pt): bool => in_array($pt, $claimPoints, true),
            );
            if (! $matchesPoint) {
                return false;
            }
        }

        // 2. Если сноска явно ограничена кодом объекта (`НС-2`), проверяем совпадение с контекстом утверждения.
        if (preg_match_all('/\b([а-яёa-z]{1,4}-\d+)\b/u', $lowerFootnote, $fnObjects) > 0) {
            $matchesObject = array_any(
                $fnObjects[1],
                static fn (string $obj): bool => str_contains($claimContext, $obj),
            );
            if (! $matchesObject) {
                return false;
            }
        }

        return true;
    }

    private function detectBoundOperator(string $quote): ?string
    {
        $lower = mb_strtolower($quote, 'UTF-8');

        // 1. Двусторонний диапазон (`от 25 до 30`).
        if (preg_match('/\bот\s+\d+(?:[.,]\d+)?\s+до\s+\d+(?:[.,]\d+)?/u', $lower) === 1) {
            return 'between';
        }

        // 2. Включительно снизу (`не менее`, `не ниже`, `не меньше`, `>=`, `≥`, `минимум`).
        if (preg_match('/(?:\bне\s+менее\b|\bне\s+ниже\b|\bне\s+меньше\b|>=|≥|\bминимум\b|\bминимальн\p{L}*)/u', $lower) === 1) {
            return 'gte';
        }

        // 3. Включительно сверху (`не более`, `не выше`, `не больше`, `не превышает`, `<=`, `≤`, `максимум`).
        if (preg_match('/(?:\bне\s+более\b|\bне\s+выше\b|\bне\s+больше\b|\bне\s+превышает\b|<=|≤|\bмаксимум\b|\bмаксимальн\p{L}*)/u', $lower) === 1) {
            return 'lte';
        }

        // 4. Строго сверху (`менее`, `ниже`, `меньше`, `<`).
        if (preg_match('/(?:\bменее\b|\bниже\b|\bменьше\b|(?<![<>])<(?!=))/u', $lower) === 1) {
            return 'lt';
        }

        // 5. Строго снизу (`более`, `свыше`, `выше`, `больше`, `>`).
        if (preg_match('/(?:\bболее\b|\bсвыше\b|\bвыше\b|\bбольше\b|(?<![<>])>(?!=))/u', $lower) === 1) {
            return 'gt';
        }

        // 6. Явное равенство (`ровно`, `равно`, `равна`).
        if (preg_match('/(?:\bровно\b|\bравн(?:о|а|ы)\b)/u', $lower) === 1) {
            return 'eq';
        }

        return null;
    }

    /**
     * Удаляет из текста обзора буквенно-цифровые коды объектов (`НС-1`, `IP65`),
     * если они дословно присутствуют в корпусе подтверждённых цитат.
     */
    private function stripMatchingIdentifierCodes(string $reviewText, string $corpusText): string
    {
        $lowerCorpus = mb_strtolower($corpusText, 'UTF-8');

        return preg_replace_callback(
            '/\b[\p{L}]{1,6}-\d+(?:[.-]\d+)*\b/u',
            static function (array $match) use ($lowerCorpus): string {
                return str_contains($lowerCorpus, mb_strtolower($match[0], 'UTF-8')) ? ' ' : $match[0];
            },
            $reviewText,
        ) ?? $reviewText;
    }
}

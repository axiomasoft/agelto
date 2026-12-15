<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\QuantityFormulaResult;
use App\Support\Numbers\DecimalNormalizer;
use App\Support\Numbers\EstimateBcMath;
use InvalidArgumentException;

/**
 * Безопасный рекурсивный парсер и вычислитель формул расчёта объёмов ВОР (`QuantityFormula`, П11.1 / 04 §5.4).
 *
 * - Выполняет вычисления строго в PHP 8.6 BCMath (промежуточный `scale = 16`, финальное
 *   округление до 7 знаков по Методике № 421/пр с `RoundingMode::HalfAwayFromZero`).
 * - Поддерживает `+`, `-`, `*`, `/`, скобки `(...)`, унарный минус/плюс и русские десятичные запятые.
 * - Ограничивает длину выражения, число токенов и глубину вложенности, защищает от деления на ноль
 *   и полностью исключает динамическое выполнение кода.
 */
final readonly class QuantityFormulaEvaluator
{
    public const int MAX_EXPRESSION_LENGTH = 512;

    public const int MAX_NESTING_DEPTH = 32;

    public const int MAX_TOKENS = 256;

    private const string TYPE_NUMBER = 'number';

    private const string TYPE_OPERATOR = 'op';

    private const string TYPE_LPAREN = 'lparen';

    private const string TYPE_RPAREN = 'rparen';

    public function evaluate(string $formula): QuantityFormulaResult
    {
        if (strlen($formula) > self::MAX_EXPRESSION_LENGTH) {
            return QuantityFormulaResult::error(
                'expression_too_long',
                sprintf('Длина формулы превышает лимит %d байт.', self::MAX_EXPRESSION_LENGTH),
            );
        }

        // Trim only permitted ASCII whitespace; NUL (\0) and vertical tabs must reach allowlist validation.
        $trimmed = trim($formula, " \t\r\n");
        if ($trimmed === '') {
            return QuantityFormulaResult::error('empty_formula', 'Формула объёмов пуста.');
        }

        // Normalize NBSP / narrow NBSP to plain ASCII space before strict ASCII allowlist validation.
        $asciiNormalized = str_replace(["\u{00A0}", "\u{202F}"], ' ', $trimmed);
        if (preg_match('/^[0-9.,+\-*\/() \t\r\n]+$/D', $asciiNormalized) !== 1) {
            return QuantityFormulaResult::error(
                'invalid_character',
                'Формула содержит недопустимые символы (разрешены только числа, запятая/точка, скобки и +-*/).',
            );
        }

        $tokens = $this->tokenize($asciiNormalized);
        if ($tokens instanceof QuantityFormulaResult) {
            return $tokens;
        }

        if ($tokens === []) {
            return QuantityFormulaResult::error('empty_formula', 'Формула не содержит токенов.');
        }

        $cursor = 0;
        $depth = 0;

        try {
            $raw = $this->parseExpression($tokens, $cursor, $depth);

            if (isset($tokens[$cursor])) {
                return QuantityFormulaResult::error(
                    'unexpected_token',
                    sprintf('Лишний токен "%s" в формуле.', $tokens[$cursor]['value']),
                );
            }
            if ($cursor !== count($tokens)) {
                throw new \LogicException('Token cursor out of bounds.');
            }
        } catch (InvalidArgumentException $failure) {
            [$code, $message] = $this->splitError($failure->getMessage());

            return QuantityFormulaResult::error($code, $message);
        }

        $rounded = EstimateBcMath::roundQuantity($raw);

        return QuantityFormulaResult::ok($rounded, $raw);
    }

    /**
     * @return numeric-string
     */
    public function evaluateOrThrow(string $formula): string
    {
        $result = $this->evaluate($formula);

        if (! $result->valid || $result->value === null) {
            throw new InvalidArgumentException($result->errorMessage ?? 'Invalid quantity formula.');
        }

        return $result->value;
    }

    /**
     * @return list<array{type: string, value: string}>|QuantityFormulaResult
     */
    private function tokenize(string $input): array|QuantityFormulaResult
    {
        $tokens = [];
        $length = strlen($input);
        $i = 0;

        while ($i < $length) {
            $ch = $input[$i];

            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                $i++;

                continue;
            }

            if ($ch === '(') {
                $tokens[] = ['type' => self::TYPE_LPAREN, 'value' => '('];
                $i++;
            } elseif ($ch === ')') {
                $tokens[] = ['type' => self::TYPE_RPAREN, 'value' => ')'];
                $i++;
            } elseif ($ch === '+' || $ch === '-' || $ch === '*' || $ch === '/') {
                $tokens[] = ['type' => self::TYPE_OPERATOR, 'value' => $ch];
                $i++;
            } elseif ($ch >= '0' && $ch <= '9') {
                $numStart = $i;
                $digits = '';
                while ($i < $length && $input[$i] >= '0' && $input[$i] <= '9') {
                    $digits .= $input[$i];
                    $i++;
                }

                // Allow Russian thousands space grouping strictly in 1..3 + (space + 3 digits)+ pattern (e.g., "1 000,5").
                if (strlen($digits) <= 3) {
                    while (
                        $i + 3 < $length
                        && $input[$i] === ' '
                        && $input[$i + 1] >= '0' && $input[$i + 1] <= '9'
                        && $input[$i + 2] >= '0' && $input[$i + 2] <= '9'
                        && $input[$i + 3] >= '0' && $input[$i + 3] <= '9'
                        && ($i + 4 >= $length || $input[$i + 4] < '0' || $input[$i + 4] > '9')
                    ) {
                        $digits .= substr($input, $i + 1, 3);
                        $i += 4;
                    }
                }

                if ($i < $length && ($input[$i] === '.' || $input[$i] === ',')) {
                    $digits .= '.';
                    $i++;
                    $fracStart = $i;
                    while ($i < $length && $input[$i] >= '0' && $input[$i] <= '9') {
                        $digits .= $input[$i];
                        $i++;
                    }
                    if ($i === $fracStart) {
                        return QuantityFormulaResult::error(
                            'invalid_number',
                            sprintf('Некорректное десятичное число в позиции %d.', $numStart),
                        );
                    }
                    if ($i < $length && ($input[$i] === '.' || $input[$i] === ',')) {
                        return QuantityFormulaResult::error(
                            'invalid_number',
                            sprintf('Лишний десятичный разделитель в позиции %d.', $i),
                        );
                    }
                }

                if (! DecimalNormalizer::isWellFormedBcmath($digits)) {
                    return QuantityFormulaResult::error('invalid_number', "Некорректное число: {$digits}");
                }

                $tokens[] = ['type' => self::TYPE_NUMBER, 'value' => $digits];
            } else {
                return QuantityFormulaResult::error(
                    'invalid_number',
                    sprintf('Неожиданный символ "%s" в позиции %d.', $ch, $i),
                );
            }

            if (count($tokens) > self::MAX_TOKENS) {
                return QuantityFormulaResult::error(
                    'too_many_tokens',
                    sprintf('Количество токенов формулы превышает лимит %d.', self::MAX_TOKENS),
                );
            }
        }

        return $tokens;
    }

    /**
     * expr := term (('+' | '-') term)*
     *
     * @param  list<array{type: string, value: string}>  $tokens
     * @return numeric-string
     */
    private function parseExpression(array $tokens, int &$cursor, int &$depth): string
    {
        $left = $this->parseTerm($tokens, $cursor, $depth);

        while (isset($tokens[$cursor])
            && $tokens[$cursor]['type'] === self::TYPE_OPERATOR
            && ($tokens[$cursor]['value'] === '+' || $tokens[$cursor]['value'] === '-')
        ) {
            $op = $tokens[$cursor]['value'];
            $cursor++;
            $right = $this->parseTerm($tokens, $cursor, $depth);

            $left = $op === '+'
                ? EstimateBcMath::add($left, $right, EstimateBcMath::INTERMEDIATE_SCALE)
                : EstimateBcMath::sub($left, $right, EstimateBcMath::INTERMEDIATE_SCALE);
        }

        return $left;
    }

    /**
     * term := unary (('*' | '/') unary)*
     *
     * @param  list<array{type: string, value: string}>  $tokens
     * @return numeric-string
     */
    private function parseTerm(array $tokens, int &$cursor, int &$depth): string
    {
        $left = $this->parseUnary($tokens, $cursor, $depth);

        while (isset($tokens[$cursor])
            && $tokens[$cursor]['type'] === self::TYPE_OPERATOR
            && ($tokens[$cursor]['value'] === '*' || $tokens[$cursor]['value'] === '/')
        ) {
            $op = $tokens[$cursor]['value'];
            $cursor++;
            $right = $this->parseUnary($tokens, $cursor, $depth);

            if ($op === '*') {
                $left = EstimateBcMath::mul($left, $right, EstimateBcMath::INTERMEDIATE_SCALE);
            } else {
                $dotPos = strpos($right, '.');
                $rightScale = $dotPos === false ? 0 : strlen($right) - $dotPos - 1;
                if (bccomp($right, '0', max(EstimateBcMath::INTERMEDIATE_SCALE, $rightScale)) === 0) {
                    throw new InvalidArgumentException('division_by_zero:Деление на ноль в формуле объёмов.');
                }
                $left = EstimateBcMath::div($left, $right, EstimateBcMath::INTERMEDIATE_SCALE);
            }
        }

        return $left;
    }

    /**
     * unary := ('+' | '-') unary | primary
     *
     * @param  list<array{type: string, value: string}>  $tokens
     * @return numeric-string
     */
    private function parseUnary(array $tokens, int &$cursor, int &$depth): string
    {
        if (isset($tokens[$cursor])
            && $tokens[$cursor]['type'] === self::TYPE_OPERATOR
            && ($tokens[$cursor]['value'] === '+' || $tokens[$cursor]['value'] === '-')
        ) {
            $op = $tokens[$cursor]['value'];
            $cursor++;
            $depth++;
            if ($depth > self::MAX_NESTING_DEPTH) {
                throw new InvalidArgumentException(sprintf('max_depth_exceeded:Превышена максимальная глубина вложенности (%d).', self::MAX_NESTING_DEPTH));
            }

            try {
                $operand = $this->parseUnary($tokens, $cursor, $depth);
            } finally {
                $depth--;
            }

            return $op === '-'
                ? EstimateBcMath::mul($operand, '-1', EstimateBcMath::INTERMEDIATE_SCALE)
                : $operand;
        }

        return $this->parsePrimary($tokens, $cursor, $depth);
    }

    /**
     * primary := NUMBER | '(' expr ')'
     *
     * @param  list<array{type: string, value: string}>  $tokens
     * @return numeric-string
     */
    private function parsePrimary(array $tokens, int &$cursor, int &$depth): string
    {
        if (! isset($tokens[$cursor])) {
            throw new InvalidArgumentException('unexpected_token:Неожиданный конец формулы.');
        }

        $token = $tokens[$cursor];

        if ($token['type'] === self::TYPE_NUMBER) {
            $cursor++;

            return EstimateBcMath::requireNumeric($token['value']);
        }

        if ($token['type'] === self::TYPE_LPAREN) {
            $cursor++;
            $depth++;
            if ($depth > self::MAX_NESTING_DEPTH) {
                throw new InvalidArgumentException(sprintf('max_depth_exceeded:Превышена максимальная глубина скобок (%d).', self::MAX_NESTING_DEPTH));
            }

            try {
                $value = $this->parseExpression($tokens, $cursor, $depth);
            } finally {
                $depth--;
            }

            if (! isset($tokens[$cursor]) || $tokens[$cursor]['type'] !== self::TYPE_RPAREN) {
                throw new InvalidArgumentException('unmatched_parenthesis:Незакрытая скобка в формуле.');
            }

            $cursor++;

            return $value;
        }

        throw new InvalidArgumentException(sprintf('unexpected_token:Неожиданный токен "%s".', $token['value']));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitError(string $encoded): array
    {
        $pos = strpos($encoded, ':');
        if ($pos === false) {
            return ['unexpected_token', $encoded];
        }

        return [substr($encoded, 0, $pos), substr($encoded, $pos + 1)];
    }
}

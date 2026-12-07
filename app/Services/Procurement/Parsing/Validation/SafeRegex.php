<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Validation;

use App\Dto\Procurement\Parsing\Primitives\RegexPattern;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Parsing\RegexExecutionFailed;
use InvalidArgumentException;

/**
 * Валидатор и безопасный исполнитель регулярных выражений с защитой от ReDoS.
 */
final class SafeRegex
{
    private const int MAX_PATTERN_LENGTH = 512;

    private const int MAX_SUBJECT_BYTES = 65536;

    private const string ALLOWED_FLAGS = 'uismD';

    private const string PCRE_INLINE_LIMITS = '(*LIMIT_MATCH=50000)(*LIMIT_DEPTH=256)';

    public static function assertSafe(string $pattern, ?int $minCaptureGroups = null): void
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_PATTERN_LENGTH) {
            throw new InvalidArgumentException('Regex pattern must be non-empty and at most 512 bytes.');
        }

        $delimiter = $pattern[0];
        if ($delimiter !== '/' && $delimiter !== '~') {
            throw new InvalidArgumentException('Regex pattern must use / or ~ delimiter.');
        }

        $lastDelimiterPos = strrpos($pattern, $delimiter);
        if ($lastDelimiterPos === false || $lastDelimiterPos === 0) {
            throw new InvalidArgumentException('Regex pattern must have a closing delimiter.');
        }

        $body = substr($pattern, 1, $lastDelimiterPos - 1);
        $flags = substr($pattern, $lastDelimiterPos + 1);

        if ($body === '') {
            throw new InvalidArgumentException('Regex pattern body must not be empty.');
        }

        if ($flags !== '' && preg_match('/^['.self::ALLOWED_FLAGS.']+$/', $flags) !== 1) {
            throw new InvalidArgumentException('Regex pattern contains disallowed flags (allowed: u, i, s, m, D).');
        }

        $captureGroups = self::scanPatternBody($body, $delimiter);

        if ($minCaptureGroups !== null && $captureGroups < $minCaptureGroups) {
            throw new InvalidArgumentException(sprintf(
                'Regex pattern must contain at least %d capture group(s), %d found.',
                $minCaptureGroups,
                $captureGroups,
            ));
        }

        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException('Regex pattern failed PCRE compilation.');
        }
    }

    /**
     * @param  array<int|string, mixed>  $matches
     *
     * @param-out array<int|string, mixed> $matches
     */
    public static function match(RegexPattern $pattern, string $subject, array &$matches = [], int $flags = 0): bool
    {
        if (strlen($subject) > self::MAX_SUBJECT_BYTES) {
            throw new RegexExecutionFailed('Regex subject exceeds maximum allowed length of 65536 bytes.');
        }

        /** @var int-mask<0, 256, 512> $pcreFlags */
        $pcreFlags = $flags;
        $result = @preg_match(self::withInlineLimits($pattern->pattern), $subject, $matches, $pcreFlags);
        $lastError = preg_last_error();

        if ($result === false || $lastError !== PREG_NO_ERROR) {
            throw new RegexExecutionFailed(sprintf(
                'Regex match failed with PCRE error code %d.',
                $lastError,
            ));
        }

        return $result === 1;
    }

    /**
     * Same as match(), but a value the pattern cannot be evaluated on (oversized subject,
     * PCRE backtrack/recursion limit) counts as "no match". Parsers call this per cell or
     * per journal line, so one pathological value skips that value instead of failing the
     * whole page; the skip is logged so a rule that keeps hitting the limit is visible.
     *
     * @param  array<int|string, mixed>  $matches
     *
     * @param-out array<int|string, mixed> $matches
     */
    public static function matchOrMiss(RegexPattern $pattern, string $subject, array &$matches = []): bool
    {
        try {
            return self::match($pattern, $subject, $matches);
        } catch (RegexExecutionFailed $failure) {
            $matches = [];
            LogChannel::Platforms->warning('parsing.regex_skipped', [
                'pattern_sha256' => hash('sha256', $pattern->pattern),
                'subject_bytes' => strlen($subject),
                'reason' => $failure->getMessage(),
            ]);

            return false;
        }
    }

    public static function replace(RegexPattern $pattern, string $replacement, string $subject): string
    {
        if (strlen($subject) > self::MAX_SUBJECT_BYTES) {
            throw new RegexExecutionFailed('Regex subject exceeds maximum allowed length of 65536 bytes.');
        }

        $result = @preg_replace(self::withInlineLimits($pattern->pattern), $replacement, $subject);
        $lastError = preg_last_error();

        if ($result === null || $lastError !== PREG_NO_ERROR) {
            throw new RegexExecutionFailed(sprintf(
                'Regex replace failed with PCRE error code %d.',
                $lastError,
            ));
        }

        return $result;
    }

    /**
     * Проверяет «голое» тело регулярного выражения (без разделителей, напр. из БД-словарей)
     * и возвращает безопасный PCRE-паттерн с разделителями.
     */
    public static function wrapBarePattern(string $body, string $flags = 'ui'): string
    {
        if ($body === '') {
            throw new InvalidArgumentException('Regex pattern must be non-empty and at most 512 bytes.');
        }

        $pattern = '~'.self::escapeDelimiter($body, '~').'~'.$flags;
        self::assertSafe($pattern);

        return $pattern;
    }

    public static function assertSafeBody(string $body, string $flags = 'ui'): void
    {
        self::wrapBarePattern($body, $flags);
    }

    private static function escapeDelimiter(string $body, string $delimiter): string
    {
        $escaped = '';
        $length = strlen($body);

        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];

            if ($char === '\\') {
                $escaped .= $char;
                if ($i + 1 < $length) {
                    $escaped .= $body[$i + 1];
                    $i++;
                }

                continue;
            }

            if ($char === $delimiter) {
                $escaped .= '\\'.$delimiter;

                continue;
            }

            $escaped .= $char;
        }

        return $escaped;
    }

    private static function withInlineLimits(string $pattern): string
    {
        if ($pattern === '') {
            return $pattern;
        }

        return $pattern[0].self::PCRE_INLINE_LIMITS.substr($pattern, 1);
    }

    private static function scanPatternBody(string $body, string $delimiter): int
    {
        if (preg_match('/(?:^|[^\\\\])(?:\\\\\\\\)*\(\*/', $body) === 1) {
            throw new InvalidArgumentException('Regex pattern must not contain PCRE control verbs (*...).');
        }

        if (preg_match('/(?:^|[^\\\\])(?:\\\\\\\\)*\\\\(?:[1-9]|k[<{\']|g[<{0-9-])/', $body) === 1) {
            throw new InvalidArgumentException('Regex pattern must not contain backreferences.');
        }

        if (preg_match('/(?:^|[^\\\\])(?:\\\\\\\\)*\(\?(?:R|0|[+-]?\d+|&|P>)/', $body) === 1) {
            throw new InvalidArgumentException('Regex pattern must not contain recursive subpattern calls.');
        }

        if (preg_match('/\.\*.*\.\*|\.\+.*\.\+/', $body) === 1) {
            throw new InvalidArgumentException('Regex pattern contains consecutive unbounded wildcards.');
        }

        if (preg_match('/\([^()]*\|[^()]*\)[+*{]/', $body) === 1) {
            throw new InvalidArgumentException('Regex pattern contains quantified alternation group.');
        }

        $length = strlen($body);
        $inClass = false;
        $classStart = false;
        $captureGroups = 0;
        /** @var list<array{hasQuantifier: bool, hasAlternation: bool, isCapturing: bool}> $groupStack */
        $groupStack = [];

        for ($i = 0; $i < $length; $i++) {
            $char = $body[$i];

            if ($char === '\\') {
                $i++;
                $classStart = false;

                continue;
            }

            if ($inClass) {
                if ($classStart && $char === '^') {
                    continue;
                }
                if ($classStart && $char === ']') {
                    $classStart = false;

                    continue;
                }
                $classStart = false;
                if ($char === ']') {
                    $inClass = false;
                }

                continue;
            }

            if ($char === $delimiter) {
                throw new InvalidArgumentException('Regex pattern contains an unescaped delimiter.');
            }

            if ($char === '[') {
                $inClass = true;
                $classStart = true;

                continue;
            }

            if ($char === '(') {
                $isCapturing = true;
                if ($i + 1 < $length && $body[$i + 1] === '?') {
                    $isCapturing = $i + 2 < $length && $body[$i + 2] === '<'
                        && ($i + 3 >= $length || ($body[$i + 3] !== '=' && $body[$i + 3] !== '!'));
                }
                if ($isCapturing) {
                    $captureGroups++;
                }
                $groupStack[] = ['hasQuantifier' => false, 'hasAlternation' => false, 'isCapturing' => $isCapturing];

                continue;
            }

            if ($char === '|') {
                if ($groupStack !== []) {
                    $topIndex = count($groupStack) - 1;
                    $groupStack[$topIndex]['hasAlternation'] = true;
                }

                continue;
            }

            if ($char === ')') {
                if ($groupStack === []) {
                    throw new InvalidArgumentException('Regex pattern has unbalanced closing parenthesis.');
                }
                $closed = array_pop($groupStack);
                $next = $i + 1 < $length ? $body[$i + 1] : '';
                $groupRepeated = $next === '+' || $next === '*' || $next === '{';

                if ($groupRepeated && $closed['hasQuantifier']) {
                    throw new InvalidArgumentException('Regex pattern must not contain nested quantifiers.');
                }

                if ($groupRepeated && $closed['hasAlternation']) {
                    throw new InvalidArgumentException('Regex pattern contains quantified alternation group.');
                }

                if ($groupStack !== []) {
                    $topIndex = count($groupStack) - 1;
                    if ($groupRepeated || $closed['hasQuantifier']) {
                        $groupStack[$topIndex]['hasQuantifier'] = true;
                    }
                    if ($closed['hasAlternation']) {
                        $groupStack[$topIndex]['hasAlternation'] = true;
                    }
                }

                continue;
            }

            if ($char === '+' || $char === '*' || $char === '{') {
                if ($groupStack !== []) {
                    $topIndex = count($groupStack) - 1;
                    $groupStack[$topIndex]['hasQuantifier'] = true;
                }
            }
        }

        return $captureGroups;
    }
}

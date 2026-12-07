<?php

declare(strict_types=1);

use App\Dto\Procurement\Parsing\Primitives\RegexPattern;
use App\Exceptions\Procurement\Parsing\RegexExecutionFailed;
use App\Services\Procurement\Parsing\Validation\SafeRegex;

test('валидатор отвергает некорректные и небезопасные выражения до исполнения', function (string $pattern, string $reason): void {
    expect(fn () => SafeRegex::assertSafe($pattern))->toThrow(InvalidArgumentException::class, $reason);
})->with([
    ['', 'non-empty'],
    [str_repeat('a', 513), 'at most 512'],
    ['#abc#', 'delimiter'],
    ['/abc', 'closing delimiter'],
    ['//', 'body must not be empty'],
    ['/abc/x', 'disallowed flags'],
    ['/(abc/', 'PCRE compilation'],
    ['/abc)/', 'unbalanced closing'],
    ['/a/b/', 'unescaped delimiter'],
    ['/(a+)+/', 'nested quantifiers'],
    ['/((a+))+/', 'nested quantifiers'],
    ['/(?:a|b)+/', 'quantified alternation'],
    ['/((?:a|aa))+/', 'quantified alternation'],
    ['/a.*b.*/', 'unbounded wildcards'],
    ['/(*ACCEPT)/', 'control verbs'],
    ['/(a)\\1/', 'backreferences'],
    ['/(?R)/', 'recursive subpattern'],
    ['/(a(?1)?)/', 'recursive subpattern'],
]);

test('подсчёт захватывающих групп различает именованные группы и проверки вперёд', function (): void {
    $pattern = RegexPattern::fromString('/(?<name>[a-z]+)(?:-)(?=\d)(\d+)/', 2);
    $matches = [];
    expect(SafeRegex::match($pattern, 'part-12', $matches))->toBeTrue()
        ->and($matches['name'])->toBe('part')
        ->and($matches[2])->toBe('12')
        ->and(SafeRegex::replace($pattern, '$1', 'part-12'))->toBe('part')
        ->and(fn () => SafeRegex::assertSafe('/(?:a)(b)/', 2))->toThrow(InvalidArgumentException::class, 'at least 2');
});

test('ошибка выполнения не меняет лимиты PCRE вызывающего процесса', function (): void {
    $backtrack = ini_get('pcre.backtrack_limit');
    $recursion = ini_get('pcre.recursion_limit');
    $pattern = new RegexPattern('/./u');
    expect(fn () => SafeRegex::match($pattern, "\xff"))->toThrow(RegexExecutionFailed::class, 'PCRE error')
        ->and(fn () => SafeRegex::replace($pattern, '', "\xff"))->toThrow(RegexExecutionFailed::class, 'PCRE error')
        ->and(ini_get('pcre.backtrack_limit'))->toBe($backtrack)
        ->and(ini_get('pcre.recursion_limit'))->toBe($recursion);
});

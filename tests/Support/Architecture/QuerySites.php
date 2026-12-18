<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use PhpToken;

/** Syntactic call sites only. An expression may contain several sites, e.g. table + whereRaw. */
final class QuerySites
{
    /** @return list<array{line: int, category: string, method: string, index: int}> */
    public static function in(string $php): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($php), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $dbAliases = ['DB' => true];
        foreach (self::imports($tokens) as $import) {
            if ($import['fqn'] === 'Illuminate\\Support\\Facades\\DB') {
                $dbAliases[$import['alias']] = true;
            }
        }
        $sites = [];

        foreach ($tokens as $i => $token) {
            if ($token->id !== T_STRING || ($tokens[$i + 1]->text ?? '') !== '(' || $i < 2) {
                continue;
            }

            $operator = $tokens[$i - 1]->id;
            $name = $token->text;
            $rawClass = ltrim($tokens[$i - 2]->text, '\\');
            $class = basename(str_replace('\\', '/', $rawClass));
            $isDbFacade = $rawClass === 'Illuminate\\Support\\Facades\\DB' || isset($dbAliases[$rawClass]) || $class === 'DB';
            $category = match (true) {
                $operator === T_DOUBLE_COLON && $isDbFacade && in_array($name, [
                    'select', 'selectOne', 'scalar', 'insert', 'update', 'delete', 'statement',
                    'affectingStatement', 'unprepared', 'cursor', 'selectFromWriteConnection',
                ], true) => 'sql',
                $operator === T_DOUBLE_COLON && $isDbFacade && in_array($name, ['table', 'query'], true) => 'builder',
                $operator === T_DOUBLE_COLON && $isDbFacade && $name === 'raw' => 'raw',
                $operator === T_DOUBLE_COLON && in_array($class, ['LedgerRow', 'SqlRow', 'ProviderRow'], true)
                    && in_array($name, ['all', 'one'], true) => 'rows',
                in_array($operator, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
                    && in_array($name, [
                        'whereRaw', 'selectRaw', 'orWhereRaw', 'orderByRaw', 'groupByRaw',
                        'havingRaw', 'orHavingRaw', 'fromRaw',
                    ], true) => 'raw',
                default => null,
            };

            if ($category !== null) {
                $sites[] = ['line' => $token->line, 'category' => $category, 'method' => $name, 'index' => $i];
            }
        }

        return $sites;
    }

    /**
     * @param  list<PhpToken>  $tokens
     * @return list<array{fqn: string, alias: string}>
     */
    public static function imports(array $tokens): array
    {
        $imports = [];
        $braceDepth = 0;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '{') {
                $braceDepth++;

                continue;
            }
            if ($text === '}') {
                $braceDepth = max(0, $braceDepth - 1);

                continue;
            }
            if ($braceDepth > 0 || $tokens[$i]->id !== T_USE) {
                continue;
            }
            if (($tokens[$i + 1]->text ?? '') === '(' || in_array($tokens[$i + 1]->id ?? null, [T_FUNCTION, T_CONST], true)) {
                continue;
            }

            $end = $i + 1;
            while ($end < $count && $tokens[$end]->text !== ';') {
                $end++;
            }
            $clause = array_slice($tokens, $i + 1, $end - $i - 1);
            $imports = [...$imports, ...self::parseUseClause($clause)];
            $i = $end;
        }

        return $imports;
    }

    /**
     * @param  list<PhpToken>  $clause
     * @return list<array{fqn: string, alias: string}>
     */
    private static function parseUseClause(array $clause): array
    {
        $prefix = '';
        $body = $clause;
        $openBrace = null;
        foreach ($clause as $idx => $token) {
            if ($token->text === '{') {
                $openBrace = $idx;
                break;
            }
        }

        if ($openBrace !== null) {
            $prefix = implode('', array_map(static fn (PhpToken $t): string => $t->text, array_slice($clause, 0, $openBrace)));
            $closeBrace = count($clause) - 1;
            while ($closeBrace > $openBrace && $clause[$closeBrace]->text !== '}') {
                $closeBrace--;
            }
            $body = array_slice($clause, $openBrace + 1, max(0, $closeBrace - $openBrace - 1));
        }

        $entries = [];
        $current = [];
        foreach ($body as $token) {
            if ($token->text === ',') {
                $entries[] = $current;
                $current = [];
            } else {
                $current[] = $token;
            }
        }
        if ($current !== []) {
            $entries[] = $current;
        }

        $parsed = [];
        foreach ($entries as $entry) {
            $nameParts = [];
            $alias = null;
            $sawAs = false;
            foreach ($entry as $token) {
                if ($token->id === T_AS) {
                    $sawAs = true;

                    continue;
                }
                if ($sawAs) {
                    $alias = $token->text;
                } elseif (! in_array($token->id, [T_FUNCTION, T_CONST], true)) {
                    $nameParts[] = $token->text;
                }
            }
            $name = implode('', $nameParts);
            if ($name === '') {
                continue;
            }
            $fqn = ltrim($prefix.$name, '\\');
            $parsed[] = [
                'fqn' => $fqn,
                'alias' => $alias ?? basename(str_replace('\\', '/', $fqn)),
            ];
        }

        return $parsed;
    }
}

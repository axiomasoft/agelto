<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use PhpToken;

/** Syntactic call sites only. An expression may contain several sites, e.g. table + whereRaw. */
final class QuerySites
{
    /** @return list<array{line: int, category: string, method: string}> */
    public static function in(string $php): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($php), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $sites = [];

        foreach ($tokens as $i => $token) {
            if ($token->id !== T_STRING || ($tokens[$i + 1]->text ?? '') !== '(' || $i < 2) {
                continue;
            }

            $operator = $tokens[$i - 1]->id;
            $name = $token->text;
            $class = basename(str_replace('\\', '/', $tokens[$i - 2]->text));
            $category = match (true) {
                $operator === T_DOUBLE_COLON && $class === 'DB' && in_array($name, [
                    'select', 'selectOne', 'scalar', 'insert', 'update', 'delete', 'statement',
                    'affectingStatement', 'unprepared', 'cursor', 'selectFromWriteConnection',
                ], true) => 'sql',
                $operator === T_DOUBLE_COLON && $class === 'DB' && in_array($name, ['table', 'query'], true) => 'builder',
                $operator === T_DOUBLE_COLON && $class === 'DB' && $name === 'raw' => 'raw',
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
                $sites[] = ['line' => $token->line, 'category' => $category, 'method' => $name];
            }
        }

        return $sites;
    }
}

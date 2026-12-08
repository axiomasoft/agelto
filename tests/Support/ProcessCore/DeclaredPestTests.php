<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use LogicException;

/** Pest test descriptions declared in a test file, read from its tokens without running it. */
final class DeclaredPestTests
{
    /** @var array<string, list<string>> */
    private static array $cache = [];

    /** @return list<string> */
    public static function in(string $path): array
    {
        if (isset(self::$cache[$path])) {
            return self::$cache[$path];
        }
        $source = file_get_contents($path);
        if ($source === false) {
            throw new LogicException("Unreadable test file {$path}.");
        }

        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $names = [];
        foreach ($tokens as $index => $token) {
            $previous = $tokens[$index - 1] ?? null;
            if (! is_array($token) || $token[0] !== T_STRING || ! in_array($token[1], ['test', 'it'], true)
                || (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true))
                || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $literal = $tokens[$index + 2] ?? null;
            if (is_array($literal) && $literal[0] === T_CONSTANT_ENCAPSED_STRING) {
                $names[] = self::decode($literal[1]);
            }
        }

        return self::$cache[$path] = $names;
    }

    private static function decode(string $literal): string
    {
        $body = substr($literal, 1, -1);

        return $literal[0] === "'"
            ? strtr($body, ['\\\\' => '\\', "\\'" => "'"])
            : stripcslashes($body);
    }
}

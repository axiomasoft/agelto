<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Overlay;

use InvalidArgumentException;

/**
 * Layer 2 Curated Overlay engine implementing atomic RFC 6902 JSON Patch (`test`, `replace`, `add`, `remove`)
 * over immutable Layer 1 raw estimate payloads. Never mutates the input array in place.
 */
final readonly class EstimatePatchOverlayService
{
    /**
     * Applies one or more RFC 6902 patch envelopes atomically onto an immutable raw estimate payload.
     *
     * @param  array<string, mixed>  $rawEstimate
     * @param  list<array{op: string, path: string, value?: mixed}>  $ops
     * @return array<array-key, mixed> PHP turns numeric object keys added by a patch into int keys.
     */
    public function apply(array $rawEstimate, array $ops): array
    {
        $working = $rawEstimate;

        foreach ($ops as $idx => $opSpec) {
            $op = strtolower(trim($opSpec['op']));
            if ($op !== 'remove' && ! array_key_exists('value', $opSpec)) {
                throw new InvalidArgumentException('У операции отсутствует value.');
            }
            $path = $opSpec['path'];
            $tokens = $this->parsePointer($path);

            match ($op) {
                'test' => $this->assertEqualAt($working, $tokens, $opSpec['value'] ?? null, $idx),
                'replace' => $this->setAt($working, $tokens, $opSpec['value'] ?? null, mustExist: true),
                'add' => $this->setAt($working, $tokens, $opSpec['value'] ?? null, mustExist: false),
                'remove' => $this->removeAt($working, $tokens),
                default => throw new InvalidArgumentException("Unsupported RFC 6902 op '{$op}' at index {$idx}."),
            };
        }

        return $working;
    }

    /** @return non-empty-list<string> */
    private function parsePointer(string $path): array
    {
        if ($path === '' || $path[0] !== '/' || preg_match('/~(?![01])/', $path)) {
            throw new InvalidArgumentException("RFC 6902 path must start with '/': '{$path}'.");
        }

        $parts = explode('/', substr($path, 1));
        $decoded = [];
        foreach ($parts as $part) {
            $decoded[] = str_replace(['~1', '~0'], ['/', '~'], $part);
        }

        return $decoded;
    }

    /**
     * @param  array<mixed, mixed>  $document
     * @param  non-empty-list<string>  $tokens
     */
    private function assertEqualAt(array $document, array $tokens, mixed $expected, int $opIndex): void
    {
        $cursor = $document;
        foreach ($tokens as $token) {
            $key = $this->resolveKey($cursor, $token);
            if (! is_array($cursor) || ! array_key_exists($key, $cursor)) {
                throw new InvalidArgumentException("RFC 6902 test failed at op #{$opIndex}: path segment '{$token}' missing.");
            }
            $cursor = $cursor[$key];
        }

        if (! $this->equal($cursor, $expected)) {
            throw new InvalidArgumentException("RFC 6902 test failed at op #{$opIndex}: value mismatch.");
        }
    }

    /** PostgreSQL jsonb may reorder object keys, but list order is significant. */
    private function equal(mixed $actual, mixed $expected): bool
    {
        if (! is_array($actual) || ! is_array($expected)) {
            return $actual === $expected || (is_float($actual) && is_int($expected) || is_int($actual) && is_float($expected)) && $actual == $expected;
        }
        if (count($actual) !== count($expected) || array_is_list($actual) !== array_is_list($expected)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $actual) || ! $this->equal($actual[$key], $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<mixed, mixed>  $document
     * @param  non-empty-list<string>  $tokens
     */
    private function setAt(array &$document, array $tokens, mixed $value, bool $mustExist): void
    {
        $lastToken = array_pop($tokens);
        $cursor = &$document;

        foreach ($tokens as $token) {
            $key = $this->resolveKey($cursor, $token);
            if (! array_key_exists($key, $cursor) || ! is_array($cursor[$key])) {
                throw new InvalidArgumentException("RFC 6902 parent path missing segment '{$token}'.");
            }
            $cursor = &$cursor[$key];
        }

        if ($lastToken === '-' && ! $mustExist && array_is_list($cursor)) {
            $cursor[] = $value;

            return;
        }

        $key = $this->resolveKey($cursor, $lastToken);
        if ($mustExist && ! array_key_exists($key, $cursor)) {
            throw new InvalidArgumentException("RFC 6902 replace target missing segment '{$lastToken}'.");
        }
        if (! $mustExist && is_int($key)) {
            if ($key > count($cursor)) {
                throw new InvalidArgumentException('Индекс вставки выходит за границы списка.');
            }
            array_splice($cursor, $key, 0, [$value]);

            return;
        }
        $cursor[$key] = $value;
    }

    /**
     * @param  array<mixed, mixed>  $document
     * @param  non-empty-list<string>  $tokens
     */
    private function removeAt(array &$document, array $tokens): void
    {
        $lastToken = array_pop($tokens);
        $cursor = &$document;

        foreach ($tokens as $token) {
            $key = $this->resolveKey($cursor, $token);
            if (! array_key_exists($key, $cursor) || ! is_array($cursor[$key])) {
                throw new InvalidArgumentException("RFC 6902 remove parent missing segment '{$token}'.");
            }
            $cursor = &$cursor[$key];
        }

        $key = $this->resolveKey($cursor, $lastToken);
        if (! array_key_exists($key, $cursor)) {
            throw new InvalidArgumentException("RFC 6902 remove target missing segment '{$lastToken}'.");
        }
        unset($cursor[$key]);
        if (is_int($key)) {
            $cursor = array_values($cursor);
        }
    }

    private function resolveKey(mixed $container, string $token): int|string
    {
        if (is_array($container) && $container !== [] && array_is_list($container)) {
            if (! preg_match('/^(0|[1-9][0-9]*)$/D', $token)) {
                throw new InvalidArgumentException('Неверный индекс в списке.');
            }

            return (int) $token;
        }

        return $token;
    }
}

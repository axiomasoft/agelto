<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use InvalidArgumentException;
use Normalizer;

/** Shared canonicalization for provider and stored screening evidence. */
final class ScreeningValueNormalizer
{
    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function commonFields(array $data): array
    {
        if (array_key_exists('summary', $data)) {
            $data['summary'] = self::requiredText($data['summary'], maximumLength: 1000, field: 'summary');
        }

        if (array_key_exists('tags', $data)) {
            $data['tags'] = self::tags($data['tags']);
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function classificationNote(array $data): array
    {
        if (array_key_exists('classification_note', $data)) {
            $data['classification_note'] = self::optionalText($data['classification_note'], maximumLength: 500, field: 'classification note');
        }

        return $data;
    }

    public static function requiredText(mixed $value, int $maximumLength, string $field): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException("Screening {$field} must be a string.");
        }

        return self::text($value, maximumLength: $maximumLength, field: $field);
    }

    public static function optionalText(mixed $value, int $maximumLength, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::requiredText($value, maximumLength: $maximumLength, field: $field);
    }

    /**
     * @return list<string>
     */
    public static function tags(mixed $tags): array
    {
        return self::normalizedList($tags, maxItems: 12, maxAggregateLength: 512, itemField: 'tag', listLabel: 'tags');
    }

    /**
     * @return list<string>
     */
    public static function signals(mixed $signals): array
    {
        return self::normalizedList($signals, maxItems: 24, maxAggregateLength: 1024, itemField: 'signal', listLabel: 'detected_signals');
    }

    /**
     * @return list<string>
     */
    private static function normalizedList(mixed $items, int $maxItems, int $maxAggregateLength, string $itemField, string $listLabel): array
    {
        if (! is_array($items) || ! array_is_list($items) || count($items) > $maxItems) {
            throw new InvalidArgumentException("Screening {$listLabel} must be a list with at most {$maxItems} values.");
        }

        $normalized = [];
        $seen = [];

        foreach ($items as $item) {
            $value = self::requiredText($item, maximumLength: 64, field: $itemField);
            $key = mb_strtolower($value);

            if (isset($seen[$key])) {
                throw new InvalidArgumentException("Screening {$listLabel} must be unique after case-folding.");
            }

            $seen[$key] = true;
            $normalized[] = $value;
        }

        if (array_sum(array_map(mb_strlen(...), $normalized)) > $maxAggregateLength) {
            throw new InvalidArgumentException("Screening {$listLabel} exceed the {$maxAggregateLength}-code-point aggregate limit.");
        }

        return $normalized;
    }

    private static function text(string $value, int $maximumLength, string $field): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);

        if (! is_string($normalized)) {
            throw new InvalidArgumentException("Screening {$field} cannot be normalized.");
        }

        $normalized = preg_replace('/\\s+/u', ' ', $normalized);

        if ($normalized === null || preg_match('/\\p{Cc}/u', $normalized) === 1) {
            throw new InvalidArgumentException("Screening {$field} contains invalid control characters.");
        }

        $normalized = trim($normalized);
        $length = mb_strlen($normalized);

        if ($length < 1 || $length > $maximumLength) {
            throw new InvalidArgumentException("Screening {$field} length is outside the allowed range.");
        }

        return $normalized;
    }
}

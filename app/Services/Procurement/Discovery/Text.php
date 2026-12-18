<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery;

use DomainException;
use Normalizer;

final class Text
{
    public static function spaces(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? throw new DomainException('invalid_text'));
    }

    public static function normalize(string $value): string
    {
        $nfkc = Normalizer::normalize($value, Normalizer::FORM_KC);
        if (! is_string($nfkc)) {
            throw new DomainException('invalid_text');
        }

        return self::spaces(mb_strtolower($nfkc));
    }

    public static function words(string $value): string
    {
        return trim(preg_replace('/[^\pL\pN]+/u', ' ', self::normalize($value)) ?? '');
    }

    public static function mask(string $value): string
    {
        return preg_replace([
            '/[\pL\pN._%+-]+@[\pL\pN.-]+\.[\pL]{2,}/u',
            '/(?<!\d)(?:\+?[78][\s().-]*)?(?:\d[\s().-]*){9}\d(?!\d)/u',
            '/\b(?:\d{3}-\d{3}-\d{3}[- ]?\d{2}|\d{2}\s?\d{2}\s?\d{6}|\d{11,19})\b/u',
            '/\b(?:Ф\.?\s?И\.?\s?О\.?|подпись|контактное лицо|телефон|тел\.?)\s*[:=–-]?\s*[^,;\n]+/iu',
            '/\b(?:[а-яё-]{2,}\h+){2}[а-яё-]+(?:ович|евич|овна|евна|ична|оглы|кызы)\b/iu',
            '/\b[а-яё-]{2,}\h+[а-яё-]+(?:ович|евич|овна|евна|ична)\h+[а-яё-]{2,}\b/iu',
            '/\b(?:[А-ЯЁ][а-яё-]+\s+[А-ЯЁ]\.\s?[А-ЯЁ]\.|[А-ЯЁ]\.\s?[А-ЯЁ]\.\s*[А-ЯЁ][а-яё-]+)/u',
        ], '[ПДн]', $value) ?? throw new DomainException('mask_failed');
    }

    /** @param array<string,mixed> $policy */
    public static function payload(string $text, array $policy): string
    {
        array_walk_recursive($policy, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = self::mask($value);
            }
        });

        return self::json(['policy' => $policy, 'fragments' => ['f1' => self::mask($text)]]);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function hash(mixed $value): string
    {
        return hash('sha256', self::json($value));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Storage;

use RuntimeException;

/**
 * Исключение нарушения целостности полезной нагрузки синтеза (подмена байтов, битое сжатие,
 * отсутствие объекта или несовпадение SHA-256).
 */
final class PayloadIntegrityException extends RuntimeException
{
    public static function hashMismatch(string $expected, string $actual, string $context): self
    {
        return new self(
            sprintf(
                'Нарушена целостность payload (%s): ожидался SHA-256 %s, получен %s.',
                $context,
                $expected,
                $actual,
            ),
        );
    }

    public static function lengthMismatch(int $expected, int $actual, string $context): self
    {
        return new self(
            sprintf(
                'Нарушена длина payload (%s): ожидалось %d байт, получено %d байт.',
                $context,
                $expected,
                $actual,
            ),
        );
    }

    public static function missingInlinePayload(): self
    {
        return new self('Нарушена целостность payload: для режима inline отсутствует payload_inline.');
    }

    public static function missingExternalReference(): self
    {
        return new self('Нарушена целостность payload: для режима s3 отсутствуют payload_disk или payload_ref.');
    }

    public static function missingObject(string $disk, string $ref): self
    {
        return new self(
            sprintf('Нарушена целостность payload: объект %s не найден на диске %s.', $ref, $disk),
        );
    }

    public static function corruptedCompressedPayload(string $codec, string $context): self
    {
        return new self(
            sprintf('Нарушена целостность сжатого payload (%s, кодек %s): распаковка завершилась ошибкой.', $context, $codec),
        );
    }

    public static function invalidJson(string $context, string $reason): self
    {
        return new self(
            sprintf('Нарушена целостность payload (%s): некорректный JSON (%s).', $context, $reason),
        );
    }
}

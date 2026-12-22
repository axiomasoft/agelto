<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Vision;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Services\Procurement\Intelligence\Ir\FlowStructure;
use Opis\JsonSchema\CompliantValidator;
use UnexpectedValueException;

final class RegionResponse
{
    /** @return array<string,mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['key', 'cells'],
            'properties' => [
                'key' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
                'cells' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 32, 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['column', 'bbox', 'raw', 'decimal'],
                    'properties' => [
                        'column' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 32],
                        'bbox' => ['type' => 'array', 'minItems' => 4, 'maxItems' => 4, 'items' => ['type' => 'integer', 'minimum' => 0]],
                        'raw' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 256],
                        'decimal' => ['type' => ['string', 'null'], 'maxLength' => 64, 'pattern' => '^[+-]?[0-9]+(?:[.][0-9]+)?$'],
                    ],
                ]],
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function validate(RegionReview $region, string $json): array
    {
        if (strlen($json) > 16384) {
            throw new UnexpectedValueException('Region response exceeds budget.');
        }
        $object = json_decode($json, false, 12, JSON_THROW_ON_ERROR);
        $validator = new CompliantValidator(null, 1, false);
        $schema = json_decode(json_encode(self::schema(), JSON_THROW_ON_ERROR), false, 32, JSON_THROW_ON_ERROR);
        if (! is_object($schema) || ! $validator->validate($object, $schema)->isValid()) {
            throw new UnexpectedValueException('Invalid region response.');
        }
        /** @var array{key:string,cells:list<array{column:int,bbox:array{int|float,int|float,int|float,int|float},raw:?string,decimal:?string}>} $response */
        $response = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        $cells = $response['cells'];
        if (! hash_equals($region->key, $response['key'])
            || (new PiiRedactor)->redactPayload($cells)->piiState !== PiiState::Clean) {
            throw new UnexpectedValueException('Unsafe or unrelated region response.');
        }
        [$previous,$top,$right,$bottom] = $region->bbox;
        foreach ($cells as $index => $cell) {
            [$x,$y,$x2,$y2] = $cell['bbox'];
            $raw = $cell['raw'];
            if ($cell['column'] !== $index + 1 || ! array_all($cell['bbox'], static fn (mixed $n): bool => is_int($n))
                || $x < $previous || $x2 <= $x || $y < $top || $y2 <= $y || $x2 > $right || $y2 > $bottom) {
                throw new UnexpectedValueException('Invalid region coordinates.');
            }
            $previous = $x2;
            if ($raw !== null && (trim($raw) === '' || preg_match('~[\x00-\x1f]|data:|base64|[A-Za-z0-9+/]{64}~iu', $raw))) {
                throw new UnexpectedValueException('Invalid region text.');
            }
            $number = $raw === null ? null : FlowStructure::decimal(trim($raw));
            if ($cell['decimal'] !== $number) {
                throw new UnexpectedValueException('Inconsistent region decimal.');
            }
        }

        return $cells;
    }
}

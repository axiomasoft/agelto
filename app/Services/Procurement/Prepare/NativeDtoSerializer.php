<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use BackedEnum;
use UnitEnum;

final class NativeDtoSerializer
{
    public static function encode(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if (is_object($value)) {
            $result = [];
            foreach (get_object_vars($value) as $key => $prop) {
                $result[$key] = self::encode($prop);
            }

            return $result;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::encode($item);
            }

            return $result;
        }

        return $value;
    }
}

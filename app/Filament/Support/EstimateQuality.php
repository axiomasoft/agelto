<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Models\Procurement\Estimate\Item;

final class EstimateQuality
{
    /**
     * Оператор различает происхождение пометки по подписям «не прочитано моделью»
     * и «нашла проверка сметы».
     *
     * @return list<string>
     */
    public static function lines(Item $record): array
    {
        $quality = $record->quality;

        if ($quality === null) {
            return [];
        }

        $lines = [];

        $model = $quality->get('model');

        if (is_array($model)) {
            $reasonValue = $model['reason'] ?? null;

            if (is_string($reasonValue) && $reasonValue !== '') {
                $reasonLabel = RowQualityReason::tryFrom($reasonValue)?->label() ?? $reasonValue;
                $fields = collect(self::stringList($model['fields'] ?? null))
                    ->map(static fn (string $field): string => EstimateRow::fieldLabel($field))
                    ->implode(', ');

                $lines[] = $fields !== ''
                    ? "Не прочитано моделью: {$reasonLabel} ({$fields})"
                    : "Не прочитано моделью: {$reasonLabel}";
            }
        }

        $validator = $quality->get('validator');

        if (is_array($validator)) {
            $reasons = collect(self::stringList($validator['reasons'] ?? null))
                ->filter(static fn (string $reason): bool => $reason !== '')
                ->map(static fn (string $reason): string => RowQualityReason::tryFrom($reason)?->label() ?? $reason)
                ->implode(', ');

            $notes = array_values(array_filter(
                self::stringList($validator['notes'] ?? null),
                static fn (string $note): bool => trim($note) !== '',
            ));

            if ($reasons !== '' && $notes !== []) {
                $lines[] = "Нашла проверка сметы: {$reasons} — ".implode('; ', $notes);
            } elseif ($reasons !== '') {
                $lines[] = "Нашла проверка сметы: {$reasons}";
            } elseif ($notes !== []) {
                $lines[] = 'Нашла проверка сметы: '.implode('; ', $notes);
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $entry) {
            if (is_string($entry)) {
                $result[] = $entry;
            }
        }

        return $result;
    }
}

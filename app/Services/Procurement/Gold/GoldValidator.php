<?php

declare(strict_types=1);

namespace App\Services\Procurement\Gold;

use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\PassportResponse;
use App\Support\Json\StringKeyMap;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Exceptions\CannotCreateData;

/**
 * Проверка формы gold через PassportResponse::validateAndCreate() для паспорта
 * и EstimateRow::validateAndCreate() для каждой строки. Gold и результат извлечения
 * проходят одну типизированную форму без дополнительного маппера сравнения.
 */
final readonly class GoldValidator
{
    /**
     * @param  array<string, mixed>  $gold
     * @return list<string> Адреса `estimates.<i>.<поле>` / `estimates.<i>.rows.<j>.<поле>`; пустой
     *                      список = валидно.
     */
    public function validate(array $gold): array
    {
        if (! is_array($gold['estimates'] ?? null)) {
            return ['ожидается объект вида {"estimates": [...]} (docs/dev/ai/estimate-extraction.md)'];
        }

        $errors = [];

        foreach (array_values($gold['estimates']) as $index => $estimateJson) {
            if (! is_array($estimateJson)) {
                $errors[] = "estimates.{$index}: ожидается объект";

                continue;
            }

            $rowsJson = $estimateJson['rows'] ?? [];

            try {
                PassportResponse::validateAndCreate(Arr::except(StringKeyMap::from($estimateJson), ['rows']));
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $errors[] = "estimates.{$index}.{$field}: ".$this->joinMessages($messages);
                }
            } catch (CannotCreateData $e) {
                $errors[] = "estimates.{$index}: {$e->getMessage()}";
            }

            $rows = is_array($rowsJson) ? array_values($rowsJson) : [$rowsJson];

            foreach ($rows as $rowIndex => $rowJson) {
                if (! is_array($rowJson)) {
                    $errors[] = "estimates.{$index}.rows.{$rowIndex}: ожидается объект";

                    continue;
                }

                try {
                    EstimateRow::validateAndCreate(StringKeyMap::from($rowJson));
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $field => $messages) {
                        $errors[] = "estimates.{$index}.rows.{$rowIndex}.{$field}: ".$this->joinMessages($messages);
                    }
                } catch (CannotCreateData $e) {
                    $errors[] = "estimates.{$index}.rows.{$rowIndex}: {$e->getMessage()}";
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $gold
     *
     * @throws ValidationException Список ошибок под ключом `gold`.
     */
    public function assertValid(array $gold): void
    {
        $errors = $this->validate($gold);

        if ($errors !== []) {
            throw ValidationException::withMessages(['gold' => $errors]);
        }
    }

    private function joinMessages(mixed $messages): string
    {
        if (! is_array($messages)) {
            return is_scalar($messages) ? (string) $messages : 'неизвестная ошибка валидации';
        }

        return implode('; ', array_filter($messages, is_string(...)));
    }
}

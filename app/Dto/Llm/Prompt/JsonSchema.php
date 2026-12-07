<?php

declare(strict_types=1);

namespace App\Dto\Llm\Prompt;

/**
 * `responseJsonSchema` для structured output — обёртка над массивом от
 * `JsonSchemaGenerator`. Держим доменной DTO, а не сырым `array`/фреймворковым
 * `Illuminate\JsonSchema\JsonSchema` (тот — для миграций/валидации запросов, другая семантика).
 */
final readonly class JsonSchema
{
    /**
     * @param  array<string, mixed>  $schema
     */
    public function __construct(
        public array $schema,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Services\Llm\Schema;

use App\Attributes\Ai\Description;
use ReflectionClass;

/**
 * Ридер атрибута `#[Description]` контракта — узкий, только рефлексия по
 * ≤6 классам на вызов, без кэша. Не знает ни про JSON Schema, ни про промт:
 * решение «эмитить ли `description`» принимает потребитель.
 * Докблоки не парсит — ни как фолбэк, ни временно.
 */
final readonly class ContractAttributeReader
{
    /**
     * @param  class-string  $class
     * @return array<string, string> имя свойства → текст описания; свойство без атрибута — БЕЗ ключа
     */
    public function descriptions(string $class): array
    {
        $descriptions = [];

        foreach ($this->constructorParameters($class) as $parameter) {
            $attributes = $parameter->getAttributes(Description::class);

            if ($attributes === []) {
                continue;
            }

            $descriptions[$parameter->getName()] = $attributes[0]->newInstance()->text;
        }

        return $descriptions;
    }

    /**
     * @param  class-string  $class
     * @return list<\ReflectionParameter>
     */
    private function constructorParameters(string $class): array
    {
        $constructor = new ReflectionClass($class)->getConstructor();

        return $constructor === null ? [] : $constructor->getParameters();
    }
}

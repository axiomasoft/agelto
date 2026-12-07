<?php

declare(strict_types=1);

namespace App\Services\Llm\Schema;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Spatie\LaravelData\Data;

/**
 * ЕДИНСТВЕННЫЙ владелец правила «какие типы вложены в Data-контракт»: обход конструктора,
 * элементы массивов по докблоку `@param X[] $prop`, enum'ы, самоссылки без зацикливания.
 * Правило читают ОБА носителя контракта шага — блок схем системной инструкции
 * (`PromptContextGenerator`) и JSON-схема structured output (`JsonSchemaGenerator`).
 *
 * Вторая реализация рядом запрещена: расхождение носителей глазами не видно — класс попадает в
 * схему, но не в контекст, и модель получает имена полей без единого пояснения (находка F4
 * аудита согласованности схемы и промпта). Инвариант держит тест когерентности «множество классов
 * блока схем шага ⊇ множество классов JSON-схемы того же шага».
 *
 * Граф отвечает на вопрос «что вложено», а не «в каком порядке это печатать»: порядок —
 * инвариант потребителя (детерминированный префикс implicit-кэша собирает
 * `PromptContextGenerator`), поэтому замыкание возвращается в порядке обнаружения.
 */
final readonly class DataTypeGraph
{
    /**
     * Транзитивное замыкание вложенных Data-классов и enum'ов, включая сам корень. Корень, не
     * являющийся Data-классом (enum-словарь), возвращается один — вложений у него нет.
     *
     * @param  class-string  $class
     * @return list<class-string>
     */
    public function closure(string $class): array
    {
        $closure = [];
        $queue = [$class];

        while ($queue !== []) {
            $current = array_shift($queue);

            if (in_array($current, $closure, true)) {
                continue;
            }

            $closure[] = $current;

            foreach ($this->nestedTypes($current) as $nested) {
                $queue[] = $nested;
            }
        }

        return $closure;
    }

    /**
     * Прямые вложения одного Data-класса: типы свойств конструктора, доехавшие до Data-класса или
     * enum'а. Скаляры и типы, которых правило не знает, вложением не считаются — расширять этот
     * ответ значит менять контракт обоих носителей сразу.
     *
     * @param  class-string  $class
     * @return list<class-string>
     */
    public function nestedTypes(string $class): array
    {
        if (! $this->isDataClass($class)) {
            return [];
        }

        $constructor = new ReflectionClass($class)->getConstructor();

        if ($constructor === null) {
            return [];
        }

        $nested = [];

        foreach ($constructor->getParameters() as $parameter) {
            $typeName = $this->parameterTypeName($parameter, $constructor);

            if ($typeName === null) {
                continue;
            }

            if ($this->isDataClass($typeName) || $this->isEnum($typeName)) {
                $nested[] = $typeName;
            }
        }

        return $nested;
    }

    /**
     * Тип элементов массива по докблоку конструктора (`@param X[] $prop`) — нативной типизации
     * элементов в PHP нет, и это ЕДИНСТВЕННОЕ место, где правило разбора живёт.
     */
    public function docblockArrayItemType(ReflectionParameter $parameter, ReflectionMethod $constructor): ?string
    {
        $doc = $constructor->getDocComment();

        if ($doc === false) {
            return null;
        }

        $paramName = $parameter->getName();

        if (preg_match('/@param\s+([^\r\n]+?)\s+\$'.preg_quote($paramName, '/').'\b/', $doc, $matches) !== 1) {
            return null;
        }

        $itemType = $this->extractCollectionItemType(trim($matches[1]));
        if ($itemType === null) {
            return null;
        }

        return $this->resolveClassName($itemType, $constructor->getDeclaringClass());
    }

    /**
     * Сужение типа объявлено предикатом: вынос правила из `JsonSchemaGenerator` не имеет права
     * забрать у потребителя знание, которое ему давал прямой `is_subclass_of`.
     *
     * @phpstan-assert-if-true class-string<Data> $typeName
     */
    public function isDataClass(string $typeName): bool
    {
        return is_subclass_of($typeName, Data::class);
    }

    /**
     * @phpstan-assert-if-true class-string<\UnitEnum> $typeName
     */
    public function isEnum(string $typeName): bool
    {
        return enum_exists($typeName);
    }

    /**
     * Имя типа свойства для обхода: для массива — тип элементов из докблока, иначе — сам тип.
     * Union/intersection обходу не поддаются и вложением не считаются (JSON-схема на них падает
     * явной ошибкой — там это отказ, здесь просто нечего обходить).
     */
    private function parameterTypeName(ReflectionParameter $parameter, ReflectionMethod $constructor): ?string
    {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionNamedType) {
            return null;
        }

        return $type->getName() === 'array'
            ? $this->docblockArrayItemType($parameter, $constructor)
            : $type->getName();
    }

    /**
     * @param  ReflectionClass<object>  $declaringClass
     */
    private function resolveClassName(string $shortType, ReflectionClass $declaringClass): string
    {
        if (in_array($shortType, ['string', 'int', 'float', 'bool'], true)) {
            return $shortType;
        }

        if (str_starts_with($shortType, '\\')) {
            $fqcn = ltrim($shortType, '\\');

            return class_exists($fqcn) || enum_exists($fqcn) ? $fqcn : $shortType;
        }

        $imports = $this->fileUseImports($declaringClass->getFileName());
        $parts = explode('\\', $shortType, 2);
        if (isset($imports[$parts[0]])) {
            $imported = count($parts) === 2 ? $imports[$parts[0]].'\\'.$parts[1] : $imports[$parts[0]];
            if (class_exists($imported) || enum_exists($imported)) {
                return $imported;
            }
        }

        $namespace = $declaringClass->getNamespaceName();
        $candidate = $namespace !== '' ? $namespace.'\\'.$shortType : $shortType;

        return class_exists($candidate) || enum_exists($candidate) ? $candidate : $shortType;
    }

    private function extractCollectionItemType(string $typeExpr): ?string
    {
        $normalized = trim($typeExpr);
        if (str_starts_with($normalized, '?')) {
            $normalized = ltrim(substr($normalized, 1));
        }
        $normalized = preg_replace('/(?:\|null$|^null\|)/i', '', $normalized) ?? $normalized;
        $normalized = trim($normalized);

        if (preg_match('/^([^\s\[\]<>|]+)\[\]$/', $normalized, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^(?:non-empty-)?list<\s*([^\s<>|]+)\s*>$/', $normalized, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^array<\s*(?:[^,<>]+,\s*)?([^\s<>|]+)\s*>$/', $normalized, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /** @return array<string, string> */
    private function fileUseImports(string|false $filePath): array
    {
        if (! is_string($filePath) || $filePath === '' || ! is_file($filePath)) {
            return [];
        }
        $source = file_get_contents($filePath);
        if (! is_string($source)) {
            return [];
        }

        $tokens = \PhpToken::tokenize($source);
        $imports = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (in_array($token->id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                $prev = $tokens[$i - 1] ?? null;
                if (! $prev instanceof \PhpToken || $prev->text !== '::') {
                    break;
                }
            }
            if ($token->id !== T_USE) {
                continue;
            }
            $clause = '';
            for ($j = $i + 1; $j < $count; $j++) {
                $next = $tokens[$j];
                if ($next->text === ';' || $next->text === '(') {
                    $i = $j;
                    break;
                }
                $clause .= $next->isIgnorable() ? ' ' : $next->text;
            }
            $clause = trim($clause);
            if ($clause === '' || preg_match('/^(?:function|const)\s+/i', $clause) === 1) {
                continue;
            }
            $this->parseUseClause($clause, $imports);
        }

        return $imports;
    }

    /** @param array<string, string> $imports */
    private function parseUseClause(string $clause, array &$imports): void
    {
        $clause = preg_replace('/\s+/', ' ', $clause) ?? $clause;
        if (preg_match('/^([^{]+)\{\s*([^}]+)\s*\}$/', $clause, $group) === 1) {
            $prefix = ltrim(rtrim(str_replace(' ', '', $group[1]), '\\'), '\\');
            foreach (explode(',', $group[2]) as $item) {
                $this->registerImport($prefix.'\\'.trim($item), $imports);
            }

            return;
        }

        foreach (explode(',', $clause) as $item) {
            $this->registerImport(trim($item), $imports);
        }
    }

    /** @param array<string, string> $imports */
    private function registerImport(string $entry, array &$imports): void
    {
        $entry = trim($entry);
        if ($entry === '') {
            return;
        }
        if (preg_match('/^(.+?)\s+as\s+([A-Za-z_][A-Za-z0-9_]*)$/i', $entry, $m) === 1) {
            $fqcn = ltrim(str_replace(' ', '', $m[1]), '\\');
            $alias = $m[2];
        } else {
            $fqcn = ltrim(str_replace(' ', '', $entry), '\\');
            $parts = explode('\\', $fqcn);
            $alias = end($parts);
        }
        if ($fqcn !== '' && $alias !== '') {
            $imports[$alias] = $fqcn;
        }
    }
}

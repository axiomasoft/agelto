<?php

declare(strict_types=1);

namespace App\Services\Llm\Schema;

use App\Exceptions\Llm\InvalidSchemaException;
use Illuminate\Support\Facades\Log;

/**
 * Compiles provider schema definitions into OpenAI Strict Structured Outputs JSON Schema (strict: true)
 * and enforces fail-fast OpenAI/Gemini FSM limits.
 */
final class OpenAiStrictSchemaCompiler
{
    public const int MAX_PROPERTIES = 5_000;

    public const int MAX_DEPTH = 10;

    public const int MAX_TOTAL_CHARS = 120_000;

    public const int MAX_ENUM_VALUES = 1_000;

    public const int ENUM_CHAR_THRESHOLD = 250;

    public const int MAX_ENUM_CHARS_ABOVE_THRESHOLD = 15_000;

    public const int GEMINI_FSM_WARN_BYTES = 14_336;

    /** @var list<string> */
    private const array STRIPPED_KEYWORDS = [
        'additionalProperties',
        'pattern',
        'minimum',
        'maximum',
        'minItems',
        'maxItems',
        'minLength',
        'maxLength',
    ];

    /** @var list<string> */
    public const array FORBIDDEN_WIRE_KEYWORDS = [
        '$id',
        'default',
        'pattern',
        'format',
        'minimum',
        'maximum',
        'minItems',
        'maxItems',
        'minLength',
        'maxLength',
        'oneOf',
        'allOf',
        'not',
    ];

    /**
     * Transforms an already-compiled ProviderSchema definition into OpenAI strict mode
     * and validates OpenAI/Gemini FSM limits fail-fast.
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    public function strictify(array $definition): array
    {
        $local = [];
        $strict = $this->strictifyArrayNode($definition, '#', $local);
        $metrics = $this->assertStrictLimits($strict);

        if ($metrics['bytes'] > self::GEMINI_FSM_WARN_BYTES) {
            $this->warnOversizedWireSchema($metrics['bytes']);
        }

        return $strict;
    }

    /**
     * Audits a wire schema against OpenAI strict & optional byte budget (e.g. Gemini 4 < 14 KiB).
     *
     * @param  array<string, mixed>  $schema
     * @return array{bytes: int, depth: int, properties: int, enum_count: int, enum_chars: int, total_chars: int}
     */
    public function audit(array $schema, ?int $maxBytes = null): array
    {
        $metrics = $this->assertStrictLimits($schema);

        if ($maxBytes !== null && $metrics['bytes'] > $maxBytes) {
            throw new InvalidSchemaException(sprintf(
                'Wire schema serialized size %d bytes exceeds FSM budget of %d bytes.',
                $metrics['bytes'],
                $maxBytes,
            ));
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<string>  $local
     * @return array<string, mixed>
     */
    private function strictifyArrayNode(array $node, string $path, array &$local): array
    {
        $result = [];
        foreach ($node as $key => $value) {
            if (in_array($key, self::STRIPPED_KEYWORDS, true)) {
                $local[] = $path.'/'.$key;

                continue;
            }
            if ($key === 'properties' && is_array($value)) {
                $properties = [];
                foreach ($value as $name => $property) {
                    if (is_array($property)) {
                        $properties[(string) $name] = $this->strictifyArrayNode($this->stringKeyed($property), $path.'/'.$name, $local);
                    }
                }
                $result[$key] = $properties;
            } elseif ($key === 'items' && is_array($value)) {
                $result[$key] = $this->strictifyArrayNode($this->stringKeyed($value), $path.'/items', $local);
            } elseif ($key === 'anyOf' && is_array($value)) {
                $branches = [];
                foreach ($value as $index => $branch) {
                    if (is_array($branch)) {
                        $branches[] = $this->strictifyArrayNode($this->stringKeyed($branch), $path.'/anyOf/'.$index, $local);
                    }
                }
                $result[$key] = $branches;
            } elseif ($key === '$defs' && is_array($value)) {
                $defs = [];
                foreach ($value as $defName => $defSchema) {
                    if (is_array($defSchema)) {
                        $defs[(string) $defName] = $this->strictifyArrayNode($this->stringKeyed($defSchema), $path.'/$defs/'.$defName, $local);
                    }
                }
                $result[$key] = $defs;
            } else {
                $result[$key] = $value;
            }
        }

        return $this->applyStrictObjectRules($result);
    }

    /**
     * Не-nullable поля со значениями по умолчанию (напр. `resources = []`) НЕ делаются nullable —
     * иначе провайдер отдаст `null` и `CanonicalSchemaValidator` отклонит ответ.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function applyStrictObjectRules(array $node): array
    {
        $isObject = $this->nodeHasType($node, 'object') || array_key_exists('properties', $node);
        if (! $isObject) {
            return $node;
        }
        $node['additionalProperties'] = false;
        if (! isset($node['properties']) || ! is_array($node['properties'])) {
            return $node;
        }
        $allKeys = [];
        foreach (array_keys($node['properties']) as $name) {
            $allKeys[] = (string) $name;
        }
        $node['required'] = $allKeys;

        return $node;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array{bytes: int, depth: int, properties: int, enum_count: int, enum_chars: int, total_chars: int}
     */
    private function assertStrictLimits(array $schema): array
    {
        if (($schema['type'] ?? null) !== 'object' || isset($schema['anyOf'])) {
            throw new InvalidSchemaException('Strict wire schema root must be {"type": "object"} without root anyOf.');
        }

        $stats = [
            'depth' => 0,
            'properties' => 0,
            'enum_count' => 0,
            'enum_chars' => 0,
            'total_chars' => 0,
        ];

        $defs = [];
        if (isset($schema['$defs'])) {
            if (! is_array($schema['$defs'])) {
                throw new InvalidSchemaException('Schema $defs must be an object.');
            }
            foreach ($schema['$defs'] as $defName => $defSchema) {
                $key = (string) $defName;
                $stats['total_chars'] += mb_strlen($key);
                if (! is_array($defSchema)) {
                    throw new InvalidSchemaException("Invalid definition schema at #/\$defs/{$key}.");
                }
                $defs[$key] = $this->stringKeyed($defSchema);
            }
        }

        $countedDefs = [];
        $this->inspectNode($schema, '#', 0, $stats, $defs, [], $countedDefs, true);

        foreach ($defs as $defName => $defSchema) {
            if (isset($countedDefs[$defName])) {
                continue;
            }
            $countedDefs[$defName] = true;
            $ref = "#/\$defs/{$defName}";
            $this->inspectNode($defSchema, $ref, 0, $stats, $defs, [$ref => true], $countedDefs, true);
        }

        if ($stats['depth'] > self::MAX_DEPTH) {
            throw new InvalidSchemaException(sprintf('Schema nesting depth %d exceeds OpenAI limit of %d.', $stats['depth'], self::MAX_DEPTH));
        }
        if ($stats['properties'] > self::MAX_PROPERTIES) {
            throw new InvalidSchemaException(sprintf('Schema property count %d exceeds OpenAI limit of %d.', $stats['properties'], self::MAX_PROPERTIES));
        }
        if ($stats['total_chars'] > self::MAX_TOTAL_CHARS) {
            throw new InvalidSchemaException(sprintf('Schema identifier/enum character sum %d exceeds OpenAI limit of %d.', $stats['total_chars'], self::MAX_TOTAL_CHARS));
        }
        if ($stats['enum_count'] > self::MAX_ENUM_VALUES) {
            throw new InvalidSchemaException(sprintf('Schema enum value count %d exceeds OpenAI limit of %d.', $stats['enum_count'], self::MAX_ENUM_VALUES));
        }
        if ($stats['enum_count'] > self::ENUM_CHAR_THRESHOLD && $stats['enum_chars'] > self::MAX_ENUM_CHARS_ABOVE_THRESHOLD) {
            throw new InvalidSchemaException(sprintf(
                'Schema enum string length %d exceeds OpenAI limit of %d when enum count > %d.',
                $stats['enum_chars'],
                self::MAX_ENUM_CHARS_ABOVE_THRESHOLD,
                self::ENUM_CHAR_THRESHOLD,
            ));
        }

        $bytes = strlen(json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [
            'bytes' => $bytes,
            'depth' => $stats['depth'],
            'properties' => $stats['properties'],
            'enum_count' => $stats['enum_count'],
            'enum_chars' => $stats['enum_chars'],
            'total_chars' => $stats['total_chars'],
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array{depth: int, properties: int, enum_count: int, enum_chars: int, total_chars: int}  $stats
     * @param  array<string, array<string, mixed>>  $defs
     * @param  array<string, true>  $activeRefs
     * @param  array<string, true>  $countedDefs
     */
    private function inspectNode(
        array $node,
        string $path,
        int $containerDepth,
        array &$stats,
        array $defs,
        array $activeRefs,
        array &$countedDefs,
        bool $countStats,
    ): void {
        foreach (array_keys($node) as $keyword) {
            if (in_array((string) $keyword, self::FORBIDDEN_WIRE_KEYWORDS, true)) {
                throw new InvalidSchemaException("Forbidden wire schema keyword '{$keyword}' at {$path}.");
            }
        }

        $isContainer = $this->nodeHasType($node, 'object')
            || $this->nodeHasType($node, 'array')
            || isset($node['properties']);

        $currentDepth = $isContainer ? $containerDepth + 1 : $containerDepth;
        if ($currentDepth > $stats['depth']) {
            $stats['depth'] = $currentDepth;
        }

        if (array_key_exists('$ref', $node)) {
            $ref = $node['$ref'];
            if (! is_string($ref) || ! str_starts_with($ref, '#/$defs/')) {
                throw new InvalidSchemaException("Unsupported \$ref at {$path}.");
            }
            $defName = substr($ref, 8);
            if (! array_key_exists($defName, $defs)) {
                throw new InvalidSchemaException("Unknown \$ref '{$ref}' at {$path}.");
            }
            if (! isset($activeRefs[$ref])) {
                $shouldCount = $countStats && ! isset($countedDefs[$defName]);
                $countedDefs[$defName] = true;
                $this->inspectNode(
                    $defs[$defName],
                    "{$path}->\$ref({$defName})",
                    $currentDepth,
                    $stats,
                    $defs,
                    $activeRefs + [$ref => true],
                    $countedDefs,
                    $shouldCount,
                );
            }
        }

        if (isset($node['enum'])) {
            if (! is_array($node['enum']) || $node['enum'] === []) {
                throw new InvalidSchemaException("Invalid or empty enum at {$path}.");
            }
            if ($countStats) {
                foreach ($node['enum'] as $value) {
                    $stats['enum_count']++;
                    if (is_string($value)) {
                        $len = mb_strlen($value);
                        $stats['enum_chars'] += $len;
                        $stats['total_chars'] += $len;
                    }
                }
            }
        }

        if ($this->nodeHasType($node, 'object') || isset($node['properties'])) {
            if (($node['additionalProperties'] ?? null) !== false) {
                throw new InvalidSchemaException("Object at {$path} must set additionalProperties=false.");
            }
            $properties = $node['properties'] ?? null;
            if (! is_array($properties)) {
                throw new InvalidSchemaException("Object at {$path} must declare properties.");
            }
            $required = $node['required'] ?? null;
            if (! is_array($required)) {
                throw new InvalidSchemaException("Object at {$path} must declare required.");
            }
            $propKeys = array_map(static fn (int|string $k): string => (string) $k, array_keys($properties));
            $reqKeys = [];
            foreach ($required as $reqItem) {
                if (! is_string($reqItem)) {
                    throw new InvalidSchemaException("Object at {$path} must list only strings in required.");
                }
                $reqKeys[] = $reqItem;
            }
            sort($propKeys);
            sort($reqKeys);
            if ($propKeys !== $reqKeys) {
                throw new InvalidSchemaException("Object at {$path} must list 100% of properties in required.");
            }

            foreach ($properties as $name => $propertySchema) {
                $propName = (string) $name;
                if ($countStats) {
                    $stats['properties']++;
                    $stats['total_chars'] += mb_strlen($propName);
                }
                if (! is_array($propertySchema)) {
                    throw new InvalidSchemaException("Invalid property schema at {$path}/{$propName}.");
                }
                $this->inspectNode(
                    $this->stringKeyed($propertySchema),
                    "{$path}/{$propName}",
                    $currentDepth,
                    $stats,
                    $defs,
                    $activeRefs,
                    $countedDefs,
                    $countStats,
                );
            }
        }

        if (isset($node['items'])) {
            if (! is_array($node['items'])) {
                throw new InvalidSchemaException("Invalid items schema at {$path}.");
            }
            $this->inspectNode(
                $this->stringKeyed($node['items']),
                "{$path}/items",
                $currentDepth,
                $stats,
                $defs,
                $activeRefs,
                $countedDefs,
                $countStats,
            );
        }

        if (isset($node['anyOf'])) {
            if (! is_array($node['anyOf']) || $node['anyOf'] === []) {
                throw new InvalidSchemaException("Invalid or empty anyOf at {$path}.");
            }
            foreach ($node['anyOf'] as $idx => $branch) {
                if (! is_array($branch)) {
                    throw new InvalidSchemaException("Invalid anyOf branch at {$path}/anyOf/{$idx}.");
                }
                $this->inspectNode(
                    $this->stringKeyed($branch),
                    "{$path}/anyOf/{$idx}",
                    $currentDepth,
                    $stats,
                    $defs,
                    $activeRefs,
                    $countedDefs,
                    $countStats,
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function nodeHasType(array $node, string $expected): bool
    {
        $type = $node['type'] ?? null;
        if (is_string($type)) {
            return $type === $expected;
        }
        if (is_array($type)) {
            return in_array($expected, $type, true);
        }

        return false;
    }

    private function warnOversizedWireSchema(int $bytes): void
    {
        if (function_exists('app') && app()->bound('log')) {
            Log::warning('Compiled wire schema exceeds Gemini 4 FSM 14 KiB threshold.', [
                'bytes' => $bytes,
                'threshold' => self::GEMINI_FSM_WARN_BYTES,
            ]);
        }
    }

    /**
     * @param  array<mixed>  $value
     * @return array<string, mixed>
     */
    private function stringKeyed(array $value): array
    {
        $result = [];
        foreach ($value as $k => $v) {
            $result[(string) $k] = $v;
        }

        return $result;
    }
}

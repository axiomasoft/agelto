<?php

declare(strict_types=1);

namespace App\Services\Llm\Schema;

use App\Dto\Llm\Schema\CanonicalSchema;
use App\Dto\Llm\Schema\SchemaValidationResult;
use App\Support\Time\Monotonic;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Schema;
use stdClass;

/** Opis owns validation. Only trusted, bounded local definitions may reach its loader. */
final class CanonicalSchemaValidator
{
    public const int DEFAULT_MAX_BYTES = 1_048_576;

    public const int ATTACHED_MAX_BYTES = 16_777_216;

    private const int MAX_CACHED_SCHEMAS = 128;

    /** Remote validation budget per started MiB of the permitted response size. */
    private const int REMOTE_VALIDATION_NS_PER_MIB = 250_000_000;

    private const int LOCAL_VALIDATION_TIMEOUT_NS = 5_000_000_000;

    private ?CompliantValidator $validator = null;

    /** @var array<string, Schema> */
    private array $compiledSchemas = [];

    public function validate(string $raw, CanonicalSchema $schema, int $maxBytes = self::DEFAULT_MAX_BYTES): SchemaValidationResult
    {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('Max schema payload bytes must be >= 1.');
        }

        return $this->validateAgainstSchema(
            raw: $raw,
            schema: $schema,
            maxBytes: $maxBytes,
            maxDurationNs: self::remoteValidationBudgetNs($maxBytes),
        );
    }

    /** The time budget grows with the permitted payload, so a valid response up to the size cap is not rejected as slow. */
    private static function remoteValidationBudgetNs(int $maxBytes): int
    {
        return intdiv($maxBytes + self::DEFAULT_MAX_BYTES - 1, self::DEFAULT_MAX_BYTES) * self::REMOTE_VALIDATION_NS_PER_MIB;
    }

    /**
     * Validates locally assembled canonical JSON (e.g. Track 2a deterministic output)
     * against the pinned JSON Schema without the 1 MiB remote HTTP response-size cap.
     */
    public function validateLocal(string $raw, CanonicalSchema $schema): SchemaValidationResult
    {
        return $this->validateAgainstSchema(
            raw: $raw,
            schema: $schema,
            maxBytes: null,
            maxDurationNs: self::LOCAL_VALIDATION_TIMEOUT_NS,
        );
    }

    private function validateAgainstSchema(
        string $raw,
        CanonicalSchema $schema,
        ?int $maxBytes,
        int $maxDurationNs,
    ): SchemaValidationResult {
        if ($maxBytes !== null && strlen($raw) > $maxBytes) {
            return new SchemaValidationResult(errors: ['response_size_limit'], splitRequired: true);
        }
        $compiled = $this->compileSchema($schema);
        try {
            $data = json_decode($raw, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new SchemaValidationResult(['invalid_json']);
        }
        $started = Monotonic::nanoseconds();
        $result = $this->validator()->validate($data, $compiled);
        if (Monotonic::nanoseconds() - $started > $maxDurationNs) {
            return new SchemaValidationResult(['validation_time_limit']);
        }
        if ($result->isValid()) {
            return new SchemaValidationResult([]);
        }

        return new SchemaValidationResult(['schema:'.($result->error()?->keyword() ?? 'invalid')]);
    }

    public function assertSchema(CanonicalSchema $schema): void
    {
        $this->compileSchema($schema);
    }

    private function compileSchema(CanonicalSchema $schema): Schema
    {
        if (isset($this->compiledSchemas[$schema->hash])) {
            return $this->compiledSchemas[$schema->hash];
        }
        $root = $schema->object();
        $nodes = 0;
        $this->inspect($root, $root, [], 0, $nodes);
        if (count($this->compiledSchemas) >= self::MAX_CACHED_SCHEMAS) {
            // Reset Opis SchemaLoader's internal dataCache/uriCache so retained objects stay bounded O(1).
            $this->compiledSchemas = [];
            $this->validator = null;
        }
        // Compile before any paid operation. Local refs were checked above.
        $compiled = $this->validator()->loader()->loadObjectSchema($root);
        $this->compiledSchemas[$schema->hash] = $compiled;

        return $compiled;
    }

    private function validator(): CompliantValidator
    {
        if ($this->validator === null) {
            // No URI handlers, directories or remote resolvers are registered.
            $validator = new CompliantValidator;
            $validator->setMaxErrors(16);
            $this->validator = $validator;
        }

        return $this->validator;
    }

    /** @param list<string> $refs */
    private function inspect(mixed $node, stdClass $root, array $refs, int $depth, int &$nodes): void
    {
        if (++$nodes > 4096 || $depth > 32) {
            throw new \InvalidArgumentException('Schema complexity limit.');
        }
        if ($node instanceof stdClass) {
            foreach (get_object_vars($node) as $key => $value) {
                if (in_array($key, ['$id', '$dynamicRef', '$recursiveRef'], true)) {
                    throw new \InvalidArgumentException('Only root-local schema references are supported.');
                }
                if ($key === '$ref') {
                    if (! is_string($value) || ! str_starts_with($value, '#/$defs/') || in_array($value, $refs, true)) {
                        throw new \InvalidArgumentException('External or recursive schema reference.');
                    }
                    $name = substr($value, 8);
                    $defs = $root->{'$defs'} ?? null;
                    if (! $defs instanceof stdClass || ! property_exists($defs, $name)) {
                        throw new \InvalidArgumentException('Unknown local schema reference.');
                    }
                    $this->inspect($defs->{$name}, $root, [...$refs, $value], $depth + 1, $nodes);
                } else {
                    $this->inspect($value, $root, $refs, $depth + 1, $nodes);
                }
            }
        } elseif (is_array($node)) {
            foreach ($node as $value) {
                $this->inspect($value, $root, $refs, $depth + 1, $nodes);
            }
        }
    }
}

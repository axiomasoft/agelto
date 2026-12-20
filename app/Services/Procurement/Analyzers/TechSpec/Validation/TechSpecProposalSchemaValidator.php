<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Validation;

use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;
use App\Services\Procurement\Analyzers\TechSpec\Contract\TechSpecProposal;
use InvalidArgumentException;
use JsonException;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use RuntimeException;
use Throwable;

/**
 * Структурный валидатор (слой 1) схемы `agelto_tech_spec_proposal.v2.schema.json` (Draft 2020-12).
 *
 * Строго использует `Opis\JsonSchema\CompliantValidator` поверх `stdClass` (`json_decode($raw, false)`),
 * а не ассоциативных массивов (паттерн `ParsingRuleValidator`).
 */
final class TechSpecProposalSchemaValidator
{
    private const int MAX_SCHEMA_ERRORS = 32;

    /** @var array<string, object> */
    private static array $schemaCache = [];

    private readonly string $schemaPath;

    public function __construct(?string $schemaPath = null)
    {
        $this->schemaPath = $schemaPath
            ?? dirname(__DIR__, 6).'/resources/ai/schemas/agelto_tech_spec_proposal.v2.schema.json';
    }

    public function schemaPath(): string
    {
        return $this->schemaPath;
    }

    public function validateJson(string $rawJson): SchemaValidationResult
    {
        try {
            $decoded = json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return new SchemaValidationResult(
                valid: false,
                decoded: null,
                proposal: null,
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'Invalid JSON payload: '.$exception->getMessage(),
                    ),
                ],
            );
        }

        return $this->validateDecoded($decoded);
    }

    /**
     * Конвертирует массив в JSON -> `stdClass` и проверяет через Opis `CompliantValidator`.
     *
     * @param  array<string, mixed>  $data
     */
    public function validateArray(array $data): SchemaValidationResult
    {
        try {
            $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            return new SchemaValidationResult(
                valid: false,
                decoded: null,
                proposal: null,
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'Failed to encode proposal array to JSON: '.$exception->getMessage(),
                    ),
                ],
            );
        }

        return $this->validateJson($encoded);
    }

    /**
     * Проверяет декодированное значение строго как `stdClass` против Draft 2020-12 схемы.
     */
    public function validateDecoded(mixed $decoded): SchemaValidationResult
    {
        if (! is_object($decoded)) {
            return new SchemaValidationResult(
                valid: false,
                decoded: null,
                proposal: null,
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'Proposal payload must decode to a JSON object (stdClass).',
                    ),
                ],
            );
        }

        $schemaObject = $this->loadSchemaObject();
        $validator = new CompliantValidator(null, self::MAX_SCHEMA_ERRORS, false);
        $validator->setMaxErrors(self::MAX_SCHEMA_ERRORS);
        $result = $validator->validate($decoded, $schemaObject);

        if (! $result->isValid()) {
            $errors = [];
            $error = $result->error();

            if ($error === null) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::SchemaInvalid,
                    path: '$',
                    message: 'JSON Schema validation failed.',
                );
            } else {
                $formatted = (new ErrorFormatter)->format($error, true);
                foreach ($formatted as $path => $messages) {
                    if (! is_array($messages)) {
                        continue;
                    }
                    $normalizedPath = is_string($path) && $path !== '' ? $path : '$';
                    foreach ($messages as $message) {
                        if (is_string($message)) {
                            $errors[] = new ProposalValidationError(
                                code: ProposalErrorCode::SchemaInvalid,
                                path: $normalizedPath,
                                message: $message,
                            );
                        }
                    }
                }

                if ($errors === []) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'JSON Schema validation failed.',
                    );
                }
            }

            return new SchemaValidationResult(
                valid: false,
                decoded: $decoded,
                proposal: null,
                errors: $errors,
            );
        }

        try {
            $proposal = TechSpecProposal::fromDecodedObject($decoded);
        } catch (Throwable $exception) {
            return new SchemaValidationResult(
                valid: false,
                decoded: $decoded,
                proposal: null,
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'Proposal hydration failed: '.$exception->getMessage(),
                    ),
                ],
            );
        }

        return new SchemaValidationResult(
            valid: true,
            decoded: $decoded,
            proposal: $proposal,
            errors: [],
        );
    }

    private function loadSchemaObject(): object
    {
        if (isset(self::$schemaCache[$this->schemaPath])) {
            return self::$schemaCache[$this->schemaPath];
        }

        if (! is_file($this->schemaPath)) {
            throw new RuntimeException(sprintf('Tech-spec proposal schema file not found: %s', $this->schemaPath));
        }

        $raw = file_get_contents($this->schemaPath);
        if (! is_string($raw)) {
            throw new RuntimeException(sprintf('Failed to read tech-spec proposal schema file: %s', $this->schemaPath));
        }

        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(
                sprintf('Invalid JSON in tech-spec proposal schema "%s": %s', $this->schemaPath, $exception->getMessage()),
                0,
                $exception,
            );
        }

        if (! is_object($decoded)) {
            throw new RuntimeException(sprintf('Tech-spec proposal schema "%s" must decode to an object.', $this->schemaPath));
        }

        self::assertLocalSchemaAst($decoded, '$');
        self::$schemaCache[$this->schemaPath] = $decoded;

        return $decoded;
    }

    private static function assertLocalSchemaAst(mixed $node, string $path): void
    {
        if (is_array($node)) {
            foreach ($node as $index => $item) {
                self::assertLocalSchemaAst($item, $path.'['.$index.']');
            }

            return;
        }

        if (! is_object($node)) {
            return;
        }

        /** @var array<string, mixed> $vars */
        $vars = get_object_vars($node);

        foreach (['$id', '$dynamicRef', '$recursiveRef'] as $forbiddenKey) {
            if (array_key_exists($forbiddenKey, $vars)) {
                throw new InvalidArgumentException(sprintf(
                    'Tech-spec proposal schema forbids non-local keyword "%s" at %s.',
                    $forbiddenKey,
                    $path,
                ));
            }
        }

        if (array_key_exists('$ref', $vars)) {
            $ref = $vars['$ref'];
            if (! is_string($ref) || ! str_starts_with($ref, '#/')) {
                throw new InvalidArgumentException(sprintf(
                    'Tech-spec proposal schema requires local "#/" $ref at %s.',
                    $path,
                ));
            }
        }

        foreach ($vars as $key => $value) {
            self::assertLocalSchemaAst($value, $path.'.'.$key);
        }
    }
}

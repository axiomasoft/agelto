<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Validation;

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Support\Numbers\DecimalNormalizer;
use InvalidArgumentException;
use JsonException;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use RuntimeException;

/**
 * Строгий валидатор контейнера `document-extraction/1` и секции `specification` (`section_role_id = 2`)
 * по Draft 2020-12 схеме `resources/ai/schemas/agelto_document_extraction.v1.schema.json` (05.2a).
 *
 * Проверяет:
 * 1. Структуру JSON Schema (`Opis\JsonSchema\CompliantValidator` на `stdClass`, только локальные `#/$defs/...`).
 * 2. Наличие и согласованность `fragment_span` и `evidence[].locator` для каждой позиции спецификации.
 * 3. Распознаваемость единиц измерения (`unit_raw`) через `CanonicalUnitRegistry` (невалидная единица -> отказ без публикации).
 * 4. Защиту от кортежей сечений (`3×2,5`) в роли количества позиции спецификации (S05).
 */
final class DocumentExtractionSchemaValidator
{
    public const string SPECIFICATION_SECTION_SCHEMA = 'specification/1';

    private const int MAX_SCHEMA_ERRORS = 32;

    /** @var array<string, object> */
    private static array $schemaCache = [];

    private readonly string $schemaPath;

    public function __construct(
        ?string $schemaPath = null,
        private readonly CanonicalUnitRegistry $unitRegistry = new CanonicalUnitRegistry,
    ) {
        $this->schemaPath = $schemaPath
            ?? dirname(__DIR__, 6).'/resources/ai/schemas/agelto_document_extraction.v1.schema.json';
    }

    public function schemaPath(): string
    {
        return $this->schemaPath;
    }

    public function validateEnvelopeJson(string $rawJson): DocumentExtractionValidationResult
    {
        try {
            $decoded = json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return new DocumentExtractionValidationResult(
                valid: false,
                schemaValid: false,
                semanticValid: false,
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'Invalid document-extraction/1 JSON payload: '.$exception->getMessage(),
                    ),
                ],
            );
        }

        return $this->validateDecodedEnvelope($decoded);
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    public function validateEnvelopeArray(array $envelope): DocumentExtractionValidationResult
    {
        try {
            $encoded = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            return new DocumentExtractionValidationResult(
                valid: false,
                schemaValid: false,
                semanticValid: false,
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'Failed to encode document-extraction/1 envelope: '.$exception->getMessage(),
                    ),
                ],
            );
        }

        return $this->validateEnvelopeJson($encoded);
    }

    /**
     * Проверяет отдельную секцию `specification` (`section_role_id = 2`), оборачивая её в минимальный
     * контейнер `document-extraction/1` для полной проверки схемы и семантики.
     *
     * @param  array<string, mixed>  $section
     */
    public function validateSpecificationSection(array $section): DocumentExtractionValidationResult
    {
        return $this->validateEnvelopeArray([
            'schema' => DocumentExtractionEnvelope::SCHEMA_VERSION,
            'sections' => [$section],
            'coverage' => (object) [],
            'source_observed_at' => null,
        ]);
    }

    public function validateDecodedEnvelope(mixed $decoded): DocumentExtractionValidationResult
    {
        if (! is_object($decoded)) {
            return new DocumentExtractionValidationResult(
                valid: false,
                schemaValid: false,
                semanticValid: false,
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::SchemaInvalid,
                        path: '$',
                        message: 'Document extraction envelope must decode to a JSON object.',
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

            if ($error !== null) {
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
            }

            if ($errors === []) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::SchemaInvalid,
                    path: '$',
                    message: 'JSON Schema validation failed for agelto_document_extraction.v1.schema.json.',
                );
            }

            return new DocumentExtractionValidationResult(
                valid: false,
                schemaValid: false,
                semanticValid: false,
                errors: $errors,
            );
        }

        $semanticErrors = $this->validateSpecificationSectionsSemantics($decoded);

        return new DocumentExtractionValidationResult(
            valid: $semanticErrors === [],
            schemaValid: true,
            semanticValid: $semanticErrors === [],
            errors: $semanticErrors,
        );
    }

    /**
     * @return list<ProposalValidationError>
     */
    private function validateSpecificationSectionsSemantics(object $envelope): array
    {
        $errors = [];
        /** @var array<string, mixed> $vars */
        $vars = get_object_vars($envelope);
        $sections = $vars['sections'] ?? [];
        if (! is_array($sections)) {
            return [];
        }

        foreach ($sections as $sectionIndex => $section) {
            if (! is_object($section)) {
                continue;
            }
            /** @var array<string, mixed> $secVars */
            $secVars = get_object_vars($section);
            if (($secVars['role'] ?? null) !== SectionRoleCode::Specification->key()) {
                continue;
            }

            $sectionPath = "$.sections[{$sectionIndex}]";
            $span = is_object($secVars['fragment_span'] ?? null) ? get_object_vars($secVars['fragment_span']) : [];
            $spanRepId = is_int($span['representation_id'] ?? null) ? $span['representation_id'] : null;
            $spanFragmentIds = is_array($span['fragment_ids'] ?? null)
                ? array_values(array_filter($span['fragment_ids'], static fn (mixed $v): bool => is_string($v)))
                : [];
            $spanCount = is_int($span['fragment_count'] ?? null) ? $span['fragment_count'] : 0;
            $firstFrag = is_string($span['first_fragment_id'] ?? null) ? $span['first_fragment_id'] : null;
            $lastFrag = is_string($span['last_fragment_id'] ?? null) ? $span['last_fragment_id'] : null;

            if ($spanFragmentIds === [] || $spanCount !== count($spanFragmentIds)) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::SchemaInvalid,
                    path: "{$sectionPath}.fragment_span",
                    message: 'Specification section fragment_span.fragment_count must match fragment_ids count.',
                );
            }
            if ($spanFragmentIds !== [] && ($firstFrag !== $spanFragmentIds[0] || $lastFrag !== $spanFragmentIds[count($spanFragmentIds) - 1])) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::SchemaInvalid,
                    path: "{$sectionPath}.fragment_span",
                    message: 'Specification section first_fragment_id/last_fragment_id must match fragment_ids boundaries.',
                );
            }

            $spanFragmentSet = array_fill_keys($spanFragmentIds, true);
            $payload = is_object($secVars['payload'] ?? null) ? get_object_vars($secVars['payload']) : [];
            $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
            $seenIds = [];

            foreach ($items as $itemIndex => $rawItem) {
                if (! is_object($rawItem)) {
                    continue;
                }
                /** @var array<string, mixed> $item */
                $item = get_object_vars($rawItem);
                $itemPath = "{$sectionPath}.payload.items[{$itemIndex}]";
                $itemId = is_string($item['id'] ?? null) ? $item['id'] : '';

                if ($itemId !== '' && isset($seenIds[$itemId])) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::IdCollision,
                        path: "{$itemPath}.id",
                        message: sprintf('Duplicate specification item ID "%s".', $itemId),
                        claimId: $itemId,
                    );
                }
                if ($itemId !== '') {
                    $seenIds[$itemId] = true;
                }

                // 1. Строгая проверка канонической единицы измерения через CanonicalUnitRegistry.
                $unitRaw = is_string($item['unit_raw'] ?? null) ? $item['unit_raw'] : '';
                $resolvedUnit = $this->unitRegistry->resolve($unitRaw);
                if ($resolvedUnit === null) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::UnsupportedValue,
                        path: "{$itemPath}.unit_raw",
                        message: sprintf('Invalid or unrecognized specification unit "%s".', $unitRaw),
                        claimId: $itemId !== '' ? $itemId : null,
                    );
                }

                // 2. Проверка evidence span (locator границы и принадлежность representation_id / fragment_span).
                $evidenceList = is_array($item['evidence'] ?? null) ? $item['evidence'] : [];
                $quotes = [];
                foreach ($evidenceList as $evIndex => $rawEvidence) {
                    if (! is_object($rawEvidence)) {
                        continue;
                    }
                    /** @var array<string, mixed> $ev */
                    $ev = get_object_vars($rawEvidence);
                    $evFragmentId = is_string($ev['fragment_id'] ?? null) ? $ev['fragment_id'] : '';
                    $quote = is_string($ev['quote'] ?? null) ? $ev['quote'] : '';
                    $quotes[] = $quote;

                    if ($evFragmentId === '' || ! isset($spanFragmentSet[$evFragmentId])) {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::UnknownFragment,
                            path: "{$itemPath}.evidence[{$evIndex}].fragment_id",
                            message: sprintf('Specification item evidence fragment "%s" is outside section fragment_span.', $evFragmentId),
                            claimId: $itemId !== '' ? $itemId : null,
                            fragmentId: $evFragmentId !== '' ? $evFragmentId : null,
                        );
                    }

                    $locator = is_object($ev['locator'] ?? null) ? get_object_vars($ev['locator']) : [];
                    $charStart = is_int($locator['char_start'] ?? null) ? $locator['char_start'] : -1;
                    $charEnd = is_int($locator['char_end'] ?? null) ? $locator['char_end'] : -1;
                    $locRepId = is_int($locator['representation_id'] ?? null) ? $locator['representation_id'] : null;

                    if ($charStart < 0 || $charEnd <= $charStart) {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::SchemaInvalid,
                            path: "{$itemPath}.evidence[{$evIndex}].locator",
                            message: 'Specification evidence span must have non-empty character bounds (char_end > char_start).',
                            claimId: $itemId !== '' ? $itemId : null,
                            fragmentId: $evFragmentId !== '' ? $evFragmentId : null,
                        );
                    }

                    if ($spanRepId !== null && $locRepId !== null && $locRepId !== $spanRepId) {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::ScopeMismatch,
                            path: "{$itemPath}.evidence[{$evIndex}].locator.representation_id",
                            message: 'Specification item evidence representation_id differs from section fragment_span.',
                            claimId: $itemId !== '' ? $itemId : null,
                            fragmentId: $evFragmentId !== '' ? $evFragmentId : null,
                        );
                    }
                }

                // 3. Защита S05: «3×2,5» в сечении кабеля не даёт количества позиции спецификации.
                $quantity = is_string($item['quantity'] ?? null) ? $item['quantity'] : '';
                if ($quantity !== '' && $quotes !== [] && $this->isQuantityOnlyFromDimensionTuple($quantity, implode("\n", $quotes))) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::UnsupportedValue,
                        path: "{$itemPath}.quantity",
                        message: sprintf('Quantity "%s" originates only from a cable/dimension tuple (e.g. "3×2,5"), not a standalone quantity.', $quantity),
                        claimId: $itemId !== '' ? $itemId : null,
                    );
                }

                // 4. Проверка единиц и границ в параметрах позиции спецификации.
                $parameters = is_array($item['parameters'] ?? null) ? $item['parameters'] : [];
                foreach ($parameters as $paramIndex => $rawParam) {
                    if (! is_object($rawParam)) {
                        continue;
                    }
                    /** @var array<string, mixed> $param */
                    $param = get_object_vars($rawParam);
                    $paramUnitRaw = is_string($param['unit_raw'] ?? null) ? $param['unit_raw'] : '';
                    if ($this->unitRegistry->resolve($paramUnitRaw) === null) {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::UnsupportedValue,
                            path: "{$itemPath}.parameters[{$paramIndex}].unit_raw",
                            message: sprintf('Invalid or unrecognized specification parameter unit "%s".', $paramUnitRaw),
                            claimId: $itemId !== '' ? $itemId : null,
                        );
                    }
                    $operator = is_string($param['operator'] ?? null) ? $param['operator'] : '';
                    $valueMax = $param['value_max'] ?? null;
                    if ($operator === 'between' && ! is_string($valueMax)) {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::BoundMismatch,
                            path: "{$itemPath}.parameters[{$paramIndex}].value_max",
                            message: 'Specification parameter operator "between" requires value_max.',
                            claimId: $itemId !== '' ? $itemId : null,
                        );
                    } elseif ($operator !== 'between' && $valueMax !== null) {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::BoundMismatch,
                            path: "{$itemPath}.parameters[{$paramIndex}].value_max",
                            message: sprintf('Specification parameter operator "%s" must not specify value_max.', $operator),
                            claimId: $itemId !== '' ? $itemId : null,
                        );
                    }
                }
            }
        }

        return $errors;
    }

    private function isQuantityOnlyFromDimensionTuple(string $quantity, string $combinedQuotes): bool
    {
        $target = DecimalNormalizer::normalize($quantity);
        if ($target === null) {
            return false;
        }

        if (preg_match_all('/(?<![\p{L}\d])(\d+(?:[.,]\d+)?)(?![\p{L}\d])/u', $combinedQuotes, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return false;
        }

        $matchedTuple = false;
        $matchedStandalone = false;

        foreach ($matches[1] as $match) {
            $raw = $match[0];
            $offset = $match[1];
            $norm = DecimalNormalizer::normalize($raw);
            if ($norm === null || bccomp($norm, $target, 6) !== 0) {
                continue;
            }

            $beforeRaw = substr($combinedQuotes, max(0, $offset - 6), min(6, $offset));
            $before = mb_convert_encoding($beforeRaw, 'UTF-8', 'UTF-8');
            $after = mb_strcut($combinedQuotes, $offset + strlen($raw), 16, 'UTF-8');
            $isTuple = preg_match('/^[ \t]*[xх×][ \t]*\d/iu', $after) === 1
                || preg_match('/\d[ \t]*[xх×][ \t]*$/iu', $before) === 1;

            if ($isTuple) {
                $matchedTuple = true;
            } else {
                $matchedStandalone = true;
            }
        }

        return $matchedTuple && ! $matchedStandalone;
    }

    private function loadSchemaObject(): object
    {
        if (isset(self::$schemaCache[$this->schemaPath])) {
            return self::$schemaCache[$this->schemaPath];
        }

        if (! is_file($this->schemaPath)) {
            throw new RuntimeException(sprintf('Document extraction schema file not found: %s', $this->schemaPath));
        }

        $raw = file_get_contents($this->schemaPath);
        if (! is_string($raw)) {
            throw new RuntimeException(sprintf('Failed to read document extraction schema file: %s', $this->schemaPath));
        }

        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(
                sprintf('Invalid JSON in document extraction schema "%s": %s', $this->schemaPath, $exception->getMessage()),
                0,
                $exception,
            );
        }

        if (! is_object($decoded)) {
            throw new RuntimeException(sprintf('Document extraction schema "%s" must decode to an object.', $this->schemaPath));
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
                    'Document extraction schema forbids non-local keyword "%s" at %s.',
                    $forbiddenKey,
                    $path,
                ));
            }
        }

        if (array_key_exists('$ref', $vars)) {
            $ref = $vars['$ref'];
            if (! is_string($ref) || ! str_starts_with($ref, '#/')) {
                throw new InvalidArgumentException(sprintf(
                    'Document extraction schema requires local "#/" $ref at %s.',
                    $path,
                ));
            }
        }

        foreach ($vars as $key => $value) {
            self::assertLocalSchemaAst($value, $path.'.'.$key);
        }
    }
}

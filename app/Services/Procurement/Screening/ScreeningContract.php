<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\StructuredDisposition;

/**
 * @phpstan-type AnyScreeningOutput ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult
 */
final class ScreeningContract
{
    /** @var array<class-string<AnyScreeningOutput>, CanonicalSchema> */
    private static array $schemaCache = [];

    private static ?StructuredTaskValidator $sharedValidator = null;

    /** @return StructuredTask<AnyScreeningOutput> */
    public function task(PromptSnapshot $prompt): StructuredTask
    {
        return $this->buildCandidateTask(ScreeningOutputV2::class, $prompt);
    }

    /**
     * Explicit v1 contract retained for unit tests and compatibility checks of runs sealed before ScreeningOutputV2.
     *
     * @return StructuredTask<AnyScreeningOutput>
     */
    public function v1Task(PromptSnapshot $prompt): StructuredTask
    {
        return $this->buildCandidateTask(ScreeningResult::class, $prompt);
    }

    /**
     * Resolves the current v2 screening contract or a compatible v1/legacy contract for
     * runs sealed before v2 or mandatory complexity/subtype fields were introduced.
     *
     * @return StructuredTask<AnyScreeningOutput>|null
     */
    public function taskForSnapshot(TaskSnapshot $snapshot): ?StructuredTask
    {
        foreach ($this->candidateTasks($snapshot->prompt) as $candidate) {
            if ($candidate->schema->hash === $snapshot->schema->hash) {
                return $candidate;
            }
        }

        return null;
    }

    /** Checkpoint/result decoding is a schema boundary, just like initial model hydration. */
    public function restore(string $json, ?string $pinnedSchemaHash = null): ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult
    {
        $prompt = new PromptSnapshot('Local screening result validation.', 1);
        $candidates = $this->candidateTasks($prompt);

        if ($pinnedSchemaHash !== null) {
            foreach ($candidates as $candidate) {
                if ($candidate->schema->hash === $pinnedSchemaHash) {
                    return $this->validateRestored($candidate, $json);
                }
            }

            throw new \InvalidArgumentException('Invalid pinned screening schema hash.');
        }

        foreach ($candidates as $candidate) {
            $result = self::sharedValidator()->validate($candidate, $json, 'STOP');
            if ($result->disposition === StructuredDisposition::Accepted
                && ($result->data instanceof ScreeningOutputV2
                    || $result->data instanceof ScreeningResult
                    || $result->data instanceof LegacyScreeningResult
                    || $result->data instanceof LegacyOptionalFieldsScreeningResult)) {
                return $result->data;
            }
        }

        throw new \InvalidArgumentException('Invalid stored screening result.');
    }

    /**
     * @return list<StructuredTask<AnyScreeningOutput>>
     */
    private function candidateTasks(PromptSnapshot $prompt): array
    {
        return [
            $this->buildCandidateTask(ScreeningOutputV2::class, $prompt),
            $this->buildCandidateTask(ScreeningResult::class, $prompt),
            $this->buildCandidateTask(LegacyScreeningResult::class, $prompt),
            $this->buildCandidateTask(LegacyOptionalFieldsScreeningResult::class, $prompt),
        ];
    }

    /**
     * @param  class-string<AnyScreeningOutput>  $responseType
     * @return StructuredTask<AnyScreeningOutput>
     */
    private function buildCandidateTask(string $responseType, PromptSnapshot $prompt): StructuredTask
    {
        $schema = self::$schemaCache[$responseType] ??= new CanonicalSchema(
            (new JsonSchemaGenerator)->generate($responseType, canonical: true),
        );

        return new StructuredTask(
            $responseType,
            $prompt,
            TaskPurpose::Screening,
            new ScreeningSemanticValidator,
            $schema,
        );
    }

    /**
     * @param  StructuredTask<AnyScreeningOutput>  $task
     */
    private function validateRestored(StructuredTask $task, string $json): ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult
    {
        $result = self::sharedValidator()->validate($task, $json, 'STOP');
        if ($result->disposition !== StructuredDisposition::Accepted
            || ! ($result->data instanceof ScreeningOutputV2
                || $result->data instanceof ScreeningResult
                || $result->data instanceof LegacyScreeningResult
                || $result->data instanceof LegacyOptionalFieldsScreeningResult)) {
            throw new \InvalidArgumentException('Invalid stored screening result.');
        }

        return $result->data;
    }

    private static function sharedValidator(): StructuredTaskValidator
    {
        return self::$sharedValidator ??= new StructuredTaskValidator(new CanonicalSchemaValidator);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Llm\Requests\PromptSnapshot;
use App\Dto\Llm\Requests\StructuredTask;
use App\Dto\Llm\Requests\TaskSnapshot;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Llm\StructuredDisposition;
use App\Enums\Llm\TaskPurpose;
use App\Services\Llm\Schema\CanonicalSchemaValidator;
use App\Services\Llm\Validation\StructuredTaskValidator;

final class ScreeningContract
{
    /** @return StructuredTask<ScreeningResult> */
    public function task(PromptSnapshot $prompt): StructuredTask
    {
        return new StructuredTask(ScreeningResult::class, $prompt, TaskPurpose::Screening, new ScreeningSemanticValidator);
    }

    /**
     * Resolves either the current strict screening contract or a compatible legacy contract for
     * runs sealed before mandatory complexity/subtype fields were introduced.
     *
     * @return StructuredTask<ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult>|null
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
    public function restore(string $json, ?string $pinnedSchemaHash = null): ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult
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
            $result = (new StructuredTaskValidator(new CanonicalSchemaValidator))->validate($candidate, $json, 'STOP');
            if ($result->disposition === StructuredDisposition::Accepted
                && ($result->data instanceof ScreeningResult
                    || $result->data instanceof LegacyScreeningResult
                    || $result->data instanceof LegacyOptionalFieldsScreeningResult)) {
                return $result->data;
            }
        }

        throw new \InvalidArgumentException('Invalid stored screening result.');
    }

    /**
     * @return list<StructuredTask<ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult>>
     */
    private function candidateTasks(PromptSnapshot $prompt): array
    {
        $validator = new LegacyScreeningSemanticValidator;

        return [
            $this->buildCandidateTask(ScreeningResult::class, $prompt, $validator),
            $this->buildCandidateTask(LegacyScreeningResult::class, $prompt, $validator),
            $this->buildCandidateTask(LegacyOptionalFieldsScreeningResult::class, $prompt, $validator),
        ];
    }

    /**
     * @param  class-string<ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult>  $responseType
     * @return StructuredTask<ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult>
     */
    private function buildCandidateTask(
        string $responseType,
        PromptSnapshot $prompt,
        LegacyScreeningSemanticValidator $validator,
    ): StructuredTask {
        return new StructuredTask($responseType, $prompt, TaskPurpose::Screening, $validator);
    }

    /**
     * @param  StructuredTask<ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult>  $task
     */
    private function validateRestored(StructuredTask $task, string $json): ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult
    {
        $result = (new StructuredTaskValidator(new CanonicalSchemaValidator))->validate($task, $json, 'STOP');
        if ($result->disposition !== StructuredDisposition::Accepted
            || ! ($result->data instanceof ScreeningResult
                || $result->data instanceof LegacyScreeningResult
                || $result->data instanceof LegacyOptionalFieldsScreeningResult)) {
            throw new \InvalidArgumentException('Invalid stored screening result.');
        }

        return $result->data;
    }
}

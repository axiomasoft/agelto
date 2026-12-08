<?php

declare(strict_types=1);

namespace App\Services\Llm\Validation;

use App\Dto\Llm\Requests\StructuredResult;
use App\Dto\Llm\Requests\StructuredTask;
use App\Enums\Llm\StructuredDisposition as Decision;
use App\Services\Llm\Schema\CanonicalSchemaValidator;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Exceptions\CannotCreateData;

/** Parses stored model JSON only; never sends, repairs, continues or schedules a paid call. */
final readonly class StructuredTaskValidator
{
    public function __construct(private CanonicalSchemaValidator $schemas) {}

    /**
     * @template T of Data
     *
     * @param  StructuredTask<T>  $task
     * @return StructuredResult<T>
     */
    public function validate(StructuredTask $task, string $raw, string $finishReason, bool $expectedNonempty = true, bool $unexpectedContent = false): StructuredResult
    {
        if ($finishReason === 'MAX_TOKENS') {
            return new StructuredResult(Decision::SplitRequired);
        }
        if (in_array($finishReason, ['SAFETY', 'REFUSAL'], true)) {
            return new StructuredResult(Decision::Refusal);
        }
        if ($unexpectedContent) {
            return new StructuredResult(Decision::Unsupported);
        }
        if ($finishReason !== 'STOP') {
            return new StructuredResult(Decision::Unsupported);
        }
        if ($raw === '' && $expectedNonempty) {
            return new StructuredResult(Decision::Incomplete);
        }
        $validation = $this->schemas->validate($raw, $task->schema);
        if ($validation->splitRequired) {
            return new StructuredResult(Decision::SplitRequired, errors: $validation->errors);
        }
        if (! $validation->valid()) {
            return new StructuredResult(Decision::InvalidSchema, errors: $validation->errors);
        }
        $decoded = json_decode($raw, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! str_starts_with(ltrim($raw), '{') || ! is_array($decoded)) {
            return new StructuredResult(Decision::InvalidSchema, errors: ['object_required']);
        }
        try {
            $data = $task->responseType::from($decoded);
        } catch (CannotCreateData|ValidationException|\TypeError|\InvalidArgumentException) {
            return new StructuredResult(Decision::InvalidSchema, errors: ['schema_hydration_failed']);
        }
        $errors = $task->validator->errors($data);
        if (in_array('empty_required_output', $errors, true)) {
            return new StructuredResult(Decision::Incomplete, errors: $errors);
        }

        return $errors === []
            ? new StructuredResult(Decision::Accepted, $data)
            : new StructuredResult(Decision::InvalidSemantics, errors: $errors);
    }
}

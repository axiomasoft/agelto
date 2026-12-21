<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Validation;

use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;

/**
 * Результат проверки контейнера `document-extraction/1` и секции `specification` (`section_role_id = 2`)
 * против `agelto_document_extraction.v1.schema.json` и доменных правил единиц/свидетельств (05.2a).
 */
final readonly class DocumentExtractionValidationResult
{
    /**
     * @param  list<ProposalValidationError>  $errors
     */
    public function __construct(
        public bool $valid,
        public bool $schemaValid,
        public bool $semanticValid,
        public array $errors = [],
    ) {}

    public function hasError(ProposalErrorCode $code): bool
    {
        return array_any(
            $this->errors,
            static fn (ProposalValidationError $error): bool => $error->code === $code,
        );
    }

    /**
     * @return list<string>
     */
    public function errorMessages(): array
    {
        return array_map(
            static fn (ProposalValidationError $error): string => $error->message,
            $this->errors,
        );
    }
}

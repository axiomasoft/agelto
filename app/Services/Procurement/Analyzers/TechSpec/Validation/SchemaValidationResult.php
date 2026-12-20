<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Validation;

use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;
use App\Services\Procurement\Analyzers\TechSpec\Contract\TechSpecProposal;

/**
 * Результат структурной проверки (слой 1: JSON Schema `tech-spec-proposal/2`).
 */
final readonly class SchemaValidationResult
{
    /**
     * @param  list<ProposalValidationError>  $errors
     */
    public function __construct(
        public bool $valid,
        public ?object $decoded,
        public ?TechSpecProposal $proposal,
        public array $errors,
    ) {}
}

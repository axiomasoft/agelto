<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft\Contract;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentCoverage;

/**
 * Проверенный и очищенный от ПДн (152-ФЗ) результат разбора проекта договора (`contract-draft-proposal/1`)
 * и связанной секции графика (`schedule`, `section_role_id = 5`).
 */
final readonly class ValidatedContractDraftProposal
{
    public const string SCHEMA_VERSION = 'contract-draft-proposal/1';

    /**
     * @param  array<string, int>  $redactedCounts
     * @param  list<array<string, mixed>>  $terms
     * @param  list<array<string, mixed>>  $schedule
     * @param  list<array{text: string, ref_ids: list<string>}>  $review
     * @param  list<array{reason: string, fragment_id: string, note: ?string}>  $issues
     * @param  list<ProposalValidationError>  $errors
     */
    public function __construct(
        public bool $valid,
        public bool $schemaValid,
        public bool $semanticValid,
        public string $documentStatus,
        public bool $isExecutedFact,
        public SubjectRef $subject,
        public int $documentVersionId,
        public int $representationId,
        public string $contentHash,
        public FragmentCoverage $coverage,
        public PiiState $piiState,
        public int $redactorVersion,
        public array $redactedCounts,
        public array $terms,
        public array $schedule,
        public array $review,
        public array $issues,
        public array $errors,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentCoverage;

/**
 * Результат двухслойной валидации предложения `tech-spec-proposal/2` (02.2b -> 02.3 -> 03.2).
 *
 * Содержит:
 * - раздельные статусы структурного (`schemaValid`) и семантического (`semanticValid`) слоёв;
 * - только подтверждённые, нормализованные (`CanonicalUnit`) и очищенные (`PiiRedactor`) утверждения;
 * - только поддержанные фразы обзора и описательные теги (никогда не превращаются в числовые фильтры);
 * - метаданные 152-ФЗ (`piiState`, `redactorVersion`), охват `FragmentCoverage` и детерминированный `errors[]`.
 */
final readonly class ValidatedTechSpecProposal
{
    /**
     * @param  array<string, int>  $redactedCounts
     * @param  list<ValidatedClaim>  $claims
     * @param  list<string>  $rejectedClaimIds
     * @param  list<ProposalTag>  $tags
     * @param  list<ProposalReviewItem>  $review
     * @param  list<ProposalIssue>  $issues
     * @param  list<ProposalValidationError>  $errors
     */
    public function __construct(
        public bool $valid,
        public bool $schemaValid,
        public bool $semanticValid,
        public ?TechSpecProposal $proposal,
        public SubjectRef $subject,
        public int $documentVersionId,
        public int $representationId,
        public string $contentHash,
        public FragmentCoverage $coverage,
        public PiiState $piiState,
        public int $redactorVersion,
        public array $redactedCounts,
        public array $claims,
        public array $rejectedClaimIds,
        public array $tags,
        public array $review,
        public array $issues,
        public array $errors,
        public bool $replayedFromPrevious = false,
    ) {}

    public function isValid(): bool
    {
        return $this->valid;
    }

    public function isPublishable(): bool
    {
        return $this->valid
            && $this->piiState->isPublishable()
            && ! $this->hasError(ProposalErrorCode::CoverageGap);
    }

    public function hasError(ProposalErrorCode $code): bool
    {
        return array_any(
            $this->errors,
            static fn (ProposalValidationError $error): bool => $error->code === $code,
        );
    }

    /**
     * @return list<ProposalErrorCode>
     */
    public function errorCodes(): array
    {
        return array_map(
            static fn (ProposalValidationError $error): ProposalErrorCode => $error->code,
            $this->errors,
        );
    }

    /**
     * @return list<ProposalValidationError>
     */
    public function errorsByCode(ProposalErrorCode $code): array
    {
        return array_values(array_filter(
            $this->errors,
            static fn (ProposalValidationError $error): bool => $error->code === $code,
        ));
    }

    public function claimById(string $id): ?ValidatedClaim
    {
        foreach ($this->claims as $claim) {
            if ($claim->id === $id) {
                return $claim;
            }
        }

        return null;
    }

    /**
     * Утверждения, подтверждающие обязательную поставку подрядчиком.
     *
     * @return list<ValidatedClaim>
     */
    public function contractorSupplyClaims(): array
    {
        return array_values(array_filter(
            $this->claims,
            static fn (ValidatedClaim $claim): bool => $claim->isContractorSupply(),
        ));
    }

    public function fingerprint(): string
    {
        $payload = [
            'subject' => [
                'kind' => $this->subject->subjectKind->value,
                'id' => $this->subject->subjectId,
                'tenant_id' => $this->subject->tenantId,
            ],
            'document_version_id' => $this->documentVersionId,
            'representation_id' => $this->representationId,
            'content_hash' => $this->contentHash,
            'valid' => $this->valid,
            'schema_valid' => $this->schemaValid,
            'semantic_valid' => $this->semanticValid,
            'pii_state' => $this->piiState->value,
            'redactor_version' => $this->redactorVersion,
            'claims' => array_map(static fn (ValidatedClaim $claim): array => $claim->toArray(), $this->claims),
            'tags' => array_map(static fn (ProposalTag $tag): array => $tag->toArray(), $this->tags),
            'review' => array_map(static fn (ProposalReviewItem $item): array => $item->toArray(), $this->review),
            'issues' => array_map(static fn (ProposalIssue $issue): array => $issue->toArray(), $this->issues),
            'errors' => array_map(static fn (ProposalValidationError $error): array => $error->toArray(), $this->errors),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => TechSpecProposal::SCHEMA_VERSION,
            'valid' => $this->valid,
            'schema_valid' => $this->schemaValid,
            'semantic_valid' => $this->semanticValid,
            'subject' => [
                'subject_kind' => $this->subject->subjectKind->value,
                'subject_id' => $this->subject->subjectId,
                'tenant_id' => $this->subject->tenantId,
            ],
            'document_version_id' => $this->documentVersionId,
            'representation_id' => $this->representationId,
            'content_hash' => $this->contentHash,
            'coverage' => $this->coverage->toArray(),
            'pii_state' => $this->piiState->value,
            'redactor_version' => $this->redactorVersion,
            'redacted_counts' => $this->redactedCounts,
            'claims' => array_map(static fn (ValidatedClaim $claim): array => $claim->toArray(), $this->claims),
            'rejected_claim_ids' => $this->rejectedClaimIds,
            'tags' => array_map(static fn (ProposalTag $tag): array => $tag->toArray(), $this->tags),
            'review' => array_map(static fn (ProposalReviewItem $item): array => $item->toArray(), $this->review),
            'issues' => array_map(static fn (ProposalIssue $issue): array => $issue->toArray(), $this->issues),
            'errors' => array_map(static fn (ProposalValidationError $error): array => $error->toArray(), $this->errors),
            'replayed_from_previous' => $this->replayedFromPrevious,
        ];
    }
}

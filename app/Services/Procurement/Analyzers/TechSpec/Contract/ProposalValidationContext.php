<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;

/**
 * Дополнительный контекст вызова валидатора (дрейф хэша, изоляция владельца, обрыв ответа, повтор квитанции).
 */
final readonly class ProposalValidationContext
{
    public function __construct(
        public ?string $currentContentHash = null,
        public ?string $currentText = null,
        public ?int $expectedRepresentationId = null,
        public ?int $expectedDocumentVersionId = null,
        public ?SubjectRef $expectedSubject = null,
        public bool $responseTruncated = false,
        public ?ValidatedTechSpecProposal $previousAcceptance = null,
    ) {}
}

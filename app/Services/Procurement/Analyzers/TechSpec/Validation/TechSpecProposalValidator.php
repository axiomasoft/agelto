<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Validation;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalClaim;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalIssue;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalReviewItem;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalTag;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationContext;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedClaim;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedTechSpecProposal;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentLocator;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentLocatorResult;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPart;
use App\Services\Procurement\Analyzers\TechSpec\Input\ManifestHashDriftException;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;

/**
 * Двухслойный stateless-валидатор предложений `tech-spec-proposal/2` (S02, S03, 02.2b).
 *
 * Порядок слоёв:
 * 1. Структурная проверка через `TechSpecProposalSchemaValidator` (`Opis\JsonSchema\CompliantValidator` на `stdClass`).
 * 2. Проверка дрейфа `content_hash` (`input_changed`), ссылок манифеста (`unknown_fragment`, `dangling_ref`, `id_collision`).
 * 3. Отклонение 5 отложенных `value_kind` с детерминированным кодом `unsupported_kind`.
 * 4. Семантическая проверка чисел (`unsupported_value`), стороны (`actor_conflict`), границ (`bound_mismatch`),
 *    области (`scope_mismatch`), обзора (`review_unsupported`) и охвата (`coverage_gap`).
 * 5. Нормализация единиц через `CanonicalUnitRegistry` (BCMath) и детерминированная очистка `PiiRedactor` (152-ФЗ).
 */
final readonly class TechSpecProposalValidator
{
    public function __construct(
        private TechSpecProposalSchemaValidator $schemaValidator = new TechSpecProposalSchemaValidator,
        private CanonicalUnitRegistry $unitRegistry = new CanonicalUnitRegistry,
        private PiiRedactor $piiRedactor = new PiiRedactor,
        private TechSpecSemanticAnalyzer $semanticAnalyzer = new TechSpecSemanticAnalyzer,
    ) {}

    /**
     * @param  string|object|array<string, mixed>  $rawProposal
     */
    public function validate(
        string|object|array $rawProposal,
        FragmentManifest $manifest,
        ?ProposalValidationContext $context = null,
    ): ValidatedTechSpecProposal {
        $ctx = $context ?? new ProposalValidationContext;

        // Слой 1: структурная проверка строго ДО проверки манифеста и смысла.
        $schemaResult = match (true) {
            is_string($rawProposal) => $this->schemaValidator->validateJson($rawProposal),
            is_array($rawProposal) => $this->schemaValidator->validateArray($rawProposal),
            default => $this->schemaValidator->validateDecoded($rawProposal),
        };

        if (! $schemaResult->valid || $schemaResult->proposal === null) {
            return new ValidatedTechSpecProposal(
                valid: false,
                schemaValid: false,
                semanticValid: false,
                proposal: null,
                subject: $manifest->subject,
                documentVersionId: $manifest->documentVersionId,
                representationId: $manifest->representationId,
                contentHash: $manifest->contentHash,
                coverage: $manifest->coverage,
                piiState: PiiState::Clean,
                redactorVersion: PiiRedactor::REDACTOR_VERSION,
                redactedCounts: [],
                claims: [],
                rejectedClaimIds: [],
                tags: [],
                review: [],
                issues: [],
                errors: $schemaResult->errors,
            );
        }

        $proposal = $schemaResult->proposal;
        $locator = new FragmentLocator($manifest);
        $errors = [];

        // Слой 2a: немедленная остановка при изменении `content_hash` представления (`input_changed`).
        try {
            if ($ctx->currentContentHash !== null) {
                $locator->verifyContentHash($ctx->currentContentHash);
            }
            if ($ctx->currentText !== null) {
                $locator->verifyText($ctx->currentText);
            }
        } catch (ManifestHashDriftException $drift) {
            return new ValidatedTechSpecProposal(
                valid: false,
                schemaValid: true,
                semanticValid: false,
                proposal: $proposal,
                subject: $manifest->subject,
                documentVersionId: $manifest->documentVersionId,
                representationId: $manifest->representationId,
                contentHash: $manifest->contentHash,
                coverage: $manifest->coverage,
                piiState: PiiState::Clean,
                redactorVersion: PiiRedactor::REDACTOR_VERSION,
                redactedCounts: [],
                claims: [],
                rejectedClaimIds: array_map(static fn (ProposalClaim $c): string => $c->id, $proposal->claims),
                tags: [],
                review: [],
                issues: [],
                errors: [
                    new ProposalValidationError(
                        code: ProposalErrorCode::InputChanged,
                        path: '$',
                        message: $drift->getMessage(),
                        context: [
                            'representation_id' => $drift->representationId,
                            'expected_hash' => $drift->expectedHash,
                            'actual_hash' => $drift->actualHash,
                        ],
                    ),
                ],
            );
        }

        // Слой 2b: обнаружение коллизий ID внутри предложения (`id_collision`).
        /** @var array<string, list<int>> $claimIndicesById */
        $claimIndicesById = [];
        foreach ($proposal->claims as $index => $claim) {
            $claimIndicesById[$claim->id][] = $index;
        }

        /** @var array<string, true> $collidingClaimIds */
        $collidingClaimIds = [];
        foreach ($claimIndicesById as $claimId => $indices) {
            if (count($indices) > 1) {
                $collidingClaimIds[$claimId] = true;
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::IdCollision,
                    path: sprintf('$.claims[%d].id', $indices[1]),
                    message: sprintf('Duplicate claim ID "%s" detected within proposal.', $claimId),
                    claimId: $claimId,
                    context: ['indices' => $indices],
                );
            }
        }

        $declaredClaimIds = array_keys($claimIndicesById);

        // Проверка `issues[].fragment_id` в манифесте.
        $acceptedIssues = [];
        foreach ($proposal->issues as $issueIndex => $issue) {
            $located = $locator->locate(
                fragmentId: $issue->fragmentId,
                representationId: $ctx->expectedRepresentationId,
                documentVersionId: $ctx->expectedDocumentVersionId,
                subject: $ctx->expectedSubject,
            );
            if (! $located->resolved) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnknownFragment,
                    path: "$.issues[{$issueIndex}].fragment_id",
                    message: sprintf(
                        'Issue references unknown or inaccessible fragment "%s" (%s).',
                        $issue->fragmentId,
                        $located->errorCode ?? FragmentLocatorResult::ERROR_UNKNOWN_FRAGMENT,
                    ),
                    fragmentId: $issue->fragmentId,
                );

                continue;
            }
            $acceptedIssues[] = $issue;
        }

        // Проверка `tags[].claim_ids` на висячие ссылки (`dangling_ref`).
        /** @var array<int, bool> $tagHasDanglingRef */
        $tagHasDanglingRef = [];
        foreach ($proposal->tags as $tagIndex => $tag) {
            foreach ($tag->claimIds as $refIndex => $claimId) {
                if (! in_array($claimId, $declaredClaimIds, true)) {
                    $tagHasDanglingRef[$tagIndex] = true;
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::DanglingRef,
                        path: "$.tags[{$tagIndex}].claim_ids[{$refIndex}]",
                        message: sprintf('Tag references unknown claim ID "%s".', $claimId),
                        claimId: $claimId,
                    );
                }
            }
        }

        // Проверка `review[].claim_ids` на висячие ссылки (`dangling_ref`).
        /** @var array<int, bool> $reviewHasDanglingRef */
        $reviewHasDanglingRef = [];
        foreach ($proposal->review as $reviewIndex => $reviewItem) {
            foreach ($reviewItem->claimIds as $refIndex => $claimId) {
                if (! in_array($claimId, $declaredClaimIds, true)) {
                    $reviewHasDanglingRef[$reviewIndex] = true;
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::DanglingRef,
                        path: "$.review[{$reviewIndex}].claim_ids[{$refIndex}]",
                        message: sprintf('Review item references unknown claim ID "%s".', $claimId),
                        claimId: $claimId,
                    );
                }
            }
        }

        // Слои 3, 4 и 5 для каждого утверждения: deferred kinds -> манифест/цитаты -> семантика -> нормализация + PII.
        /** @var array<string, ValidatedClaim> $acceptedClaimsById */
        $acceptedClaimsById = [];
        /** @var array<string, list<string>> $rawQuotesByClaimId */
        $rawQuotesByClaimId = [];
        /** @var list<string> $rejectedClaimIds */
        $rejectedClaimIds = [];
        /** @var array<string, int> $redactedCounts */
        $redactedCounts = [];
        $anyRedacted = false;

        foreach ($proposal->claims as $claimIndex => $claim) {
            if (isset($collidingClaimIds[$claim->id])) {
                if (! in_array($claim->id, $rejectedClaimIds, true)) {
                    $rejectedClaimIds[] = $claim->id;
                }

                continue;
            }

            // Проверка существования фрагментов и совпадения цитат через `FragmentLocator`.
            $claimErrors = [];
            /** @var list<array{fragment_id: string, quote: string, part: FragmentPart}> $resolvedEvidence */
            $resolvedEvidence = [];
            /** @var list<FragmentPart> $resolvedParts */
            $resolvedParts = [];

            foreach ($claim->evidence as $evIndex => $evidence) {
                $located = $locator->locate(
                    fragmentId: $evidence->fragmentId,
                    representationId: $ctx->expectedRepresentationId,
                    documentVersionId: $ctx->expectedDocumentVersionId,
                    subject: $ctx->expectedSubject,
                    quote: $evidence->quote,
                );

                if (! $located->resolved || $located->part === null) {
                    if ($located->errorCode === FragmentLocatorResult::ERROR_QUOTE_MISMATCH) {
                        $partText = $manifest->part($evidence->fragmentId)?->text;
                        $claimErrors[] = new ProposalValidationError(
                            code: ProposalErrorCode::UnsupportedValue,
                            path: "$.claims[{$claimIndex}].evidence[{$evIndex}].quote",
                            message: sprintf('Quote does not match fragment "%s" text.', $evidence->fragmentId),
                            claimId: $claim->id,
                            fragmentId: $evidence->fragmentId,
                            sourceExcerpt: $partText,
                        );
                    } else {
                        $claimErrors[] = new ProposalValidationError(
                            code: ProposalErrorCode::UnknownFragment,
                            path: "$.claims[{$claimIndex}].evidence[{$evIndex}].fragment_id",
                            message: sprintf(
                                'Evidence references unknown or inaccessible fragment "%s" (%s).',
                                $evidence->fragmentId,
                                $located->errorCode ?? FragmentLocatorResult::ERROR_UNKNOWN_FRAGMENT,
                            ),
                            claimId: $claim->id,
                            fragmentId: $evidence->fragmentId,
                        );
                    }

                    continue;
                }

                $resolvedEvidence[] = [
                    'fragment_id' => $evidence->fragmentId,
                    'quote' => $evidence->quote,
                    'part' => $located->part,
                ];
                $resolvedParts[] = $located->part;
            }

            // Слой 3: 5 отложенных `value_kind` детерминированно отклоняются с `unsupported_kind`.
            if ($claim->isDeferredKind()) {
                $claimErrors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnsupportedKind,
                    path: "$.claims[{$claimIndex}].value_kind",
                    message: sprintf(
                        'Value kind "%s" is deferred in phase 02 and cannot produce an accepted claim.',
                        $claim->valueKind,
                    ),
                    claimId: $claim->id,
                    fragmentId: $claim->evidence[0]->fragmentId ?? null,
                    sourceExcerpt: $claim->raw,
                    context: ['value_kind' => $claim->valueKind],
                );
            } elseif ($claimErrors === []) {
                // Слой 4: семантическая проверка чисел, стороны, границ и области.
                foreach ($this->semanticAnalyzer->checkValueGrounding($claim, $claimIndex, $resolvedParts) as $err) {
                    $claimErrors[] = $err;
                }
                foreach ($this->semanticAnalyzer->checkActorGrounding($claim, $claimIndex, $resolvedParts, $manifest) as $err) {
                    $claimErrors[] = $err;
                }
                foreach ($this->semanticAnalyzer->checkBoundGrounding($claim, $claimIndex) as $err) {
                    $claimErrors[] = $err;
                }
                foreach ($this->semanticAnalyzer->checkScopeGrounding($claim, $claimIndex, $resolvedParts, $manifest) as $err) {
                    $claimErrors[] = $err;
                }
            }

            if ($claimErrors !== []) {
                foreach ($claimErrors as $err) {
                    $errors[] = $err;
                }
                $rejectedClaimIds[] = $claim->id;

                continue;
            }

            // Слой 5: нормализация `CanonicalUnitRegistry` + очистка `PiiRedactor`.
            $valueRaw = $claim->isQuantity() ? (string) $claim->quantity : (string) $claim->value;
            $unitRaw = (string) $claim->unitRaw;

            $normalizedValue = $this->unitRegistry->normalize($valueRaw, $unitRaw);
            $normalizedValueMax = $claim->valueMax !== null
                ? $this->unitRegistry->normalize($claim->valueMax, $unitRaw)
                : null;

            $redactedName = $claim->name !== null
                ? $this->redactField($claim->name, $redactedCounts, $anyRedacted)
                : null;
            $redactedParameter = $claim->parameter !== null
                ? $this->redactField($claim->parameter, $redactedCounts, $anyRedacted)
                : null;

            $sanitizedEvidence = [];
            $rawQuotes = [];
            foreach ($resolvedEvidence as $item) {
                $rawQuotes[] = $item['quote'];
                $sanitizedEvidence[] = [
                    'fragment_id' => $item['fragment_id'],
                    'quote' => $this->redactField($item['quote'], $redactedCounts, $anyRedacted),
                    'locator' => $item['part']->locator($item['quote']),
                ];
            }

            $compositeKey = sprintf('%d:%d:%s', $manifest->documentVersionId, $manifest->representationId, $claim->id);

            if (($manifest->parts[0]->sourceAddress ?? null) !== null) {
                $compositeKey .= ':'.$manifest->contentHash;
            }
            $acceptedClaimsById[$claim->id] = new ValidatedClaim(
                id: $claim->id,
                compositeKey: $compositeKey,
                valueKind: $claim->valueKind,
                item: $claim->item,
                parentItem: $claim->parentItem,
                name: $redactedName,
                role: $claim->role,
                actor: $claim->actor,
                parameter: $redactedParameter,
                operator: $claim->operator,
                valueRaw: $valueRaw,
                valueMaxRaw: $claim->valueMax,
                unitRaw: $unitRaw,
                normalizedValue: $normalizedValue,
                normalizedValueMax: $normalizedValueMax,
                provenanceTier: $claim->provenanceTier,
                nullReason: $claim->nullReason,
                evidence: $sanitizedEvidence,
            );
            $rawQuotesByClaimId[$claim->id] = $rawQuotes;
        }

        // Очистка и фильтрация описательных тегов (НИКОГДА не превращаются в числовые фильтры).
        $acceptedTags = [];
        foreach ($proposal->tags as $tagIndex => $tag) {
            if (isset($tagHasDanglingRef[$tagIndex])) {
                continue;
            }
            $allReferencedAccepted = array_all(
                $tag->claimIds,
                static fn (string $id): bool => isset($acceptedClaimsById[$id]),
            );
            if (! $allReferencedAccepted) {
                continue;
            }
            $acceptedTags[] = new ProposalTag(
                axis: $tag->axis,
                label: $this->redactField($tag->label, $redactedCounts, $anyRedacted),
                claimIds: $tag->claimIds,
            );
        }

        // Проверка и очистка фраз обзора (`review_unsupported`).
        // Если обзор неподтверждён, валидные утверждения сохраняются, а неподтверждённая фраза исключается (S03).
        $acceptedReview = [];
        foreach ($proposal->review as $reviewIndex => $reviewItem) {
            if (isset($reviewHasDanglingRef[$reviewIndex])) {
                continue;
            }
            $allReferencedAccepted = array_all(
                $reviewItem->claimIds,
                static fn (string $id): bool => isset($acceptedClaimsById[$id]),
            );
            if (! $allReferencedAccepted) {
                continue;
            }

            $referencedClaims = [];
            $referencedRawQuotes = [];
            foreach ($reviewItem->claimIds as $claimId) {
                $referencedClaims[] = $acceptedClaimsById[$claimId];
                foreach ($rawQuotesByClaimId[$claimId] as $rawQuote) {
                    $referencedRawQuotes[] = $rawQuote;
                }
            }

            $reviewError = $this->semanticAnalyzer->checkReviewGrounding(
                $reviewItem,
                $reviewIndex,
                $referencedClaims,
                $referencedRawQuotes,
            );
            if ($reviewError !== null) {
                $errors[] = $reviewError;

                continue;
            }

            $acceptedReview[] = new ProposalReviewItem(
                text: $this->redactField($reviewItem->text, $redactedCounts, $anyRedacted),
                claimIds: $reviewItem->claimIds,
            );
        }

        // Проверка полноты охвата (`coverage_gap`, S03: неполные страницы 2/4 или обрыв ответа).
        $coverageGapReason = $this->detectCoverageGapReason($manifest, $ctx);
        if ($coverageGapReason !== null) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::CoverageGap,
                path: '$',
                message: $coverageGapReason,
                context: $manifest->coverage->toArray(),
            );
        }

        // Проверка повтора квитанции после сбоя (S03 строка 8: совпадение -> прежнее принятие, отличие -> `id_collision`).
        $replayedFromPrevious = false;
        if ($ctx->previousAcceptance !== null) {
            $replayStatus = $this->compareWithPreviousAcceptance(
                previous: $ctx->previousAcceptance,
                manifest: $manifest,
                acceptedClaimsById: $acceptedClaimsById,
                acceptedTags: $acceptedTags,
                acceptedReview: $acceptedReview,
                acceptedIssues: $acceptedIssues,
                errors: $errors,
                rejectedClaimIds: $rejectedClaimIds,
            );

            if ($replayStatus === 'identical' && $errors === []) {
                $replayedFromPrevious = true;
            }
        }

        $piiState = $anyRedacted ? PiiState::Redacted : PiiState::Clean;
        $isValid = $errors === [];

        return new ValidatedTechSpecProposal(
            valid: $isValid,
            schemaValid: true,
            semanticValid: $isValid,
            proposal: $proposal,
            subject: $manifest->subject,
            documentVersionId: $manifest->documentVersionId,
            representationId: $manifest->representationId,
            contentHash: $manifest->contentHash,
            coverage: $manifest->coverage,
            piiState: $piiState,
            redactorVersion: PiiRedactor::REDACTOR_VERSION,
            redactedCounts: $redactedCounts,
            claims: array_values($acceptedClaimsById),
            rejectedClaimIds: array_values(array_unique($rejectedClaimIds)),
            tags: $acceptedTags,
            review: $acceptedReview,
            issues: $acceptedIssues,
            errors: $errors,
            replayedFromPrevious: $replayedFromPrevious,
        );
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function redactField(string $value, array &$counts, bool &$anyRedacted): string
    {
        $result = $this->piiRedactor->redactText($value);
        if ($result->wasRedacted()) {
            $anyRedacted = true;
            foreach ($result->redactedCounts as $category => $count) {
                $counts[$category] = ($counts[$category] ?? 0) + $count;
            }
        }

        return $result->text ?? $value;
    }

    private function detectCoverageGapReason(FragmentManifest $manifest, ProposalValidationContext $context): ?string
    {
        if ($context->responseTruncated) {
            return 'Model response was truncated at output limit (coverage_gap).';
        }

        $coverage = $manifest->coverage;

        if ($coverage->missing !== []) {
            return sprintf(
                'Incomplete coverage: %d of %s %s checked; missing: [%s].',
                $coverage->checked,
                $coverage->expected === null ? 'unknown' : (string) $coverage->expected,
                $coverage->basis,
                implode(', ', $coverage->missing),
            );
        }

        if ($coverage->expected === null || $coverage->checked < $coverage->expected || $coverage->checked === 0) {
            return sprintf(
                'Incomplete coverage: %d of %s %s checked.',
                $coverage->checked,
                $coverage->expected === null ? 'unknown' : (string) $coverage->expected,
                $coverage->basis,
            );
        }

        if (($manifest->coverageManifest['complete'] ?? null) === false) {
            return 'Coverage manifest marks representation as incomplete.';
        }

        if ($coverage->reason === 'ambiguous_page_anchors') {
            return 'Ambiguous or duplicated page anchors prevent complete coverage proof.';
        }

        return null;
    }

    /**
     * @param  array<string, ValidatedClaim>  $acceptedClaimsById
     * @param  list<ProposalTag>  $acceptedTags
     * @param  list<ProposalReviewItem>  $acceptedReview
     * @param  list<ProposalIssue>  $acceptedIssues
     * @param  list<ProposalValidationError>  $errors
     * @param  list<string>  $rejectedClaimIds
     */
    private function compareWithPreviousAcceptance(
        ValidatedTechSpecProposal $previous,
        FragmentManifest $manifest,
        array &$acceptedClaimsById,
        array $acceptedTags,
        array $acceptedReview,
        array $acceptedIssues,
        array &$errors,
        array &$rejectedClaimIds,
    ): string {
        $sameIdentity = $previous->subject->subjectKind === $manifest->subject->subjectKind
            && $previous->subject->subjectId === $manifest->subject->subjectId
            && $previous->subject->tenantId === $manifest->subject->tenantId
            && $previous->documentVersionId === $manifest->documentVersionId
            && $previous->representationId === $manifest->representationId
            && $previous->contentHash === $manifest->contentHash;

        if (! $sameIdentity) {
            return 'different_identity';
        }

        $previousById = [];
        foreach ($previous->claims as $prevClaim) {
            $previousById[$prevClaim->id] = $prevClaim->toArray();
        }

        $hasCollision = false;
        foreach ($acceptedClaimsById as $id => $currentClaim) {
            if (isset($previousById[$id]) && $previousById[$id] !== $currentClaim->toArray()) {
                $hasCollision = true;
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::IdCollision,
                    path: "$.claims[{$id}]",
                    message: sprintf(
                        'Replay collision for claim ID "%s": payload differs from previously accepted result.',
                        $id,
                    ),
                    claimId: $id,
                );
                unset($acceptedClaimsById[$id]);
                $rejectedClaimIds[] = $id;
            }
        }

        if ($hasCollision) {
            return 'collision';
        }

        $currentCanonical = [
            'claims' => array_map(static fn (ValidatedClaim $c): array => $c->toArray(), array_values($acceptedClaimsById)),
            'tags' => array_map(static fn (ProposalTag $t): array => $t->toArray(), $acceptedTags),
            'review' => array_map(static fn (ProposalReviewItem $r): array => $r->toArray(), $acceptedReview),
            'issues' => array_map(static fn (ProposalIssue $i): array => $i->toArray(), $acceptedIssues),
        ];

        $previousCanonical = [
            'claims' => array_map(static fn (ValidatedClaim $c): array => $c->toArray(), $previous->claims),
            'tags' => array_map(static fn (ProposalTag $t): array => $t->toArray(), $previous->tags),
            'review' => array_map(static fn (ProposalReviewItem $r): array => $r->toArray(), $previous->review),
            'issues' => array_map(static fn (ProposalIssue $i): array => $i->toArray(), $previous->issues),
        ];

        return $currentCanonical === $previousCanonical ? 'identical' : 'diverged';
    }
}

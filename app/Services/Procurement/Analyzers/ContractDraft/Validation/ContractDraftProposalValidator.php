<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft\Validation;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Analyzers\ContractDraft\Contract\ExplicitContractTerms;
use App\Services\Procurement\Analyzers\ContractDraft\Contract\ValidatedContractDraftProposal;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationContext;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationError;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentLocator;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\ManifestHashDriftException;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use ControLlm\Application\Schema\CanonicalJson;
use InvalidArgumentException;
use JsonException;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use RuntimeException;

/**
 * Двухслойный stateless-валидатор предложений `contract-draft-proposal/1` (05.2b, S05, S11).
 *
 * Проверяет:
 * 1. Структуру Draft 2020-12 JSON Schema (`resources/ai/schemas/agelto_contract_draft_proposal.v1.schema.json`)
 *    через `Opis\JsonSchema\CompliantValidator` на `stdClass` (только локальные `#/$defs/...`).
 * 2. Отсутствие дрейфа `content_hash` (`input_changed`), корректность `fragment_id` и доказательных локаторов.
 * 3. Инварианты S05:
 *    - проект договора (`draft`/`template`) никогда не трактуется как установленный факт исполнения (`isExecutedFact=false`);
 *    - условная формулировка («если предусмотрено заявкой») без подтверждённой заявки обязана сохранять `is_conditional=true` и `polarity=conditional`;
 *    - аванс в % от этапа (`payment_base=stage`) не допускает вычисленной суммы аванса от всей цены контракта без явной суммы в цитате;
 *    - срок окончания подачи заявок (`bid_submission` / «окончание подачи заявок») не может попасть в график как срок поставки/монтажа;
 *    - относительный срок (`date_precision=relative` без даты события) не может выдумывать `start_date`/`end_date`;
 *    - два конфликтующих срока на один этап без замещения требуют `null_reason=conflict` и issue `conflicting_dates`.
 * 4. Детерминированную очистку ПДн через `PiiRedactor` (152-ФЗ) ДО записи в `agelto_intel`.
 */
final class ContractDraftProposalValidator
{
    private const int MAX_SCHEMA_ERRORS = 32;

    /** @var array<string, object> */
    private static array $schemaCache = [];

    private readonly string $schemaPath;

    public function __construct(
        ?string $schemaPath = null,
        private readonly PiiRedactor $piiRedactor = new PiiRedactor,
    ) {
        $this->schemaPath = $schemaPath
            ?? dirname(__DIR__, 6).'/resources/ai/schemas/agelto_contract_draft_proposal.v1.schema.json';
    }

    public function schemaPath(): string
    {
        return $this->schemaPath;
    }

    /**
     * @param  string|object|array<string, mixed>  $rawProposal
     */
    public function validate(
        string|object|array $rawProposal,
        FragmentManifest $manifest,
        ?ProposalValidationContext $context = null,
    ): ValidatedContractDraftProposal {
        $ctx = $context ?? new ProposalValidationContext;

        $decoded = $this->decodeToObject($rawProposal);
        if ($decoded instanceof ProposalValidationError) {
            return $this->invalidResult($manifest, false, false, [$decoded]);
        }

        $schemaErrors = $this->validateSchema($decoded);
        if ($schemaErrors !== []) {
            return $this->invalidResult($manifest, false, false, $schemaErrors);
        }

        /** @var array<string, mixed> $data */
        $data = json_decode(
            json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $locator = new FragmentLocator($manifest);

        try {
            if ($ctx->currentContentHash !== null) {
                $locator->verifyContentHash($ctx->currentContentHash);
            }
            if ($ctx->currentText !== null) {
                $locator->verifyText($ctx->currentText);
            }
        } catch (ManifestHashDriftException $drift) {
            return $this->invalidResult($manifest, true, false, [
                new ProposalValidationError(
                    code: ProposalErrorCode::InputChanged,
                    path: '$',
                    message: $drift->getMessage(),
                ),
            ]);
        }

        $errors = [];

        if ($ctx->expectedRepresentationId !== null && $manifest->representationId !== $ctx->expectedRepresentationId) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::ScopeMismatch,
                path: '$',
                message: 'Representation ID mismatch during contract draft validation.',
            );
        }
        if ($ctx->expectedDocumentVersionId !== null && $manifest->documentVersionId !== $ctx->expectedDocumentVersionId) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::ScopeMismatch,
                path: '$',
                message: 'Document version ID mismatch during contract draft validation.',
            );
        }
        if ($ctx->expectedSubject !== null && (
            $manifest->subject->subjectKind !== $ctx->expectedSubject->subjectKind
            || $manifest->subject->subjectId !== $ctx->expectedSubject->subjectId
            || $manifest->subject->tenantId !== $ctx->expectedSubject->tenantId
        )) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::ScopeMismatch,
                path: '$',
                message: 'Subject scope mismatch during contract draft validation.',
            );
        }
        if ($ctx->responseTruncated) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::CoverageGap,
                path: '$',
                message: 'Truncated contract draft proposal response cannot be accepted.',
            );
        }

        $documentStatus = is_string($data['document_status'] ?? null) ? $data['document_status'] : 'unknown';
        $isExecutedFact = $documentStatus === 'signed';

        $seenIds = [];
        $explicit = ExplicitContractTerms::read($manifest);
        $validatedTerms = [];
        $rawTerms = is_array($data['terms'] ?? null) ? $data['terms'] : [];
        foreach ($rawTerms as $idx => $rawTerm) {
            if (! is_array($rawTerm)) {
                continue;
            }
            $path = "$.terms[{$idx}]";
            $termId = is_string($rawTerm['id'] ?? null) ? $rawTerm['id'] : '';
            if ($termId !== '') {
                if (isset($seenIds[$termId])) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::IdCollision,
                        path: "{$path}.id",
                        message: "Duplicate local ID \"{$termId}\".",
                        claimId: $termId,
                    );
                }
                $seenIds[$termId] = true;
            }

            $enrichedEvidence = $this->validateEvidenceList($rawTerm['evidence'] ?? null, $locator, $path, $termId, $errors);
            $combinedQuotes = implode(' ', array_map(static fn (array $e): string => $e['quote'], $enrichedEvidence));

            // S05: «если предусмотрено заявкой» без подтверждённой заявки остаётся условным.
            $isConditional = (bool) ($rawTerm['is_conditional'] ?? false);
            $polarity = is_string($rawTerm['polarity'] ?? null) ? $rawTerm['polarity'] : 'uncertain';
            if ($this->hasConditionalMarker($combinedQuotes) && (! $isConditional || $polarity !== 'conditional')) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnsupportedValue,
                    path: "{$path}.polarity",
                    message: 'Conditional clause ("если предусмотрено заявкой" / similar) must stay conditional without a confirmed order.',
                    claimId: $termId !== '' ? $termId : null,
                );
            }

            // S05: аванс в процентах от этапа не допускает вычисленной суммы от всей цены контракта.
            $paymentBase = is_string($rawTerm['payment_base'] ?? null) ? $rawTerm['payment_base'] : 'unspecified';
            $paymentPercent = is_string($rawTerm['payment_percent'] ?? null) ? $rawTerm['payment_percent'] : null;
            $paymentAmount = is_string($rawTerm['payment_amount'] ?? null) ? $rawTerm['payment_amount'] : null;
            if ($paymentBase === 'stage' && $paymentPercent !== null && $paymentAmount !== null && ! $this->quoteContainsExplicitMoneyAmount($combinedQuotes, $paymentAmount)) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnsupportedValue,
                    path: "{$path}.payment_amount",
                    message: 'Stage-based advance percentage must not fabricate a monetary amount from total contract price.',
                    claimId: $termId !== '' ? $termId : null,
                );
            }

            $termRow = [
                'id' => $termId,
                'clause_ref' => is_string($rawTerm['clause_ref'] ?? null) ? $rawTerm['clause_ref'] : null,
                'category' => is_string($rawTerm['category'] ?? null) ? $rawTerm['category'] : 'obligation',
                'obligated_party' => is_string($rawTerm['obligated_party'] ?? null) ? $rawTerm['obligated_party'] : 'unknown',
                'action' => is_string($rawTerm['action'] ?? null) ? $rawTerm['action'] : '',
                'recipient' => is_string($rawTerm['recipient'] ?? null) ? $rawTerm['recipient'] : null,
                'condition' => is_string($rawTerm['condition'] ?? null) ? $rawTerm['condition'] : null,
                'is_conditional' => $isConditional,
                'exception' => is_string($rawTerm['exception'] ?? null) ? $rawTerm['exception'] : null,
                'trigger_event' => is_string($rawTerm['trigger_event'] ?? null) ? $rawTerm['trigger_event'] : null,
                'duration_value' => is_int($rawTerm['duration_value'] ?? null) ? $rawTerm['duration_value'] : null,
                'calendar_kind' => is_string($rawTerm['calendar_kind'] ?? null) ? $rawTerm['calendar_kind'] : 'unspecified',
                'payment_percent' => $paymentPercent,
                'payment_amount' => $paymentAmount,
                'payment_base' => $paymentBase,
                'acceptance_document' => is_string($rawTerm['acceptance_document'] ?? null) ? $rawTerm['acceptance_document'] : null,
                'location' => is_string($rawTerm['location'] ?? null) ? $rawTerm['location'] : null,
                'item_ref' => is_string($rawTerm['item_ref'] ?? null) ? $rawTerm['item_ref'] : null,
                'polarity' => $polarity,
                'provenance_tier' => is_string($rawTerm['provenance_tier'] ?? null) ? $rawTerm['provenance_tier'] : 'text',
                'null_reason' => is_string($rawTerm['null_reason'] ?? null) ? $rawTerm['null_reason'] : null,
                'evidence' => $enrichedEvidence,
            ];
            if (in_array($termRow['category'], ['customer', 'contractor', 'amount', 'security'], true)
                || isset($rawTerm['currency']) || isset($rawTerm['party_name'])) {
                $match = false;
                foreach ($explicit[$enrichedEvidence[0]['fragment_id'] ?? ''] ?? [] as $expected) {
                    if (CanonicalJson::encode(ExplicitContractTerms::proposal($expected, $termId)) === CanonicalJson::encode($rawTerm)) {
                        $termRow += $expected;
                        $match = true;
                        break;
                    }
                }
                if (! $match) {
                    $errors[] = new ProposalValidationError(ProposalErrorCode::UnsupportedValue, $path,
                        'Explicit contract term does not match source evidence.');
                }
            }
            $validatedTerms[] = $termRow;
        }

        $validatedSchedule = [];
        $rawSchedule = is_array($data['schedule'] ?? null) ? $data['schedule'] : [];
        /** @var array<string, list<array{id: string, start: ?string, end: ?string, duration: ?int, calendar: string, null_reason: ?string}>> $stageDeadlines */
        $stageDeadlines = [];

        foreach ($rawSchedule as $idx => $rawEntry) {
            if (! is_array($rawEntry)) {
                continue;
            }
            $path = "$.schedule[{$idx}]";
            $entryId = is_string($rawEntry['id'] ?? null) ? $rawEntry['id'] : '';
            if ($entryId !== '') {
                if (isset($seenIds[$entryId])) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::IdCollision,
                        path: "{$path}.id",
                        message: "Duplicate local ID \"{$entryId}\".",
                        claimId: $entryId,
                    );
                }
                $seenIds[$entryId] = true;
            }

            $enrichedEvidence = $this->validateEvidenceList($rawEntry['evidence'] ?? null, $locator, $path, $entryId, $errors);
            $combinedQuotes = implode(' ', array_map(static fn (array $e): string => $e['quote'], $enrichedEvidence));

            $dateRole = is_string($rawEntry['date_role'] ?? null) ? $rawEntry['date_role'] : 'other';
            $datePrecision = is_string($rawEntry['date_precision'] ?? null) ? $rawEntry['date_precision'] : 'unspecified';
            $startDate = is_string($rawEntry['start_date'] ?? null) ? $rawEntry['start_date'] : null;
            $endDate = is_string($rawEntry['end_date'] ?? null) ? $rawEntry['end_date'] : null;
            $dependsOn = is_string($rawEntry['depends_on_event'] ?? null) ? $rawEntry['depends_on_event'] : null;
            $durationValue = is_int($rawEntry['duration_value'] ?? null) ? $rawEntry['duration_value'] : null;
            $calendarKind = is_string($rawEntry['calendar_kind'] ?? null) ? $rawEntry['calendar_kind'] : 'unspecified';
            $nullReason = is_string($rawEntry['null_reason'] ?? null) ? $rawEntry['null_reason'] : null;
            $stageKey = is_string($rawEntry['stage_key'] ?? null) ? $rawEntry['stage_key'] : '';

            // S05: окончание подачи заявок не становится сроком поставки/монтажа/выполнения.
            if ($dateRole === 'bid_submission' || ($this->isBidSubmissionQuote($combinedQuotes) && in_array($dateRole, ['delivery', 'installation', 'completion', 'stage_milestone'], true))) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::ScopeMismatch,
                    path: "{$path}.date_role",
                    message: 'Bid submission deadline cannot be admitted as a delivery or performance schedule date.',
                    claimId: $entryId !== '' ? $entryId : null,
                );
            }

            // S05: относительный срок без даты события не вычисляет календарную дату или месяц.
            if ($datePrecision === 'relative' && ($startDate !== null || $endDate !== null)) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnsupportedValue,
                    path: "{$path}.start_date",
                    message: 'Relative schedule term without an anchor date must not fabricate calendar start_date or end_date.',
                    claimId: $entryId !== '' ? $entryId : null,
                );
            }

            $conflictWithIds = [];
            if (is_array($rawEntry['conflict_with_ids'] ?? null)) {
                foreach ($rawEntry['conflict_with_ids'] as $cid) {
                    if (is_string($cid)) {
                        $conflictWithIds[] = $cid;
                    }
                }
            }

            $stageKeyRole = $stageKey.'|'.$dateRole;
            $stageDeadlines[$stageKeyRole][] = [
                'id' => $entryId,
                'start' => $startDate,
                'end' => $endDate,
                'duration' => $durationValue,
                'calendar' => $calendarKind,
                'null_reason' => $nullReason,
            ];

            $validatedSchedule[] = [
                'id' => $entryId,
                'stage_key' => $stageKey,
                'stage_label' => is_string($rawEntry['stage_label'] ?? null) ? $rawEntry['stage_label'] : '',
                'depends_on_event' => $dependsOn,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'date_precision' => $datePrecision,
                'duration_value' => $durationValue,
                'calendar_kind' => $calendarKind,
                'date_role' => $dateRole,
                'item_ref' => is_string($rawEntry['item_ref'] ?? null) ? $rawEntry['item_ref'] : null,
                'conflict_with_ids' => $conflictWithIds,
                'provenance_tier' => is_string($rawEntry['provenance_tier'] ?? null) ? $rawEntry['provenance_tier'] : 'text',
                'null_reason' => $nullReason,
                'evidence' => $enrichedEvidence,
            ];
        }

        // S05: два различных срока на один этап и роль без отметки конфликта требуют уточнения.
        foreach ($stageDeadlines as $stageKeyRole => $entriesForStage) {
            if (count($entriesForStage) < 2) {
                continue;
            }
            $signatures = [];
            foreach ($entriesForStage as $entryInfo) {
                $signatures[] = ($entryInfo['start'] ?? '').'|'.($entryInfo['end'] ?? '').'|'.($entryInfo['duration'] ?? '').'|'.$entryInfo['calendar'];
            }
            if (count(array_unique($signatures)) > 1) {
                foreach ($entriesForStage as $entryInfo) {
                    if ($entryInfo['null_reason'] !== 'conflict') {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::UnsupportedValue,
                            path: '$.schedule',
                            message: "Conflicting dates for stage \"{$stageKeyRole}\" must be marked with null_reason=conflict.",
                            claimId: $entryInfo['id'] !== '' ? $entryInfo['id'] : null,
                        );
                    }
                }
            }
        }

        // Проверка dangling_ref в conflict_with_ids и review[].ref_ids
        foreach ($validatedSchedule as $idx => $entry) {
            foreach ($entry['conflict_with_ids'] as $cid) {
                if (! isset($seenIds[$cid])) {
                    $errors[] = new ProposalValidationError(
                        code: ProposalErrorCode::DanglingRef,
                        path: "$.schedule[{$idx}].conflict_with_ids",
                        message: "Dangling conflict reference \"{$cid}\".",
                        claimId: $entry['id'],
                    );
                }
            }
        }

        $validatedReview = [];
        $rawReview = is_array($data['review'] ?? null) ? $data['review'] : [];
        foreach ($rawReview as $idx => $rawSentence) {
            if (! is_array($rawSentence)) {
                continue;
            }
            $text = is_string($rawSentence['text'] ?? null) ? $rawSentence['text'] : '';
            $refIds = [];
            if (is_array($rawSentence['ref_ids'] ?? null)) {
                foreach ($rawSentence['ref_ids'] as $refId) {
                    if (! is_string($refId)) {
                        continue;
                    }
                    if (! isset($seenIds[$refId])) {
                        $errors[] = new ProposalValidationError(
                            code: ProposalErrorCode::DanglingRef,
                            path: "$.review[{$idx}].ref_ids",
                            message: "Review sentence references unknown ID \"{$refId}\".",
                        );
                    }
                    $refIds[] = $refId;
                }
            }
            $validatedReview[] = ['text' => $text, 'ref_ids' => $refIds];
        }

        $validatedIssues = [];
        $rawIssues = is_array($data['issues'] ?? null) ? $data['issues'] : [];
        foreach ($rawIssues as $idx => $rawIssue) {
            if (! is_array($rawIssue)) {
                continue;
            }
            $fragmentId = is_string($rawIssue['fragment_id'] ?? null) ? $rawIssue['fragment_id'] : '';
            if ($manifest->part($fragmentId) === null) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnknownFragment,
                    path: "$.issues[{$idx}].fragment_id",
                    message: "Unknown fragment ID \"{$fragmentId}\" in issue.",
                    fragmentId: $fragmentId !== '' ? $fragmentId : null,
                );
            }
            $validatedIssues[] = [
                'reason' => is_string($rawIssue['reason'] ?? null) ? $rawIssue['reason'] : 'missing_context',
                'fragment_id' => $fragmentId,
                'note' => is_string($rawIssue['note'] ?? null) ? $rawIssue['note'] : null,
            ];
        }

        if ($errors !== []) {
            return $this->invalidResult($manifest, true, false, $errors, $documentStatus, $isExecutedFact);
        }

        // 152-ФЗ: детерминированная очистка ПДн по всем полям ДО записи в agelto_intel.
        $redaction = $this->piiRedactor->redactPayload([
            'terms' => $validatedTerms,
            'schedule' => $validatedSchedule,
            'review' => $validatedReview,
            'issues' => $validatedIssues,
        ]);

        /** @var list<array<string, mixed>> $cleanTerms */
        $cleanTerms = is_array($redaction->payload['terms'] ?? null) ? array_values($redaction->payload['terms']) : [];
        /** @var list<array<string, mixed>> $cleanSchedule */
        $cleanSchedule = is_array($redaction->payload['schedule'] ?? null) ? array_values($redaction->payload['schedule']) : [];
        /** @var list<array{text: string, ref_ids: list<string>}> $cleanReview */
        $cleanReview = is_array($redaction->payload['review'] ?? null) ? array_values($redaction->payload['review']) : [];
        /** @var list<array{reason: string, fragment_id: string, note: ?string}> $cleanIssues */
        $cleanIssues = is_array($redaction->payload['issues'] ?? null) ? array_values($redaction->payload['issues']) : [];

        return new ValidatedContractDraftProposal(
            valid: true,
            schemaValid: true,
            semanticValid: true,
            documentStatus: $documentStatus,
            isExecutedFact: $isExecutedFact,
            subject: $manifest->subject,
            documentVersionId: $manifest->documentVersionId,
            representationId: $manifest->representationId,
            contentHash: $manifest->contentHash,
            coverage: $manifest->coverage,
            piiState: $redaction->piiState,
            redactorVersion: $redaction->redactorVersion,
            redactedCounts: $redaction->redactedCounts,
            terms: $cleanTerms,
            schedule: $cleanSchedule,
            review: $cleanReview,
            issues: $cleanIssues,
            errors: [],
        );
    }

    /**
     * @param  list<ProposalValidationError>  $errors
     * @return list<array{fragment_id: string, quote: string, locator: array<string, mixed>}>
     */
    private function validateEvidenceList(
        mixed $rawEvidence,
        FragmentLocator $locator,
        string $path,
        string $itemId,
        array &$errors,
    ): array {
        if (! is_array($rawEvidence) || $rawEvidence === []) {
            $errors[] = new ProposalValidationError(
                code: ProposalErrorCode::SchemaInvalid,
                path: "{$path}.evidence",
                message: 'Evidence list must be non-empty.',
                claimId: $itemId !== '' ? $itemId : null,
            );

            return [];
        }

        $enriched = [];
        foreach ($rawEvidence as $evIdx => $ev) {
            if (! is_array($ev)) {
                continue;
            }
            $fragmentId = is_string($ev['fragment_id'] ?? null) ? $ev['fragment_id'] : '';
            $quote = is_string($ev['quote'] ?? null) ? $ev['quote'] : '';
            $loc = $locator->locate($fragmentId);
            $locArray = $loc->locator();
            if (! $loc->resolved || $locArray === null) {
                $errors[] = new ProposalValidationError(
                    code: ProposalErrorCode::UnknownFragment,
                    path: "{$path}.evidence[{$evIdx}].fragment_id",
                    message: "Unknown fragment ID \"{$fragmentId}\".",
                    claimId: $itemId !== '' ? $itemId : null,
                    fragmentId: $fragmentId !== '' ? $fragmentId : null,
                );

                continue;
            }

            $enriched[] = [
                'fragment_id' => $fragmentId,
                'quote' => $quote,
                'locator' => $locArray,
            ];
        }

        return $enriched;
    }

    private function hasConditionalMarker(string $text): bool
    {
        return preg_match('/если\s+предусмотрено\s+заявк|при\s+наличии\s+заявк|по\s+отдельной\s+заявк|в\s+случае\s+направления\s+заявк/iu', $text) === 1;
    }

    private function isBidSubmissionQuote(string $text): bool
    {
        return preg_match('/окончани[ея]\s+подачи\s+заявок|срок\s+подачи\s+заявок|дата\s+окончания\s+срока\s+подачи\s+заявок/iu', $text) === 1;
    }

    private function quoteContainsExplicitMoneyAmount(string $quote, string $amount): bool
    {
        $normalized = str_replace('.', '[.,]', preg_quote($amount, '/'));

        return preg_match('/'.$normalized.'\s*(?:руб|₽|тыс\.?\s*руб)/iu', $quote) === 1;
    }

    /**
     * @param  string|object|array<string, mixed>  $rawProposal
     */
    private function decodeToObject(string|object|array $rawProposal): object
    {
        try {
            if (is_string($rawProposal)) {
                $decoded = json_decode($rawProposal, false, 512, JSON_THROW_ON_ERROR);
            } elseif (is_array($rawProposal)) {
                $encoded = json_encode($rawProposal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $decoded = json_decode($encoded, false, 512, JSON_THROW_ON_ERROR);
            } else {
                $decoded = $rawProposal;
            }
        } catch (JsonException $exception) {
            return new ProposalValidationError(
                code: ProposalErrorCode::SchemaInvalid,
                path: '$',
                message: 'Invalid contract draft proposal JSON: '.$exception->getMessage(),
            );
        }

        if (! is_object($decoded)) {
            return new ProposalValidationError(
                code: ProposalErrorCode::SchemaInvalid,
                path: '$',
                message: 'Contract draft proposal must decode to a JSON object.',
            );
        }

        return $decoded;
    }

    /**
     * @return list<ProposalValidationError>
     */
    private function validateSchema(object $decoded): array
    {
        $schemaObject = $this->loadSchemaObject();
        $validator = new CompliantValidator(null, self::MAX_SCHEMA_ERRORS, false);
        $validator->setMaxErrors(self::MAX_SCHEMA_ERRORS);
        $result = $validator->validate($decoded, $schemaObject);

        if ($result->isValid()) {
            return [];
        }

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
                message: 'JSON Schema validation failed for agelto_contract_draft_proposal.v1.schema.json.',
            );
        }

        return $errors;
    }

    /**
     * @param  list<ProposalValidationError>  $errors
     */
    private function invalidResult(
        FragmentManifest $manifest,
        bool $schemaValid,
        bool $semanticValid,
        array $errors,
        string $documentStatus = 'unknown',
        bool $isExecutedFact = false,
    ): ValidatedContractDraftProposal {
        return new ValidatedContractDraftProposal(
            valid: false,
            schemaValid: $schemaValid,
            semanticValid: $semanticValid,
            documentStatus: $documentStatus,
            isExecutedFact: $isExecutedFact,
            subject: $manifest->subject,
            documentVersionId: $manifest->documentVersionId,
            representationId: $manifest->representationId,
            contentHash: $manifest->contentHash,
            coverage: $manifest->coverage,
            piiState: PiiState::Clean,
            redactorVersion: PiiRedactor::REDACTOR_VERSION,
            redactedCounts: [],
            terms: [],
            schedule: [],
            review: [],
            issues: [],
            errors: $errors,
        );
    }

    private function loadSchemaObject(): object
    {
        if (isset(self::$schemaCache[$this->schemaPath])) {
            return self::$schemaCache[$this->schemaPath];
        }

        if (! is_file($this->schemaPath)) {
            throw new RuntimeException("Contract draft proposal schema file not found: {$this->schemaPath}");
        }

        $raw = file_get_contents($this->schemaPath);
        if (! is_string($raw)) {
            throw new RuntimeException("Failed to read contract draft proposal schema file: {$this->schemaPath}");
        }

        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(
                "Invalid JSON in contract draft proposal schema \"{$this->schemaPath}\": {$exception->getMessage()}",
                0,
                $exception,
            );
        }

        if (! is_object($decoded)) {
            throw new RuntimeException("Contract draft proposal schema \"{$this->schemaPath}\" must decode to an object.");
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
                throw new InvalidArgumentException("Contract draft schema forbids non-local keyword \"{$forbiddenKey}\" at {$path}.");
            }
        }

        if (array_key_exists('$ref', $vars)) {
            $ref = $vars['$ref'];
            if (! is_string($ref) || ! str_starts_with($ref, '#/')) {
                throw new InvalidArgumentException("Contract draft schema requires local \"#/\" \$ref at {$path}.");
            }
        }

        foreach ($vars as $key => $value) {
            self::assertLocalSchemaAst($value, $path.'.'.$key);
        }
    }
}

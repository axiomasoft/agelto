<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent\Operations;

use App\Dto\Procurement\Intelligence\Package\PackageReadScope;
use App\Enums\Procurement\Intelligence\Storage\SourceFamilyCode;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Agent\AgentEvidenceRepository;
use App\Repositories\Procurement\Intelligence\Search\AgeltoFactSourceRepository;
use App\Services\Procurement\Intelligence\Agent\AgentCapabilities;
use App\Services\Procurement\Intelligence\Agent\AgentInvalidRequestException;
use App\Services\Procurement\Intelligence\Agent\AgentOperationName;
use App\Services\Procurement\Intelligence\Agent\AgentOperationResponse;
use App\Services\Procurement\Intelligence\Agent\AgentOperationStatus;
use App\Services\Procurement\Intelligence\Agent\AuthorizedIntelligenceReadGate;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Read-only операция `evidence`: проверяет права AzGuard, 152-ФЗ takedown и актуальность версии,
 * после чего возвращает обезличенные фрагменты (включая полные цитаты из `AnalysisPayloadStore`)
 * в пределах лимита 8 фрагментов по 800 символов (06.1a, S06, 05-search.md, D01, I9).
 */
final readonly class EvidenceOperation implements AgentOperationInterface
{
    public const int MAX_FRAGMENTS = 8;

    public const int MAX_CHARS_PER_FRAGMENT = 800;

    /** @var list<string> */
    private const array ALLOWED_KEYS = [
        'evidence_ids',
        'procurement_id',
        'selection_id',
        'snapshot_id',
        'max_chars',
        'tenant_id',
    ];

    /** @var list<SourceFamilyCode> */
    private const array ANALYSIS_SOURCE_FAMILIES = [
        SourceFamilyCode::TechSpec,
        SourceFamilyCode::Specification,
        SourceFamilyCode::Vor,
        SourceFamilyCode::ContractDraft,
        SourceFamilyCode::Schedule,
        SourceFamilyCode::Kac,
        SourceFamilyCode::MarketplaceOffer,
    ];

    public function __construct(
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        private AgentEvidenceRepository $evidenceRepo = new AgentEvidenceRepository,
        private AgeltoFactSourceRepository $ageltoSource = new AgeltoFactSourceRepository,
    ) {}

    public function operationName(): string
    {
        return AgentOperationName::Evidence->value;
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException
     */
    public function execute(User $actor, array $input): AgentOperationResponse
    {
        $callId = (string) Str::uuid7();
        $this->gate->assertNoMutationOrRawSql($input);
        $this->gate->assertAllowedKeys($input, self::ALLOWED_KEYS, 'evidence');

        $capabilities = $this->gate->capabilitiesFor($actor);
        if (! $capabilities->canViewProcurements) {
            throw new AuthorizationException('Procurement read access denied.');
        }

        $scope = $this->gate->scopeFor($actor, $input['tenant_id'] ?? null);

        $rawEvidenceIds = $input['evidence_ids'] ?? null;
        if (! is_array($rawEvidenceIds) || $rawEvidenceIds === [] || count($rawEvidenceIds) > self::MAX_FRAGMENTS) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter evidence_ids must be a non-empty list of at most %d identifiers.', self::MAX_FRAGMENTS),
                'invalid_evidence_ids',
            );
        }

        $evidenceIds = [];
        foreach ($rawEvidenceIds as $rawId) {
            if (! is_string($rawId) || trim($rawId) === '') {
                throw new AgentInvalidRequestException('Every evidence_id must be a non-empty string.', 'invalid_evidence_ids');
            }
            $trimmed = trim($rawId);
            $this->assertValidEvidenceIdFormat($trimmed);
            $evidenceIds[] = $trimmed;
        }

        $maxChars = $input['max_chars'] ?? self::MAX_CHARS_PER_FRAGMENT;
        if (! is_int($maxChars) || $maxChars < 1 || $maxChars > self::MAX_CHARS_PER_FRAGMENT) {
            throw new AgentInvalidRequestException(
                sprintf('Parameter max_chars must be an integer between 1 and %d.', self::MAX_CHARS_PER_FRAGMENT),
                'invalid_max_chars',
            );
        }

        $procurementId = $input['procurement_id'] ?? null;
        if ($procurementId !== null && (! is_int($procurementId) || $procurementId <= 0)) {
            throw new AgentInvalidRequestException('Parameter procurement_id must be a positive integer or null.', 'invalid_procurement_id');
        }

        $selectionId = $input['selection_id'] ?? null;
        if ($selectionId !== null && ! is_string($selectionId)) {
            throw new AgentInvalidRequestException('Parameter selection_id must be a string or null.', 'invalid_selection_id');
        }

        $snapshotId = $input['snapshot_id'] ?? null;
        if ($snapshotId !== null && ! is_string($snapshotId)) {
            throw new AgentInvalidRequestException('Parameter snapshot_id must be a string or null.', 'invalid_snapshot_id');
        }

        $warnings = [];
        /** @var array<int, true>|null $selectionVisibleMap */
        $selectionVisibleMap = null;
        if ($selectionId !== null && $selectionId !== '') {
            $resolved = $this->gate->resolveOwnedSelection($actor, $selectionId);
            $selectionVisibleMap = array_fill_keys($resolved['visible_procurement_ids'], true);
            if ($resolved['permissions_changed']) {
                $warnings[] = 'permissions_changed_since_selection';
            }
        }

        if ($procurementId !== null) {
            if ($selectionVisibleMap !== null && ! isset($selectionVisibleMap[$procurementId])) {
                throw new AuthorizationException('Procurement is not accessible within the specified selection.');
            }
            $this->gate->assertProcurementVisible($actor, $procurementId, $scope);
        }

        $fragments = [];
        $deniedCount = 0;

        foreach ($evidenceIds as $evidenceId) {
            $fragment = $this->resolveSingleEvidence(
                actor: $actor,
                scope: $scope,
                capabilities: $capabilities,
                evidenceId: $evidenceId,
                requiredProcurementId: $procurementId,
                selectionVisibleMap: $selectionVisibleMap,
                maxChars: $maxChars,
            );

            if ($fragment === null) {
                $deniedCount++;

                continue;
            }

            $fragments[] = $fragment;
        }

        $asOf = CarbonImmutable::now('UTC')->toIso8601String();
        $resolvedSnapshotId = ($snapshotId !== null && $snapshotId !== '') ? $snapshotId : (string) Str::uuid7();

        if ($fragments === []) {
            return new AgentOperationResponse(
                callId: $callId,
                operation: $this->operationName(),
                status: AgentOperationStatus::Denied,
                snapshotId: $resolvedSnapshotId,
                selectionId: $selectionId,
                asOf: $asOf,
                filters: [
                    'evidence_ids_count' => count($evidenceIds),
                    'procurement_id' => $procurementId,
                ],
                coverage: [
                    'requested' => count($evidenceIds),
                    'returned' => 0,
                    'denied_or_unavailable' => $deniedCount,
                ],
                data: [
                    'fragments' => [],
                    'capabilities' => $capabilities->toArray(),
                ],
                warnings: $warnings,
                errorCode: 'evidence_denied',
                errorMessage: 'Requested evidence is not accessible.',
            );
        }

        if ($deniedCount > 0) {
            $warnings[] = 'some_evidence_unavailable';
        }

        return new AgentOperationResponse(
            callId: $callId,
            operation: $this->operationName(),
            status: $deniedCount > 0 ? AgentOperationStatus::Partial : AgentOperationStatus::Ok,
            snapshotId: $resolvedSnapshotId,
            selectionId: $selectionId,
            asOf: $asOf,
            filters: [
                'evidence_ids_count' => count($evidenceIds),
                'procurement_id' => $procurementId,
            ],
            coverage: [
                'requested' => count($evidenceIds),
                'returned' => count($fragments),
                'denied_or_unavailable' => $deniedCount,
            ],
            data: [
                'fragments' => $fragments,
                'capabilities' => $capabilities->toArray(),
            ],
            warnings: array_values(array_unique($warnings)),
        );
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     * @return array<string, mixed>|null
     */
    private function resolveSingleEvidence(
        User $actor,
        PackageReadScope $scope,
        AgentCapabilities $capabilities,
        string $evidenceId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
        int $maxChars,
    ): ?array {
        $parts = explode(':', $evidenceId, 3);
        $kind = $parts[0];
        $primary = $parts[1] ?? '';
        $secondary = $parts[2] ?? null;

        return match ($kind) {
            'card_item' => $this->resolveCardItemEvidence($actor, $scope, (int) $primary, $evidenceId, $requiredProcurementId, $selectionVisibleMap, $maxChars),
            'estimate' => $this->resolveEstimateEvidence($actor, $scope, $capabilities, (int) $primary, $evidenceId, $requiredProcurementId, $selectionVisibleMap, $maxChars),
            'estimate_item' => $this->resolveEstimateItemEvidence($actor, $scope, $capabilities, (int) $primary, $evidenceId, $requiredProcurementId, $selectionVisibleMap, $maxChars),
            'synthesis' => $this->resolveSynthesisEvidence($actor, $scope, $capabilities, $primary, $secondary, $evidenceId, $requiredProcurementId, $selectionVisibleMap, $maxChars),
            'review_sentence' => $this->resolveReviewSentenceEvidence($actor, $scope, $capabilities, $primary, $evidenceId, $requiredProcurementId, $selectionVisibleMap, $maxChars),
            'fact' => $this->resolveFactEvidence($actor, $scope, $capabilities, (int) $primary, $evidenceId, $requiredProcurementId, $selectionVisibleMap, $maxChars),
            default => null,
        };
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     * @return array<string, mixed>|null
     */
    private function resolveCardItemEvidence(
        User $actor,
        PackageReadScope $scope,
        int $itemId,
        string $evidenceId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
        int $maxChars,
    ): ?array {
        $item = $this->evidenceRepo->findCardItem($itemId);
        if ($item === null) {
            return null;
        }

        if (! $this->isProcurementAllowed($actor, $scope, $item['procurement_id'], $requiredProcurementId, $selectionVisibleMap)) {
            return null;
        }

        $quoteParts = array_filter([
            trim($item['name']),
            $item['characteristics'] !== null ? trim($item['characteristics']) : '',
            $item['quantity'] !== null ? trim($item['quantity'].($item['unit'] !== null ? ' '.$item['unit'] : '')) : '',
        ], static fn (string $s): bool => $s !== '');

        return [
            'evidence_id' => $evidenceId,
            'kind' => 'card_item',
            'procurement_id' => $item['procurement_id'],
            'lot_id' => $item['lot_id'],
            'document_id' => null,
            'document_version_id' => null,
            'document_title' => null,
            'role' => 'required',
            'quote' => self::truncate(implode(' — ', $quoteParts), $maxChars),
            'locator' => [
                'item_id' => $item['item_id'],
                'position_number' => $item['position_number'],
                'classifier_code' => $item['classifier_code'],
            ],
            'availability' => 'available',
        ];
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     * @return array<string, mixed>|null
     */
    private function resolveEstimateEvidence(
        User $actor,
        PackageReadScope $scope,
        AgentCapabilities $capabilities,
        int $estimateId,
        string $evidenceId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
        int $maxChars,
    ): ?array {
        if (! $capabilities->canViewEstimates) {
            return null;
        }

        $estimate = $this->evidenceRepo->findVisibleEstimate($estimateId, $scope, $capabilities->canViewDocuments);
        if ($estimate === null) {
            return null;
        }

        if (! $this->isProcurementAllowed($actor, $scope, $estimate['procurement_id'], $requiredProcurementId, $selectionVisibleMap)) {
            return null;
        }

        $redacted = $this->gate->redactedVersionIdsForProcurements([$estimate['procurement_id']]);
        if (isset($redacted[$estimate['document_version_id']])) {
            return null;
        }

        $label = $estimate['estimate_number'] !== null
            ? 'Смета '.$estimate['estimate_number']
            : 'Смета #'.$estimate['ordinal'];
        $summary = trim($label.' ('.($estimate['total_amount'] ?? '—').' '.$estimate['currency'].')');

        return [
            'evidence_id' => $evidenceId,
            'kind' => 'estimate',
            'procurement_id' => $estimate['procurement_id'],
            'document_id' => $capabilities->canViewDocuments ? $estimate['document_id'] : null,
            'document_version_id' => $capabilities->canViewDocuments ? $estimate['document_version_id'] : null,
            'document_title' => $capabilities->canViewDocuments ? $estimate['document_title'] : null,
            'role' => 'required',
            'quote' => self::truncate($summary, $maxChars),
            'locator' => [
                'estimate_id' => $estimate['estimate_id'],
                'estimate_number' => $estimate['estimate_number'],
                'ordinal' => $estimate['ordinal'],
                'currency' => $estimate['currency'],
                'total_amount' => $estimate['total_amount'],
            ],
            'availability' => 'available',
        ];
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     * @return array<string, mixed>|null
     */
    private function resolveEstimateItemEvidence(
        User $actor,
        PackageReadScope $scope,
        AgentCapabilities $capabilities,
        int $estimateItemId,
        string $evidenceId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
        int $maxChars,
    ): ?array {
        if (! $capabilities->canViewEstimates) {
            return null;
        }

        $item = $this->evidenceRepo->findVisibleEstimateItem($estimateItemId, $scope, $capabilities->canViewDocuments);
        if ($item === null) {
            return null;
        }

        if (! $this->isProcurementAllowed($actor, $scope, $item['procurement_id'], $requiredProcurementId, $selectionVisibleMap)) {
            return null;
        }

        $redacted = $this->gate->redactedVersionIdsForProcurements([$item['procurement_id']]);
        if (isset($redacted[$item['document_version_id']])) {
            return null;
        }

        $quoteParts = array_filter([
            $item['code'] !== null ? trim($item['code']) : '',
            trim($item['name']),
            $item['quantity'] !== null ? trim($item['quantity'].($item['unit'] !== null ? ' '.$item['unit'] : '')) : '',
        ], static fn (string $s): bool => $s !== '');

        return [
            'evidence_id' => $evidenceId,
            'kind' => 'estimate_item',
            'procurement_id' => $item['procurement_id'],
            'document_id' => $capabilities->canViewDocuments ? $item['document_id'] : null,
            'document_version_id' => $capabilities->canViewDocuments ? $item['document_version_id'] : null,
            'document_title' => $capabilities->canViewDocuments ? $item['document_title'] : null,
            'role' => 'required',
            'quote' => self::truncate(implode(' — ', $quoteParts), $maxChars),
            'locator' => [
                'estimate_id' => $item['estimate_id'],
                'estimate_item_id' => $item['estimate_item_id'],
                'estimate_number' => $item['estimate_number'],
                'row_index' => $item['row_index'],
                'code' => $item['code'],
            ],
            'availability' => 'available',
        ];
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     * @return array<string, mixed>|null
     */
    private function resolveSynthesisEvidence(
        User $actor,
        PackageReadScope $scope,
        AgentCapabilities $capabilities,
        string $synthesisId,
        ?string $targetRef,
        string $evidenceId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
        int $maxChars,
    ): ?array {
        if (! $capabilities->canViewAnalyses) {
            return null;
        }

        $active = $this->evidenceRepo->findActiveSynthesisById($synthesisId);
        if ($active === null || $active['procurement_id'] === null) {
            return null;
        }

        $procurementId = $active['procurement_id'];
        if (! $this->isProcurementAllowed($actor, $scope, $procurementId, $requiredProcurementId, $selectionVisibleMap)) {
            return null;
        }

        $versionId = $active['document_version_id'];
        $verification = $this->ageltoSource->verifyDocumentBackedVersions([$versionId], $actor, $scope);
        $verMeta = $verification['visible_versions'][$versionId] ?? null;
        if (
            $verMeta === null
            || $verMeta['procurement_id'] !== $procurementId
            || ! isset($verification['analysis_allowed_versions'][$versionId])
        ) {
            return null;
        }

        $activeSynthIds = $verification['active_synthesis_ids_by_version'][$versionId] ?? [];
        if ($activeSynthIds !== [] && ! in_array($synthesisId, $activeSynthIds, true)) {
            return null;
        }

        $extracted = $this->extractSynthesisQuote($active['payload'], $targetRef);
        if ($extracted === null) {
            return null;
        }

        return [
            'evidence_id' => $evidenceId,
            'kind' => 'synthesis',
            'procurement_id' => $procurementId,
            'document_id' => $active['document_id'],
            'document_version_id' => $versionId,
            'document_title' => $verMeta['title'],
            'role' => $extracted['role'],
            'quote' => self::truncate($extracted['quote'], $maxChars),
            'locator' => [
                'synthesis_id' => $synthesisId,
                'target_ref' => $targetRef,
                'section_role' => $extracted['section_role'],
                'fragment_id' => $extracted['fragment_id'],
                'claim_id' => $extracted['claim_id'],
            ],
            'availability' => 'available',
        ];
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     * @return array<string, mixed>|null
     */
    private function resolveReviewSentenceEvidence(
        User $actor,
        PackageReadScope $scope,
        AgentCapabilities $capabilities,
        string $sentenceId,
        string $evidenceId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
        int $maxChars,
    ): ?array {
        if (! $capabilities->canViewAnalyses) {
            return null;
        }

        $sentence = $this->evidenceRepo->findReviewSentenceById($sentenceId);
        if ($sentence === null) {
            return null;
        }

        $procurementId = $sentence['procurement_id'];
        if (! $this->isProcurementAllowed($actor, $scope, $procurementId, $requiredProcurementId, $selectionVisibleMap)) {
            return null;
        }

        $documentId = null;
        $documentVersionId = null;
        $documentTitle = null;

        if ($sentence['level_id'] === 1) {
            $versionId = $sentence['subject_id'];
            $redacted = $this->gate->redactedVersionIdsForProcurements([$procurementId]);
            if (isset($redacted[$versionId])) {
                return null;
            }
            $verification = $this->ageltoSource->verifyDocumentBackedVersions([$versionId], $actor, $scope);
            $verMeta = $verification['visible_versions'][$versionId] ?? null;
            if (
                $verMeta === null
                || $verMeta['procurement_id'] !== $procurementId
                || ! isset($verification['analysis_allowed_versions'][$versionId])
            ) {
                return null;
            }
            $documentId = $verMeta['document_id'];
            $documentVersionId = $versionId;
            $documentTitle = $verMeta['title'];
        }

        return [
            'evidence_id' => $evidenceId,
            'kind' => 'review_sentence',
            'procurement_id' => $procurementId,
            'document_id' => $documentId,
            'document_version_id' => $documentVersionId,
            'document_title' => $documentTitle,
            'role' => 'context',
            'quote' => self::truncate($sentence['text'], $maxChars),
            'locator' => [
                'sentence_id' => $sentence['id'],
                'level_id' => $sentence['level_id'],
                'mode_id' => $sentence['mode_id'],
                'fact_refs' => $sentence['fact_refs'],
                'issue_refs' => $sentence['issue_refs'],
            ],
            'availability' => 'available',
        ];
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     * @return array<string, mixed>|null
     */
    private function resolveFactEvidence(
        User $actor,
        PackageReadScope $scope,
        AgentCapabilities $capabilities,
        int $factId,
        string $evidenceId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
        int $maxChars,
    ): ?array {
        $fact = $this->evidenceRepo->findFactById($factId);
        if ($fact === null) {
            return null;
        }

        if (! $this->isProcurementAllowed($actor, $scope, $fact->procurementId, $requiredProcurementId, $selectionVisibleMap)) {
            return null;
        }

        $redacted = $this->gate->redactedVersionIdsForProcurements([$fact->procurementId]);
        if ($fact->documentVersionId !== null && isset($redacted[$fact->documentVersionId])) {
            return null;
        }

        $documentId = null;
        $documentVersionId = null;
        $documentTitle = null;
        $quote = is_string($fact->evidenceLocator['quote'] ?? null)
            ? $fact->evidenceLocator['quote']
            : $fact->searchText;
        $locator = $fact->evidenceLocator;

        if ($fact->sourceFamily === SourceFamilyCode::CardItem) {
            // Доступно при ProcurementPermission::View.
        } elseif ($fact->sourceFamily === SourceFamilyCode::Estimate) {
            if (! $capabilities->canViewEstimates || $fact->documentVersionId === null) {
                return null;
            }
            $estVersions = $this->gate->visibilityRepository()->loadVisibleEstimateVersions(
                actor: $actor,
                versionIds: [$fact->documentVersionId],
                includeDocumentTitle: $capabilities->canViewDocuments,
                scope: $scope,
            );
            $estMeta = $estVersions[$fact->documentVersionId] ?? null;
            if ($estMeta === null || $estMeta['procurement_id'] !== $fact->procurementId) {
                return null;
            }
            if ($capabilities->canViewDocuments) {
                $documentId = $estMeta['document_id'];
                $documentVersionId = $fact->documentVersionId;
                $documentTitle = $estMeta['document_title'];
            } else {
                unset($locator['document_title'], $locator['document_id'], $locator['filename'], $locator['file_name'], $locator['title']);
            }
        } elseif (in_array($fact->sourceFamily, self::ANALYSIS_SOURCE_FAMILIES, true)) {
            if (! $capabilities->canViewAnalyses || $fact->documentVersionId === null) {
                return null;
            }
            $verification = $this->ageltoSource->verifyDocumentBackedVersions([$fact->documentVersionId], $actor, $scope);
            $verMeta = $verification['visible_versions'][$fact->documentVersionId] ?? null;
            if (
                $verMeta === null
                || $verMeta['procurement_id'] !== $fact->procurementId
                || ! isset($verification['analysis_allowed_versions'][$fact->documentVersionId])
            ) {
                return null;
            }
            $activeSynthIds = $verification['active_synthesis_ids_by_version'][$fact->documentVersionId] ?? [];
            if ($fact->synthesisId !== null && $activeSynthIds !== [] && ! in_array($fact->synthesisId, $activeSynthIds, true)) {
                return null;
            }
            $documentId = $verMeta['document_id'];
            $documentVersionId = $fact->documentVersionId;
            $documentTitle = $verMeta['title'];

            // Дочитываем полную проверенную цитату из AnalysisPayloadStore при наличии synthesis_id.
            if ($fact->synthesisId !== null) {
                $activeSynthesis = $this->evidenceRepo->findActiveSynthesisForVersion($fact->documentVersionId, $fact->epochMonth);
                if ($activeSynthesis !== null && $activeSynthesis['synthesis_id']->value === $fact->synthesisId) {
                    $targetRef = is_string($fact->evidenceLocator['fragment_id'] ?? null)
                        ? $fact->evidenceLocator['fragment_id']
                        : $fact->itemRef;
                    $extracted = $this->extractSynthesisQuote($activeSynthesis['payload'], $targetRef);
                    if ($extracted !== null && $extracted['quote'] !== '') {
                        $quote = $extracted['quote'];
                    }
                }
            }
        } else {
            return null;
        }

        return [
            'evidence_id' => $evidenceId,
            'kind' => 'fact',
            'source_family' => $fact->sourceFamily->key(),
            'procurement_id' => $fact->procurementId,
            'lot_id' => $fact->lotId,
            'document_id' => $documentId,
            'document_version_id' => $documentVersionId,
            'document_title' => $documentTitle,
            'role' => $fact->role->key(),
            'actor' => $fact->actor->key(),
            'quote' => self::truncate($quote, $maxChars),
            'locator' => $locator,
            'availability' => 'available',
        ];
    }

    /**
     * @param  array<int, true>|null  $selectionVisibleMap
     */
    private function isProcurementAllowed(
        User $actor,
        PackageReadScope $scope,
        int $targetProcurementId,
        ?int $requiredProcurementId,
        ?array $selectionVisibleMap,
    ): bool {
        if ($requiredProcurementId !== null && $targetProcurementId !== $requiredProcurementId) {
            return false;
        }
        if ($selectionVisibleMap !== null && ! isset($selectionVisibleMap[$targetProcurementId])) {
            return false;
        }

        return $this->gate->isProcurementVisible($actor, $targetProcurementId, $scope);
    }

    /**
     * Извлекает проверенную цитату из очищенного `DocumentExtractionEnvelope` payload (`AnalysisPayloadStore`).
     *
     * @param  array<string, mixed>|null  $payload
     * @return array{quote: string, role: string, section_role: ?string, fragment_id: ?string, claim_id: ?string}|null
     */
    private function extractSynthesisQuote(?array $payload, ?string $targetRef): ?array
    {
        if ($payload === null) {
            return null;
        }

        $sections = $payload['sections'] ?? null;
        if (! is_array($sections)) {
            return null;
        }

        $fallback = null;

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            $sectionRole = is_string($section['role'] ?? null) ? $section['role'] : null;
            $secPayload = is_array($section['payload'] ?? null) ? $section['payload'] : [];

            $claims = $secPayload['active_claims'] ?? ($secPayload['claims'] ?? []);
            if (is_array($claims)) {
                foreach ($claims as $claim) {
                    if (! is_array($claim)) {
                        continue;
                    }
                    $claimId = is_string($claim['id'] ?? null) ? $claim['id'] : null;
                    $claimRole = is_string($claim['role'] ?? null) ? $claim['role'] : 'required';
                    $evList = is_array($claim['evidence'] ?? null) ? $claim['evidence'] : [];

                    foreach ($evList as $ev) {
                        if (! is_array($ev)) {
                            continue;
                        }
                        $fragId = is_string($ev['fragment_id'] ?? null) ? $ev['fragment_id'] : null;
                        $quote = is_string($ev['quote'] ?? null) ? trim($ev['quote']) : '';
                        if ($quote === '') {
                            continue;
                        }

                        $candidate = [
                            'quote' => $quote,
                            'role' => $claimRole,
                            'section_role' => $sectionRole,
                            'fragment_id' => $fragId,
                            'claim_id' => $claimId,
                        ];

                        if ($targetRef === null || $targetRef === '') {
                            return $candidate;
                        }
                        if ($claimId === $targetRef || $fragId === $targetRef) {
                            return $candidate;
                        }

                        $fallback ??= $candidate;
                    }
                }
            }

            $summaryText = is_string($secPayload['summary_text'] ?? null) ? trim($secPayload['summary_text']) : '';
            if ($summaryText !== '' && $fallback === null) {
                $fallback = [
                    'quote' => $summaryText,
                    'role' => 'context',
                    'section_role' => $sectionRole,
                    'fragment_id' => null,
                    'claim_id' => null,
                ];
            }
        }

        if ($targetRef !== null && $targetRef !== '') {
            return $fallback;
        }

        return $fallback;
    }

    private function assertValidEvidenceIdFormat(string $evidenceId): void
    {
        if (str_contains($evidenceId, '..') || str_contains($evidenceId, '/') || str_contains($evidenceId, '\\')) {
            throw new AgentInvalidRequestException("Invalid evidence_id format '{$evidenceId}'.", 'invalid_evidence_id');
        }

        $patterns = [
            '/^fact:[1-9]\d*$/D',
            '/^card_item:[1-9]\d*$/D',
            '/^estimate:[1-9]\d*$/D',
            '/^estimate_item:[1-9]\d*$/D',
            '/^review_sentence:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD',
            '/^synthesis:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?::[A-Za-z0-9_.\-]{1,128})?$/iD',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $evidenceId) === 1) {
                return;
            }
        }

        throw new AgentInvalidRequestException("Unsupported evidence_id format '{$evidenceId}'.", 'invalid_evidence_id');
    }

    private static function truncate(string $text, int $maxChars): string
    {
        $clean = trim($text);
        if (mb_strlen($clean, 'UTF-8') <= $maxChars) {
            return $clean;
        }

        return rtrim(mb_substr($clean, 0, max(1, $maxChars - 1), 'UTF-8')).'…';
    }
}

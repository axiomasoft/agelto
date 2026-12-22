<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Review;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedClaim;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedTechSpecProposal;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentNavigationType;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPart;
use App\Services\Procurement\Contracts\Dto\AnalysisSummary;
use App\Services\Procurement\Contracts\Dto\SummaryMetric;

/**
 * Stateless-построитель обзора ТЗ (`tech-spec-review/2`) из `ValidatedTechSpecProposal`.
 *
 * Гарантии (02.3):
 * - включает только поддержанные утверждения и проверенные навигационные ссылки;
 * - строго изолирует ссылки по `(SubjectRef, document_version_id, representation_id)`;
 * - без подтверждённой страницы оригинала выдаёт только `representation_block`;
 * - при потере страницы/фрагмента отзывает утверждение с явной причиной;
 * - при смене стороны пересобирает и текст обзора, и признак поставки подрядчиком;
 * - гарантирует детерминированный порядок фраз, ссылок и метрик.
 */
final readonly class TechSpecReviewBuilder
{
    public const string REASON_OWNER_MISMATCH = 'owner_mismatch';

    public const string REASON_REPRESENTATION_MISMATCH = 'representation_mismatch';

    public const string REASON_PAGE_DELETED = 'page_deleted';

    public const string REASON_FRAGMENT_MISSING = 'fragment_missing';

    public const string REASON_LOCATOR_UNVERIFIED = 'locator_unverified';

    public const string REASON_CLAIM_WITHDRAWN = 'claim_withdrawn';

    public const string REASON_UNSUPPORTED_CLAIM = 'unsupported_claim';

    public const string REASON_EMPTY_CLAIM_REFS = 'empty_claim_refs';

    /**
     * @param  array<string, string>  $headingsByFragment
     */
    public function build(
        ValidatedTechSpecProposal $validated,
        ?FragmentManifest $manifest = null,
        array $headingsByFragment = [],
    ): TechSpecReview {
        $ownerMismatch = false;
        $representationMismatch = false;
        $contentHashChanged = false;

        if ($manifest !== null) {
            $ownerMismatch = ! $this->sameSubject($manifest->subject, $validated->subject)
                || $manifest->documentVersionId !== $validated->documentVersionId;
            $representationMismatch = $manifest->representationId !== $validated->representationId;
            $contentHashChanged = $manifest->contentHash !== $validated->contentHash;
        }

        $claims = $validated->claims;
        usort($claims, static fn (ValidatedClaim $a, ValidatedClaim $b): int => strcmp($a->id, $b->id));

        /** @var array<string, ValidatedClaim> $activeById */
        $activeById = [];
        /** @var array<string, list<NavigationTarget>> $targetsByClaimId */
        $targetsByClaimId = [];
        /** @var list<array{claim_id: string, reason: string, fragment_id: ?string}> $withdrawnClaims */
        $withdrawnClaims = [];
        /** @var array<string, NavigationTarget> $allTargetsMap */
        $allTargetsMap = [];

        foreach ($claims as $claim) {
            $resolved = $this->resolveClaimTargets(
                claim: $claim,
                validated: $validated,
                manifest: $manifest,
                ownerMismatch: $ownerMismatch,
                representationMismatch: $representationMismatch,
                contentHashChanged: $contentHashChanged,
                headingsByFragment: $headingsByFragment,
            );

            if ($resolved['error_reason'] !== null) {
                $withdrawnClaims[] = [
                    'claim_id' => $claim->id,
                    'reason' => $resolved['error_reason'],
                    'fragment_id' => $resolved['fragment_id'],
                ];

                continue;
            }

            $activeById[$claim->id] = $claim;
            $targetsByClaimId[$claim->id] = $resolved['targets'];

            foreach ($resolved['targets'] as $target) {
                $allTargetsMap[$target->identityKey()] = $target;
            }
        }

        $activeClaims = array_values($activeById);
        $contractorSupplyClaims = array_values(array_filter(
            $activeClaims,
            static fn (ValidatedClaim $claim): bool => $claim->isContractorSupply(),
        ));

        $allTargets = array_values($allTargetsMap);
        usort($allTargets, static fn (NavigationTarget $a, NavigationTarget $b): int => strcmp($a->identityKey(), $b->identityKey()));

        $withdrawnIds = [];
        foreach ($withdrawnClaims as $withdrawn) {
            $withdrawnIds[$withdrawn['claim_id']] = true;
        }

        $sentences = [];
        $summaryParts = [];

        $groupedByItem = $this->groupClaimsByItem($activeClaims);
        foreach ($groupedByItem as $itemClaims) {
            $synthesizedText = $this->synthesizeItemSentence($itemClaims);
            if ($synthesizedText === null) {
                continue;
            }

            $itemClaimIds = array_map(static fn (ValidatedClaim $c): string => $c->id, $itemClaims);
            sort($itemClaimIds);

            $itemTargets = $this->collectTargetsForClaims($itemClaimIds, $targetsByClaimId);
            $hasContractorSupply = array_any(
                $itemClaims,
                static fn (ValidatedClaim $c): bool => $c->isContractorSupply(),
            );

            $summaryParts[] = $synthesizedText;
            $sentences[] = new ReviewSentenceDto(
                text: $synthesizedText,
                claimIds: $itemClaimIds,
                targets: $itemTargets,
                supplyByContractor: $hasContractorSupply,
                synthesized: true,
            );
        }

        $droppedPhrases = [];
        $reviewItems = $validated->review;
        usort($reviewItems, static function ($a, $b): int {
            $byText = strcmp($a->text, $b->text);

            return $byText !== 0 ? $byText : strcmp(implode(',', $a->claimIds), implode(',', $b->claimIds));
        });

        foreach ($reviewItems as $item) {
            $text = trim($item->text);
            if ($text === '') {
                continue;
            }

            if ($item->claimIds === []) {
                $droppedPhrases[] = [
                    'text' => $text,
                    'reason' => self::REASON_EMPTY_CLAIM_REFS,
                    'claim_ids' => [],
                ];

                continue;
            }

            $hasWithdrawn = false;
            $hasUnsupported = false;
            foreach ($item->claimIds as $claimId) {
                if (isset($withdrawnIds[$claimId])) {
                    $hasWithdrawn = true;
                } elseif (! isset($activeById[$claimId])) {
                    $hasUnsupported = true;
                }
            }

            if ($hasWithdrawn || $hasUnsupported) {
                $droppedPhrases[] = [
                    'text' => $text,
                    'reason' => $hasWithdrawn ? self::REASON_CLAIM_WITHDRAWN : self::REASON_UNSUPPORTED_CLAIM,
                    'claim_ids' => $item->claimIds,
                ];

                continue;
            }

            $claimIds = array_values(array_unique($item->claimIds));
            sort($claimIds);

            $hasContractorSupply = array_any(
                $claimIds,
                static fn (string $id): bool => $activeById[$id]->isContractorSupply(),
            );

            $sentences[] = new ReviewSentenceDto(
                text: $text,
                claimIds: $claimIds,
                targets: $this->collectTargetsForClaims($claimIds, $targetsByClaimId),
                supplyByContractor: $hasContractorSupply,
                synthesized: false,
            );
        }

        $summaryText = $summaryParts !== []
            ? implode('; ', $summaryParts)
            : $this->emptySummaryText($withdrawnClaims);

        $hasGaps = ($manifest !== null ? $manifest->coverage->hasGaps() : $validated->coverage->hasGaps())
            || $withdrawnClaims !== []
            || $ownerMismatch
            || $representationMismatch
            || $contentHashChanged;

        $counts = [
            'active_claims' => count($activeClaims),
            'contractor_supply' => count($contractorSupplyClaims),
            'targets' => count($allTargets),
            'withdrawn_claims' => count($withdrawnClaims),
            'dropped_phrases' => count($droppedPhrases),
            'sentences' => count($sentences),
        ];

        return new TechSpecReview(
            subject: $validated->subject,
            documentVersionId: $validated->documentVersionId,
            representationId: $validated->representationId,
            contentHash: $validated->contentHash,
            summaryText: $summaryText,
            sentences: $sentences,
            targets: $allTargets,
            activeClaims: $activeClaims,
            contractorSupplyClaims: $contractorSupplyClaims,
            withdrawnClaims: $withdrawnClaims,
            droppedPhrases: $droppedPhrases,
            piiState: $validated->piiState,
            redactorVersion: $validated->redactorVersion,
            coverage: $manifest !== null ? $manifest->coverage : $validated->coverage,
            hasGaps: $hasGaps,
            counts: $counts,
        );
    }

    /**
     * Защитное построение `AnalysisSummary` из сериализованного `tech-spec-review/2` payload.
     *
     * Никогда не бросает исключение на частично повреждённых данных и гарантирует <= 20 метрик без HTML.
     *
     * @param  array<string, mixed>  $payload
     */
    public function summarizePayload(array $payload): AnalysisSummary
    {
        $summaryText = $payload['summary_text'] ?? null;
        $title = is_string($summaryText) && trim($summaryText) !== ''
            ? $this->stripPlainText($summaryText)
            : 'ТЗ: обзор недоступен (неполный формат v2)';

        $counts = is_array($payload['counts'] ?? null) ? $payload['counts'] : [];

        $activeCount = $this->safeCount($counts['active_claims'] ?? null, $payload['active_claims'] ?? null);
        $contractorCount = $this->safeCount($counts['contractor_supply'] ?? null, $payload['contractor_supply_claim_ids'] ?? null);
        $targetsCount = $this->safeCount($counts['targets'] ?? null, $payload['targets'] ?? null);
        $withdrawnCount = $this->safeCount($counts['withdrawn_claims'] ?? null, $payload['withdrawn_claims'] ?? null);
        $droppedCount = $this->safeCount($counts['dropped_phrases'] ?? null, $payload['dropped_phrases'] ?? null);
        $hasGaps = is_bool($payload['has_gaps'] ?? null) ? $payload['has_gaps'] : ($withdrawnCount > 0);

        $metrics = [
            new SummaryMetric(label: 'Утверждения', value: $activeCount),
            new SummaryMetric(label: 'Поставка подрядчиком', value: $contractorCount),
            new SummaryMetric(label: 'Ссылки на источник', value: $targetsCount),
            new SummaryMetric(label: 'Отозвано', value: $withdrawnCount),
            new SummaryMetric(label: 'Отброшено фраз', value: $droppedCount),
            new SummaryMetric(label: 'Пробелы охвата', value: $hasGaps ? 'есть' : 'нет'),
        ];

        return new AnalysisSummary(
            title: $title,
            metrics: array_slice($metrics, 0, TechSpecReview::MAX_SUMMARY_METRICS),
        );
    }

    /**
     * @param  array<string, string>  $headingsByFragment
     * @return array{targets: list<NavigationTarget>, error_reason: ?string, fragment_id: ?string}
     */
    private function resolveClaimTargets(
        ValidatedClaim $claim,
        ValidatedTechSpecProposal $validated,
        ?FragmentManifest $manifest,
        bool $ownerMismatch,
        bool $representationMismatch,
        bool $contentHashChanged,
        array $headingsByFragment,
    ): array {
        if ($claim->evidence === []) {
            return [
                'targets' => [],
                'error_reason' => self::REASON_LOCATOR_UNVERIFIED,
                'fragment_id' => null,
            ];
        }

        if ($ownerMismatch) {
            return [
                'targets' => [],
                'error_reason' => self::REASON_OWNER_MISMATCH,
                'fragment_id' => $this->extractFragmentId($claim->evidence[0]),
            ];
        }

        if ($representationMismatch) {
            return [
                'targets' => [],
                'error_reason' => self::REASON_REPRESENTATION_MISMATCH,
                'fragment_id' => $this->extractFragmentId($claim->evidence[0]),
            ];
        }

        $targets = [];

        foreach ($claim->evidence as $ev) {
            $fragmentId = $this->extractFragmentId($ev);
            [$locator, $quote] = $this->navigationEvidence($ev);

            if ($fragmentId === null || $locator === null) {
                return [
                    'targets' => [],
                    'error_reason' => self::REASON_LOCATOR_UNVERIFIED,
                    'fragment_id' => $fragmentId,
                ];
            }

            $locVersionId = $locator['document_version_id'] ?? null;
            $locRepId = $locator['representation_id'] ?? null;

            if ($locVersionId !== $validated->documentVersionId || $locRepId !== $validated->representationId) {
                return [
                    'targets' => [],
                    'error_reason' => self::REASON_OWNER_MISMATCH,
                    'fragment_id' => $fragmentId,
                ];
            }

            if ($manifest !== null) {
                $missingPages = $manifest->coverage->missing;
                $claimedPage = is_int($locator['page'] ?? null) ? $locator['page'] : null;
                if ($claimedPage !== null && in_array($claimedPage, $missingPages, true)) {
                    return [
                        'targets' => [],
                        'error_reason' => self::REASON_PAGE_DELETED,
                        'fragment_id' => $fragmentId,
                    ];
                }

                $part = $manifest->part($fragmentId);
                if ($part === null) {
                    $errorReason = ($claimedPage !== null && $manifest->coverage->basis === 'page' && $manifest->coverage->missing !== [])
                        ? self::REASON_PAGE_DELETED
                        : self::REASON_FRAGMENT_MISSING;

                    return [
                        'targets' => [],
                        'error_reason' => $errorReason,
                        'fragment_id' => $fragmentId,
                    ];
                }

                if ($contentHashChanged) {
                    return [
                        'targets' => [],
                        'error_reason' => self::REASON_REPRESENTATION_MISMATCH,
                        'fragment_id' => $fragmentId,
                    ];
                }

                $heading = $this->resolveHeading($fragmentId, $part, $headingsByFragment);

                $targets[] = new NavigationTarget(
                    subject: $validated->subject,
                    documentVersionId: $part->documentVersionId,
                    representationId: $part->representationId,
                    fragmentId: $part->id,
                    navigationType: $part->navigationType,
                    originalPage: $part->navigationType === FragmentNavigationType::VerifiedOriginalPage ? $part->originalPage : null,
                    blockIndex: $part->blockIndex,
                    heading: $heading,
                    quote: $quote,
                    charStart: $part->charStart,
                    charEnd: $part->charEnd,
                );

                continue;
            }

            $rawNavType = is_string($locator['navigation_type'] ?? null) ? $locator['navigation_type'] : null;
            $navType = FragmentNavigationType::tryFrom($rawNavType ?? '');
            $blockIndex = is_int($locator['block_index'] ?? null) ? $locator['block_index'] : null;
            $charStart = is_int($locator['char_start'] ?? null) ? $locator['char_start'] : null;
            $charEnd = is_int($locator['char_end'] ?? null) ? $locator['char_end'] : null;

            if ($navType === null || $blockIndex === null || $blockIndex < 1 || $charStart === null || $charEnd === null || $charStart < 0 || $charEnd < $charStart) {
                return [
                    'targets' => [],
                    'error_reason' => self::REASON_LOCATOR_UNVERIFIED,
                    'fragment_id' => $fragmentId,
                ];
            }

            $originalPage = null;
            if ($navType === FragmentNavigationType::VerifiedOriginalPage) {
                $candidatePage = $locator['page'] ?? null;
                if (! is_int($candidatePage) || $candidatePage < 1) {
                    return [
                        'targets' => [],
                        'error_reason' => self::REASON_LOCATOR_UNVERIFIED,
                        'fragment_id' => $fragmentId,
                    ];
                }
                $originalPage = $candidatePage;
            }

            $targets[] = new NavigationTarget(
                subject: $validated->subject,
                documentVersionId: $validated->documentVersionId,
                representationId: $validated->representationId,
                fragmentId: $fragmentId,
                navigationType: $navType,
                originalPage: $originalPage,
                blockIndex: $blockIndex,
                heading: $headingsByFragment[$fragmentId] ?? $this->extractHeadingFromFragmentId($fragmentId),
                quote: $quote,
                charStart: $charStart,
                charEnd: $charEnd,
            );
        }

        usort($targets, static fn (NavigationTarget $a, NavigationTarget $b): int => strcmp($a->identityKey(), $b->identityKey()));

        return [
            'targets' => $targets,
            'error_reason' => null,
            'fragment_id' => null,
        ];
    }

    /**
     * @param  array<string, string>  $headingsByFragment
     */
    private function resolveHeading(string $fragmentId, FragmentPart $part, array $headingsByFragment): ?string
    {
        if (isset($headingsByFragment[$fragmentId]) && trim($headingsByFragment[$fragmentId]) !== '') {
            return trim($headingsByFragment[$fragmentId]);
        }

        if (preg_match('/^((?:п\.|раздел|глава)\s*\d+(?:\.\d+)*[^\r\n]*)/iu', trim($part->text), $matches) === 1) {
            return trim($matches[1]);
        }

        return $this->extractHeadingFromFragmentId($fragmentId);
    }

    private function extractHeadingFromFragmentId(string $fragmentId): ?string
    {
        if (preg_match('/^[pb]\d+-(\d+)$/', $fragmentId, $matches) === 1) {
            return 'п. '.$matches[1];
        }

        return null;
    }

    /**
     * @param  list<ValidatedClaim>  $claims
     * @return array<string, list<ValidatedClaim>>
     */
    private function groupClaimsByItem(array $claims): array
    {
        /** @var array<string, list<ValidatedClaim>> $grouped */
        $grouped = [];
        foreach ($claims as $claim) {
            $grouped[$claim->item][] = $claim;
        }
        ksort($grouped);

        return $grouped;
    }

    /**
     * @param  list<ValidatedClaim>  $itemClaims
     */
    private function synthesizeItemSentence(array $itemClaims): ?string
    {
        /** @var list<ValidatedClaim> $quantities */
        $quantities = [];
        /** @var list<ValidatedClaim> $ranges */
        $ranges = [];

        foreach ($itemClaims as $claim) {
            if ($claim->valueKind === 'quantity') {
                $quantities[] = $claim;
            } elseif ($claim->valueKind === 'numeric_range') {
                $ranges[] = $claim;
            }
        }

        $clauses = [];

        if ($quantities !== []) {
            $primary = $quantities[0];
            $name = $primary->name !== null && trim($primary->name) !== '' ? trim($primary->name) : $primary->item;
            $clauses[] = $this->formatQuantityWithNoun($primary->valueRaw, $name);
        }

        foreach ($ranges as $range) {
            $clauses[] = $this->formatNumericRange($range);
        }

        if ($quantities !== []) {
            $actorClause = $this->formatActorClause($quantities[0]->actor);
            if ($actorClause !== null) {
                $clauses[] = $actorClause;
            }
        }

        if ($clauses === []) {
            return null;
        }

        return implode(', ', $clauses);
    }

    private function formatQuantityWithNoun(string $quantityRaw, string $noun): string
    {
        $normalized = str_replace(',', '.', trim($quantityRaw));
        $lowerNoun = mb_strtolower(trim($noun), 'UTF-8');

        if ($lowerNoun === 'насос' && is_numeric($normalized) && (float) $normalized === floor((float) $normalized)) {
            $n = abs((int) $normalized);
            $mod100 = $n % 100;
            $mod10 = $n % 10;

            $form = match (true) {
                $mod100 >= 11 && $mod100 <= 14 => 'насосов',
                $mod10 === 1 => 'насос',
                $mod10 >= 2 && $mod10 <= 4 => 'насоса',
                default => 'насосов',
            };

            return trim($quantityRaw).' '.$form;
        }

        return trim($quantityRaw).' '.$noun;
    }

    private function formatNumericRange(ValidatedClaim $range): string
    {
        $unit = trim($range->unitRaw);
        $suffix = $unit !== '' ? ' '.$unit : '';
        $value = trim($range->valueRaw);
        $perUnit = $range->parameter !== null && str_contains($range->parameter, 'per_unit');

        return match ($range->operator) {
            'gte', 'gt' => ($perUnit ? 'каждый от ' : 'от ').$value.$suffix,
            'lte', 'lt' => ($perUnit ? 'каждый до ' : 'до ').$value.$suffix,
            'between' => $range->valueMaxRaw !== null
                ? ($perUnit ? 'каждый от ' : 'от ').$value.' до '.trim($range->valueMaxRaw).$suffix
                : ($perUnit ? 'каждый от ' : 'от ').$value.$suffix,
            'eq' => $value.$suffix,
            default => $value.$suffix,
        };
    }

    private function formatActorClause(?string $actor): ?string
    {
        return match ($actor) {
            'contractor' => 'поставляет подрядчик',
            'customer' => 'поставляет заказчик',
            'third_party' => 'поставляет третья сторона',
            default => null,
        };
    }

    /**
     * @param  list<array{claim_id: string, reason: string, fragment_id: ?string}>  $withdrawnClaims
     */
    private function emptySummaryText(array $withdrawnClaims): string
    {
        if ($withdrawnClaims === []) {
            return 'ТЗ: нет подтверждённых утверждений';
        }

        $reasons = array_values(array_unique(array_map(
            static fn (array $item): string => $item['reason'],
            $withdrawnClaims,
        )));
        sort($reasons);

        return sprintf(
            'ТЗ: нет подтверждённых утверждений (отозвано: %d, причины: %s)',
            count($withdrawnClaims),
            implode(', ', $reasons),
        );
    }

    /**
     * @param  list<string>  $claimIds
     * @param  array<string, list<NavigationTarget>>  $targetsByClaimId
     * @return list<NavigationTarget>
     */
    private function collectTargetsForClaims(array $claimIds, array $targetsByClaimId): array
    {
        $map = [];
        foreach ($claimIds as $claimId) {
            foreach ($targetsByClaimId[$claimId] ?? [] as $target) {
                $map[$target->identityKey()] = $target;
            }
        }

        $targets = array_values($map);
        usort($targets, static fn (NavigationTarget $a, NavigationTarget $b): int => strcmp($a->identityKey(), $b->identityKey()));

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array{array<array-key, mixed>|null, string|null}
     */
    private function navigationEvidence(array $evidence): array
    {
        return [
            is_array($evidence['locator'] ?? null) ? $evidence['locator'] : null,
            is_string($evidence['quote'] ?? null) ? $evidence['quote'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    private function extractFragmentId(array $evidence): ?string
    {
        $fragmentId = $evidence['fragment_id'] ?? null;

        return is_string($fragmentId) && trim($fragmentId) !== '' ? trim($fragmentId) : null;
    }

    private function sameSubject(SubjectRef $a, SubjectRef $b): bool
    {
        return $a->subjectKind === $b->subjectKind
            && $a->subjectId === $b->subjectId
            && $a->tenantId === $b->tenantId;
    }

    private function safeCount(mixed $explicitCount, mixed $list): int
    {
        if (is_int($explicitCount) && $explicitCount >= 0) {
            return $explicitCount;
        }

        if (is_array($list)) {
            return count($list);
        }

        return 0;
    }

    private function stripPlainText(string $value): string
    {
        return trim(strip_tags($value));
    }
}

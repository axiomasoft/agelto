<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Review;

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedClaim;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentCoverage;
use App\Services\Procurement\Contracts\Dto\SummaryMetric;

/**
 * Результат сборки обзора ТЗ (`tech-spec-review/2`) из проверенного предложения.
 *
 * Содержит только поддержанные утверждения и проверенные навигационные ссылки владельца,
 * явно фиксирует отозванные утверждения (например, при удалении страницы) и отброшенные
 * неподдержанные фразы.
 */
final readonly class TechSpecReview
{
    public const string SCHEMA_VERSION = 'tech-spec-review/2';

    public const int MAX_SUMMARY_METRICS = 20;

    /**
     * @param  list<ReviewSentenceDto>  $sentences
     * @param  list<NavigationTarget>  $targets
     * @param  list<ValidatedClaim>  $activeClaims
     * @param  list<ValidatedClaim>  $contractorSupplyClaims
     * @param  list<array{claim_id: string, reason: string, fragment_id: ?string}>  $withdrawnClaims
     * @param  list<array{text: string, reason: string, claim_ids: list<string>}>  $droppedPhrases
     * @param  array<string, int|string>  $counts
     */
    public function __construct(
        public SubjectRef $subject,
        public int $documentVersionId,
        public int $representationId,
        public string $contentHash,
        public string $summaryText,
        public array $sentences,
        public array $targets,
        public array $activeClaims,
        public array $contractorSupplyClaims,
        public array $withdrawnClaims,
        public array $droppedPhrases,
        public PiiState $piiState,
        public int $redactorVersion,
        public FragmentCoverage $coverage,
        public bool $hasGaps,
        public array $counts,
    ) {}

    public function hasContractorSupply(): bool
    {
        return $this->contractorSupplyClaims !== [];
    }

    /**
     * @return list<SummaryMetric>
     */
    public function toSummaryMetrics(): array
    {
        $metrics = [
            new SummaryMetric(label: 'Утверждения', value: count($this->activeClaims)),
            new SummaryMetric(label: 'Поставка подрядчиком', value: count($this->contractorSupplyClaims)),
            new SummaryMetric(label: 'Ссылки на источник', value: count($this->targets)),
            new SummaryMetric(label: 'Отозвано', value: count($this->withdrawnClaims)),
            new SummaryMetric(label: 'Отброшено фраз', value: count($this->droppedPhrases)),
            new SummaryMetric(label: 'Пробелы охвата', value: $this->hasGaps ? 'есть' : 'нет'),
        ];

        return array_slice($metrics, 0, self::MAX_SUMMARY_METRICS);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA_VERSION,
            'subject' => [
                'subject_kind' => $this->subject->subjectKind->value,
                'subject_id' => $this->subject->subjectId,
                'tenant_id' => $this->subject->tenantId,
            ],
            'document_version_id' => $this->documentVersionId,
            'representation_id' => $this->representationId,
            'content_hash' => $this->contentHash,
            'summary_text' => $this->summaryText,
            'sentences' => array_map(
                static fn (ReviewSentenceDto $sentence): array => $sentence->toArray(),
                $this->sentences,
            ),
            'targets' => array_map(
                static fn (NavigationTarget $target): array => $target->toArray(),
                $this->targets,
            ),
            'active_claims' => array_map(
                static fn (ValidatedClaim $claim): array => $claim->toArray(),
                $this->activeClaims,
            ),
            'contractor_supply_claim_ids' => array_map(
                static fn (ValidatedClaim $claim): string => $claim->id,
                $this->contractorSupplyClaims,
            ),
            'withdrawn_claims' => $this->withdrawnClaims,
            'dropped_phrases' => $this->droppedPhrases,
            'pii_state' => $this->piiState->value,
            'redactor_version' => $this->redactorVersion,
            'coverage' => $this->coverage->toArray(),
            'has_gaps' => $this->hasGaps,
            'counts' => $this->counts,
        ];
    }
}

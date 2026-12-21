<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft\Pipeline;

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Services\Procurement\Analyzers\ContractDraft\Contract\ValidatedContractDraftProposal;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Сборщик контейнера `document-extraction/1` для проекта договора (`contract_draft`, `section_role_id = 4`)
 * и секции графика (`schedule`, `section_role_id = 5`) с детерминированными `span_hash` (05.2b, S05, S11).
 */
final readonly class ContractDraftEnvelopeBuilder
{
    public const string CONTRACT_DRAFT_SECTION_SCHEMA = 'contract-draft/1';

    public const string SCHEDULE_SECTION_SCHEMA = 'schedule/1';

    public function build(
        ValidatedContractDraftProposal $validated,
        FragmentManifest $manifest,
        string $promptVersion,
        ?string $sourceObservedAt = null,
    ): DocumentExtractionEnvelope {
        $allFragmentIds = array_map(static fn ($part): string => $part->id, $manifest->parts);
        $baseSpan = [
            'representation_id' => $manifest->representationId,
            'fragment_count' => count($allFragmentIds),
            'first_fragment_id' => $allFragmentIds[0] ?? null,
            'last_fragment_id' => $allFragmentIds !== [] ? $allFragmentIds[count($allFragmentIds) - 1] : null,
        ];

        $termIds = array_fill_keys(
            array_map(static fn (array $t): string => is_string($t['id'] ?? null) ? $t['id'] : '', $validated->terms),
            true,
        );
        $scheduleIds = array_fill_keys(
            array_map(static fn (array $s): string => is_string($s['id'] ?? null) ? $s['id'] : '', $validated->schedule),
            true,
        );

        $contractReview = array_values(array_filter(
            $validated->review,
            static function (array $item) use ($termIds): bool {
                foreach ($item['ref_ids'] as $id) {
                    if (isset($termIds[$id])) {
                        return true;
                    }
                }

                return false;
            },
        ));
        $scheduleReview = array_values(array_filter(
            $validated->review,
            static function (array $item) use ($scheduleIds): bool {
                foreach ($item['ref_ids'] as $id) {
                    if (isset($scheduleIds[$id])) {
                        return true;
                    }
                }

                return false;
            },
        ));

        $scheduleIssueReasons = ['conflicting_dates', 'non_delivery_deadline', 'relative_term_without_anchor'];
        $scheduleIssues = array_values(array_filter(
            $validated->issues,
            static fn (array $issue): bool => in_array($issue['reason'], $scheduleIssueReasons, true),
        ));
        $contractIssues = array_values(array_filter(
            $validated->issues,
            static fn (array $issue): bool => ! in_array($issue['reason'], $scheduleIssueReasons, true),
        ));

        $contractStatus = $validated->terms !== []
            ? SectionStatusCode::Accepted->key()
            : SectionStatusCode::Empty->key();

        $sections = [
            [
                'role' => SectionRoleCode::ContractDraft->key(),
                'fragment_span' => $baseSpan,
                'schema' => self::CONTRACT_DRAFT_SECTION_SCHEMA,
                'status' => $contractStatus,
                'null_reason' => null,
                'payload' => [
                    'schema' => self::CONTRACT_DRAFT_SECTION_SCHEMA,
                    'document_status' => $validated->documentStatus,
                    'is_executed_fact' => $validated->isExecutedFact,
                    'terms' => $validated->terms,
                    'review' => $contractReview,
                    'issues' => $contractIssues,
                ],
                'prompt_version' => $promptVersion,
                'span_hash' => ContentHash::of(CanonicalJson::encode($baseSpan))->hex,
                'claims_count' => count($validated->terms),
                'issues_count' => count($contractIssues),
            ],
        ];

        if ($validated->schedule !== [] || $scheduleIssues !== []) {
            $scheduleFragmentIds = $this->collectFragmentIds($validated->schedule, $scheduleIssues, $allFragmentIds);
            $scheduleSpan = [
                'representation_id' => $manifest->representationId,
                'fragment_ids' => $scheduleFragmentIds,
                'fragment_count' => count($scheduleFragmentIds),
                'first_fragment_id' => $scheduleFragmentIds[0] ?? null,
                'last_fragment_id' => $scheduleFragmentIds !== [] ? $scheduleFragmentIds[count($scheduleFragmentIds) - 1] : null,
            ];

            $hasConflict = false;
            foreach ($validated->schedule as $entry) {
                if (($entry['null_reason'] ?? null) === 'conflict') {
                    $hasConflict = true;
                    break;
                }
            }

            $scheduleStatus = match (true) {
                $validated->schedule === [] => SectionStatusCode::Empty->key(),
                $hasConflict => SectionStatusCode::Partial->key(),
                default => SectionStatusCode::Accepted->key(),
            };

            $sections[] = [
                'role' => SectionRoleCode::Schedule->key(),
                'fragment_span' => $scheduleSpan,
                'schema' => self::SCHEDULE_SECTION_SCHEMA,
                'status' => $scheduleStatus,
                'null_reason' => $hasConflict ? 'conflict' : null,
                'payload' => [
                    'schema' => self::SCHEDULE_SECTION_SCHEMA,
                    'document_status' => $validated->documentStatus,
                    'is_executed_fact' => $validated->isExecutedFact,
                    'entries' => $validated->schedule,
                    'review' => $scheduleReview,
                    'issues' => $scheduleIssues,
                ],
                'prompt_version' => $promptVersion,
                'span_hash' => ContentHash::of(CanonicalJson::encode($scheduleSpan))->hex,
                'claims_count' => count($validated->schedule),
                'issues_count' => count($scheduleIssues),
            ];
        }

        return new DocumentExtractionEnvelope(
            sections: $sections,
            coverage: $manifest->coverage->toArray(),
            sourceObservedAt: $sourceObservedAt ?? gmdate('Y-m-d\TH:i:s\Z'),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $scheduleEntries
     * @param  list<array{reason: string, fragment_id: string, note: ?string}>  $scheduleIssues
     * @param  list<string>  $fallbackIds
     * @return list<string>
     */
    private function collectFragmentIds(array $scheduleEntries, array $scheduleIssues, array $fallbackIds): array
    {
        $ids = [];
        foreach ($scheduleEntries as $entry) {
            $evidence = is_array($entry['evidence'] ?? null) ? $entry['evidence'] : [];
            foreach ($evidence as $ev) {
                if (is_array($ev) && is_string($ev['fragment_id'] ?? null)) {
                    $ids[$ev['fragment_id']] = true;
                }
            }
        }
        foreach ($scheduleIssues as $issue) {
            if ($issue['fragment_id'] !== '') {
                $ids[$issue['fragment_id']] = true;
            }
        }

        if ($ids === []) {
            return $fallbackIds;
        }

        $ordered = [];
        foreach ($fallbackIds as $fid) {
            if (isset($ids[$fid])) {
                $ordered[] = $fid;
            }
        }

        return $ordered !== [] ? $ordered : array_keys($ids);
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft;

use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftLlmPurpose;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftPromptStep;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftExtractionHandler;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftExtractionResultRepository;
use App\Services\Procurement\Analyzers\ContractDraft\Pipeline\ContractDraftPublicationHandler;
use App\Services\Procurement\Contracts\Dto\AnalysisSummary;
use App\Services\Procurement\Contracts\Dto\SummaryMetric;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use Closure;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Errors\UnsupportedConsumer;
use InvalidArgumentException;

/**
 * Плагин анализатора проектов договоров (`contract_draft`, `section_role_id = 4`)
 * и связанной секции графика (`schedule`, `section_role_id = 5`).
 *
 * Подключён к Process Core по не-оконной ветке (`usesWindowPlan() === false`) за флагом
 * `AI_CONTRACT_DRAFT_EXTRACTION_ENABLED` (по умолчанию `false`), с публикацией в `agelto_intel`
 * через `IntelPublicationRepository` (0 записей в `prc_estimates`).
 */
final readonly class ContractDraftAnalyzer implements SupportsAnalysisPipeline
{
    public function hasExtraction(): bool
    {
        return (bool) config('ai.contract_draft_extraction_enabled', false);
    }

    public function dispatchExtraction(int $documentId): void
    {
        throw new UnsupportedConsumer;
    }

    public function usesWindowPlan(): bool
    {
        return false;
    }

    public function tasks(Closure $prompt): array
    {
        return [
            new TaskSnapshot(
                purpose: TaskPurpose::ExtractContractDraft,
                prompt: $prompt(ContractDraftPromptStep::ExtractionContractDraft->value),
                schema: self::proposalWireSchema(),
            ),
        ];
    }

    public function handler(StageCode $stage): StageHandler
    {
        return match ($stage) {
            StageCode::Extraction => app(ContractDraftExtractionHandler::class),
            StageCode::Publication => app(ContractDraftPublicationHandler::class),
            default => throw new InvalidArgumentException('Unsupported contract_draft stage.'),
        };
    }

    public function results(StageCode $stage): StageResultRepository
    {
        return match ($stage) {
            StageCode::Extraction => app(ContractDraftExtractionResultRepository::class),
            StageCode::Publication => app(IntelPublicationRepository::class),
            default => throw new InvalidArgumentException('Unsupported contract_draft stage.'),
        };
    }

    /** @return list<PromptStep> */
    public function promptSteps(): array
    {
        return [
            ContractDraftPromptStep::ExtractionContractDraft,
        ];
    }

    /** @return list<LlmPurpose> */
    public function purposes(): array
    {
        return [
            ContractDraftLlmPurpose::ExtractContractDraft,
        ];
    }

    public function summarize(Analysis $analysis): AnalysisSummary
    {
        $result = $analysis->result;

        if ($result?->get('schema') === IntelPointerProjection::SCHEMA) {
            $sections = $result->get('sections_summary');
            $sectionsCount = is_array($sections) ? count($sections) : 0;
            $claims = 0;
            $issues = 0;
            if (is_array($sections)) {
                foreach ($sections as $section) {
                    if (is_array($section)) {
                        $claims += is_int($section['claims_count'] ?? null) ? $section['claims_count'] : 0;
                        $issues += is_int($section['issues_count'] ?? null) ? $section['issues_count'] : 0;
                    }
                }
            }

            return new AnalysisSummary(
                title: "Проект договора (intel): {$claims} усл., {$issues} вопр.",
                metrics: [
                    new SummaryMetric(label: 'Секции', value: $sectionsCount),
                    new SummaryMetric(label: 'Условия и этапы', value: $claims),
                    new SummaryMetric(label: 'Вопросы', value: $issues),
                ],
            );
        }

        $terms = $result?->get('terms');
        $schedule = $result?->get('schedule');
        $termsCount = is_array($terms) ? count($terms) : 0;
        $scheduleCount = is_array($schedule) ? count($schedule) : 0;

        return new AnalysisSummary(
            title: "Проект договора: {$termsCount} усл., {$scheduleCount} этапов",
            metrics: [
                new SummaryMetric(label: 'Условия', value: $termsCount),
                new SummaryMetric(label: 'Этапы графика', value: $scheduleCount),
            ],
        );
    }

    /**
     * Wire-совместимое подмножество схемы `contract-draft-proposal/1` для `ProviderSchemaCompiler`.
     * Полную проверку Draft 2020-12 (`anyOf`, `const`, `uniqueItems`, семантику S05, `PiiRedactor`)
     * выполняет серверный `ContractDraftProposalValidator`.
     */
    public static function proposalWireSchema(): CanonicalSchema
    {
        $localId = [
            'type' => 'string',
            'pattern' => '^[a-z][a-z0-9_-]{0,47}$',
        ];
        $nullableLocalId = [
            'anyOf' => [
                $localId,
                ['type' => 'null'],
            ],
        ];
        $decimalStr = [
            'type' => 'string',
            'pattern' => '^(0|[1-9][0-9]{0,11})(\\.[0-9]{1,6})?$',
        ];
        $nullableDecimal = [
            'anyOf' => [
                $decimalStr,
                ['type' => 'null'],
            ],
        ];
        $nullableShortText = [
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1, 'maxLength' => 240, 'pattern' => '\\S'],
                ['type' => 'null'],
            ],
        ];
        $nullableDuration = [
            'anyOf' => [
                ['type' => 'integer', 'minimum' => 1, 'maximum' => 3650],
                ['type' => 'null'],
            ],
        ];
        $calendarKind = [
            'type' => 'string',
            'enum' => ['working_days', 'calendar_days', 'months', 'unspecified'],
        ];
        $provenanceTier = [
            'type' => 'string',
            'enum' => ['structured', 'text', 'ocr', 'inferred'],
        ];
        $nullReason = [
            'anyOf' => [
                ['type' => 'string', 'enum' => ['not_read', 'not_stated', 'not_applicable', 'conflict']],
                ['type' => 'null'],
            ],
        ];
        $evidenceList = [
            'type' => 'array',
            'minItems' => 1,
            'maxItems' => 6,
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['fragment_id', 'quote'],
                'properties' => [
                    'fragment_id' => $localId,
                    'quote' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 400, 'pattern' => '\\S'],
                ],
            ],
        ];

        return new CanonicalSchema([
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['schema', 'document_status', 'terms', 'schedule', 'review', 'issues'],
            'properties' => [
                'schema' => [
                    'type' => 'string',
                    'enum' => ['contract-draft-proposal/1'],
                ],
                'document_status' => [
                    'type' => 'string',
                    'enum' => ['draft', 'template', 'signed', 'unknown'],
                ],
                'terms' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 64,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => [
                            'id', 'category', 'obligated_party', 'action', 'polarity',
                            'is_conditional', 'provenance_tier', 'null_reason', 'evidence',
                        ],
                        'properties' => [
                            'id' => $localId,
                            'clause_ref' => $nullableShortText,
                            'category' => ['type' => 'string', 'enum' => ['supply_side', 'payment', 'acceptance', 'warranty', 'location', 'term', 'obligation', 'liability']],
                            'obligated_party' => ['type' => 'string', 'enum' => ['contractor', 'customer', 'other', 'unknown']],
                            'action' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 240, 'pattern' => '\\S'],
                            'recipient' => $nullableShortText,
                            'condition' => $nullableShortText,
                            'is_conditional' => ['type' => 'boolean'],
                            'exception' => $nullableShortText,
                            'trigger_event' => $nullableShortText,
                            'duration_value' => $nullableDuration,
                            'calendar_kind' => $calendarKind,
                            'payment_percent' => $nullableDecimal,
                            'payment_amount' => $nullableDecimal,
                            'payment_base' => ['type' => 'string', 'enum' => ['stage', 'contract_total', 'item', 'unspecified']],
                            'acceptance_document' => $nullableShortText,
                            'location' => $nullableShortText,
                            'item_ref' => $nullableLocalId,
                            'polarity' => ['type' => 'string', 'enum' => ['affirmed', 'negated', 'conditional', 'uncertain']],
                            'provenance_tier' => $provenanceTier,
                            'null_reason' => $nullReason,
                            'evidence' => $evidenceList,
                        ],
                    ],
                ],
                'schedule' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 64,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => [
                            'id', 'stage_key', 'stage_label', 'date_role', 'date_precision',
                            'provenance_tier', 'null_reason', 'evidence',
                        ],
                        'properties' => [
                            'id' => $localId,
                            'stage_key' => $localId,
                            'stage_label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 180, 'pattern' => '\\S'],
                            'depends_on_event' => $nullableShortText,
                            'start_date' => $nullableShortText,
                            'end_date' => $nullableShortText,
                            'date_precision' => ['type' => 'string', 'enum' => ['day', 'month', 'quarter', 'year', 'relative', 'unspecified']],
                            'duration_value' => $nullableDuration,
                            'calendar_kind' => $calendarKind,
                            'date_role' => ['type' => 'string', 'enum' => ['delivery', 'installation', 'completion', 'stage_milestone', 'payment', 'acceptance', 'bid_submission', 'contract_signing', 'other']],
                            'item_ref' => $nullableLocalId,
                            'conflict_with_ids' => ['type' => 'array', 'items' => $localId, 'maxItems' => 8],
                            'provenance_tier' => $provenanceTier,
                            'null_reason' => $nullReason,
                            'evidence' => $evidenceList,
                        ],
                    ],
                ],
                'review' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 32,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['text', 'ref_ids'],
                        'properties' => [
                            'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 400, 'pattern' => '\\S'],
                            'ref_ids' => ['type' => 'array', 'items' => $localId, 'minItems' => 1, 'maxItems' => 8],
                        ],
                    ],
                ],
                'issues' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 32,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['reason', 'fragment_id'],
                        'properties' => [
                            'reason' => ['type' => 'string', 'enum' => ['missing_context', 'ambiguous_actor', 'conditional_without_trigger', 'conflicting_dates', 'non_delivery_deadline', 'relative_term_without_anchor', 'unclear_value', 'other_scope', 'no_requirement']],
                            'fragment_id' => $localId,
                            'note' => $nullableShortText,
                        ],
                    ],
                ],
            ],
        ]);
    }
}

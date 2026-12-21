<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec;

use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecLlmPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Services\Procurement\Analyzers\TechSpec\Pipeline\TechSpecExtractionHandler;
use App\Services\Procurement\Analyzers\TechSpec\Pipeline\TechSpecExtractionResultRepository;
use App\Services\Procurement\Analyzers\TechSpec\Pipeline\TechSpecPublicationHandler;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReviewBuilder;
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

/**
 * Плагин анализатора технических заданий (`tech_spec`).
 * Подключён к Process Core по не-оконной ветке (`usesWindowPlan() === false`),
 * с отдельной версионированной задачей `extraction:tech_spec_proposal_v2` и публикацией в `agelto_intel`.
 */
final readonly class TechSpecAnalyzer implements SupportsAnalysisPipeline
{
    public function __construct(
        private TechSpecReviewBuilder $reviewBuilder = new TechSpecReviewBuilder,
    ) {}

    public function hasExtraction(): bool
    {
        return (bool) config('ai.tech_spec_extraction_enabled', false);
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
                purpose: TaskPurpose::ExtractTechSpecProposal,
                prompt: $prompt(TechSpecPromptStep::ExtractionProposalV2->value),
                schema: self::proposalWireSchema(),
            ),
        ];
    }

    public function handler(StageCode $stage): StageHandler
    {
        return match ($stage) {
            StageCode::Extraction => app(TechSpecExtractionHandler::class),
            StageCode::Publication => app(TechSpecPublicationHandler::class),
            default => throw new \InvalidArgumentException('Unsupported tech_spec stage.'),
        };
    }

    public function results(StageCode $stage): StageResultRepository
    {
        return match ($stage) {
            StageCode::Extraction => app(TechSpecExtractionResultRepository::class),
            StageCode::Publication => app(IntelPublicationRepository::class),
            default => throw new \InvalidArgumentException('Unsupported tech_spec stage.'),
        };
    }

    /** @return list<PromptStep> */
    public function promptSteps(): array
    {
        return [
            TechSpecPromptStep::ExtractionSummary,
            TechSpecPromptStep::ExtractionProposalV2,
        ];
    }

    /** @return list<LlmPurpose> */
    public function purposes(): array
    {
        return [
            TechSpecLlmPurpose::ExtractTechSpecSummary,
            TechSpecLlmPurpose::ExtractTechSpecProposal,
        ];
    }

    public function summarize(Analysis $analysis): AnalysisSummary
    {
        $result = $analysis->result;

        if ($result?->get('schema') === TechSpecReview::SCHEMA_VERSION) {
            /** @var array<string, mixed> $payload */
            $payload = $result->all();

            return $this->reviewBuilder->summarizePayload($payload);
        }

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
                title: "ТЗ (intel): {$claims} утв., {$issues} вопр.",
                metrics: [
                    new SummaryMetric(label: 'Секции', value: $sectionsCount),
                    new SummaryMetric(label: 'Утверждения', value: $claims),
                    new SummaryMetric(label: 'Вопросы', value: $issues),
                ],
            );
        }

        // `result` is cast to a Collection, so an is_array() check would always report zero items.
        $requirements = $result?->get('key_requirements');
        $risks = $result?->get('risks');
        $requirementsCount = is_array($requirements) ? count($requirements) : 0;
        $risksCount = is_array($risks) ? count($risks) : 0;

        return new AnalysisSummary(
            title: "ТЗ: {$requirementsCount} треб., {$risksCount} рисков",
            metrics: [
                new SummaryMetric(label: 'Требования', value: $requirementsCount),
                new SummaryMetric(label: 'Риски', value: $risksCount),
            ],
        );
    }

    /**
     * Wire-совместимое подмножество схемы `tech-spec-proposal/2` для `ProviderSchemaCompiler`.
     * Полную проверку Draft 2020-12 (`oneOf`, `const`, `uniqueItems`, семантика, `PiiRedactor`,
     * `CanonicalUnit`) выполняет серверный `TechSpecProposalValidator`.
     */
    public static function proposalWireSchema(): CanonicalSchema
    {
        $localId = [
            'type' => 'string',
            'pattern' => '^[a-z][a-z0-9_-]{0,47}$',
        ];
        $decimalStr = [
            'type' => 'string',
            'pattern' => '^(0|[1-9][0-9]{0,11})(\\.[0-9]{1,6})?$',
        ];
        $nullableLocalId = [
            'anyOf' => [
                $localId,
                ['type' => 'null'],
            ],
        ];
        $nullableDecimal = [
            'anyOf' => [
                $decimalStr,
                ['type' => 'null'],
            ],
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
            'required' => ['schema', 'claims', 'tags', 'review', 'issues'],
            'properties' => [
                'schema' => [
                    'type' => 'string',
                    'enum' => ['tech-spec-proposal/2'],
                ],
                'claims' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 32,
                    'items' => [
                        'anyOf' => [
                            [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => [
                                    'id', 'value_kind', 'item', 'name', 'role', 'actor',
                                    'provenance_tier', 'null_reason', 'quantity', 'unit_raw', 'evidence',
                                ],
                                'properties' => [
                                    'id' => $localId,
                                    'value_kind' => ['type' => 'string', 'enum' => ['quantity']],
                                    'item' => $localId,
                                    'parent_item' => $nullableLocalId,
                                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 180, 'pattern' => '\\S'],
                                    'role' => ['type' => 'string', 'enum' => ['required', 'example', 'offer', 'context', 'uncertain']],
                                    'actor' => ['type' => 'string', 'enum' => ['contractor', 'customer', 'other', 'unknown']],
                                    'provenance_tier' => $provenanceTier,
                                    'null_reason' => $nullReason,
                                    'quantity' => $decimalStr,
                                    'unit_raw' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60, 'pattern' => '\\S'],
                                    'evidence' => $evidenceList,
                                ],
                            ],
                            [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => [
                                    'id', 'value_kind', 'item', 'parameter', 'operator', 'value',
                                    'unit_raw', 'provenance_tier', 'null_reason', 'evidence',
                                ],
                                'properties' => [
                                    'id' => $localId,
                                    'value_kind' => ['type' => 'string', 'enum' => ['numeric_range']],
                                    'item' => $localId,
                                    'parameter' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80, 'pattern' => '\\S'],
                                    'operator' => ['type' => 'string', 'enum' => ['gt', 'gte', 'lt', 'lte', 'eq', 'between']],
                                    'value' => $decimalStr,
                                    'value_max' => $nullableDecimal,
                                    'unit_raw' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60, 'pattern' => '\\S'],
                                    'provenance_tier' => $provenanceTier,
                                    'null_reason' => $nullReason,
                                    'evidence' => $evidenceList,
                                ],
                            ],
                            [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => [
                                    'id', 'value_kind', 'item', 'provenance_tier', 'null_reason', 'raw', 'evidence',
                                ],
                                'properties' => [
                                    'id' => $localId,
                                    'value_kind' => ['type' => 'string', 'enum' => ['categorical', 'dimension_tuple', 'schedule', 'money_price', 'regulatory']],
                                    'item' => $localId,
                                    'provenance_tier' => $provenanceTier,
                                    'null_reason' => $nullReason,
                                    'raw' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 240, 'pattern' => '\\S'],
                                    'evidence' => $evidenceList,
                                ],
                            ],
                        ],
                    ],
                ],
                'tags' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 16,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['axis', 'label', 'claim_ids'],
                        'properties' => [
                            'axis' => ['type' => 'string', 'enum' => ['industry_category', 'equipment', 'material', 'work_type', 'brand', 'document_kind', 'requirement_tag']],
                            'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80, 'pattern' => '\\S'],
                            'claim_ids' => ['type' => 'array', 'items' => $localId, 'minItems' => 1, 'maxItems' => 8],
                        ],
                    ],
                ],
                'review' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 16,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['text', 'claim_ids'],
                        'properties' => [
                            'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 400, 'pattern' => '\\S'],
                            'claim_ids' => ['type' => 'array', 'items' => $localId, 'minItems' => 1, 'maxItems' => 8],
                        ],
                    ],
                ],
                'issues' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 16,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['reason', 'fragment_id'],
                        'properties' => [
                            'reason' => ['type' => 'string', 'enum' => ['missing_context', 'ambiguous_actor', 'unclear_value', 'other_scope', 'no_requirement', 'unsupported_kind']],
                            'fragment_id' => $localId,
                        ],
                    ],
                ],
            ],
        ]);
    }
}

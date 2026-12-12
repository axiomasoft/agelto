<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Analyzers\Estimate\RowsChunkResponse;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Storage\FileLocationResolver;
use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;

/**
 * Live-адаптер оценки golden-примеров поверх SmartTargetResolver + StandaloneLlmCallRunner
 * и производственного контракта AttachedEstimateContract / ScreeningContract.
 */
final readonly class LiveEvalPredictionGateway implements EvalPredictionGateway
{
    public function __construct(
        private StandaloneLlmCallRunner $runner,
        private StructuredTaskValidator $validator,
        private AttachedEstimateContract $attachedContract = new AttachedEstimateContract,
        private ?FileLocationResolver $locationResolver = null,
    ) {}

    public function predictExtraction(
        EvalRun $evalRun,
        DatasetExample $example,
        ResolvedExecutionTarget $target,
        ComposedPrompt $prompt,
        string $inputText,
    ): array {
        $attachment = null;
        if ($target->inputMode === 'attached_document_dialogue') {
            if ($target->account->provider->driver !== 'agenthub') {
                throw new OperationDenied("eval_unsupported_input_mode:{$target->inputMode}");
            }
            $attachment = $this->resolveDocumentAttachment($example->documentVersion);
            $userContent = $prompt->attachedUserInstruction;
            if (! is_string($userContent) || trim($userContent) === '') {
                $userContent = AttachedEstimateContract::resolveAttachedUserInstructionWithCandidate(
                    EstimatePromptStep::ExtractionAttachedFull,
                );
            }
            if (! is_string($userContent) || trim($userContent) === '') {
                throw new OperationDenied('eval_attached_user_instruction_missing');
            }
        } elseif (in_array($target->inputMode, ['windowed_structured', 'text'], true)) {
            $userContent = $this->wrapUntrusted($prompt->rulesHash, $inputText);
        } else {
            throw new OperationDenied("eval_unsupported_input_mode:{$target->inputMode}");
        }

        $version = max(1, ...(array_values($prompt->promptVersionSet) ?: [1]));
        $snapshot = new PromptSnapshot($prompt->systemPart, $version);
        $schema = AttachedEstimateContract::schema();
        $noopValidator = new /** @implements SemanticValidator<RowsChunkResponse> */ class implements SemanticValidator
        {
            public function errors(object $data): array
            {
                return [];
            }
        };
        $task = new StructuredTask(
            responseType: RowsChunkResponse::class,
            prompt: $snapshot,
            purpose: TaskPurpose::AttachedFull,
            validator: $noopValidator,
            schema: $schema,
        );

        $replayIntentId = Uuid::uuid5(Uuid::NAMESPACE_URL, "eval-run:{$evalRun->id}:example:{$example->id}")->toString();
        $result = $this->runner->execute(
            pinnedContext: AnalysisContextFactory::fromTarget($target),
            resolvedPricing: $target->pricing,
            task: $task,
            rulesHash: $prompt->rulesHash,
            userContent: $userContent,
            correlationId: "eval-run:{$evalRun->id}",
            replayIntentId: $replayIntentId,
            documentVersionId: $example->document_version_id,
            attachment: $attachment,
        );

        $decodedResponse = $result['decoded'];
        if ($decodedResponse->unexpectedContent || $decodedResponse->finishReason !== 'STOP') {
            throw new OperationDenied("eval_extraction_validation_failed: finish_reason={$decodedResponse->finishReason}");
        }

        try {
            $validated = $this->attachedContract->validate(
                $decodedResponse->modelJson,
                $schema,
                ExtractionSemanticValidator::configuredArithmetic(),
            );
        } catch (\InvalidArgumentException|\JsonException $e) {
            throw new OperationDenied('eval_extraction_validation_failed: '.$e->getMessage(), previous: $e);
        }

        $estimates = array_map($this->normalizeAttachedEstimate(...), $validated['estimates']);

        return [
            'estimates' => $estimates,
            'cost_micros' => $result['cost_micros'],
            'prompt_tokens' => $result['prompt_tokens'],
            'completion_tokens' => $result['completion_tokens'],
            'latency_ms' => $result['latency_ms'],
        ];
    }

    public function predictScreening(
        EvalRun $evalRun,
        DatasetExample $example,
        ResolvedExecutionTarget $target,
        ComposedPrompt $prompt,
        string $inputText,
    ): array {
        if (! in_array($target->inputMode, ['windowed_structured', 'text'], true)) {
            throw new OperationDenied("eval_unsupported_input_mode:{$target->inputMode}");
        }

        $version = max(1, ...(array_values($prompt->promptVersionSet) ?: [1]));
        $task = (new ScreeningContract)->task(new PromptSnapshot($prompt->systemPart, $version));
        $replayIntentId = Uuid::uuid5(Uuid::NAMESPACE_URL, "eval-run:{$evalRun->id}:example:{$example->id}")->toString();

        $result = $this->runner->execute(
            pinnedContext: AnalysisContextFactory::fromTarget($target),
            resolvedPricing: $target->pricing,
            task: $task,
            rulesHash: $prompt->rulesHash,
            userContent: $this->wrapUntrusted($prompt->rulesHash, $inputText),
            correlationId: "eval-run:{$evalRun->id}",
            replayIntentId: $replayIntentId,
            documentVersionId: $example->document_version_id,
        );

        $validated = $this->validator->validate(
            $task,
            $result['decoded']->modelJson,
            $result['decoded']->finishReason,
            unexpectedContent: $result['decoded']->unexpectedContent,
        );
        if ($validated->disposition !== StructuredDisposition::Accepted || ! $validated->data instanceof ScreeningResult) {
            throw new OperationDenied('eval_screening_validation_failed: '.implode('; ', $validated->errors));
        }

        return [
            'result' => $validated->data,
            'cost_micros' => $result['cost_micros'],
            'prompt_tokens' => $result['prompt_tokens'],
            'completion_tokens' => $result['completion_tokens'],
            'latency_ms' => $result['latency_ms'],
        ];
    }

    /**
     * @param  array<string, mixed>  $estimate
     * @return array<string, mixed>
     */
    private function normalizeAttachedEstimate(array $estimate): array
    {
        $passport = is_array($estimate['passport'] ?? null) ? $estimate['passport'] : [];
        $rows = [];
        foreach (is_array($estimate['rows'] ?? null) ? $estimate['rows'] : [] as $rawRow) {
            if (! is_array($rawRow)) {
                continue;
            }
            $row = $this->stringKeyedMap($rawRow);
            $equipment = is_array($row['equipment_costs'] ?? null) ? $row['equipment_costs'] : null;
            $ks3 = is_array($row['ks3_amounts'] ?? null) ? $row['ks3_amounts'] : null;
            $modifiers = is_array($row['modifiers'] ?? null) ? $row['modifiers'] : [];
            $isDeductible = (bool) ($row['is_deductible'] ?? false);
            $vorFormula = $row['vor_formula'] ?? null;
            $vorProjectLink = $row['vor_project_link'] ?? null;

            if ($modifiers !== [] || $equipment !== null || $ks3 !== null || $isDeductible || $vorFormula !== null || $vorProjectLink !== null) {
                $row['attributes'] = [
                    'modifiers' => $modifiers,
                    'is_deductible' => $isDeductible,
                    'vor_formula' => $vorFormula,
                    'vor_project_link' => $vorProjectLink,
                    'equipment_transport_cost' => $equipment['transport_cost'] ?? null,
                    'equipment_zsr_cost' => $equipment['zsr_cost'] ?? null,
                    'amount_since_start' => $ks3['since_start'] ?? null,
                    'amount_since_year_start' => $ks3['since_year_start'] ?? null,
                    'amount_reporting_period' => $ks3['reporting_period'] ?? null,
                ];
            }
            $rows[] = $row;
        }

        $rawTotals = is_array($estimate['totals'] ?? null) ? $estimate['totals'] : [];

        return [
            'ordinal' => $estimate['ordinal'],
            'estimate_number' => $estimate['estimate_number'] ?? null,
            'currency' => $estimate['currency'] ?? 'RUB',
            'total_amount' => $estimate['total_amount'] ?? null,
            'base_year' => $passport['base_year'] ?? null,
            'price_level' => $passport['price_level'] ?? null,
            'regulatory_base' => $passport['regulatory_base'] ?? null,
            'calc_method' => $passport['calc_method'] ?? null,
            'labor_hours_workers' => $passport['labor_hours_workers'] ?? null,
            'labor_hours_machinists' => $passport['labor_hours_machinists'] ?? null,
            'document_number' => $passport['document_number'] ?? null,
            'document_date' => $passport['document_date'] ?? null,
            'period_start' => $passport['period_start'] ?? null,
            'period_end' => $passport['period_end'] ?? null,
            'rows_expected' => $passport['rows_expected'] ?? 0,
            'passport' => [
                'type' => $passport['estimate_type'] ?? null,
                'reference' => $passport['reference'] ?? null,
                'target' => $passport['target'] ?? null,
                'address' => $passport['address'] ?? null,
                'generator' => $passport['software'] ?? null,
                'contract_number' => $passport['contract_number'] ?? null,
                'contract_date' => $passport['contract_date'] ?? null,
                'tax_regime' => $passport['tax_regime'] ?? null,
                'vat_rate' => $passport['vat_rate'] ?? null,
                'input_vat_compensation_amount' => $passport['input_vat_compensation_amount'] ?? null,
                'form_variant' => $passport['form_variant'] ?? null,
                'regulatory_amendments' => $passport['regulatory_amendments'] ?? null,
                'frsn_date' => $passport['frsn_date'] ?? null,
                'index_letter' => $passport['index_letter'] ?? null,
                'estimate_guid' => $passport['estimate_guid'] ?? null,
                'unit_scale_rub' => $passport['unit_scale_rub'] ?? 1,
            ],
            'totals' => [
                'footer' => $this->buildTotalsFooterTree($rawTotals),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $flatTotals
     * @return list<array<string, mixed>>
     */
    private function buildTotalsFooterTree(array $flatTotals): array
    {
        if (is_array($flatTotals['footer'] ?? null)) {
            $footerLines = [];
            foreach ($flatTotals['footer'] as $line) {
                if (is_array($line)) {
                    $footerLines[] = $this->stringKeyedMap($line);
                }
            }

            return $footerLines;
        }

        /** @var array<string, list<array<string, mixed>>> $childrenByParent */
        $childrenByParent = [];
        foreach ($flatTotals as $node) {
            if (! is_array($node)) {
                continue;
            }
            $parentId = is_string($node['parent_id'] ?? null) && $node['parent_id'] !== '' ? $node['parent_id'] : '';
            $childrenByParent[$parentId][] = $this->stringKeyedMap($node);
        }

        /**
         * @return list<array<string, mixed>>
         */
        $build = static function (string $parentId) use (&$build, $childrenByParent): array {
            $lines = [];
            foreach ($childrenByParent[$parentId] ?? [] as $node) {
                $nodeId = is_string($node['node_id'] ?? null) ? $node['node_id'] : '';
                $lines[] = [
                    'node_id' => $nodeId,
                    'parent_id' => $parentId === '' ? null : $parentId,
                    'label' => $node['label'] ?? '',
                    'value' => $node['value'] ?? null,
                    'kind' => $node['kind'] ?? null,
                    'chapter_number' => $node['chapter_number'] ?? null,
                    'rate' => $node['rate'] ?? null,
                    'children' => $nodeId !== '' ? $build($nodeId) : [],
                ];
            }

            return $lines;
        };

        return $build('');
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @return array<string, mixed>
     */
    private function stringKeyedMap(array $source): array
    {
        $map = [];
        foreach ($source as $key => $value) {
            if (is_string($key)) {
                $map[$key] = $value;
            }
        }

        return $map;
    }

    private function wrapUntrusted(string $rulesHash, string $inputText): string
    {
        $token = substr(hash('sha256', $rulesHash.':'.strlen($inputText)), 0, 12);

        return (new UntrustedDocumentSanitizer)->wrap($inputText, $token);
    }

    /**
     * @return array{filename: string, disk: string, path: string, size_bytes: int, sha256: string}
     */
    private function resolveDocumentAttachment(?DocumentVersion $version): array
    {
        if ($version === null) {
            throw new OperationDenied('eval_attached_source_missing');
        }

        $rawExt = $version->extension !== ''
            ? $version->extension
            : pathinfo($version->filename, PATHINFO_EXTENSION);
        $extension = preg_replace('/[^a-zA-Z0-9]+/', '', (string) $rawExt);
        $filename = $extension === '' ? 'document' : 'document.'.$extension;

        if ($version->blob_id !== null) {
            $blob = LedgerRow::one(
                "SELECT disk, object_key, size_bytes, encode(content_hash, 'hex') AS blob_hash
                 FROM prc_document_blobs
                 WHERE id = ? AND deletion_marked_at IS NULL",
                [$version->blob_id],
            );
            if ($blob !== null && Storage::disk($blob->string('disk'))->exists($blob->string('object_key'))) {
                return [
                    'filename' => $filename,
                    'disk' => $blob->string('disk'),
                    'path' => $blob->string('object_key'),
                    'size_bytes' => $blob->int('size_bytes'),
                    'sha256' => $blob->string('blob_hash'),
                ];
            }
        }

        if ($version->storage_path !== '') {
            $resolver = $this->locationResolver ?? app(FileLocationResolver::class);
            $location = $resolver->forDocumentVersion($version);
            $storage = Storage::disk($location->disk);
            if ($storage->exists($location->path)) {
                $contents = $storage->get($location->path);
                if (is_string($contents) && $contents !== '') {
                    return [
                        'filename' => $filename,
                        'disk' => $location->disk,
                        'path' => $location->path,
                        'size_bytes' => strlen($contents),
                        'sha256' => hash('sha256', $contents),
                    ];
                }
            }
        }

        throw new OperationDenied('eval_attached_source_missing');
    }
}

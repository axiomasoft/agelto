<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Enums\Llm\BillingMode;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Str;
use JsonException;
use Override;
use stdClass;

/**
 * Pure wire codec for AgentHub async job submission (`POST /v1/jobs`) and result decoding.
 */
final readonly class AgentHubWireCodec implements ProviderWireCodec
{
    public function __construct(
        private AgentHubOptions $agentHubOptions = new AgentHubOptions,
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    #[Override]
    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        $input = $plan->generation ?? throw new OperationDenied(OperationDenialCode::MissingAgentHubGeneration->value);

        return $this->compile($plan, $origin, $input->system->content, $input->user, (object) $input->schema->definition);
    }

    /**
     * @param  list<array{file_id: string, role?: string}>  $extraAttachments
     */
    public function compile(
        ProviderOperationPlan $plan,
        string $origin,
        string $system,
        string $user,
        object $schema,
        ?string $fileId = null,
        array $extraAttachments = [],
        bool $isSlice = false,
    ): ProviderWireRequest {
        $context = $plan->context;
        $account = $context->options['remote_account_id'] ?? null;
        if (! is_string($account) || ! Str::isUuid($account) || ($context->options['failover_policy'] ?? null) !== 'none'
            || ($fileId !== null && ! Str::isUuid($fileId))) {
            throw new OperationDenied('invalid_agenthub_target');
        }
        if (array_key_exists('max_output_tokens', $context->options) && $context->options['max_output_tokens'] !== null) {
            throw new OperationDenied('agenthub_max_output_tokens_unsupported');
        }

        $attachments = $fileId === null ? [] : [['file_id' => $fileId, 'role' => 'document']];
        foreach ($extraAttachments as $extra) {
            $extraId = $extra['file_id'];
            $extraRole = $extra['role'] ?? 'reference';
            if (! Str::isUuid($extraId) || ! in_array($extraRole, ['document', 'reference'], true)
                || ($fileId !== null && strcasecmp($fileId, $extraId) === 0)) {
                throw new OperationDenied('invalid_agenthub_attachment');
            }
            $attachments[] = ['file_id' => $extraId, 'role' => $extraRole];
        }
        if (count($attachments) > 32) {
            throw new OperationDenied('agenthub_too_many_attachments');
        }

        $rawEffort = $context->thinking['effort'] ?? null;
        // AgentHub echoes an explicit "none" in the receipt, distinct from an unspecified effort.
        $reasoningEffort = is_string($rawEffort) ? $rawEffort : null;
        $schemaName = is_string($context->options['attached_schema_name'] ?? null) && $context->options['attached_schema_name'] !== ''
            ? $context->options['attached_schema_name']
            : ($attachments === [] ? 'agelto_window_v1' : 'agelto_estimates_v1');
        // Скрининг, маппинг, Discovery и ТЗ имеют собственные схемы и не могут
        // проверяться валидатором целой сметы из профиля attached.
        $isTechSpecProposal = $plan->generation !== null
            && $plan->identity->taskPurpose === TaskPurpose::ExtractTechSpecProposal->value;
        $preparation = $plan->generation !== null && in_array($plan->identity->taskPurpose,
            [TaskPurpose::Screening->value, EscalatedPurpose::ScreeningSecondOpinion->value, TaskPurpose::ColumnMapper->value, TaskPurpose::Discovery->value], true);
        if ($isTechSpecProposal) {
            $schemaName = 'agelto_tech_spec_proposal_v2';
        } elseif ($preparation || ($isSlice && $plan->generation !== null)) {
            $schemaName = 'agelto_window_v1';
        }
        $configuredPreset = $context->options['agenthub_preset'] ?? $this->agentHubOptions->defaultPreset;
        $preset = is_string($configuredPreset) && trim($configuredPreset) !== '' ? trim($configuredPreset) : null;
        if (($preparation || $isTechSpecProposal) && ($context->options['agenthub_validator'] ?? null) === 'agelto_estimate_v3') {
            $preset = 'structured-document-extractor';
        }
        $passThrough = ($context->options['agenthub_pass_through'] ?? false) === true;

        $v11Fields = [];
        $apiVersion = is_string($context->options['agenthub_api_version'] ?? null)
            ? trim($context->options['agenthub_api_version'])
            : '1.0';
        if (version_compare($apiVersion, '1.1', '>=')) {
            $packs = self::optionArray($context->options['agenthub_capability_packs'] ?? null);
            if ($packs !== null && $packs !== []) {
                $v11Fields['capability_packs'] = array_values($packs);
            }
            $extraSkills = self::optionArray($context->options['agenthub_extra_skills'] ?? null);
            if ($extraSkills !== null && $extraSkills !== []) {
                $v11Fields['extra_skills'] = array_values($extraSkills);
            }
            $validatorConfig = self::optionArray($context->options['agenthub_validator_config'] ?? null);
            if ($isSlice && $plan->generation !== null) {
                $validatorConfig['validation_mode'] = 'slice';
            } elseif (($context->options['agenthub_validator'] ?? null) === 'agelto_estimate_v3') {
                if ($preparation || $isTechSpecProposal) {
                    $validatorConfig = null;
                } elseif ($plan->identity->taskPurpose === TaskPurpose::Repair->value) {
                    $validatorConfig['validation_mode'] = 'repair';
                } elseif ($isSlice) {
                    $validatorConfig['validation_mode'] = 'slice';
                }
            }
            if ($validatorConfig !== null && $validatorConfig !== []) {
                $v11Fields['validator_config'] = $validatorConfig;
            }
            $repairPrompt = $context->options['agenthub_repair_prompt_template'] ?? null;
            if (is_string($repairPrompt) && $repairPrompt !== '') {
                $v11Fields['repair_prompt_template'] = $repairPrompt;
            }
        }

        $priority = self::resolveJobPriority($plan, $attachments);
        $compiledSchema = self::strictifyWireSchema($schema);

        $payload = [
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'attachments' => $attachments,
            'response_format' => ['type' => 'json_schema', 'json_schema' => [
                'name' => $schemaName,
                'strict' => true, 'require_native_schema' => false, 'schema' => $compiledSchema,
            ]],
            'target' => [
                'account_id' => $account,
                'model' => $context->model,
                'reasoning_effort' => $reasoningEffort,
                'failover_policy' => 'none',
            ],
            'execution_mode' => 'async',
            'max_repair_turns' => 0,
            'allow_paid_fallback' => false,
            ...($priority !== 0 ? ['priority' => $priority] : []),
            ...($preset !== null ? ['preset' => $preset] : []),
            ...($passThrough ? ['pass_through' => true] : []),
            ...$v11Fields,
            ...(($context->options['billing_mode'] ?? null) === BillingMode::MeteredApi->value ? ['max_cost_usd' => bcadd($plan->pricing->upperBound, '0', 6)] : []),
        ];
        $body = CanonicalJson::encode($payload);

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $origin.'/v1/jobs',
            allowedOrigin: $origin,
            body: $body,
            authScheme: AuthHeaderScheme::Bearer,
            wireOptions: $this->wireOptions,
            idempotencyHeader: 'Idempotency-Key',
        );
    }

    /** @param list<array{string, int, string}> $attachments filename, byte count, SHA-256 */
    public function requestHash(ProviderWireRequest $wire, array $attachments): string
    {
        $bodyHash = CanonicalJson::hash([
            'dialogue' => json_decode($wire->body, flags: JSON_THROW_ON_ERROR),
            'max_tokens' => null,
            'inline_files' => null,
        ], unescapedLineTerminators: true);

        return CanonicalJson::hash([
            'body_sha256' => $bodyHash,
            'history' => null,
            'attachments' => $attachments,
        ], unescapedLineTerminators: true);
    }

    public function verifiedResult(string $response, string $job, string $expectedHash): ?string
    {
        if (hash('sha256', $response) === $expectedHash) {
            return $response;
        }
        $value = json_decode($response);
        if (! $value instanceof stdClass || ($value->job_id ?? null) !== $job
            || ($value->status ?? null) !== 'COMPLETED') {
            return null;
        }
        $bytes = match (true) {
            is_string($value->raw_output ?? null) => $value->raw_output,
            is_string($value->output ?? null) => $value->output,
            ($value->output ?? null) instanceof stdClass => CanonicalJson::encode($value->output),
            default => null,
        };

        return $bytes !== null && hash('sha256', $bytes) === $expectedHash ? $bytes : null;
    }

    #[Override]
    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        $envelope = CanonicalJson::decodeAssocObject($receipt->body);
        $result = $envelope['result'] ?? null;
        if (! is_string($result)) {
            throw new JsonException('Missing AgentHub result.');
        }

        return new GenerationResponse($result, 'STOP');
    }

    /** @return array<string, mixed> */
    public function remoteReceipt(VerifiedReceipt $receipt): array
    {
        $envelope = CanonicalJson::decodeAssocObject($receipt->body);
        $remote = $envelope['receipt'] ?? null;
        if (! is_string($remote)) {
            throw new JsonException('Missing AgentHub receipt.');
        }

        return CanonicalJson::decodeAssocObject($remote);
    }

    #[Override]
    public function isUncachedGenerationBody(string $body): bool
    {
        $value = json_decode($body, true);

        return is_array($value) && ! isset($value['previous_job_id']) && ! isset($value['session_id']);
    }

    /**
     * Maps task purpose to AgentHub queue priority (`estimate extraction > column_mapper > tech_spec > screening`)
     * when the server supports `job_priority`.
     *
     * @param  list<array{file_id: string, role: string}>  $attachments
     */
    public static function resolveJobPriority(ProviderOperationPlan $plan, array $attachments = []): int
    {
        $options = $plan->context->options;
        if (($options['agenthub_supports_job_priority'] ?? false) !== true) {
            return 0;
        }
        $explicit = $options['agenthub_priority'] ?? null;
        if (is_int($explicit)) {
            return max(-100, min(100, $explicit));
        }

        return match ($plan->identity->taskPurpose) {
            TaskPurpose::Screening->value, EscalatedPurpose::ScreeningSecondOpinion->value => 0,
            TaskPurpose::ExtractTechSpecProposal->value => 25,
            TaskPurpose::ColumnMapper->value => 50,
            TaskPurpose::AttachedFull->value,
            EscalatedPurpose::ExtractionSecondOpinion->value,
            TaskPurpose::Repair->value,
            TaskPurpose::Rows->value,
            TaskPurpose::Discovery->value => 100,
            null => $attachments !== [] ? 100 : 0,
            default => 0,
        };
    }

    /** @return array<array-key, mixed>|null */
    private static function optionArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    /**
     * Compiles schemas declaring object properties through OpenAI Strict mode so
     * nullable fields (`fot_curr`, `nr_*`, `sp_*`) are included in `required`.
     *
     * @return array<string, mixed>|object
     */
    private static function strictifyWireSchema(object $schema): array|object
    {
        $decoded = json_decode(CanonicalJson::encode($schema), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! is_array($decoded['properties'] ?? null) || $decoded['properties'] === []) {
            return $schema;
        }

        /** @var array<string, mixed> $stringKeyed */
        $stringKeyed = [];
        foreach ($decoded as $key => $value) {
            $stringKeyed[(string) $key] = $value;
        }

        return (new OpenAiStrictSchemaCompiler)->strictify($stringKeyed);
    }
}

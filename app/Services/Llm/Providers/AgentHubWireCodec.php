<?php

declare(strict_types=1);

namespace App\Services\Llm\Providers;

use App\Dto\Llm\Requests\GenerationResponse;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Enums\Llm\AuthHeaderScheme;
use App\Exceptions\Llm\OperationDenied;
use App\Services\Llm\Contracts\ProviderWireCodec;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Schema\CanonicalJson;
use Illuminate\Support\Str;

final class AgentHubWireCodec implements ProviderWireCodec
{
    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        $input = $plan->generation ?? throw new OperationDenied('missing_agenthub_generation');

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
            if (! Str::isUuid($extraId) || ! in_array($extraRole, ['document', 'reference'], true)) {
                throw new OperationDenied('invalid_agenthub_attachment');
            }
            $attachments[] = ['file_id' => $extraId, 'role' => $extraRole];
        }
        if (count($attachments) > 32) {
            throw new OperationDenied('agenthub_too_many_attachments');
        }

        $rawEffort = $context->thinking['effort'] ?? null;
        $reasoningEffort = is_string($rawEffort) && $rawEffort !== 'none' ? $rawEffort : null;
        $schemaName = is_string($context->options['attached_schema_name'] ?? null) && $context->options['attached_schema_name'] !== ''
            ? $context->options['attached_schema_name']
            : ($attachments === [] ? 'agelto_window_v1' : 'agelto_estimates_v1');
        $preset = is_string($context->options['agenthub_preset'] ?? null) && trim($context->options['agenthub_preset']) !== ''
            ? trim($context->options['agenthub_preset'])
            : null;
        $passThrough = ($context->options['agenthub_pass_through'] ?? false) === true;
        $apiVersion = $context->options['agenthub_api_version'] ?? null;
        $supportsV11 = is_string($apiVersion) && version_compare($apiVersion, '1.1', '>=');
        $v11Fields = [];
        if ($supportsV11) {
            if (is_array($context->options['agenthub_capability_packs'] ?? null)) {
                $v11Fields['capability_packs'] = $context->options['agenthub_capability_packs'];
            }
            if (is_array($context->options['agenthub_extra_skills'] ?? null)) {
                $v11Fields['extra_skills'] = $context->options['agenthub_extra_skills'];
            }
            if (is_array($context->options['agenthub_validator_config'] ?? null)) {
                $v11Fields['validator_config'] = $context->options['agenthub_validator_config'];
            }
            if (is_string($context->options['agenthub_repair_prompt_template'] ?? null) && $context->options['agenthub_repair_prompt_template'] !== '') {
                $v11Fields['repair_prompt_template'] = $context->options['agenthub_repair_prompt_template'];
            }
        }

        $payload = [
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'attachments' => $attachments,
            'response_format' => ['type' => 'json_schema', 'json_schema' => [
                'name' => $schemaName,
                'strict' => true, 'require_native_schema' => false, 'schema' => $schema,
            ]],
            'target' => ['account_id' => $account, 'model' => $context->model,
                'reasoning_effort' => $reasoningEffort, 'failover_policy' => 'none'],
            'execution_mode' => 'async', 'max_repair_turns' => 0, 'allow_paid_fallback' => false,
            ...($preset !== null ? ['preset' => $preset] : []),
            ...($passThrough ? ['pass_through' => true] : []),
            ...$v11Fields,
            ...(($context->options['billing_mode'] ?? null) === 'metered_api' ? ['max_cost_usd' => bcadd($plan->pricing->upperBound, '0', 6)] : []),
        ];
        $body = CanonicalJson::encode($payload);

        return new ProviderWireRequest($plan, 'POST', $origin.'/v1/jobs', $origin, $body, authScheme: AuthHeaderScheme::Bearer);
    }

    /** @param list<array{string,int,string}> $attachments filename, byte count, SHA-256 */
    public function requestHash(ProviderWireRequest $wire, array $attachments): string
    {
        $bodyHash = CanonicalJson::hash(['dialogue' => json_decode($wire->body, flags: JSON_THROW_ON_ERROR),
            'max_tokens' => null, 'inline_files' => null], unescapedLineTerminators: true);

        return CanonicalJson::hash(['body_sha256' => $bodyHash, 'history' => null, 'attachments' => $attachments], unescapedLineTerminators: true);
    }

    public function verifiedResult(string $response, string $job, string $expectedHash): ?string
    {
        if (hash('sha256', $response) === $expectedHash) {
            return $response;
        }
        $value = json_decode($response);
        if (! $value instanceof \stdClass || ($value->job_id ?? null) !== $job
            || ($value->status ?? null) !== 'COMPLETED') {
            return null;
        }
        $bytes = match (true) {
            is_string($value->raw_output ?? null) => $value->raw_output,
            is_string($value->output ?? null) => $value->output,
            ($value->output ?? null) instanceof \stdClass => CanonicalJson::encode($value->output),
            default => null,
        };

        return $bytes !== null && hash('sha256', $bytes) === $expectedHash ? $bytes : null;
    }

    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        $envelope = CanonicalJson::decodeAssocObject($receipt->body);
        $result = $envelope['result'] ?? null;
        if (! is_string($result)) {
            throw new \JsonException('Missing AgentHub result.');
        }

        return new GenerationResponse($result, 'STOP');
    }

    /** @return array<string, mixed> */
    public function remoteReceipt(VerifiedReceipt $receipt): array
    {
        $envelope = CanonicalJson::decodeAssocObject($receipt->body);
        $remote = $envelope['receipt'] ?? null;
        if (! is_string($remote)) {
            throw new \JsonException('Missing AgentHub receipt.');
        }

        return CanonicalJson::decodeAssocObject($remote);
    }

    public function isUncachedGenerationBody(string $body): bool
    {
        $value = json_decode($body, true);

        return is_array($value) && ! isset($value['previous_job_id']) && ! isset($value['session_id']);
    }
}

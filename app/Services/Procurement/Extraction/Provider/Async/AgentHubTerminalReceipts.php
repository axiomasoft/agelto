<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Enums\Llm\OperationDenialCode;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Http\Client\Response;

final readonly class AgentHubTerminalReceipts
{
    public function __construct(
        private ReceiptStore $receipts,
    ) {}

    public function isReceiptResponse(Response $response): bool
    {
        return $response->status() === 200 && strlen($response->body()) <= 1_048_576;
    }

    /** @param array<string,mixed> $receipt */
    public function assertTerminalIdentity(ProviderCall $call, ProviderRow $operation, array $receipt, string $job, AsyncOperationStatus $status): void
    {
        $options = $call->context->options;
        $undispatched = in_array($status, [AsyncOperationStatus::Failed, AsyncOperationStatus::Cancelled], true) && ($receipt['attempts'] ?? null) === []
            && ($receipt['actual_account_id'] ?? null) === null && ($receipt['provider'] ?? null) === null;
        if (($receipt['schema_version'] ?? null) !== '1.0' || ($receipt['job_id'] ?? null) !== $job
            || ($receipt['idempotency_key'] ?? null) !== $operation->string('idempotency_key')
            || ($receipt['request_sha256'] ?? null) !== $operation->string('request_hash')
            || ($receipt['status'] ?? null) !== strtoupper($status->value)
            || (! $undispatched && (($receipt['actual_account_id'] ?? null) !== ($options['remote_account_id'] ?? null)
                || ($receipt['provider'] ?? null) !== ($options['remote_provider'] ?? null)))
            || ($receipt['billing_mode'] ?? null) !== ($options['billing_mode'] ?? null)
            || ($receipt['requested_model'] ?? null) !== $call->context->model
            || self::normalizedEffort($receipt['requested_effort'] ?? null) !== self::normalizedEffort($call->context->thinking['effort'] ?? null)
            || ($receipt['failover_policy'] ?? 'none') !== 'none') {
            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
        }
    }

    private static function normalizedEffort(mixed $effort): ?string
    {
        if (! is_string($effort)) {
            return null;
        }
        $trimmed = strtolower(trim($effort));

        return $trimmed === '' ? null : $trimmed;
    }

    /** @param array<string, string|list<string>> $headers */
    public function putReceipt(ProviderCall $call, int $status, string $body, array $headers = []): VerifiedReceipt
    {
        try {
            return $this->receipts->put($call, $status, $body, $headers);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== 'immutable_receipt_conflict') {
                throw $denied;
            }

            // Cancellation and a finishing worker can capture the exact call concurrently.
            return $this->receipts->inspect($call) ?? throw $denied;
        }
    }

    public function terminalBody(ProviderCall $call, string $raw, ?string $result): string
    {
        $failoverPolicy = $call->context->options['failover_policy']
            ?? throw new \LogicException('Missing failover_policy in pinned context options.');

        return CanonicalJson::encode([
            'receipt' => $raw, 'result' => $result, 'failover_policy' => $failoverPolicy,
        ]);
    }
}

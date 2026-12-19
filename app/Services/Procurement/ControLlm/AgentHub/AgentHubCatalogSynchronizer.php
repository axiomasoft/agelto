<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ExecutionVia;
use App\Services\Procurement\ControLlm\AgentHub\Contracts\AgentHubCatalogTransport;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Psr\Log\LoggerInterface;
use UnexpectedValueException;

/**
 * Fetches, schema-validates, filters, and synchronizes AgentHub execution targets into ControLlm.
 *
 * @phpstan-import-type CatalogTarget from ExecutionTargetRepository
 */
final readonly class AgentHubCatalogSynchronizer
{
    public function __construct(
        private AgentHubCatalogTransport $transport,
        private ExecutionTargetRepository $targets,
        private CanonicalSchemaValidator $validator = new CanonicalSchemaValidator,
        private ?LoggerInterface $logger = null,
    ) {}

    /** @param array<string, mixed>|null $catalogPayload */
    public function sync(
        string $connectionId = 'default',
        ?string $budgetAccount = null,
        ?array $catalogPayload = null,
    ): int {
        $payload = $catalogPayload ?? $this->transport->fetchCatalog($connectionId);
        $this->assertValidCatalogSchema($payload);

        $revision = $payload['revision'] ?? null;
        $observedAt = $payload['observed_at'] ?? null;
        $rawTargets = $payload['targets'] ?? null;

        if (! is_int($revision) || ! is_string($observedAt) || ! is_array($rawTargets)) {
            throw new UnexpectedValueException('Invalid AgentHub catalog envelope.');
        }

        /** @var list<CatalogTarget> $accepted */
        $accepted = [];
        $seen = [];
        /** @var list<CatalogTarget> $rawTargets */
        foreach ($rawTargets as $rawTarget) {
            $modelId = $rawTarget['model_id'];
            $key = $rawTarget['account_id'].':'.$modelId;
            $effort = $rawTarget['default_effort'];
            if (isset($seen[$key]) || ($effort !== null && ! in_array($effort, $rawTarget['allowed_efforts'], true))) {
                throw new UnexpectedValueException('Inconsistent AgentHub target or default effort.');
            }
            $seen[$key] = true;
            if (LlmModel::isBannedModelKey($modelId)
                || ($rawTarget['billing_tier'] ?? null) === LlmAccount::BANNED_BILLING_TIER
                || ($rawTarget['capabilities']['allows_free_tier_commercial'] ?? false) === true) {
                $this->logger?->warning('Filtered prohibited AgentHub catalog target', [
                    'connection' => $connectionId,
                    'model_id' => $modelId,
                ]);

                continue;
            }

            // Store alongside the target, under the same transaction and revision watermark.
            $rawTarget['capabilities']['agenthub_server'] = [
                'connection' => $connectionId,
                'revision' => $revision,
                'api_version' => $payload['api_version'] ?? '1.0',
                'capability_packs' => $payload['capability_packs'] ?? [],
                'validators' => $payload['validators'] ?? [],
                'server_features' => $payload['server_features'] ?? [],
            ];
            $accepted[] = $rawTarget;
        }

        $configuredBudget = config("llm.agenthub.connections.{$connectionId}.budget_account");
        $resolvedBudget = $budgetAccount ?? (is_string($configuredBudget) && trim($configuredBudget) !== '' ? trim($configuredBudget) : 'agenthub-default');

        $this->targets->sync(
            connection: $connectionId,
            revision: $revision,
            observedAt: $observedAt,
            targets: $accepted,
            budgetAccount: $resolvedBudget,
            providerCode: BuiltinProvider::AgentHub->value,
            watermarkKey: 'agenthub_catalog',
            cliExecutionVia: ExecutionVia::AgentHubCli->value,
            apiExecutionVia: ExecutionVia::AgentHubApi->value,
            meteredPricingValidator: static function (array $pricing): void {
                AgentHubPricing::metered($pricing);
            },
        );

        return count($accepted);
    }

    /** @param array<string, mixed> $payload */
    private function assertValidCatalogSchema(array $payload): void
    {
        $schemaPath = resource_path('ai/schemas/agenthub_catalog.v1.schema.json');
        $rawSchema = file_get_contents($schemaPath);
        if (! is_string($rawSchema)) {
            throw new OperationDenied('agenthub_catalog_schema_unreadable');
        }

        $schemaDefinition = json_decode($rawSchema, flags: JSON_THROW_ON_ERROR);
        if (! $schemaDefinition instanceof \stdClass) {
            throw new OperationDenied('agenthub_catalog_schema_invalid');
        }

        // The bundled schema has an informational root URI. The loader accepts only local $defs.
        unset($schemaDefinition->{'$id'});

        $result = $this->validator->validateLocal(
            raw: CanonicalJson::encode($payload),
            schema: new CanonicalSchema($schemaDefinition),
        );

        if (! $result->valid()) {
            throw new UnexpectedValueException('AgentHub catalog failed schema validation: '.implode(', ', $result->errors));
        }
    }
}

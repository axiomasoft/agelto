<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Services\Procurement\ControLlm\AgentHub\Contracts\AgentHubCatalogTransport;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Errors\OperationDenied;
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
        foreach ($rawTargets as $rawTarget) {
            if (! is_array($rawTarget)) {
                continue;
            }
            $modelId = $rawTarget['model_id'] ?? null;
            if (! is_string($modelId) || LlmModel::isBannedModelKey($modelId)) {
                $this->logger?->info('Filtered banned or invalid AgentHub catalog target', [
                    'connection' => $connectionId,
                    'model_id' => $modelId,
                ]);

                continue;
            }

            /** @var CatalogTarget $rawTarget */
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
            providerCode: 'agenthub',
            watermarkKey: 'agenthub_catalog',
            cliExecutionVia: 'agenthub_cli',
            apiExecutionVia: 'agenthub_api',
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

        $decodedSchema = json_decode($rawSchema, associative: true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decodedSchema)) {
            throw new OperationDenied('agenthub_catalog_schema_invalid');
        }

        /** @var array<string, mixed> $schemaDefinition */
        $schemaDefinition = $decodedSchema;

        $result = $this->validator->validateLocal(
            raw: CanonicalJson::encode($payload),
            schema: new CanonicalSchema($schemaDefinition),
        );

        if (! $result->valid()) {
            throw new UnexpectedValueException('AgentHub catalog failed schema validation: '.implode(', ', $result->errors));
        }
    }
}

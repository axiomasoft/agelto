<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

use App\Dto\Llm\Schema\CanonicalSchema;
use App\Enums\Telemetry\LogChannel;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Schema\CanonicalSchemaValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** @phpstan-import-type CatalogTarget from ExecutionTargetRepository */
final readonly class AgentHubCatalogSynchronizer
{
    public function __construct(private AgentHubCatalogTransport $client, private ExecutionTargetRepository $targets) {}

    public function sync(string $connectionId = 'default'): int
    {
        $connection = AgentHubConnection::configured($connectionId);
        $startedAt = DB::scalar('SELECT clock_timestamp()::text');
        if (! is_string($startedAt)) {
            throw new \RuntimeException('Не удалось получить время начала синхронизации каталога AgentHub.');
        }
        $response = $this->client->catalog($connection);
        if ($response->status() !== 200) {
            throw new \RuntimeException('Каталог AgentHub недоступен (HTTP '.$response->status().').');
        }
        $definition = CanonicalJson::decodeObject(File::get(resource_path('ai/schemas/agenthub_catalog.v1.schema.json')));
        unset($definition->{'$id'});
        $validated = (new CanonicalSchemaValidator)->validate($response->body(), new CanonicalSchema($definition));
        if (! $validated->valid()) {
            throw new \RuntimeException('AgentHub вернул каталог с нарушением схемы.');
        }
        /** @var array{
         *   api_version?: string,
         *   revision: int|float,
         *   observed_at: string,
         *   targets: list<CatalogTarget>,
         *   capability_packs?: list<array{id: string, version: string, enabled: bool}>,
         *   validators?: list<string>,
         *   server_features?: list<string>
         * } $catalog */
        $catalog = CanonicalJson::decodeAssocObject($response->body());
        $revision = $catalog['revision'];
        if (! is_int($revision)) {
            throw new \RuntimeException('Версия каталога AgentHub должна быть целым числом.');
        }

        $seen = [];
        $acceptedTargets = [];
        foreach ($catalog['targets'] as $target) {
            $key = $target['account_id'].':'.$target['model_id'];
            if (isset($seen[$key]) || (($effort = $target['default_effort']) !== null && ! in_array($effort, $target['allowed_efforts'], true))) {
                throw new \RuntimeException('AgentHub вернул противоречивый каталог.');
            }
            $seen[$key] = true;

            if ($this->shouldFilterTarget($target)) {
                LogChannel::Alerts->warning('AgentHub catalog target rejected by safety policy.', [
                    'connection_id' => $connectionId,
                    'account_id' => $target['account_id'],
                    'model_id' => $target['model_id'],
                    'provider' => $target['provider'],
                    'billing_tier' => $target['billing_tier'] ?? null,
                ]);

                continue;
            }

            $acceptedTargets[] = $target;
        }

        $catalogMeta = [
            'api_version' => is_string($catalog['api_version'] ?? null) ? $catalog['api_version'] : '1.0',
            'capability_packs' => is_array($catalog['capability_packs'] ?? null) ? $catalog['capability_packs'] : [],
            'validators' => is_array($catalog['validators'] ?? null) ? $catalog['validators'] : [],
            'server_features' => is_array($catalog['server_features'] ?? null) ? $catalog['server_features'] : [],
        ];

        $this->targets->sync($connectionId, $revision, $startedAt, $acceptedTargets, $catalogMeta);

        return count($acceptedTargets);
    }

    /** @param CatalogTarget $target */
    private function shouldFilterTarget(array $target): bool
    {
        if (LlmModel::isBannedModelKey($target['model_id'])) {
            return true;
        }

        if (($target['billing_tier'] ?? null) === LlmAccount::BANNED_BILLING_TIER) {
            return true;
        }

        return ($target['capabilities']['allows_free_tier_commercial'] ?? false) === true;
    }
}

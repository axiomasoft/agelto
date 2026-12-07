<?php

declare(strict_types=1);

namespace App\Services\Llm\AgentHub;

use App\Dto\Llm\Schema\CanonicalSchema;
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
        /** @var array{revision: int|float, observed_at: string, targets: list<CatalogTarget>} $catalog */
        $catalog = CanonicalJson::decodeAssocObject($response->body());
        $revision = $catalog['revision'];
        if (! is_int($revision)) {
            throw new \RuntimeException('Версия каталога AgentHub должна быть целым числом.');
        }
        $seen = [];
        foreach ($catalog['targets'] as $target) {
            $key = $target['account_id'].':'.$target['model_id'];
            if (isset($seen[$key]) || (($effort = $target['default_effort']) !== null && ! in_array($effort, $target['allowed_efforts'], true))) {
                throw new \RuntimeException('AgentHub вернул противоречивый каталог.');
            }
            $seen[$key] = true;
        }
        $this->targets->sync($connectionId, $revision, $startedAt, $catalog['targets']);

        return count($catalog['targets']);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Catalog;

use App\Models\Llm\ExecutionTarget;
use App\Models\Llm\Provider;
use App\Services\Llm\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @phpstan-type CatalogTarget array{
 *     account_id: string, model_id: string, kind: string, provider: string, label: string, display_name: string,
 *     allowed_efforts: list<string>, default_effort: ?string, capabilities: array<string, mixed>,
 *     pricing?: array<string, mixed>|null, quota_group: string, billing_mode: string, availability: string,
 *     cooldown_until: ?string
 * }
 */
final class ExecutionTargetRepository
{
    public function selectable(string $id): ExecutionTarget
    {
        return ExecutionTarget::query()->selectable()->whereKey($id)->lockForUpdate()->first()
            ?? throw new \InvalidArgumentException('Цель AgentHub недоступна для новых разборов.');
    }

    /** @param list<CatalogTarget> $targets */
    public function sync(string $connection, int $revision, string $observedAt, array $targets): void
    {
        DB::transaction(function () use ($connection, $revision, $observedAt, $targets): void {
            $provider = Provider::query()->where('code', 'agenthub')->where('is_active', true)->lockForUpdate()->sole();
            $options = $provider->connection_config ?? collect();
            $watermarks = $options->get('agenthub_catalog', []);
            if (! is_array($watermarks)) {
                throw new \UnexpectedValueException('Invalid AgentHub catalog watermarks.');
            }
            $previous = $watermarks[$connection] ?? null;
            if ($previous !== null) {
                if (! is_array($previous) || ! is_int($previous['revision'] ?? null) || ! is_string($previous['observed_at'] ?? null)) {
                    throw new \UnexpectedValueException('Invalid AgentHub catalog watermark for '.$connection.'.');
                }
                if ($previous['revision'] > $revision
                    || ($previous['revision'] === $revision && new \DateTimeImmutable($previous['observed_at']) > new \DateTimeImmutable($observedAt))) {
                    return;
                }
            }
            $catalog = DB::table('llm_execution_targets')->where('connection_id', $connection);
            (clone $catalog)->update(['is_available_for_new_runs' => false, 'catalog_revision' => $revision,
                'synced_at' => $observedAt, 'updated_at' => DB::raw('clock_timestamp()')]);
            $update = [
                'remote_kind', 'remote_provider', 'account_label', 'display_name', 'allowed_efforts', 'default_effort',
                'capabilities', 'pricing', 'quota_group', 'billing_mode', 'availability', 'cooldown_until',
                'catalog_revision', 'synced_at', 'is_available_for_new_runs', 'updated_at',
            ];
            foreach (array_chunk($targets, 500) as $batch) {
                $rows = [];
                foreach ($batch as $target) {
                    $rows[] = [
                        'id' => (string) Str::uuid(), 'connection_id' => $connection,
                        'remote_account_id' => $target['account_id'], 'model_id' => $target['model_id'],
                        'remote_kind' => $target['kind'], 'remote_provider' => $target['provider'], 'account_label' => $target['label'],
                        'display_name' => $target['display_name'], 'allowed_efforts' => CanonicalJson::encode($target['allowed_efforts']),
                        'default_effort' => $target['default_effort'], 'capabilities' => CanonicalJson::encode((object) $target['capabilities']),
                        'pricing' => isset($target['pricing']) ? CanonicalJson::encode((object) $target['pricing']) : null,
                        'quota_group' => $target['quota_group'], 'billing_mode' => $target['billing_mode'],
                        'availability' => $target['availability'], 'cooldown_until' => $target['cooldown_until'],
                        'catalog_revision' => $revision, 'synced_at' => $observedAt,
                        'is_available_for_new_runs' => ! in_array($target['availability'], ExecutionTarget::UNAVAILABLE_FOR_NEW_RUNS, true),
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ];
                }
                DB::table('llm_execution_targets')->upsert($rows, ['connection_id', 'remote_account_id', 'model_id'], $update);
            }
            $watermarks[$connection] = ['revision' => $revision, 'observed_at' => $observedAt];
            $provider->connection_config = $options->put('agenthub_catalog', $watermarks);
            $provider->save();
        });
    }
}

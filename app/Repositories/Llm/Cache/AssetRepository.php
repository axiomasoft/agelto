<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Cache;

use App\Dto\Llm\Cache\ContextCacheAsset;
use App\Dto\Llm\Cache\ContextCacheKey;
use App\Dto\Llm\Cache\FileAssetKey;
use App\Dto\Llm\Cache\ProviderFileAsset;
use App\Dto\Llm\Requests\FinancialAmount;
use App\Dto\Llm\Requests\ProviderCall;
use App\Enums\Llm\OperationPurpose;
use App\Exceptions\Llm\OperationDenied;
use App\Repositories\Llm\Request\ProviderRow;
use App\Repositories\Llm\Request\RequestRepository;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Asset locks follow account/period/request locks. A creation token is its exact physical call. */
final readonly class AssetRepository
{
    public function __construct(private RequestRepository $requests) {}

    public function findFile(FileAssetKey $key): ?ProviderFileAsset
    {
        $row = $this->row($this->query($key));
        if ($row === null || $row->nullableString('provider_uri') === null || $row->nullableString('expires_at') === null
            || ! in_array($row->string('state'), ['PROCESSING', 'ACTIVE', 'FAILED'], true)) {
            return null;
        }

        return new ProviderFileAsset(
            $key,
            $row->string('provider_uri'),
            $row->string('state'),
            $row->string('expires_at'),
            $row->nullableInt('file_size_bytes'),
        );
    }

    public function findCache(ContextCacheKey $key): ?ContextCacheAsset
    {
        $row = $this->row($this->query($key)->where('creation_state', 'active'));
        if ($row === null || $row->nullableString('provider_name') === null || $row->nullableString('expires_at') === null) {
            return null;
        }

        return new ContextCacheAsset($key, $row->string('provider_name'), $row->string('expires_at'));
    }

    /** Exact physical creation token, or a lookup's resource plus its sealed input hash. */
    public function recoveryKey(ProviderCall $call, string $resource): FileAssetKey|ContextCacheKey
    {
        $provider = ProviderRow::one('SELECT id FROM llm_providers WHERE code=?', [$call->context->provider])
            ?? throw new OperationDenied('provider_configuration_hold');
        $keys = [];
        foreach (['llm_file_assets' => 'provider_uri', 'llm_context_caches' => 'provider_name'] as $table => $column) {
            $scopedAccount = $table === 'llm_file_assets'
                ? ($call->context->catalogAccountId ?? $call->context->account)
                : $call->context->account;
            $query = DB::table($table)->where('provider_id', $provider->int('id'))
                ->where('account_id', $scopedAccount)->where('api_surface', $call->context->apiVersion);
            if (in_array($call->purpose, [OperationPurpose::Lookup, OperationPurpose::Delete], true)) {
                $query->where($column, $resource);
            } else {
                $query->where('creation_token', $call->authorization->physicalCallId);
            }
            $query->selectRaw($table === 'llm_file_assets' ? "*,encode(content_hash,'hex') AS content_hex" :
                "*,encode(system_hash,'hex') AS system_hex,encode(schema_tool_policy_hash,'hex') AS schema_hex,
                encode(representation_hash,'hex') AS representation_hex,encode(content_ordering_hash,'hex') AS ordering_hex");
            foreach (ProviderRow::all($query->limit(2)->toSql(), $query->getBindings()) as $row) {
                $key = $table === 'llm_file_assets' ? new FileAssetKey($call->context, $row->string('content_hex'), $row->string('mime'))
                    : new ContextCacheKey($call->context, $row->string('system_hex'), $row->string('schema_hex'), $row->string('representation_hex'), $row->string('ordering_hex'));
                if ($key instanceof ContextCacheKey && $row->string('model') !== $call->context->model) {
                    throw new OperationDenied('asset_operation_identity_drift');
                }
                if (! in_array($call->purpose, [OperationPurpose::Lookup, OperationPurpose::Delete], true) || $key->hash === $call->inputHash) {
                    $keys[] = $key;
                }
            }
        }
        if (count($keys) !== 1) {
            throw new OperationDenied('exact_asset_recovery_identity_required');
        }
        $this->assertCall($keys[0], $call, lookup: true);

        return $keys[0];
    }

    /** Expiry alone never permits stealing an uncertain remote create. */
    public function claim(FileAssetKey|ContextCacheKey $key, ProviderCall $expected): void
    {
        $call = $this->requests->lock($expected);
        $this->assertCall($key, $call);
        if ($call->claimed || $call->requestState !== 'sending') {
            throw new OperationDenied('asset_call_not_prepared');
        }
        $query = $this->query($key);
        $row = $this->row((clone $query)->selectRaw('*, (expires_at IS NOT NULL AND expires_at <= clock_timestamp()) AS is_expired')->lockForUpdate());
        $physical = $call->authorization->physicalCallId;
        $stateColumn = $key instanceof FileAssetKey ? 'state' : 'creation_state';
        if ($row !== null && $row->nullableString('creation_token') === $physical) {
            return;
        }
        if ($row !== null) {
            if ($row->nullableString('creation_token') !== null) {
                $previous = $this->requests->get($row->string('creation_token'));
                // Successful metadata must first be recovered. Unknown/orphan cost remains reserved.
                if (! in_array($previous->outcome, ['not_sent', 'known_retryable_nonbillable'], true)
                    && ! ($previous->requestState === 'completed' && ($call->purpose === OperationPurpose::CacheRefresh
                        || $row->nullableString('expires_at') !== null && $row->bool('is_expired')))) {
                    throw new OperationDenied('asset_single_flight_or_unknown');
                }
            }
            if ($row->nullableString('expires_at') !== null && ! $row->bool('is_expired')
                && ! in_array($row->string($stateColumn), ['expired', 'deleted', 'creating', 'FAILED'], true)
                && $call->purpose !== OperationPurpose::CacheRefresh) {
                throw new OperationDenied('asset_still_usable');
            }
            $query->update([$stateColumn => 'creating', 'creation_token' => $physical, 'creation_lease_until' => DB::raw("clock_timestamp()+interval '120 seconds'")]);
        } else {
            $values = $this->identity($key);
            $values['id'] = (string) Str::uuid();
            $values[$stateColumn] = 'creating';
            $values['creation_token'] = $physical;
            $values['creation_lease_until'] = DB::raw("clock_timestamp()+interval '120 seconds'");
            if ($key instanceof ContextCacheKey) {
                $values['cost'] = '0';
            }
            DB::table($key instanceof FileAssetKey ? 'llm_file_assets' : 'llm_context_caches')->insert($values);
        }
    }

    /** Verified metadata is applied with financial settlement in the caller's transaction. */
    public function restore(ProviderFileAsset|ContextCacheAsset $asset, ProviderCall $call): void
    {
        $key = $asset->key;
        $this->assertCall($key, $call, lookup: true);
        $row = $this->row($this->query($key)->lockForUpdate()) ?? throw new OperationDenied('asset_creation_missing');
        if (! in_array($call->purpose, [OperationPurpose::Lookup, OperationPurpose::Delete], true) && $row->nullableString('creation_token') !== $call->authorization->physicalCallId) {
            throw new OperationDenied('asset_creation_owner_drift');
        }
        if ($call->purpose === OperationPurpose::Lookup && $row->nullableString('expires_at') !== null
            && strtotime($asset->expiresAt) > strtotime($row->string('expires_at'))) {
            throw new OperationDenied('asset_lookup_cannot_extend_ttl');
        }
        if ($asset instanceof ProviderFileAsset) {
            if (in_array($call->purpose, [OperationPurpose::Lookup, OperationPurpose::Delete], true) && $row->nullableString('provider_uri') !== $asset->uri) {
                throw new OperationDenied('asset_lookup_identity_drift');
            }
            if ($call->purpose === OperationPurpose::Delete) {
                $this->query($key)->update([
                    'state' => 'deleted',
                    'expires_at' => DB::raw('clock_timestamp()'),
                    'creation_token' => null,
                    'creation_lease_until' => null,
                ]);

                return;
            }
            if ($row->string('state') === 'deleted') {
                throw new OperationDenied('asset_deleted');
            }
            if ($asset->state === 'FAILED' && strtotime($asset->expiresAt) <= time()) {
                $this->query($key)->update([
                    'state' => 'expired',
                    'expires_at' => DB::raw('clock_timestamp()'),
                    'creation_token' => null,
                    'creation_lease_until' => null,
                ]);

                return;
            }
            $update = ['provider_uri' => $asset->uri, 'state' => $asset->state, 'expires_at' => $asset->expiresAt];
            if ($asset->fileSizeBytes !== null) {
                $update['file_size_bytes'] = $asset->fileSizeBytes;
            }
            $this->query($key)->update($update);
        } else {
            if ($call->purpose === OperationPurpose::Lookup && $row->nullableString('provider_name') !== $asset->name) {
                throw new OperationDenied('asset_lookup_identity_drift');
            }
            $cost = DB::table('llm_provider_calls')->where('physical_call_id', $call->authorization->physicalCallId)->value('cost_actual');
            if (! is_string($cost)) {
                throw new OperationDenied('asset_cost_unsettled');
            }
            $cost = FinancialAmount::normalize($cost);
            $values = ['provider_name' => $asset->name, 'creation_state' => 'active', 'expires_at' => $asset->expiresAt];
            // Lookups never overwrite the original create/storage financial fact.
            if ($call->purpose !== OperationPurpose::Lookup) {
                $values['cost'] = $call->purpose === OperationPurpose::CacheRefresh
                    ? ($row->string('creation_state') === 'creating' ? bcadd($row->decimal('cost'), $cost, 8) : $row->decimal('cost')) : $cost;
            }
            $this->query($key)->update($values);
        }
    }

    /** A verified lookup 404 or delete invalidates a handle, never authorizes a new operation by itself. */
    public function expire(FileAssetKey|ContextCacheKey $key, ProviderCall $call): void
    {
        $this->assertCall($key, $call, lookup: true);
        if (! in_array($call->purpose, [OperationPurpose::Lookup, OperationPurpose::Delete], true)) {
            throw new OperationDenied('asset_lookup_required');
        }
        $this->query($key)->update([
            $key instanceof FileAssetKey ? 'state' : 'creation_state' => $key instanceof FileAssetKey && $call->purpose === OperationPurpose::Delete ? 'deleted' : 'expired',
            'expires_at' => DB::raw('clock_timestamp()'),
            'creation_token' => null,
            'creation_lease_until' => null,
        ]);
    }

    /** @return array{files: int, caches: int} */
    public function pruneExpired(): array
    {
        return DB::transaction(fn (): array => [
            'files' => $this->deleteExpired(table: 'llm_file_assets', state: 'state'),
            'caches' => $this->deleteExpired(table: 'llm_context_caches', state: 'creation_state'),
        ]);
    }

    private function deleteExpired(string $table, string $state): int
    {
        return DB::table($table)
            ->whereRaw('expires_at <= statement_timestamp()')
            ->where(column: $state, operator: '<>', value: 'creating')
            ->whereNotExists(function (Builder $requests) use ($table): void {
                // Pending lookups may need the expired local handle to recover a receipt.
                $requests->selectRaw('1')->from('llm_provider_calls as c')
                    ->join(table: 'llm_provider_requests as r', first: 'r.logical_request_id', operator: '=', second: 'c.logical_request_id')
                    ->whereIn(column: 'r.state', values: ['prepared', 'sending', 'unknown'])
                    ->whereColumn(first: 'c.provider_id', operator: "{$table}.provider_id")
                    ->where(function (Builder $accountMatch) use ($table): void {
                        $accountMatch->whereColumn(first: 'c.account_id', operator: "{$table}.account_id");
                        if ($table === 'llm_file_assets') {
                            $accountMatch->orWhereRaw("((r.context_json)::jsonb->>'catalog_account_id') = {$table}.account_id");
                        }
                    })
                    ->whereColumn(first: 'c.api_surface', operator: "{$table}.api_surface")
                    ->where(function (Builder $operations) use ($table): void {
                        $operations->whereIn(column: 'r.purpose', values: [OperationPurpose::Lookup->value, OperationPurpose::Delete->value])
                            ->orWhereColumn(first: 'c.physical_call_id', operator: "{$table}.creation_token");
                    });
            })
            ->delete();
    }

    private function assertCall(FileAssetKey|ContextCacheKey $key, ProviderCall $call, bool $lookup = false): void
    {
        $key instanceof FileAssetKey ? $key->assertContext($call->context) : null;
        if ($key instanceof ContextCacheKey && $key->context != $call->context
            || ! in_array($call->purpose, $key instanceof FileAssetKey
                ? [OperationPurpose::FileUpload, ...($lookup ? [OperationPurpose::Lookup, OperationPurpose::Delete] : [])]
                : [OperationPurpose::CacheCreate, OperationPurpose::CacheRefresh, ...($lookup ? [OperationPurpose::Lookup] : [])], true)) {
            throw new OperationDenied('asset_operation_identity_drift');
        }
    }

    private function query(FileAssetKey|ContextCacheKey $key): Builder
    {
        return DB::table($key instanceof FileAssetKey ? 'llm_file_assets' : 'llm_context_caches')->where($this->identity($key));
    }

    private function row(Builder $query): ?ProviderRow
    {
        return ProviderRow::one($query->toSql(), $query->getBindings());
    }

    /** @return array<string, mixed> */
    private function identity(FileAssetKey|ContextCacheKey $key): array
    {
        $provider = ProviderRow::one('SELECT id FROM llm_providers WHERE code=?', [$key->context->provider])
            ?? throw new OperationDenied('provider_configuration_hold');
        $accountScope = $key instanceof FileAssetKey
            ? ($key->context->catalogAccountId ?? $key->context->account)
            : $key->context->account;
        $identity = ['provider_id' => $provider->int('id'), 'account_id' => $accountScope, 'api_surface' => $key->context->apiVersion];
        if ($key instanceof FileAssetKey) {
            return [...$identity, 'content_hash' => '\\x'.$key->contentHash, 'mime' => $key->mime];
        }

        return [...$identity, 'model' => $key->context->model, 'system_hash' => '\\x'.$key->systemHash,
            'schema_tool_policy_hash' => '\\x'.$key->schemaToolPolicyHash, 'representation_hash' => '\\x'.$key->representationHash,
            'content_ordering_hash' => '\\x'.$key->contentOrderingHash];
    }
}

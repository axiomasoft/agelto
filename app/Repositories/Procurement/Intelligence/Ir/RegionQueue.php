<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use DomainException;
use Illuminate\Support\Facades\DB;

/** One durable record per region, serialized by current document, independent of the Redis worker. */
final readonly class RegionQueue
{
    private const string PREFIX = 'document-region/1:';

    public function __construct(private PipelineRunStateRepository $states) {}

    public function actor(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    public function version(int $id): DocumentVersion
    {
        return DocumentVersion::query()->findOrFail($id);
    }

    /** @return list<string> */
    public function otherTargetIds(string $id): array
    {
        return array_values(ExecutionTarget::query()->where('id', '<>', $id)->get(['id'])
            ->map(fn (ExecutionTarget $target): string => $target->id)->all());
    }

    /** @return list<string> */
    public function accepted(int $version, string $digest): array
    {
        $keys = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
            ->whereLike('namespace', self::PREFIX.'%')->whereNull('expires_at')->where('payload->status', 'received')->where('payload->digest', $digest)
            ->pluck('namespace')->all();

        return array_values(array_map(static fn (string $key): string => substr($key, strlen(self::PREFIX)), array_filter($keys, 'is_string')));
    }

    public function enabled(): bool
    {
        return DB::table('prc_control_scopes')->whereIn('scope_key', [
            ScopeKind::System->value, ScopeKind::Documents->value, ControlScopeKey::stage(StageCode::Screening)->value, ControlScopeKey::stage(StageCode::Extraction)->value,
        ])->where('desired_mode', 'enabled')->count() === 4;
    }

    /**
     * Failure after claiming leaves an unresolved request. Never redispatch by timeout.
     *
     * @param  array<string,mixed>  $data
     */
    public function transition(DocumentVersion $version, string $digest, string $key, ?string $from, string $to, array $data): string
    {
        return DB::transaction(function () use ($version, $digest, $key, $from, $to, $data): string {
            $current = DB::table('prc_documents')->where('id', $version->document_id)
                ->whereNull('removed_at')->whereNull('deduplicated_by_document_id')->lockForUpdate()->value('current_version_id');
            $proof = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version->id)
                ->where('namespace', DocumentIrProof::KEY)->whereNull('expires_at')->lockForUpdate()->value('payload->digest');
            if ($current !== $version->id || $proof !== $digest) {
                throw new DomainException('region_source_changed');
            }
            $namespace = self::PREFIX.$key;
            $json = $this->states->getDocumentVersionState($version->id, $namespace, true);
            $row = $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($row) || ($json !== null && (! is_string($row['status'] ?? null) || ($row['digest'] ?? null) !== $digest))) {
                throw new DomainException('region_state_invalid');
            }
            if (($row['status'] ?? null) !== $from) {
                return is_string($row['status'] ?? null) ? $row['status'] : 'missing';
            }
            if ($to === 'sending') {
                if (! $this->enabled()) {
                    return 'pending';
                }
                // The document lock serializes claims across all regions, even after an IR rebuild.
                $budget = config()->integer('intel.ir.region_calls_per_version');
                $calls = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version->id)
                    ->whereLike('namespace', self::PREFIX.'%')->whereIn('payload->status', ['sending', 'received']);
                if ($budget < 1 || $budget > 16 || $calls->count() >= $budget || $calls->where('payload->status', 'sending')->exists()) {
                    return 'blocked';
                }
            }
            $this->states->putDocumentVersionState($version->id, $namespace,
                json_encode(['status' => $to, 'digest' => $digest, $to.'_at' => now()->toISOString()] + $data + $row, JSON_THROW_ON_ERROR), ttlDays: null);

            return 'changed';
        });
    }
}

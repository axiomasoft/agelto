<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use Illuminate\Support\Facades\DB;

/** Physical content is shared, but a proof is scoped to a single immutable observation. */
final readonly class IrReceiptRepository
{
    public function matches(int $version, string $sha): bool
    {
        return DB::table('prc_document_versions')->where('id', $version)
            ->whereRaw("encode(content_hash,'hex')=?", [$sha])->exists();
    }

    public function get(int $version, string $sha): ?string
    {
        $payload = DB::table('prc_document_version_runtime_states as p')
            ->join('prc_document_versions as v', 'v.id', '=', 'p.document_version_id')
            ->where('v.id', $version)->whereNull('p.expires_at')->where('p.namespace', DocumentIrProof::KEY)
            ->whereRaw("encode(v.content_hash,'hex')=?", [$sha])->value('p.payload');

        return is_string($payload) ? $payload : null;
    }

    /** @param array<string,int|string|bool> $receipt */
    public function put(int $version, array $receipt): void
    {
        DB::table('prc_document_version_runtime_states')->upsert([[
            'document_version_id' => $version, 'namespace' => DocumentIrProof::KEY,
            'expires_at' => null, 'updated_at' => now(), 'payload' => json_encode($receipt, JSON_THROW_ON_ERROR),
        ]], ['document_version_id', 'namespace'], ['payload', 'expires_at', 'updated_at']);
    }
}

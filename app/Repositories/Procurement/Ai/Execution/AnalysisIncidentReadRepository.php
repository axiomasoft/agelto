<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Process\ControlScope;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisIncidentReadRepository
{
    public function unresolved(ContentHash $fingerprint): bool
    {
        return DB::table('prc_process_incidents')
            ->whereRaw("fingerprint = decode(?, 'hex')", [$fingerprint->hex])
            ->where('state', '<>', 'resolved')
            ->exists();
    }

    public function pendingDocuments(): int
    {
        return Document::query()
            ->whereIn('status', [
                DocumentStatus::Discovered->value,
                DocumentStatus::Downloaded->value,
                DocumentStatus::Prepared->value,
            ])
            ->where('failed_permanently', false)
            ->count();
    }

    public function scope(string $scopeKey): ?ControlScope
    {
        return ControlScope::query()->where('scope_key', $scopeKey)->first();
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Services\Llm\Contracts\LlmIncidentGateway;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Bridges LLM routing exhaustion/recovery incidents to prc_process_incidents and document backlog counts.
 */
final readonly class ProcessLlmIncidentGateway implements LlmIncidentGateway
{
    private const string EXHAUSTED_FINGERPRINT_KEY = 'llm_all_routes_exhausted:v1';

    public function __construct(
        private IncidentRepository $incidents,
        private ProcessTransaction $transactions,
    ) {}

    public function openAllRoutesExhausted(array $evidence): void
    {
        $fingerprint = ContentHash::of(self::EXHAUSTED_FINGERPRINT_KEY);

        $this->transactions->run(function () use ($fingerprint, $evidence): void {
            $this->incidents->open(
                fingerprint: $fingerprint,
                scopeKey: 'system',
                kind: 'llm_all_routes_exhausted',
                evidence: $evidence,
                incidentId: ProcessUuid::random(),
                eventId: ProcessUuid::random(),
                projectionMessageId: ProcessUuid::random(),
            );
        });
    }

    public function resolveAllRoutesExhausted(): bool
    {
        $fingerprint = ContentHash::of(self::EXHAUSTED_FINGERPRINT_KEY);

        $hasUnresolved = DB::table('prc_process_incidents')
            ->whereRaw("fingerprint = decode(?, 'hex')", [$fingerprint->hex])
            ->where('state', '<>', 'resolved')
            ->exists();

        if (! $hasUnresolved) {
            return false;
        }

        return $this->transactions->run(fn (): bool => $this->incidents->resolveByFingerprint(
            fingerprint: $fingerprint,
            reasonCode: 'llm_routes_restored',
            eventId: ProcessUuid::random(),
            projectionMessageId: ProcessUuid::random(),
        ));
    }

    public function countPendingDocuments(): int
    {
        return Document::query()
            ->whereIn('status', [
                DocumentStatus::Discovered->value,
                DocumentStatus::Downloaded->value,
                DocumentStatus::Prepared->value,
                DocumentStatus::Screened->value,
            ])
            ->where('failed_permanently', false)
            ->count();
    }
}

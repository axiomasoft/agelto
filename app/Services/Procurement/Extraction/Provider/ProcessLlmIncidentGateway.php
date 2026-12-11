<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlChangeStatus;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Process\ControlScope;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Bridges LLM routing exhaustion/recovery incidents to prc_process_incidents and document backlog counts.
 */
final readonly class ProcessLlmIncidentGateway implements LlmIncidentGateway
{
    private const string EXHAUSTED_FINGERPRINT_KEY = 'llm_all_routes_exhausted:v1';

    /** @var list<StageCode> */
    private const array ANALYSIS_STAGES = [
        StageCode::Screening,
        StageCode::Extraction,
    ];

    public function __construct(
        private IncidentRepository $incidents,
        private ProcessTransaction $transactions,
        private ControlRepository $controls,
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
            ])
            ->where('failed_permanently', false)
            ->count();
    }

    public function pauseAnalysisScopes(string $reason): array
    {
        $definitions = [
            new ScopeDefinition(ScopeKind::System, ScopeKind::System->value, null),
            new ScopeDefinition(ScopeKind::Documents, ScopeKind::Documents->value, ScopeKind::System->value),
        ];
        $stageScopeKeys = [];
        foreach (self::ANALYSIS_STAGES as $stage) {
            $scopeKey = ScopeKind::Documents->value.':stage:'.$stage->value;
            $stageScopeKeys[] = $scopeKey;
            $definitions[] = new ScopeDefinition(ScopeKind::Stage, $scopeKey, ScopeKind::Documents->value);
        }

        $safeReason = mb_substr(trim($reason) !== '' ? trim($reason) : 'no_active_llm_accounts', 0, 200);

        $this->transactions->run(function () use ($definitions): void {
            $this->controls->ensureScopes($definitions);
        });

        return $this->transactions->run(function () use ($stageScopeKeys, $safeReason): array {
            $paused = [];
            foreach ($stageScopeKeys as $scopeKey) {
                $row = ControlScope::query()->where('scope_key', $scopeKey)->first();
                if ($row === null || $row->desired_mode === ControlMode::Paused) {
                    continue;
                }

                $result = $this->controls->setMode(
                    scopeKey: $scopeKey,
                    mode: ControlMode::Paused,
                    changedBy: null,
                    reason: $safeReason,
                    expectedVersion: $row->control_version,
                    eventId: ProcessUuid::random(),
                    projectionMessageId: ProcessUuid::random(),
                );

                if ($result->status === ControlChangeStatus::Applied) {
                    $paused[] = $scopeKey;
                }
            }

            return $paused;
        });
    }

    public function resumeAnalysisScopes(string $reason, ?int $changedBy = null): array
    {
        $stageScopeKeys = [];
        foreach (self::ANALYSIS_STAGES as $stage) {
            $stageScopeKeys[] = ScopeKind::Documents->value.':stage:'.$stage->value;
        }

        $safeReason = mb_substr(trim($reason) !== '' ? trim($reason) : 'llm_account_reactivated', 0, 200);

        return $this->transactions->run(function () use ($stageScopeKeys, $safeReason, $changedBy): array {
            $resumed = [];
            foreach ($stageScopeKeys as $scopeKey) {
                $row = ControlScope::query()->where('scope_key', $scopeKey)->first();
                if ($row === null || $row->desired_mode !== ControlMode::Paused) {
                    continue;
                }

                $result = $this->controls->setMode(
                    scopeKey: $scopeKey,
                    mode: ControlMode::Enabled,
                    changedBy: $changedBy,
                    reason: $safeReason,
                    expectedVersion: $row->control_version,
                    eventId: ProcessUuid::random(),
                    projectionMessageId: ProcessUuid::random(),
                );

                if ($result->status === ControlChangeStatus::Applied) {
                    $resumed[] = $scopeKey;
                }
            }

            return $resumed;
        });
    }
}

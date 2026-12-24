<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document\Admission;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Repositories\Procurement\Document\DocumentAccessReadRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;

/** Separate, explicit maintenance pass. Never run as a side effect of admission. */
final readonly class DetachedDemand
{
    private const string CANDIDATES = "SELECT d.id,d.head_generation,i.id AS intent_id
        FROM prc_operation_intents i JOIN prc_documents d ON d.id::text=i.subject_id
        WHERE i.stage='".StageCode::Download->value."' AND i.subject_kind='".SubjectKind::Document->value."' AND i.state='".IntentState::Pending->value."'
          AND d.current_version_id IS NULL AND d.head_generation=i.expected_head_generation
          AND d.acquisition_cycle_seq=i.cycle_seq AND d.removed_at IS NULL
          AND NOT ".DocumentAccessReadRepository::LIVE_REFERENCE_SQL.'
          AND NOT EXISTS (SELECT FROM prc_process_runs r WHERE '.DocumentWorkRepository::OPEN_MANUAL_REQUEST_SQL.")
          AND NOT EXISTS (SELECT FROM prc_operation_intents other WHERE other.stage=i.stage
              AND other.subject_kind=i.subject_kind AND other.subject_id=i.subject_id
              AND other.id<>i.id AND other.state IN ('".IntentState::Active->value."','".IntentState::Pending->value."'))
          AND NOT EXISTS (SELECT FROM prc_process_work w WHERE w.intent_id=i.id)";

    public function __construct(private ProcessTransaction $transactions, private IntentRepository $intents) {}

    /** @return list<LedgerRow> */
    public function preview(int $afterId = 0): array
    {
        return LedgerRow::all(self::CANDIDATES.' AND d.id>? ORDER BY d.id LIMIT 50', [$afterId]);
    }

    /** Only the exact previewed cycle may be retired. A concurrent reattachment wins. */
    public function retire(int $documentId, int $generation, ProcessUuid $intent): ?string
    {
        return $this->transactions->run(function () use ($documentId, $generation, $intent): ?string {
            if (LedgerRow::one('SELECT id FROM prc_documents WHERE id=? AND head_generation=? FOR UPDATE SKIP LOCKED',
                [$documentId, $generation]) === null) {
                return null;
            }
            if (LedgerRow::one(self::CANDIDATES.' AND d.id=? AND i.id=? FOR UPDATE OF i SKIP LOCKED',
                [$documentId, $intent->value]) === null) {
                return null;
            }
            $this->intents->retirePendingLocked(StageCode::Download, new SubjectKey(SubjectKind::Document, $documentId));

            return 'lost_reference';
        });
    }
}

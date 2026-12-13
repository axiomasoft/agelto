<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Process;

use App\Dto\Procurement\Process\Governance\WorkMutationResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Governance\AuthorityGap;
use App\Enums\Procurement\Process\Governance\ManualRetryKind;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Work\WorkMutationRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;

/** У всех ручных повторов один порядок блокировок и стабильные идентификаторы при перечитывании снимка. */
final readonly class RetryWork
{
    private const int MAX_RELOADS = 3;

    public function __construct(
        private AuthorityRepository $authority,
        private WorkMutationRepository $mutations,
        private ProcessTransaction $transaction,
    ) {}

    public function execute(
        ManualRetryKind $kind,
        WorkId $workId,
        int $expectedTransitionSeq,
        ProcessUuid $commandId,
        string $reason,
        ?int $actorId,
    ): WorkMutationResult {
        $ids = [
            'intent' => ProcessUuid::random(),
            'work' => ProcessUuid::random(),
            'work_event' => ProcessUuid::random(),
            'work_projection' => ProcessUuid::random(),
            'event' => ProcessUuid::random(),
            'projection' => ProcessUuid::random(),
            'feed' => ProcessUuid::random(),
        ];
        for ($reload = 0; $reload < self::MAX_RELOADS; $reload++) {
            $snapshot = $this->authority->readRecoverySnapshot($workId, true);
            if ($snapshot instanceof AuthorityGap) {
                return WorkMutationResult::refused($snapshot === AuthorityGap::WorkMissing ? WorkMutationStatus::NotFound : WorkMutationStatus::SnapshotChanged);
            }
            $result = $this->transaction->run(fn (): WorkMutationResult|PrefixFailure => $this->mutations->retryFaulted(
                $snapshot, $expectedTransitionSeq, $commandId, $reason, $actorId, $ids, $kind,
            ));
            if ($result instanceof WorkMutationResult) {
                return $result;
            }
        }

        return WorkMutationResult::refused(WorkMutationStatus::SnapshotChanged);
    }
}

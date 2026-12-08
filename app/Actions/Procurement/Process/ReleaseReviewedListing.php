<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Process;

use App\Dto\Procurement\Process\Governance\WorkMutationResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\AuthorityGap;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Work\WorkMutationRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Str;

/** Возвращает проверенное оператором окно в очередь с прежним work и историей попыток. */
final readonly class ReleaseReviewedListing
{
    private const int MAX_RELOADS = 3;

    public function __construct(
        private AuthorityRepository $authority,
        private WorkMutationRepository $mutations,
        private ProcessTransaction $transaction,
    ) {}

    public function execute(WorkId $workId, string $reason, int $expectedTransitionSeq, int $actorId): WorkMutationResult
    {
        $ids = [
            'event' => new ProcessUuid(Str::lower((string) Str::uuid())),
            'projection' => new ProcessUuid(Str::lower((string) Str::uuid())),
            'feed' => new ProcessUuid(Str::lower((string) Str::uuid())),
        ];
        for ($reload = 0; $reload < self::MAX_RELOADS; $reload++) {
            $snapshot = $this->authority->readRecoverySnapshot($workId, true);
            if ($snapshot instanceof AuthorityGap) {
                return WorkMutationResult::refused($snapshot === AuthorityGap::WorkMissing ? WorkMutationStatus::NotFound : WorkMutationStatus::SnapshotChanged);
            }
            if ($snapshot->handler->stage !== StageCode::Listing) {
                return WorkMutationResult::refused(WorkMutationStatus::NotEligible);
            }
            $result = $this->transaction->run(fn (): WorkMutationResult|PrefixFailure => $this->mutations->releaseReviewedWork(
                $snapshot, $reason, $expectedTransitionSeq, $actorId, $ids,
            ));
            if ($result instanceof WorkMutationResult) {
                return $result;
            }
        }

        return WorkMutationResult::refused(WorkMutationStatus::SnapshotChanged);
    }
}

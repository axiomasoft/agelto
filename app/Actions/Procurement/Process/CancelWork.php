<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Process;

use App\Dto\Procurement\Process\Governance\WorkMutationResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Governance\AuthorityGap;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Exceptions\Procurement\Process\ProviderLinkageUnavailable;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Work\WorkMutationRepository;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Str;

/**
 * Hard cancel одного nonterminal work: короткая full-prefix tx с optimistic
 * transition_seq. Увеличивает generation, поэтому поздняя публикация владельца невозможна, и
 * освобождает всю admission group. Отмена run (CancelRun) shared work других runs не затрагивает.
 * Caller проверяет RBAC и передаёт ожидаемую transition_seq для защиты от устаревшей команды.
 */
final readonly class CancelWork
{
    private const int MAX_RELOADS = 3;

    public function __construct(
        private AuthorityRepository $authority,
        private WorkMutationRepository $mutations,
        private RecoveryReconciler $recovery,
        private ProcessTransaction $transaction,
    ) {}

    public function execute(WorkId $workId, string $reason, ?int $expectedTransitionSeq = null, ?int $actorId = null): WorkMutationResult
    {
        $ids = [];
        foreach (['event', 'projection', 'feed'] as $name) {
            $ids[$name] = new ProcessUuid(Str::lower((string) Str::uuid()));
        }
        $provider = $this->recovery->providerResolver();
        for ($reload = 0; $reload < self::MAX_RELOADS; $reload++) {
            $snapshot = $this->authority->readRecoverySnapshot($workId, true);
            if ($snapshot instanceof AuthorityGap) {
                return WorkMutationResult::refused($snapshot === AuthorityGap::WorkMissing ? WorkMutationStatus::NotFound : WorkMutationStatus::SnapshotChanged);
            }
            $finding = null;
            try {
                $finding = $provider->inspect($workId, null);
            } catch (DependencyUnavailable|ProviderLinkageUnavailable) {
                $finding = null;
            }
            $result = $this->transaction->run(fn (): WorkMutationResult|PrefixFailure => $this->mutations->cancelWork(
                $snapshot, $reason, $expectedTransitionSeq, $actorId, $provider, $ids, $finding,
            ));
            if ($result instanceof WorkMutationResult) {
                return $result;
            }
        }

        return WorkMutationResult::refused(WorkMutationStatus::SnapshotChanged);
    }
}

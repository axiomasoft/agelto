<?php

declare(strict_types=1);

namespace App\Console\Commands\Llm;

use App\Repositories\Llm\Request\RequestRepository;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'llm:reservations:reconcile')]
final class ReconcileUnknownReservationsCommand extends Command
{
    protected $signature = 'llm:reservations:reconcile
        {--account= : Budget account ID to filter (e.g. openai-estimates)}
        {--older-than-hours=24 : Release unknown reservations older than N hours}
        {--reason=Stale unknown reservation reconciled against provider billing : Audit reason}
        {--dry-run : Show matching reservations without modifying ledger}';

    protected $description = 'Inspect or release stale unknown LLM budget reservations with audit trail';

    public function handle(RequestRepository $requests): int
    {
        $hours = max(1, (int) $this->option('older-than-hours'));
        $account = $this->option('account');
        $accountId = is_string($account) && trim($account) !== '' ? trim($account) : null;
        $reason = is_string($this->option('reason')) && trim((string) $this->option('reason')) !== ''
            ? trim((string) $this->option('reason'))
            : 'Stale unknown reservation reconciled';
        $dryRun = (bool) $this->option('dry-run');

        $result = $requests->releaseStaleUnknownReservations(
            olderThanHours: $hours,
            actor: 'cli:llm:reservations:reconcile',
            reason: $reason,
            accountId: $accountId,
            dryRun: $dryRun,
        );

        $this->info(sprintf(
            '%s: matched=%d, released=%d, amount=%s',
            $dryRun ? 'DRY-RUN' : 'RECONCILED',
            $result['matched'],
            $result['released'],
            $result['released_amount_usd'],
        ));

        return self::SUCCESS;
    }
}

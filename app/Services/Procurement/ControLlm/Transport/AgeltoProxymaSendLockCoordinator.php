<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Transport;

use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Closure;
use ControLlm\ProxymaBridge\Contracts\ProxymaSendLockCoordinator;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Admission\AuthorityLocker;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Domain\Admission\AuthorityLockTier;
use Proxyma\Infrastructure\Database\ConnectionScope;

/**
 * Coordinates Agelto's ProcessTransaction + Proxyma TransactionCoordinator + Finance lock tier
 * during joint ControLlm/Proxyma claimSend() transactions.
 */
final readonly class AgeltoProxymaSendLockCoordinator implements ProxymaSendLockCoordinator
{
    public function __construct(
        private ProcessTransaction $transactions,
        private TransactionCoordinator $coordinator,
        private ConnectionScope $scope,
        private AuthorityLocker $locks,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runJointClaimTransaction(string $physicalCallId, Closure $callback): mixed
    {
        $connection = DB::connection();
        $this->scope->assertSame($connection);

        return $this->transactions->run(
            fn (): mixed => $this->coordinator->locked(
                $connection,
                function ($tx) use ($physicalCallId, $callback): mixed {
                    $this->locks->enter(AuthorityLockTier::Finance, $physicalCallId, $tx);

                    return $callback();
                },
            ),
        );
    }
}

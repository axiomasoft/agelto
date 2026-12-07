<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Execution\LockedTransactionContext;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Tests\Support\ProcessCore\Http\PermitFixtures;

final class ProxymaFixtures
{
    public static function clean(): void
    {
        PermitFixtures::clean();
        // RefreshDatabase заменяет transaction manager после boot package scopes.
        app()->forgetScopedInstances();
        DB::connection()->setTransactionManager(app('db.transactions'));
        ExecutionFixtures::truncateLedger();
        DB::statement('TRUNCATE prc_proxyma_target_links');
    }

    public static function locked(\Closure $callback): mixed
    {
        return DB::transaction(function () use ($callback): mixed {
            $scope = app(ConnectionScope::class);
            $tx = new LockedTransactionContext(DB::connection()->getName(), LedgerFixtures::uuid()->value, hrtime(true), DB::transactionLevel());
            $scope->register($tx);

            return $callback($tx);
        });
    }
}

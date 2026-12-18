<?php

declare(strict_types=1);

use App\Repositories\Cleanup\OutboxCleanup;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Recovery\RetentionPruner;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Policy\TenantKey;

trait UnwrappedCleanupDatabase
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}

uses(WithConsoleEvents::class, UnwrappedCleanupDatabase::class);

final class CheckAfterPrune implements CleanupHandler
{
    public function run(CleanupContext $context): CleanupResult
    {
        try {
            app(TenantContextResolver::class)->resolve();
        } catch (AuthorizationDenied) {
            return new CleanupResult;
        }

        throw new LogicException('Leaked PRUNE');
    }
}

test('плановый PRUNE без пользователя и кандидатов не оставляет право после команды', function (): void {
    $maintenance = app(ProxymaMaintenanceContext::class);
    expect(DB::transactionLevel())->toBe(0)->and(auth()->check())->toBeFalse();
    $this->artisan('cleanup:run --handler=proxyma.retention --dry-run')->expectsOutputToContain('preview_unavailable')->assertSuccessful();
    expect($maintenance->context())->toBeNull()->and(DB::table('cleanup_runs')->count())->toBe(0);
    $this->artisan('cleanup:run --handler=proxyma.retention --due --apply')
        ->expectsOutputToContain('proxyma.retention success eligible=0 deleted=0')->assertSuccessful();
    expect($maintenance->context())->toBeNull()
        ->and(fn () => app(RetentionPruner::class)->prune(TenantKey::system()))->toThrow(AuthorizationDenied::class);

    $maintenance->run(ProxymaMaintenanceContext::PRUNE, function () use ($maintenance): void {
        expect(Artisan::call('proxyma:prune'))->toBe(0)
            ->and($maintenance->isActive(ProxymaMaintenanceContext::PRUNE))->toBeTrue();
    });
    expect($maintenance->context())->toBeNull();
});

test('исключение в запросе pruner закрывает ровно свою область и не блокирует соседа', function (): void {
    $handlers = config('cleanup.handlers');
    $handlers['check.after'] = ['class' => CheckAfterPrune::class] + $handlers['proxyma.retention'];
    config(['cleanup.handlers' => $handlers]);
    $maintenance = app(ProxymaMaintenanceContext::class);
    $connection = DB::connection(config('proxyma.connection'));
    $inject = true;
    $connection->beforeExecuting(static function (string $sql) use (&$inject): void {
        if ($inject && str_contains($sql, 'pxm_operations')) {
            throw new RuntimeException('private payload');
        }
    });
    try {
        $maintenance->run(ProxymaMaintenanceContext::PRUNE, function () use ($maintenance): void {
            expect(Artisan::call('proxyma:prune'))->toBe(1)
                ->and($maintenance->isActive(ProxymaMaintenanceContext::PRUNE))->toBeTrue();
        });
        expect($maintenance->context())->toBeNull();
        $result = app(CleanupPipeline::class)->run(['proxyma.retention', 'check.after'], dryRun: false);
        expect($result['proxyma.retention']->status())->toBe('failed')
            ->and($result['check.after']->status())->toBe('success')
            ->and($maintenance->context())->toBeNull();
    } finally {
        $inject = false;
    }
});

test('outbox пропускает заблокированную голову и возвращается к ней после снятия блокировки', function (): void {
    $now = new DateTimeImmutable('2026-12-18T12:00:00Z');
    $ids = [];
    foreach ([10, 9] as $days) {
        $id = (string) Str::uuid();
        $ids[] = $id;
        DB::table('prc_process_outbox')->insert([
            'message_id' => $id, 'dedup_key' => 'cleanup:'.$id,
            'payload' => '{}', 'kind' => 'projection', 'payload_schema_version' => 1,
            'available_at' => $now->modify("-{$days} days")->format('c'),
            'published_at' => $now->modify("-{$days} days")->format('c'),
        ]);
    }

    $outbox = app(OutboxCleanup::class);
    $context = new CleanupContext($now, 168, 1, false);
    config(['database.connections.cleanup_locker' => DB::connection()->getConfig()]);
    $locker = DB::connection('cleanup_locker');
    $locker->beginTransaction();
    try {
        $locker->table('prc_process_outbox')->where('message_id', $ids[0])->lockForUpdate()->first();
        expect($outbox->batch($context, 200)->deleted)->toBe(1)
            ->and(DB::table('prc_process_outbox')->whereIn('message_id', $ids)->pluck('message_id')->all())->toBe([$ids[0]]);
    } finally {
        $locker->rollBack();
        DB::purge('cleanup_locker');
    }
    expect($outbox->batch($context, 200)->deleted)->toBe(1)
        ->and(DB::table('prc_process_outbox')->whereIn('message_id', $ids)->exists())->toBeFalse();
});

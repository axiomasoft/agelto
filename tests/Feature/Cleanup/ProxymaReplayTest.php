<?php

declare(strict_types=1);

use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use App\Services\Procurement\Proxyma\Panel\AgeltoAuthorizer;
use App\Services\Procurement\Proxyma\Panel\AgeltoTenantContext;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Recovery\RetentionPruner;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Tests\Support\ClaimFixtures;
use Proxyma\Tests\Support\DemandFixtures;
use Proxyma\Tests\Support\QuotaFixtures;
use Proxyma\Tests\Support\ReservationFixtures;
use Tests\Support\ProcessCore\ProxymaReplay\NativePackageReplay;

foreach (['CatalogTestCase', 'SelectionFixtures', 'DemandFixtures', 'ReservationFixtures', 'ClaimFixtures', 'QuotaFixtures'] as $file) {
    require_once dirname(__DIR__, 2).'/Support/ProcessCore/ProxymaReplay/'.$file.'.php';
}

uses(WithConsoleEvents::class, NativePackageReplay::class, DemandFixtures::class, ReservationFixtures::class, ClaimFixtures::class, QuotaFixtures::class);

test('cleanup удаляет только просроченные данные до отправки и не наследует системное право', function (): void {
    $this->tenant = TenantKey::system();
    $this->useTenant($this->tenant);
    $this->initializeQuotaFixture();
    $this->sqlClock('2030-06-01T10:10:00Z');
    [$permit, $sent, $wire] = $this->quotaPrepared();
    $this->claims->claim($permit, $sent, $wire);
    [, $first] = $this->quotaPrepared();
    [, $second] = $this->quotaPrepared();

    // Убираем тестовые полномочия для создания данных до запуска команды.
    $this->app->bind(Authorizer::class, AgeltoAuthorizer::class);
    $this->app->bind(TenantContextResolver::class, AgeltoTenantContext::class);
    DB::setDefaultConnection('pgsql');
    $this->moveSqlClock('2030-07-10T10:12:00Z');
    $this->artisan('proxyma:reconcile')->assertSuccessful();
    $this->artisan('cleanup:run --handler=proxyma.retention --dry-run')->assertSuccessful();
    $ids = [$first->operation->operationId->value, $second->operation->operationId->value];
    expect($this->table('permits')->whereIn('operation_id', $ids)->count())->toBe(2);

    $this->artisan('cleanup:run --handler=proxyma.retention --due --apply')->assertSuccessful();
    expect($this->table('permits')->whereIn('operation_id', $ids)->count())->toBe(0)
        ->and($this->table('permits')->where('operation_id', $sent->operation->operationId->value)->exists())->toBeTrue()
        ->and(app(ProxymaMaintenanceContext::class)->context())->toBeNull()
        ->and(fn () => app(RetentionPruner::class)->prune($this->tenant))->toThrow(AuthorizationDenied::class);
});

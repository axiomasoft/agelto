<?php

namespace Tests;

use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Testing\InteractsWithAzGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Proxyma\Application\Extensions\DefinitionRegistry;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\ReleaseTimings;
use Tests\Support\TestEnvironmentGuard;
use Tests\Support\TestFilesystemIsolation;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithAzGuard;

    protected bool $dropTypes = true;

    protected function setUp(): void
    {
        $started = hrtime(true);
        parent::setUp();

        if (! $this->setUpHasRun) {
            return;
        }

        // AzGuard StorageRegistry and Proxyma scoped DB participants resolve DB::connection()
        // during application bootstrap, before ParallelTesting::setUpTestCase switches to
        // agelto_test_test_{token} via DB::purge() and before RefreshDatabase installs its
        // wrapping db.transactions manager. Rebind them to the active connection.
        $this->app->forgetInstance(StorageRegistry::class);
        $this->app->forgetInstance(ConnectionScope::class);
        $this->app->forgetInstance(ProcessOwnerAuthority::class);
        $this->app->forgetInstance(AdapterSendGuard::class);
        $this->app->forgetInstance(DefinitionRegistry::class);
        $this->app['config']->set('testing.subprocess_coverage_test', hash('sha256', static::class.'::'.$this->nameWithDataSet()));
        $this->setUpInteractsWithAzGuard();
        ReleaseTimings::record('setup', $started);
    }

    /**
     * Падает сразу, если тесты подключились к dev-БД (RefreshDatabase выполняет
     * migrate:fresh — это уничтожило бы данные).
     */
    public function createApplication(): Application
    {
        $started = hrtime(true);
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        assert($app instanceof Application);
        // Core fixtures bind their own handlers explicitly. Set the empty fixture registry before
        // booting so ProxymaPolicyRegistrar does not eagerly construct the full runtime stage graph.
        // Runtime composition tests still resolve the application registration after forgetInstance().
        $app->booting(static function (Application $app): void {
            $app->instance(StageRegistry::class, new StageRegistry);
        });
        $app->make(Kernel::class)->bootstrap();
        ReleaseTimings::record('laravel', $started);

        $started = hrtime(true);

        TestFilesystemIsolation::configure($app);
        TestEnvironmentGuard::assertBootstrapTestDatabase($app);
        TestEnvironmentGuard::assertIsolatedTestFilesystem($app);
        ReleaseTimings::record('isolation', $started);
        Http::preventStrayRequests();
        $app['events']->listen(MigrationsStarted::class, static function (MigrationsStarted $event): void {
            $connection = DB::connection();
            if ($event->method !== 'up' || $connection->getDriverName() !== 'pgsql'
                || $connection->getSchemaBuilder()->hasTable(PackageSchema::tables()['attempts'])) {
                return;
            }

            // migrate:fresh drops tables and triggers, leaving their functions in the test schema.
            $functions = $connection->select(<<<'SQL'
                SELECT p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = current_schema() AND left(p.proname, 4) = 'pxm_'
                    AND p.prorettype = 'trigger'::regtype AND p.pronargs = 0
                SQL);
            foreach ($functions as $function) {
                $name = $connection->getQueryGrammar()->wrap($function->proname);
                $connection->statement("DROP FUNCTION {$name}()");
            }
        });
        // Synchronous fixtures run stages in this process without any Horizon pools.
        if ($app['config']->get('queue.default') === 'sync') {
            $app['config']->set('documents.backpressure.require_consumers', false);
        }

        return $app;
    }
}

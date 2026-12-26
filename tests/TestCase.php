<?php

namespace Tests;

use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use AzGuard\Catalog\Internal\CatalogCache;
use AzGuard\Panels\Internal\PanelRegistry as AzGuardPanelRegistry;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Testing\InteractsWithAzGuard;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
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

    /** @var array<string, array<string, mixed>> immutable per-env config value arrays cached within this process */
    private static array $configCache = [];

    private static ?string $azguardCatalogCachePath = null;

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

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            TestFilesystemIsolation::cleanStagedOutbound($this->app);
        }
        parent::tearDown();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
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

        if (! $app->configurationIsCached()) {
            $envHash = self::environmentConfigHash();
            $cachedConfig = self::$configCache[$envHash] ?? null;
            $app->bind(LoadConfiguration::class, static fn (): LoadConfiguration => new class($envHash, $cachedConfig) extends LoadConfiguration
            {
                /** @param array<string, mixed>|null $cachedConfig */
                public function __construct(
                    private readonly string $envHash,
                    private readonly ?array $cachedConfig,
                ) {}

                protected function loadConfigurationFiles(ApplicationContract $app, ConfigRepository $repository): void
                {
                    if ($this->cachedConfig !== null) {
                        foreach ($this->cachedConfig as $key => $value) {
                            $repository->set($key, $value);
                        }

                        return;
                    }

                    parent::loadConfigurationFiles($app, $repository);
                    $all = $repository->all();
                    if (! TestCase::containsObject($all)) {
                        TestCase::storeConfigCache($this->envHash, $all);
                    }
                }
            });
        }

        $azguardCachePath = self::azguardCatalogCachePath();
        // Core fixtures bind their own handlers explicitly. Set the empty fixture registry before
        // booting so ProxymaPolicyRegistrar does not eagerly construct the full runtime stage graph.
        // Runtime composition tests still resolve the application registration after forgetInstance().
        $app->booting(static function (Application $app) use ($azguardCachePath): void {
            $app->instance(StageRegistry::class, new StageRegistry);
            if ($app['config']->get('azguard.catalog.cache_path') === null) {
                $app['config']->set('azguard.catalog.cache_path', $azguardCachePath);
            }
        });
        $app->make(Kernel::class)->bootstrap();
        if (! is_file($azguardCachePath) && $app['config']->get('azguard.catalog.cache_path') === $azguardCachePath) {
            $registry = $app->make(AzGuardPanelRegistry::class);
            $app->make(CatalogCache::class)->write($registry->buildId(), $registry->snapshot());
        }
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

    /** @param array<array-key, mixed> $values */
    public static function containsObject(array $values): bool
    {
        foreach ($values as $value) {
            if (is_object($value)) {
                return true;
            }
            if (is_array($value) && self::containsObject($value)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $config */
    public static function storeConfigCache(string $envHash, array $config): void
    {
        if (count(self::$configCache) >= 16 && ! isset(self::$configCache[$envHash])) {
            array_shift(self::$configCache);
        }
        self::$configCache[$envHash] = $config;
    }

    private static function environmentConfigHash(): string
    {
        $server = $_SERVER;
        unset($server['REQUEST_TIME'], $server['REQUEST_TIME_FLOAT'], $server['argv'], $server['argc']);
        $snapshot = [
            'getenv' => getenv(),
            'env' => $_ENV,
            'server' => $server,
        ];
        ksort($snapshot['getenv']);
        ksort($snapshot['env']);
        ksort($snapshot['server']);

        return hash('sha256', serialize($snapshot));
    }

    private static function azguardCatalogCachePath(): string
    {
        if (self::$azguardCatalogCachePath !== null) {
            return self::$azguardCatalogCachePath;
        }

        $path = sys_get_temp_dir().'/agelto-azguard-catalog-'.getmypid().'-'.bin2hex(random_bytes(4)).'.php';
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                @unlink($path);
            }
        });

        return self::$azguardCatalogCachePath = $path;
    }
}

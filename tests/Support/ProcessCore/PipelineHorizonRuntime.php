<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Jobs\Procurement\Process\ExecuteWorkJob;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Acquisition\Diagnostics\AcquisitionValidation;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionHandler;
use App\Services\Procurement\Document\RuntimeDownloadHandler;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Platform\Contracts\DocumentUrlPolicy;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver as ProxyResolver;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\GeminiWireCodec;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Horizon\SupervisorCommandString;
use Laravel\Horizon\WorkerCommandString;
use Tests\Support\Doubles\DefaultEnvTargetSelector;

/** Rebuild the exact existing local EIS/OCR/fake-Gemini workflow in real Horizon children. */
final class PipelineHorizonRuntime
{
    public static function boot(string $path): void
    {
        $root = realpath(dirname($path));
        if (getenv('PROCESS_CORE_TEST') !== '1' || ! app()->environment('testing') || $root === false
            || ! str_starts_with($root, '/var/www/html/storage/app/testing/') || basename($path) !== 'pipeline.json' || is_link($path)) {
            throw new \LogicException('Pipeline Horizon fixture requires isolated test storage.');
        }
        $spec = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        config($spec['config']);
        ProxymaCallerFixtures::configure();
        foreach (array_keys($spec['config']['filesystems.disks']) as $disk) {
            Storage::forgetDisk($disk);
        }
        $policy = new UrlPolicy(array_map(CanonicalOrigin::fromUrl(...), $spec['origins']), ['fixture.test' => ['127.0.0.1']]);
        app()->instance(UrlPolicy::class, $policy);
        app()->instance(PlatformRegistry::class, new PlatformRegistry(config()));
        app()->instance(EisCardRoutes::class, new EisCardRoutes($spec['card_routes'], ['Электронный аукцион' => 'ea20']));
        app()->instance(DocumentUrlPolicy::class, new class($spec['document_origin']) implements DocumentUrlPolicy
        {
            public function __construct(private readonly string $origin) {}

            public function assertDocumentUrl(string $url): void
            {
                if (! str_starts_with($url, $this->origin.'/')) {
                    throw new \InvalidArgumentException('Untrusted fixture document origin.');
                }
            }
        });
        app()->instance(RuntimeDownloadHandler::class, app()->makeWith(RuntimeDownloadHandler::class, ['urls' => $policy]));
        app()->bind(AcquisitionHandler::class, static fn ($app, array $params): AcquisitionHandler => new AcquisitionHandler(
            stage: $params['stage'],
            platforms: $app->make(PlatformRegistry::class),
            validation: $app->make(AcquisitionValidation::class),
            routes: $app->make(ProxyResolver::class),
            catalog: $app->make(SourceCatalogRepository::class),
            urls: $policy,
        ));
        $connectionArgs = unserialize(base64_decode($spec['provider']), ['allowed_classes' => true]);
        if (! is_array($connectionArgs) || ! array_is_list($connectionArgs)) {
            throw new \LogicException('Invalid isolated provider fixture.');
        }
        $connection = new AnalysisProviderConnection(...$connectionArgs);
        $connections = new AnalysisProviderConnections;
        $connections->register($connection, preferred: true);
        app()->instance(AnalysisProviderConnections::class, $connections);
        app()->instance(AnalysisTargetSelector::class, new DefaultEnvTargetSelector($connections));
        app(ReceiptPolicies::class)->register($connection->context->provider, new GeminiAssetReceiptPolicy);
        app(ProviderCodecs::class)->register($connection->context->provider, new GeminiWireCodec);
        app()->forgetInstance(StageRegistry::class);
        app(StageRegistry::class);
        SupervisorCommandString::$command = 'exec @php tests/Support/ProcessCore/artisan.php horizon:supervisor';
        WorkerCommandString::$command = 'exec @php tests/Support/ProcessCore/artisan.php horizon:work';
        $supervisors = [];
        foreach (array_keys(config('horizon.defaults')) as $name) {
            $supervisors[$name] = ['maxProcesses' => $name === 'supervisor-1' ? 0 : 1, 'minProcesses' => 1, 'balance' => 'simple', 'sleep' => 1];
        }
        config(['horizon.environments.testing' => $supervisors]);
        Queue::before(static function ($event) use ($root): void {
            $job = unserialize($event->job->payload()['data']['command'] ?? '', ['allowed_classes' => [ExecuteWorkJob::class]]);
            if ($job instanceof ExecuteWorkJob) {
                file_put_contents($root.'/horizon-executions.jsonl', json_encode(['work' => $job->workId, 'pid' => getmypid()], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
            }
        });
    }
}

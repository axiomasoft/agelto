<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningContract;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Providers\GeminiWireCodec;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use Illuminate\Support\Facades\DB;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;

/** Real Process/financial/network owners. Only model response and clock mutations are fixtures. */
final class ProviderSendFixtures
{
    public WorkId $work;

    public ExecutionLease $lease;

    public ProcessUuid $run;

    public ProviderOperationPlan $plan;

    public ProviderWireRequest $wire;

    public AuthorizedProviderOperation $operation;

    public ProcessUuid $target;

    public ProcessUuid $route;

    public RequestProfile $profile;

    public string $period;

    /**
     * @param  (\Closure(ProviderOperationPlan, string): array{ProviderOperationPlan, ProviderWireRequest})|null  $operationFactory
     * @param  (\Closure(): void)|null  $configureRuntime
     */
    public function __construct(public WireFixture $server, bool $tls = false, ?\Closure $operationFactory = null, ?\Closure $configureRuntime = null, bool $extraction = false)
    {
        PermitFixtures::clean();
        $period = FinancialFixtures::reset();
        if ($extraction) {
            ExecutionFixtures::authority([StageCode::Extraction]);
            self::bindExtraction();
        }
        $configureRuntime?->__invoke();
        $this->period = $period;
        app(ProviderCodecs::class)->register('fixture-provider', new GeminiWireCodec);
        $context = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1',
            ['max_output_tokens' => 4096, 'temperature' => '0.25'], ['budget' => 128, 'include_thoughts' => false]);
        $window = AiFixtures::window($context);
        $this->run = $window->run->id;
        $this->work = new WorkId(LedgerFixtures::uuid());
        $input = $extraction ? new ExtractionWindowInput($this->run, $window->windowKey, $window->run->recipe->hash) : new ScreeningInput($window->run->documentVersionId, $window->run->representationHash, $window->run->recipe->hash);
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $this->work,
            input: $input,
            inputRevision: $window->run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        )));
        $this->lease = FinalizeFixtures::running($this->work);
        $snapshot = $window->run->recipe->tasks->task($extraction ? TaskPurpose::Rows : TaskPurpose::Screening);
        $task = $extraction ? $snapshot : (new ScreeningContract)->task($snapshot->prompt);
        $generation = new ProviderGenerationInput($task->prompt, 'fixture untrusted document', (new ProviderSchemaCompiler)->compile($task->schema), purpose: $extraction ? TaskPurpose::Rows : $task->purpose);
        $this->plan = new ProviderOperationPlan(new RequestIdentity($window->run->recipe->hash->hex, $extraction ? $window->subrangeInputHash($window->range)->hex : $window->run->screeningInputHash()->hex, OperationPurpose::Generate, 0, $this->run->value),
            $context, FinancialFixtures::pricing(), $this->work->value->value, generation: $generation);
        $origin = $server->url('/', $tls)->origin;
        $this->wire = (new GeminiGenerateContentClient($origin->value()))->compile($this->plan);
        if ($operationFactory !== null) {
            [$this->plan, $this->wire] = $operationFactory($this->plan, $origin->value());
        }
        $this->operation = app(AnalysisCallCoordinator::class)->authorize($this->lease, $this->run, $this->plan, $period, $this->wire);
        $this->profile = TransportFixtures::profile(['total_seconds' => 4]);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('fixture-provider'), [
            new SourceTargetDefinition('provider:fixture-provider:generate', 'provider', $origin, [$this->profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $this->target = new ProcessUuid(DB::table('prc_source_targets')->where('provider_key', 'fixture-provider')->sole()->id);
        new ProxymaProviderFixtures($this);
        $this->route = new ProcessUuid(DB::table(PackageSchema::tables()['routes'])->where('kind', 'direct')->sole()->id);
        $server->respond('/v1beta/models/fixture-model:generateContent', FinancialFixtures::body(), headers: ['Content-Type' => 'application/json'], method: 'POST');
    }

    public static function bindExtraction(): void
    {
        ExecutionFixtures::registerHandler(StageCode::Extraction);
        app(StageRegistry::class)->bindFinalization(StageCode::Extraction, new ExtractionStageCodec, new FixtureStageResultRepository);
    }

    public function gate(): AnalysisProviderSendGate
    {
        if (! DB::table((new TargetLink)->getTable())->where('source_target_id', $this->target->value)->exists()) {
            new ProxymaProviderFixtures($this);
        }

        return self::gateFor($this->lease, $this->run, $this->target, $this->route, $this->profile, $this->server);
    }

    public static function gateFor(ExecutionLease $lease, ProcessUuid $run, ProcessUuid $target, ProcessUuid $route, RequestProfile $profile, WireFixture|SafeUrl $server, ?ExecutionContext $context = null): AnalysisProviderSendGate
    {
        return app()->make(AnalysisProviderSendGate::class, ['context' => $context ?? app(ExecutionContextFactory::class)->open($lease),
            'runId' => $run, 'target' => $target, 'profile' => $profile, 'urlPolicy' => $server instanceof WireFixture ? $server->policy() : new UrlPolicy([$server->origin], ['fixture.test' => ['127.0.0.1']]),
            'apiKey' => 'fixture-only-key']);
    }

    public function worker(string $action): string
    {
        if (! DB::table((new TargetLink)->getTable())->where('source_target_id', $this->target->value)->exists()) {
            new ProxymaProviderFixtures($this);
        }
        $data = base64_encode(serialize([$this->lease, $this->run, $this->target, $this->route, $this->profile, $this->server->url('/'), $this->wire, $this->operation]));

        return '\\Tests\\Support\\ProcessCore\\FinalizeFixtures::bind(\\App\Enums\Procurement\Process\Core\StageCode::Screening);'
            .'[$lease,$run,$target,$route,$profile,$server,$wire,$operation]=unserialize(base64_decode('.var_export($data, true).'));'
            .'\\Tests\\Support\\ProcessCore\\ProxymaProviderFixtures::configure();'
            .'$gate=\\Tests\\Support\\ProcessCore\\ProviderSendFixtures::gateFor($lease,$run,$target,$route,$profile,$server);'
            .$action;
    }
}

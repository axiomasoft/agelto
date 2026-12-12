<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Capabilities\UnsupportedCapability;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\EndpointCatalog;
use App\Dto\Procurement\Platform\Definition\EndpointDefinition;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinition;
use App\Dto\Procurement\Platform\Definition\RegistryDefinitions;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Platform\Diagnostics\DiagnosticChecks;
use App\Dto\Procurement\Platform\Identity\AdapterVersion;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Parsing\AutoHealMode;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Parsing\Healing\ParsingRuleAutoHealer;
use App\Services\Procurement\Parsing\ParsingRuleManager;
use App\Services\Procurement\Platform\Contracts\DocumentAccessResolver;
use App\Services\Procurement\Platform\Contracts\PlatformChallengeDetector;
use App\Services\Procurement\Platform\Contracts\PlatformDefinitionProvider;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Database\SchemaTables;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

final readonly class AlphaTestChallengeDetector implements PlatformChallengeDetector
{
    public function isChallengeHtml(string $body): bool
    {
        return str_contains($body, 'OVERLAPPING_CHALLENGE_TOKEN');
    }

    public function isChallengeResponse(string $body, ?string $setCookie = null): bool
    {
        return $this->isChallengeHtml($body) || ($setCookie !== null && str_contains($setCookie, 'alpha-chal='));
    }

    public function isTransientErrorHtml(string $body): bool
    {
        return str_contains($body, 'OVERLAPPING_TRANSIENT_TOKEN');
    }
}

final readonly class BetaTestChallengeDetector implements PlatformChallengeDetector
{
    public function isChallengeHtml(string $body): bool
    {
        return str_contains($body, 'BETA_ONLY_CHALLENGE');
    }

    public function isChallengeResponse(string $body, ?string $setCookie = null): bool
    {
        return $this->isChallengeHtml($body);
    }

    public function isTransientErrorHtml(string $body): bool
    {
        return str_contains($body, 'BETA_ONLY_TRANSIENT');
    }
}

final readonly class AlphaChallengeTestDefinition implements PlatformDefinitionProvider
{
    public function definition(): PlatformDefinition
    {
        $profile = new RequestProfile('alpha.detail', 2, 5, 10, 2_097_152, 6_291_456, 1, 1, 1, [], ResponseKind::Text, 'UTF-8', 1);
        $endpoint = new EndpointDefinition('detail', 'alpha.detail', 'http://alpha.test/detail', $profile);
        $pending = new UnsupportedCapability('Alpha test fixture.');

        return new PlatformDefinition(
            code: new PlatformCode('alpha'),
            version: new AdapterVersion('1'),
            registries: new RegistryDefinitions([new RegistryDefinition('main', new SourceIdentifierType('opaque:alpha'))]),
            endpoints: new EndpointCatalog([$endpoint]),
            listing: $pending,
            detail: $pending,
            status: $pending,
            documents: $pending,
            checks: new DiagnosticChecks([]),
            sourceTargets: new SourceTargetDefinitions('alpha', [
                new SourceTargetDefinition('alpha.detail', 'detail', CanonicalOrigin::fromUrl($endpoint->url), [$profile]),
            ]),
            partitioning: $pending,
            challengeDetector: AlphaTestChallengeDetector::class,
        );
    }
}

final readonly class BetaChallengeTestDefinition implements PlatformDefinitionProvider
{
    public function definition(): PlatformDefinition
    {
        $profile = new RequestProfile('beta.detail', 2, 5, 10, 2_097_152, 6_291_456, 1, 1, 1, [], ResponseKind::Text, 'UTF-8', 1);
        $endpoint = new EndpointDefinition('detail', 'beta.detail', 'http://beta.test/detail', $profile);
        $pending = new UnsupportedCapability('Beta test fixture.');

        return new PlatformDefinition(
            code: new PlatformCode('beta'),
            version: new AdapterVersion('1'),
            registries: new RegistryDefinitions([new RegistryDefinition('main', new SourceIdentifierType('opaque:beta'))]),
            endpoints: new EndpointCatalog([$endpoint]),
            listing: $pending,
            detail: $pending,
            status: $pending,
            documents: $pending,
            checks: new DiagnosticChecks([]),
            sourceTargets: new SourceTargetDefinitions('beta', [
                new SourceTargetDefinition('beta.detail', 'detail', CanonicalOrigin::fromUrl($endpoint->url), [$profile]),
            ]),
            partitioning: $pending,
            challengeDetector: BetaTestChallengeDetector::class,
        );
    }
}

beforeEach(function (): void {
    PermitFixtures::clean();
    ProxymaFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

function registerAlphaAndBetaDetectors(): PlatformChallengeResolver
{
    $config = new Repository(config()->all());
    $config->set('platforms.definitions', [
        'alpha' => AlphaChallengeTestDefinition::class,
        'beta' => BetaChallengeTestDefinition::class,
    ]);
    $registry = new PlatformRegistry($config);
    app()->instance(PlatformRegistry::class, $registry);
    $resolver = new PlatformChallengeResolver($registry, app());
    app()->instance(PlatformChallengeResolver::class, $resolver);

    return $resolver;
}

test('PlatformChallengeResolver isolates registered detectors by owning platform code on overlapping input', function (): void {
    $resolver = registerAlphaAndBetaDetectors();
    $alpha = new PlatformCode('alpha');
    $beta = new PlatformCode('beta');

    $overlappingChallenge = '<html><body>OVERLAPPING_CHALLENGE_TOKEN</body></html>';
    $overlappingTransient = '<html><body>OVERLAPPING_TRANSIENT_TOKEN</body></html>';

    expect($resolver->isChallengeHtml($overlappingChallenge, $alpha))->toBeTrue()
        ->and($resolver->isChallengeHtml($overlappingChallenge, $beta))->toBeFalse()
        ->and($resolver->isChallengeHtml($overlappingChallenge, null))->toBeFalse()
        ->and($resolver->isChallengeResponse($overlappingChallenge, 'alpha-chal=1', $alpha))->toBeTrue()
        ->and($resolver->isChallengeResponse($overlappingChallenge, 'alpha-chal=1', $beta))->toBeFalse()
        ->and($resolver->isTransientErrorHtml($overlappingTransient, $alpha))->toBeTrue()
        ->and($resolver->isTransientErrorHtml($overlappingTransient, $beta))->toBeFalse()
        ->and($resolver->isChallengeHtml('BETA_ONLY_CHALLENGE', $beta))->toBeTrue()
        ->and($resolver->isChallengeHtml('BETA_ONLY_CHALLENGE', $alpha))->toBeFalse();
});

test('DownloadHandler, DesktopDownloadController, and ParsingRuleAutoHealer pass owning platform code to PlatformChallengeResolver', function (): void {
    $wire = new WireFixture;
    try {
        $f = new DownloadFixtures($wire);
        $resolver = registerAlphaAndBetaDetectors();

        $alphaPlatform = Platform::factory()->create(['code' => 'alpha', 'name' => 'Alpha']);
        $betaPlatform = Platform::factory()->create(['code' => 'beta', 'name' => 'Beta']);

        $seedWork = function (Platform $platform, string $tag): array {
            $registry = Registry::query()->firstOrCreate(
                ['platform_id' => $platform->id, 'code' => 'fz44'],
                ['name' => '44-ФЗ', 'settings' => []],
            );
            $procurement = Procurement::factory()->create(['platform_id' => $platform->id, 'registry_id' => $registry->id]);
            $doc = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $platform->id]);
            $intent = LedgerFixtures::uuid();
            $runId = LedgerFixtures::uuid();
            $userId = DB::table('users')->value('id') ?? User::factory()->create()->id;
            $accessHash = LedgerFixtures::hash('access-'.$tag);
            $work = new WorkId(LedgerFixtures::uuid());
            $input = new DownloadInput($doc->id, $intent, 1, $accessHash);
            DB::transaction(function () use ($doc, $platform, $intent, $runId, $userId, $accessHash, $work, $input, $tag): void {
                DB::table('prc_procurement_documents')->insert([
                    'procurement_id' => $doc->procurement_id,
                    'document_id' => $doc->id,
                    'observed_at' => now(),
                ]);
                app(RunStoreRepository::class)->storeRun(
                    id: $runId,
                    kind: RunKind::Manual,
                    triggerKey: 'document-analysis:'.$doc->id.':'.$tag,
                    profileId: null,
                    configuration: new VersionedPayload(json_encode(['document_id' => (string) $doc->id], JSON_THROW_ON_ERROR), 1),
                    requestedBy: $userId,
                    eventId: LedgerFixtures::uuid(),
                    projectionMessageId: LedgerFixtures::uuid(),
                );
                app(WorkStoreRepository::class)->storeIntent(
                    $intent,
                    ContentHash::of('doc-challenge-'.$doc->id),
                    StageCode::Download,
                    new SubjectKey(SubjectKind::Document, $doc->id),
                    LedgerFixtures::hash('semantic-'.$doc->id),
                    $accessHash,
                    1,
                    1,
                    IntentState::Active,
                );
                app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                    id: $work,
                    input: $input,
                    inputRevision: 1,
                    intentId: $intent,
                    cohortKey: 'platform:'.$platform->code,
                    platformId: $platform->id,
                    originRunId: $runId,
                    priority: 100,
                    eventId: LedgerFixtures::uuid(),
                    projectionMessageId: LedgerFixtures::uuid(),
                ));
            });
            ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'platform:'.$platform->code);
            $lease = FinalizeFixtures::running($work);
            $context = app(ExecutionContextFactory::class)->open($lease);

            return [$input, $work, $context, $doc];
        };

        // 1. DownloadHandler: beta document with OVERLAPPING_CHALLENGE_TOKEN -> generic HTML block (not alpha's deferral).
        [$betaInput, , $betaContext] = $seedWork($betaPlatform, 'beta-http');
        $binaryDisk = Storage::fake('transfer');
        $challengeHtml = '<html><body><p>OVERLAPPING_CHALLENGE_TOKEN</p></body></html>';
        $binaryDisk->put('beta-body', $challengeHtml);
        $betaBody = new BinaryBodyArtifact(new ArtifactRef('transfer', 'beta-body', ContentHash::of($challengeHtml)), strlen($challengeHtml));
        $betaPlan = new DocumentFetchPlan(
            new OutboundRequestPlan(
                LedgerFixtures::uuid(),
                $f->network->target,
                'GET',
                $wire->url('/beta-doc'),
                TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]),
                TrafficClass::Download,
                IdempotencyClass::ReadOnly,
            ),
            'beta.pdf',
            platform: new PlatformCode('beta'),
        );
        $betaAccess = new class($betaPlan) implements DocumentAccessResolver
        {
            public function __construct(private DocumentFetchPlan $plan) {}

            public function resolve(DownloadInput $input, ExecutionContext $execution, bool $refresh = false): DocumentFetchPlan
            {
                return $this->plan;
            }
        };
        $outbound = Mockery::mock(PlatformOutbound::class);
        $outbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(
            new ResponseEnvelope(status: 200, headers: ['content-type' => ['text/html']], body: $betaBody, wireBytes: strlen($challengeHtml), decodedBytes: strlen($challengeHtml)),
        ));
        $betaOutcome = app()->makeWith(DownloadHandler::class, [
            'access' => $betaAccess,
            'outbound' => $outbound,
            'challenges' => $resolver,
        ])->execute($betaInput, $betaContext);
        expect($betaOutcome)->toBeInstanceOf(StageBlocked::class)
            ->and($betaOutcome->reason)->toBe(BlockedReason::PolicyReview);

        // Same payload on alpha document triggers alpha's detector -> TargetCooldown deferral.
        [$alphaInput, , $alphaContext] = $seedWork($alphaPlatform, 'alpha-http');
        $binaryDisk->put('alpha-body', $challengeHtml);
        $alphaBody = new BinaryBodyArtifact(new ArtifactRef('transfer', 'alpha-body', ContentHash::of($challengeHtml)), strlen($challengeHtml));
        $alphaPlan = new DocumentFetchPlan(
            new OutboundRequestPlan(
                LedgerFixtures::uuid(),
                $f->network->target,
                'GET',
                $wire->url('/alpha-doc'),
                TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]),
                TrafficClass::Download,
                IdempotencyClass::ReadOnly,
            ),
            'alpha.pdf',
            platform: new PlatformCode('alpha'),
        );
        $alphaAccess = new class($alphaPlan) implements DocumentAccessResolver
        {
            public function __construct(private DocumentFetchPlan $plan) {}

            public function resolve(DownloadInput $input, ExecutionContext $execution, bool $refresh = false): DocumentFetchPlan
            {
                return $this->plan;
            }
        };
        $alphaOutbound = Mockery::mock(PlatformOutbound::class);
        $alphaOutbound->shouldReceive('execute')->once()->andReturn(new TransportSucceeded(
            new ResponseEnvelope(status: 200, headers: ['content-type' => ['text/html']], body: $alphaBody, wireBytes: strlen($challengeHtml), decodedBytes: strlen($challengeHtml)),
        ));
        $alphaOutcome = app()->makeWith(DownloadHandler::class, [
            'access' => $alphaAccess,
            'outbound' => $alphaOutbound,
            'challenges' => $resolver,
        ])->execute($alphaInput, $alphaContext);
        expect($alphaOutcome)->toBeInstanceOf(StageDeferred::class)
            ->and($alphaOutcome->reason)->toBe(DeferralReason::WaitingRemoteJob);

        // 2. BrowseHub TaskController: binary payload with OVERLAPPING_CHALLENGE_TOKEN is accepted for beta and rejected for alpha.
        DB::table('prc_browsehub_task_links')->delete();
        DB::table(SchemaTables::table('tasks'))->delete();
        $actor = static fn (): CatalogMutationActor => new CatalogMutationActor(new ActorRef('worker', 'fixture-caller'), 'challenge scoping test', 0, Uuid::random()->value);
        $catalog = app(CatalogCommands::class);
        $endpointId = Uuid::random();
        $catalog->upsertEndpoint(new UpsertEndpointCommand($endpointId, TenantKey::system(), ProxyProtocol::Http, '127.0.0.1', 3128, null, $actor()));
        $routeId = Uuid::random();
        $catalog->upsertRoute(new UpsertRouteCommand($routeId, TenantKey::system(), 'ws-route', RouteKind::Proxy, $endpointId, true, EgressIdentity::explicit('ws-egress'), null, false, $actor()));
        $catalog->upsertProfile(new UpsertRouteProfileCommand(Uuid::random(), TenantKey::system(), 'eis-download', [$routeId], 'uniform_random', $actor()));
        $sync = app(WorkstationSyncService::class);
        $ws = $sync->registerWorkstation('ws-scoping', 'eis-download');
        $bind = static function (string $namespace) use ($sync, $ws, $routeId): void {
            $binding = $sync->bindProfile($ws['workstation_id'], 'prof-1', $routeId->value, namespace: $namespace);
            $sync->recordAckBatch($ws['workstation_id'], [[
                'profile_name' => 'prof-1',
                'desired_generation' => $binding['desired_generation'],
                'applied_generation' => $binding['desired_generation'],
                'apply_status' => 'applied',
            ]]);
        };
        $bind('alpha');
        $token = $ws['token'];

        $pdfPayload = "%PDF-1.4\nOVERLAPPING_CHALLENGE_TOKEN";
        $sha = hash('sha256', $pdfPayload);
        $tasks = app(AgeltoBrowseHubTasks::class);
        $finalizer = app(WorkFinalizer::class);
        $retryAt = new RetryAt(app(ProcessClock::class)->dbNow()->value->modify('+60 seconds'));

        [, $betaDesktopWork, $betaDesktopContext, $betaDoc] = $seedWork($betaPlatform, 'beta-desktop');
        [, $alphaDesktopWork, $alphaDesktopContext, $alphaDoc] = $seedWork($alphaPlatform, 'alpha-desktop');

        $tasks->enqueueDocumentForWork($betaDesktopWork->value, $betaDoc->id, 'https://beta.test/file.pdf', null, 'beta.pdf', 'eis-download', 65536);
        $finalizer->finish($betaDesktopContext->lease(), new StageDeferred(DeferralReason::WaitingRemoteJob, $retryAt));
        test()->withToken($token)->postJson('/api/desktop/v1/downloads/next', [
            'profile_name' => 'prof-1',
            'route_profile_key' => 'eis-download',
            'lease_seconds' => 180,
        ])->assertNoContent();
        $bind('beta');
        $claimBeta = test()->withToken($token)->postJson('/api/desktop/v1/downloads/next', [
            'profile_name' => 'prof-1',
            'route_profile_key' => 'eis-download',
            'lease_seconds' => 180,
        ])->assertOk()->assertJsonPath('task.document_id', $betaDoc->id);
        $betaTaskId = (string) $claimBeta->json('task.id');

        $betaUpload = test()->call(
            method: 'POST',
            uri: "/api/desktop/v1/downloads/{$betaTaskId}/upload",
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/octet-stream',
                'CONTENT_LENGTH' => (string) strlen($pdfPayload),
                'HTTP_X_CONTENT_SHA256' => $sha,
                'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
                'HTTP_X_PROFILE_NAME' => 'prof-1',
                'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $claimBeta->json('task.lease_attempt'),
                'HTTP_X_HTTP_CONTENT_TYPE' => 'application/pdf',
            ],
            content: $pdfPayload,
        );
        $betaUpload->assertOk();

        $tasks->enqueueDocumentForWork($alphaDesktopWork->value, $alphaDoc->id, 'https://alpha.test/file.pdf', null, 'alpha.pdf', 'eis-download', 65536);
        $finalizer->finish($alphaDesktopContext->lease(), new StageDeferred(DeferralReason::WaitingRemoteJob, $retryAt));
        $bind('alpha');
        $claimAlpha = test()->withToken($token)->postJson('/api/desktop/v1/downloads/next', [
            'profile_name' => 'prof-1',
            'route_profile_key' => 'eis-download',
            'lease_seconds' => 180,
        ])->assertOk()->assertJsonPath('task.document_id', $alphaDoc->id);
        $alphaTaskId = (string) $claimAlpha->json('task.id');

        $alphaUpload = test()->call(
            method: 'POST',
            uri: "/api/desktop/v1/downloads/{$alphaTaskId}/upload",
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                'CONTENT_TYPE' => 'application/octet-stream',
                'CONTENT_LENGTH' => (string) strlen($pdfPayload),
                'HTTP_X_CONTENT_SHA256' => $sha,
                'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
                'HTTP_X_PROFILE_NAME' => 'prof-1',
                'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $claimAlpha->json('task.lease_attempt'),
                'HTTP_X_HTTP_CONTENT_TYPE' => 'application/pdf',
            ],
            content: $pdfPayload,
        );
        $alphaUpload->assertStatus(422)->assertJsonPath('code', 'challenge_blocked');

        // 3. ParsingRuleAutoHealer: OVERLAPPING_TRANSIENT_TOKEN rejects alpha's sample but allows beta's sample.
        $manager = app(ParsingRuleManager::class);
        $healer = app(ParsingRuleAutoHealer::class);
        $detailRules = [
            'format' => 'html',
            'dom' => [
                'section_selectors' => ['common_info' => ['.info-section']],
                'field_rows_selectors' => ['.info-row'],
                'label_selectors' => ['.info-label'],
                'value_selectors' => ['.info-value'],
            ],
            'documents' => [
                'container_selectors' => ['.old-docs'],
                'item_selectors' => ['.old-item'],
                'title_selectors' => ['a'],
                'url_selectors' => ['a'],
            ],
            'event_journal' => [
                'row_selectors' => ['.events tr'],
                'date_selectors' => ['td.d'],
                'description_selectors' => ['td.t'],
                'classifications' => [],
            ],
        ];
        $betaRuleSet = $manager->publish($betaPlatform->id, StageCode::Detail, $detailRules, 'beta detail', autoHealMode: AutoHealMode::Propose)->ruleSet->fresh();
        $alphaRuleSet = $manager->publish($alphaPlatform->id, StageCode::Detail, $detailRules, 'alpha detail', autoHealMode: AutoHealMode::Propose)->ruleSet->fresh();

        $sampleHtml = '<html><body><div class="banner">OVERLAPPING_TRANSIENT_TOKEN</div>'
            .'<section class="attachments-box"><div class="doc-row"><a href="/filestore/doc-1.pdf">Документ</a></div></section></body></html>';

        expect($healer->discoverCandidates($betaRuleSet, $sampleHtml, 'documents'))->not->toBeNull()
            ->and($healer->discoverCandidates($alphaRuleSet, $sampleHtml, 'documents'))->toBeNull();
    } finally {
        $wire->stop();
    }
});

<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\Procurement\Ai\RegisterAgentHubWebhookCommand;
use App\Console\Commands\Procurement\Ai\SyncAgentHubCatalogCommand;
use App\Notifications\TelegramLlmAlertNotifier;
use App\Repositories\Procurement\Ai\Reuse\ReusableCorrectionReadRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\ControLlm\AgeltoControLlmPlugin;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubOptions;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubProviderDriver;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWebhookController;
use App\Services\Procurement\ControLlm\AgentHub\Contracts\AgentHubCatalogTransport;
use App\Services\Procurement\ControLlm\AgentHub\Contracts\AgentHubWebhookTransport;
use App\Services\Procurement\ControLlm\Billing\AgeltoBillingCredentialResolver;
use App\Services\Procurement\ControLlm\Billing\AgeltoSpendScopeResolver;
use App\Services\Procurement\ControLlm\Filament\AgeltoPromptScopePresentation;
use App\Services\Procurement\ControLlm\Filament\AnalysisSubjectLinkResolver;
use App\Services\Procurement\ControLlm\Filament\GoldenEvalGateFilamentExtension;
use App\Services\Procurement\ControLlm\Prompts\ParsingDictionaryPromptContextProvider;
use App\Services\Procurement\ControLlm\Prompts\PromptContextGenerator;
use App\Services\Procurement\ControLlm\Rules\AgeltoPurposeAliasResolver;
use App\Services\Procurement\ControLlm\Rules\TerraSingleReuseScoringRule;
use App\Services\Procurement\ControLlm\Rules\WholePdfGeminiRule;
use App\Services\Procurement\ControLlm\Security\AgeltoControLlmAuthorizer;
use App\Services\Procurement\ControLlm\Settings\SpatieLlmRoutingSettingsAdapter;
use App\Services\Procurement\ControLlm\Transport\AgeltoProxymaSendLockCoordinator;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AgentHubProcessWake;
use App\Services\Procurement\Extraction\Provider\ProcessLlmIncidentGateway;
use App\Services\Procurement\Proxyma\Caller\OpenAiCostsOutbound;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Contracts\Authorization\Authorizer;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Contracts\Billing\SpendScopeResolver;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\ReusableCorrectionProvider;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Database\ControLlmSchemaSets;
use ControLlm\Filament\Contracts\PromptScopePresentation;
use ControLlm\Filament\Contracts\ResourceActionExtension;
use ControLlm\Filament\Contracts\SubjectLinkResolver;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Laravel\ControLlmServiceProvider as PackageControLlmServiceProvider;
use ControLlm\ProxymaBridge\Contracts\ProxymaSendLockCoordinator;
use ControLlm\ProxymaBridge\Plugins\ControLlmProxymaPlugin;
use ControLlm\ProxymaBridge\Policy\ProxymaPolicyFilter;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use ReflectionClass;

/**
 * Registers ControLlm core, Filament, Proxyma bridge, host plugin/adapters, and package migrations.
 */
final class ControLlmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $packmanPlugins = $config->get('packman.plugins', []);
        if (! is_array($packmanPlugins)) {
            $packmanPlugins = [];
        }
        if (! in_array(AgeltoControLlmPlugin::class, $packmanPlugins, true)) {
            $packmanPlugins[] = AgeltoControLlmPlugin::class;
            $config->set('packman.plugins', $packmanPlugins);
        }

        $this->app->bind(RoutingSettingsProvider::class, SpatieLlmRoutingSettingsAdapter::class);
        $this->app->bind(SpendScopeResolver::class, AgeltoSpendScopeResolver::class);
        $this->app->bind(Authorizer::class, AgeltoControLlmAuthorizer::class);
        $this->app->bind(PromptScopePresentation::class, AgeltoPromptScopePresentation::class);
        $this->app->bind(SubjectLinkResolver::class, AnalysisSubjectLinkResolver::class);
        $this->app->bind(ResourceActionExtension::class, GoldenEvalGateFilamentExtension::class);
        $this->app->bind(ProxymaSendLockCoordinator::class, AgeltoProxymaSendLockCoordinator::class);
        $this->app->bind(OpenAiCostsTransport::class, OpenAiCostsOutbound::class);
        $this->app->bind(AgentHubCatalogTransport::class, AgentHubNetwork::class);
        $this->app->bind(AgentHubWebhookTransport::class, AgentHubNetwork::class);
        $this->app->bind(AsyncOperationWake::class, AgentHubProcessWake::class);
        $this->app->bind(AgentHubOptions::class, static fn (): AgentHubOptions => AgentHubOptions::fromConfig());
        $this->app->bind(AgentHubProviderDriver::class, static fn (Application $app): AgentHubProviderDriver => new AgentHubProviderDriver(
            agentHubOptions: $app->make(AgentHubOptions::class),
            wireOptions: $app->make(WireOptions::class),
            options: $app->make(ControLlmOptions::class),
        ));
        $this->app->bind(AgentHubCatalogSynchronizer::class, static fn (Application $app): AgentHubCatalogSynchronizer => new AgentHubCatalogSynchronizer(
            transport: $app->make(AgentHubCatalogTransport::class),
            targets: $app->make(ExecutionTargetRepository::class),
            validator: $app->make(CanonicalSchemaValidator::class),
        ));
        $this->app->bind(AgentHubWebhookController::class, static fn (Application $app): AgentHubWebhookController => new AgentHubWebhookController(
            operations: $app->make(AsyncOperationRepository::class),
            wake: $app->make(AsyncOperationWake::class),
            options: $app->make(ControLlmOptions::class),
            agentHubOptions: $app->make(AgentHubOptions::class),
            credentials: $app->bound(CredentialResolver::class) ? $app->make(CredentialResolver::class) : null,
        ));
        $this->app->bind(LlmAlertNotifier::class, TelegramLlmAlertNotifier::class);
        $this->app->bind(LlmIncidentGateway::class, ProcessLlmIncidentGateway::class);
        $this->app->bind(PromptScopeRegistry::class, fn () => $this->app->make(DocumentAnalyzerRegistry::class));
        $this->app->bind(ReusableCorrectionProvider::class, ReusableCorrectionReadRepository::class);

        $this->app->singleton(WholePdfGeminiRule::class);
        $this->app->singleton(TerraSingleReuseScoringRule::class);
        $this->app->singleton(AgeltoPurposeAliasResolver::class);
        $this->app->singleton(PromptContextGenerator::class);
        $this->app->singleton(ParsingDictionaryPromptContextProvider::class);

        $this->app->bindIf(ControLlmPlugin::class, static fn (): ControLlmPlugin => new ControLlmPlugin);
        $this->app->bindIf(ControLlmProxymaPlugin::class, static fn (): ControLlmProxymaPlugin => new ControLlmProxymaPlugin);
        $this->app->singleton(ProxymaPolicyFilter::class);
        $this->app->bindIf(
            ProxymaDispatchProofVerifier::class,
            static fn (Application $app): ProxymaDispatchProofVerifier => new ProxymaDispatchProofVerifier(
                $app->make(AttemptProofQueries::class),
            ),
        );

        $this->app->register(PackageControLlmServiceProvider::class);
        $this->app->extend(CredentialResolver::class, static fn (CredentialResolver $resolver, Application $app): CredentialResolver => new AgeltoBillingCredentialResolver(
            $resolver,
            $app->make(ConfigRepository::class),
        ));
        ExtensionRegistrar::builtInFor($this->app, ControLlmProxymaPlugin::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(ControLlmSchemaSets::migrationsPath());
        $this->app->make(GoldenEvalGateFilamentExtension::class)->registerPageActions();

        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncAgentHubCatalogCommand::class,
                RegisterAgentHubWebhookCommand::class,
            ]);
        }

        $filamentFile = (new ReflectionClass(ControLlmPlugin::class))->getFileName();
        if (is_string($filamentFile)) {
            $filamentRoot = dirname($filamentFile, 2);
            $this->loadTranslationsFrom($filamentRoot.'/resources/lang', 'controllm');
            $this->loadViewsFrom($filamentRoot.'/resources/views', 'controllm');
        }
    }
}

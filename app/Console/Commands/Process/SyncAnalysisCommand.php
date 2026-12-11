<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\Providers\AgeltoProviderNetworkCatalog;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'process:sync-analysis')]
#[Signature('process:sync-analysis {--profile=} {--agenthub=} {--period-start=} {--period-end=} {--cap=} {--reason=} {--hard-exposure=}')]
final class SyncAnalysisCommand extends Command
{
    public function handle(AnalysisConfiguration $config, ProcessAuthoritySync $authority,
        FinancialReservationRepository $finance, SourceCatalogSync $catalog, AgeltoProviderNetworkCatalog $providerFactory,
        ExecutionTargetRepository $executionTargets): int
    {
        $hubId = $this->option('agenthub');
        try {
            $hub = is_string($hubId) && $hubId !== '' ? AgeltoAgentHubConnection::configured($hubId) : null;
        } catch (OperationDenied $denied) {
            $this->error('Некорректная или неактивная конфигурация --agenthub: '.$denied->getMessage());

            return self::INVALID;
        }
        if ($hub !== null && $this->option('profile') !== null) {
            $this->error('Choose a single analysis configuration.');

            return self::FAILURE;
        }
        $selected = $this->option('profile') ?? $config->selected;
        try {
            $connection = $hub === null && is_string($selected) && $selected !== '' ? $config->connectionFor($selected) : null;
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
        $options = [];
        foreach (['period-start', 'period-end', 'cap', 'reason'] as $key) {
            $value = $this->option($key);
            if (! is_string($value) || $value === '') {
                $this->error('Explicit --'.$key.' is required.');

                return self::FAILURE;
            }
            $options[$key] = $value;
        }
        $hard = $this->option('hard-exposure');
        if ($hard === '') {
            $this->error('Explicit --hard-exposure must be a non-empty decimal amount or omitted.');

            return self::INVALID;
        }
        if ($connection === null && $hub === null) {
            $this->error('An explicitly configured analysis profile is required.');

            return self::FAILURE;
        }
        // Validate every supplied amount/date before the first durable change.
        try {
            $cap = (new FinancialAmount($options['cap']))->value;
            if (is_string($hard)) {
                new FinancialAmount($hard);
            }
            if (strtotime($options['period-start']) === false || strtotime($options['period-end']) === false
                || strtotime($options['period-start']) >= strtotime($options['period-end'])) {
                throw new \InvalidArgumentException('Invalid explicit financial period (expected period-start < period-end).');
            }
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
        $providerDefinitions = null;
        if ($hub !== null) {
            $provider = 'agenthub';
            $account = $hub->account;
            $currency = 'USD';
            $origin = $hub->origin;
            $providerDefinitions = AgentHubNetwork::targetDefinitions($providerFactory, $provider);
        } else {
            $provider = $connection->context->provider;
            $account = $connection->context->account;
            $currency = $connection->pricing->currency;
            $origin = $connection->origin;
            $providerDefinitions = SourceCatalogSync::directApiTargets($provider, [$origin], [...$config->connections, $connection]);
        }
        Provider::query()->updateOrCreate(
            ['code' => $provider],
            [
                'driver' => $provider,
                'transport_kind' => $provider === 'agenthub' ? 'agenthub_gateway' : 'direct_api',
                'base_url' => $origin,
                'is_active' => true,
            ],
        );
        $finance->configureAccount($account, $currency, 1, $hard, 'process:sync-analysis', $options['reason']);
        $period = $finance->openPeriod($account, $currency, $options['period-start'], $options['period-end'], $cap);
        $authority->ensureBaseline();
        foreach ([StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stage) {
            $authority->registerHandler($stage, AnalysisRuntime::versionFor($stage));
        }
        $catalog->syncProvider($providerDefinitions);
        $provisioned = $executionTargets->provisionDirectApi();
        $this->info('Analysis authorities synchronized; budget period '.$period.'; direct API targets created: '.$provisioned.'.');

        return self::SUCCESS;
    }
}

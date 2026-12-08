<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Llm\Requests\FinancialAmount;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Llm\OperationDenied;
use App\Models\Llm\Provider;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use App\Repositories\Llm\Request\FinancialReservationRepository;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Llm\LlmProviderFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'process:sync-analysis')]
#[Signature('process:sync-analysis {--profile=} {--agenthub=} {--period-start=} {--period-end=} {--cap=} {--reason=} {--hard-exposure=}')]
final class SyncAnalysisCommand extends Command
{
    public function handle(AnalysisConfiguration $config, ProcessAuthoritySync $authority,
        FinancialReservationRepository $finance, SourceCatalogSync $catalog, LlmProviderFactory $providerFactory,
        ExecutionTargetRepository $executionTargets): int
    {
        $hubId = $this->option('agenthub');
        try {
            $hub = is_string($hubId) && $hubId !== '' ? AgentHubConnection::configured($hubId) : null;
        } catch (OperationDenied $denied) {
            $this->error('Некорректная или неактивная конфигурация --agenthub: '.$denied->getMessage());

            return self::INVALID;
        }
        if ($hub !== null && $this->option('profile') !== null) {
            $this->error('Choose a single analysis configuration.');

            return self::FAILURE;
        }
        $selected = $this->option('profile') ?? $config->selected;
        $connection = is_string($selected) ? ($config->connections[$selected] ?? null) : null;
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
        $targets = [];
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
            foreach ($config->connections as $profile) {
                if ($profile->context->provider === $provider) {
                    $target = $this->target($provider, $profile->origin, $profile->profile, '/');
                    $targets[$target->origin->value()] = $target;
                }
            }
            $providerDefinitions = new ProviderTargetDefinitions(new ProviderKey($provider), array_values($targets));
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
            $authority->registerHandler($stage, AnalysisRuntime::VERSION);
        }
        $catalog->syncProvider($providerDefinitions);
        $provisioned = $executionTargets->provisionDirectApi();
        $this->info('Analysis authorities synchronized; budget period '.$period.'; direct API targets created: '.$provisioned.'.');

        return self::SUCCESS;
    }

    private function target(string $provider, string $base, RequestProfile $profile, string $probePath, ?RequestProfile $catalog = null): SourceTargetDefinition
    {
        $origin = CanonicalOrigin::fromUrl($base);

        return new SourceTargetDefinition('provider:'.$provider.':'.substr($origin->hash()->hex, 0, 16),
            'provider', $origin, [$profile, ...($catalog === null ? [] : [$catalog]),
                new RequestProfile('network.probe', 5, 10, 20, 2097152, 6291456, 0, 1, 1, [], ResponseKind::Text, 'UTF-8', 1)],
            probeUrl: $origin->value().$probePath);
    }
}

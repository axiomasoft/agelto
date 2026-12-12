<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Network\SourceCatalogSync;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\Http\WireFixture;

final class AgentHubFixtures
{
    public const string ACCOUNT = '11111111-1111-4111-8111-111111111111';

    public const string JOB = '99999999-8888-4777-8666-555555555555';

    public const string FILE = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

    /** @return array<string, int|list<string>> */
    public static function documentUsage(): array
    {
        return [
            'input_tokens' => 8385,
            'cached_read_tokens' => 128,
            'output_tokens' => 320,
            'reasoning_tokens' => 64,
            'tool_calls_count' => 2,
            'read_attachment_ids' => [self::FILE],
        ];
    }

    public static function install(WireFixture $fixture): void
    {
        $origin = $fixture->url('/')->origin;
        config(['llm.agenthub.enabled' => true, 'llm.agenthub.connections.default.origin' => $origin->value(),
            'llm.agenthub.connections.default.budget_account' => 'agenthub-fixture',
            'llm.agenthub.connections.default.request_timeout_seconds' => 3,
            'llm.agenthub.connections.default.poll_interval_seconds' => 1, 'llm.credentials.agenthub_default' => 'fixture-only-token']);
        DB::table('llm_execution_targets')->truncate();
        Provider::query()->updateOrCreate(['code' => 'agenthub'], ['driver' => 'agenthub', 'transport_kind' => 'agenthub_gateway', 'is_active' => true, 'connection_config' => []]);
        LlmModel::query()->updateOrCreate(
            ['model_key' => 'fixture-model'],
            [
                'vendor' => 'gemini',
                'display_name' => 'Модель стенда',
                'complexity_tier' => 'medium',
                'context_window_tokens' => 1_048_576,
                'max_output_tokens' => 65_536,
                'allowed_efforts' => ['low', 'high'],
                'default_effort' => 'high',
                'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1_000_000, 'output_per_1m' => 8_000_000],
                'is_active' => true,
                'sort_order' => 100,
            ],
        );
        $connection = AgeltoAgentHubConnection::configured('default');
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('agenthub'), [
            new SourceTargetDefinition('provider:agenthub:fixture', 'provider', $origin,
                [AgentHubNetwork::profile($connection), AgentHubNetwork::catalogProfile($connection)], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        ProxymaProviderFixtures::installTarget(DB::table('prc_source_targets')->where('provider_key', 'agenthub')->soleValue('id'), $origin->value(), 'agenthub');
    }

    public static function json(WireFixture $fixture, string $path, array $body, int $status = 200, string $method = 'GET'): void
    {
        $fixture->respond($path, json_encode($body, JSON_THROW_ON_ERROR), $status, ['Content-Type' => 'application/json'], $method);
    }

    public static function catalog(int $revision = 1): array
    {
        return ['revision' => $revision, 'observed_at' => '2026-11-28T14:30:00Z', 'targets' => [[
            'account_id' => self::ACCOUNT, 'kind' => 'cli', 'provider' => 'agy', 'label' => 'fixture',
            'model_id' => 'fixture-model', 'display_name' => 'Модель стенда', 'allowed_efforts' => ['low', 'high'], 'default_effort' => 'high',
            'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
            'quota_group' => 'fixture', 'billing_mode' => 'subscription_quota', 'billing_tier' => 'subscription_pro',
            'availability' => 'ready', 'cooldown_until' => null,
        ]]];
    }

    public static function tickRemote(string $physical): void
    {
        DB::table('llm_async_operations')->where('physical_call_id', $physical)
            ->update(['next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);
    }
}

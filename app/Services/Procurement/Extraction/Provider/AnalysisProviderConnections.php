<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Exceptions\Llm\OperationDenied;
use Illuminate\Container\Attributes\Singleton;

/** Explicit provisioned account/pricing bindings; missing configuration fails before authorization. */
#[Singleton]
final class AnalysisProviderConnections
{
    /** @var array<string,AnalysisProviderConnection> */
    private array $connections = [];

    /** @var array<string,AnalysisProviderConnection> */
    private array $profiles = [];

    private ?PinnedLlmContext $preferred = null;

    public function register(AnalysisProviderConnection $connection, bool $preferred = false, ?string $name = null): void
    {
        $key = hash('sha256', $connection->context->json);
        if (isset($this->connections[$key])) {
            throw new \LogicException('Duplicate immutable provider connection.');
        }
        if ($preferred && $this->preferred !== null) {
            throw new \LogicException('Only one analysis profile may be selected.');
        }
        $name ??= $key;
        if (isset($this->profiles[$name])) {
            throw new \LogicException('Duplicate analysis profile name.');
        }
        $this->profiles[$name] = $connection;
        $this->connections[$key] = $connection;
        if ($preferred) {
            $this->preferred = $connection->context;
        }
    }

    /** @return array<string,string> */
    public function profileOptions(): array
    {
        return array_map(static fn (AnalysisProviderConnection $connection): string => $connection->context->provider.' / '.$connection->context->model.' ('.$connection->context->account.')', $this->profiles);
    }

    public function named(string $profile): AnalysisProviderConnection
    {
        return $this->profiles[$profile] ?? throw new \InvalidArgumentException('Профиль анализа недоступен.');
    }

    public function for(PinnedLlmContext $context): AnalysisProviderConnection
    {
        return $this->connections[hash('sha256', $context->json)] ?? throw new OperationDenied('provider_configuration_hold');
    }

    public function preferred(): AnalysisProviderConnection
    {
        return $this->preferred === null ? throw new OperationDenied('provider_configuration_hold') : $this->for($this->preferred);
    }
}

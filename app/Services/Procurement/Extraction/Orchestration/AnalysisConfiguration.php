<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\BuiltinProvider;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Enums\OperationPurpose;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Container\Container;

/** Resolves explicit JSON profiles and catalog-backed presets (`llm_models` / `llm_accounts` / `llm_providers`). */
#[Singleton]
final readonly class AnalysisConfiguration
{
    /** @var array<string,AnalysisProviderConnection> */
    public array $connections;

    public ?string $selected;

    private ProviderCodecs $codecs;

    public function __construct(?ProviderCodecs $codecs = null)
    {
        $container = Container::getInstance();
        $this->codecs = $codecs ?? ($container->bound(ProviderCodecs::class)
            ? $container->make(ProviderCodecs::class)
            : ProviderCodecs::default());

        $raw = config('llm.profiles_json', '{}');
        $selected = config('llm.analysis_profile');
        $credentials = config('llm.credentials', []);
        if (! is_string($raw) || ($selected !== null && ! is_string($selected)) || ! is_array($credentials)) {
            throw new \InvalidArgumentException('llm: explicit profiles, selection and credential references required.');
        }
        $selected = $selected === '' ? null : $selected;
        $profiles = PayloadReader::json($raw);
        $connections = [];
        foreach (get_object_vars($profiles->object) as $name => $entry) {
            if (! is_string($name) || ! $entry instanceof \stdClass || count($connections) >= 32) {
                throw new \InvalidArgumentException('llm.profiles_json: bounded named profiles required.');
            }
            $connections[$name] = $this->parseJsonProfile($entry, $this->codecs, $credentials);
        }

        if ($selected !== null && ! isset($connections[$selected])) {
            $presetConnection = $this->resolveCatalogProfile($selected);
            if ($presetConnection !== null) {
                $connections[$selected] = $presetConnection;
            }
        }

        if ($selected !== null && ! isset($connections[$selected])) {
            throw new \InvalidArgumentException('llm.analysis_profile: unknown explicit profile.');
        }
        $this->connections = $connections;
        $this->selected = $selected;
    }

    public function provision(AnalysisProviderConnections $registry): void
    {
        foreach ($this->connections as $name => $connection) {
            $registry->register($connection, $name === $this->selected, $name);
        }
    }

    public function connectionFor(string $name): ?AnalysisProviderConnection
    {
        return $this->connections[$name] ?? $this->resolveCatalogProfile($name);
    }

    /** @param array<array-key, mixed> $credentials */
    private function parseJsonProfile(\stdClass $entry, ProviderCodecs $codecs, array $credentials): AnalysisProviderConnection
    {
        $p = new PayloadReader($entry);
        $this->assertAllowedKeys(
            $entry,
            required: ['context', 'origin', 'pricing', 'period_id', 'credential_key'],
            optional: ['low_speed_seconds', 'request_timeout_seconds'],
        );
        $context = PinnedLlmContext::restore(CanonicalJson::encode($p->object('context')->object));
        if ($context->provider === BuiltinProvider::AgentHub->value || ! $codecs->has($context->provider)) {
            throw new \InvalidArgumentException('llm.profiles_json: provider has no activated owning transport.');
        }
        CatalogProfileBuilder::assertAllowedForNewWork($context->model);
        $price = $p->object('pricing');
        $this->assertAllowedKeys(
            $price->object,
            required: [
                'currency', 'version', 'input_max_tokens', 'output_max_tokens', 'thinking_max_tokens',
                'thinking_included_in_output', 'input_per_million', 'output_per_million', 'thinking_per_million',
                'fixed_charge', 'bound_evidence', 'valid_until',
            ],
            optional: [
                'cached_input_per_million',
                'schema_version',
                'cache_write_30m_per_million',
                'cache_write_12h_per_million',
                'long_context_threshold_tokens',
                'long_context_input_multiplier',
                'long_context_output_multiplier',
                'service_tier',
                'tier_multiplier',
                'regional_multiplier',
                'planned_cache_ttl',
            ],
        );
        $included = $price->object->thinking_included_in_output;
        if (! is_bool($included)) {
            throw new \InvalidArgumentException('llm.profiles_json: thinking accounting must be explicit.');
        }
        $schemaVersion = property_exists($price->object, 'schema_version')
            ? $price->integer('schema_version')
            : 1;
        $pricing = new PricingSnapshot(
            currency: $price->string('currency'),
            version: $price->string('version'),
            purpose: OperationPurpose::Generate,
            inputMaxTokens: $price->integer('input_max_tokens'),
            outputMaxTokens: $price->integer('output_max_tokens'),
            thinkingMaxTokens: $price->integer('thinking_max_tokens'),
            thinkingIncludedInOutput: $included,
            inputPerMillion: $price->integer('input_per_million'),
            outputPerMillion: $price->integer('output_per_million'),
            thinkingPerMillion: $price->integer('thinking_per_million'),
            fixedCharge: $price->integer('fixed_charge'),
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: $price->string('bound_evidence'),
            validUntil: $price->string('valid_until'),
            cachedInputPerMillion: $this->nullableInt($price, 'cached_input_per_million'),
            schemaVersion: $schemaVersion,
            cacheWrite30mPerMillion: $this->nullableInt($price, 'cache_write_30m_per_million'),
            cacheWrite12hPerMillion: $this->nullableInt($price, 'cache_write_12h_per_million'),
            longContextThresholdTokens: $this->nullableInt($price, 'long_context_threshold_tokens'),
            longContextInputMultiplier: $this->nullableString($price, 'long_context_input_multiplier'),
            longContextOutputMultiplier: $this->nullableString($price, 'long_context_output_multiplier'),
            serviceTier: $this->nullableString($price, 'service_tier'),
            tierMultiplier: $this->nullableString($price, 'tier_multiplier'),
            regionalMultiplier: $this->nullableString($price, 'regional_multiplier'),
            plannedCacheTtl: $this->nullableString($price, 'planned_cache_ttl'),
        );
        $period = $p->string('period_id');
        if ($period !== '') {
            new ProcessUuid($period);
        }
        $secret = $credentials[$p->string('credential_key')] ?? null;
        if (! is_string($secret) || $secret === '') {
            throw new \InvalidArgumentException('llm.credentials: selected credential reference is unavailable.');
        }
        $lowSpeedSeconds = property_exists($entry, 'low_speed_seconds') ? $p->integer('low_speed_seconds') : 180;
        $timeoutSeconds = property_exists($entry, 'request_timeout_seconds') ? $p->integer('request_timeout_seconds') : 240;
        $profile = AnalysisProviderConnection::requestProfile($lowSpeedSeconds, $timeoutSeconds);

        return new AnalysisProviderConnection($context, $p->string('origin'), $pricing, $period, $profile, $secret);
    }

    private function resolveCatalogProfile(string $selected): ?AnalysisProviderConnection
    {
        $resolved = CatalogProfileBuilder::resolve($selected, $this->codecs, 'catalog/2');
        if ($resolved === null) {
            return null;
        }

        $credentials = config('llm.credentials', []);
        $secret = is_array($credentials) ? ($credentials[$resolved['credential_key']] ?? null) : null;
        // Zero-spend invariant: never activate a catalog profile when its credential reference is empty.
        if (! is_string($secret) || $secret === '') {
            return null;
        }

        $profile = AnalysisProviderConnection::requestProfile();

        return new AnalysisProviderConnection($resolved['context'], $resolved['origin'], $resolved['pricing'], '', $profile, $secret);
    }

    private function nullableInt(PayloadReader $reader, string $key): ?int
    {
        return property_exists($reader->object, $key) && ! $reader->isNull($key)
            ? $reader->integer($key)
            : null;
    }

    private function nullableString(PayloadReader $reader, string $key): ?string
    {
        return property_exists($reader->object, $key) && ! $reader->isNull($key)
            ? $reader->string($key)
            : null;
    }

    /**
     * @param  list<string>  $required
     * @param  list<string>  $optional
     */
    private function assertAllowedKeys(\stdClass $object, array $required, array $optional): void
    {
        $actual = array_keys(get_object_vars($object));
        if (array_diff($required, $actual) !== [] || array_diff($actual, [...$required, ...$optional]) !== []) {
            throw new \InvalidArgumentException('Process payload fields do not match its closed schema.');
        }
    }
}

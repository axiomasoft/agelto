<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Llm\OperationPurpose;
use App\Enums\Procurement\Network\ResponseKind;
use App\Services\Llm\Execution\ProviderCodecs;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Container\Container;

/** Resolves explicit JSON profiles and catalog-backed presets (`llm_models` / `llm_accounts` / `llm_providers`). */
#[Singleton]
final readonly class AnalysisConfiguration
{
    /** @var array<string,AnalysisProviderConnection> */
    public array $connections;

    public ?string $selected;

    public function __construct(?ProviderCodecs $codecs = null)
    {
        $container = Container::getInstance();
        $codecs ??= $container->bound(ProviderCodecs::class)
            ? $container->make(ProviderCodecs::class)
            : ProviderCodecs::default();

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
            $connections[$name] = $this->parseJsonProfile($entry, $codecs, $credentials);
        }

        if ($selected !== null && ! isset($connections[$selected])) {
            $presetConnection = $this->resolveCatalogProfile($selected, $codecs, $credentials);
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
        if ($context->provider === 'agenthub' || ! $codecs->has($context->provider)) {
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
            optional: ['cached_input_per_million'],
        );
        $included = $price->object->thinking_included_in_output;
        if (! is_bool($included)) {
            throw new \InvalidArgumentException('llm.profiles_json: thinking accounting must be explicit.');
        }
        $cachedInputPerMillion = property_exists($price->object, 'cached_input_per_million') && $price->object->cached_input_per_million !== null
            ? $price->integer('cached_input_per_million')
            : null;
        $pricing = new PricingSnapshot(
            $price->string('currency'),
            $price->string('version'),
            OperationPurpose::Generate,
            $price->integer('input_max_tokens'),
            $price->integer('output_max_tokens'),
            $price->integer('thinking_max_tokens'),
            $included,
            $price->integer('input_per_million'),
            $price->integer('output_per_million'),
            $price->integer('thinking_per_million'),
            $price->integer('fixed_charge'),
            0,
            0,
            0,
            $price->string('bound_evidence'),
            $price->string('valid_until'),
            $cachedInputPerMillion,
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
        $profile = new RequestProfile('provider.analysis', 5, $lowSpeedSeconds, $timeoutSeconds, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);

        return new AnalysisProviderConnection($context, $p->string('origin'), $pricing, $period, $profile, $secret);
    }

    /** @param array<array-key, mixed> $credentials */
    private function resolveCatalogProfile(string $selected, ProviderCodecs $codecs, array $credentials): ?AnalysisProviderConnection
    {
        $resolved = CatalogProfileBuilder::resolve($selected, $codecs, 'catalog/2');
        if ($resolved === null) {
            return null;
        }

        $secret = $credentials[$resolved['credential_key']] ?? null;
        // Zero-spend invariant: never activate a catalog profile when its credential reference is empty.
        if (! is_string($secret) || $secret === '') {
            return null;
        }

        $profile = new RequestProfile('provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);

        return new AnalysisProviderConnection($resolved['context'], $resolved['origin'], $resolved['pricing'], '', $profile, $secret);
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

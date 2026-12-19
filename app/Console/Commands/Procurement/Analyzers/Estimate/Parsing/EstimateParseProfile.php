<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Orchestration\CatalogProfileBuilder;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Errors\OperationDenied;
use Illuminate\Console\Command;

final readonly class EstimateParseProfile
{
    /**
     * @return array{context: PinnedLlmContext, pricing: PricingSnapshot, origin: string}
     */
    public function resolveDryRunProfile(?string $profileName, LocalAnalysisInput $input): array
    {
        $connections = app(AnalysisProviderConnections::class);
        if ($profileName === null) {
            $routed = $connections->for(app(RerunAnalysisAction::class)->routedContextForLocalInput($input));

            return ['context' => $routed->context, 'pricing' => $routed->pricing, 'origin' => $routed->origin];
        }

        $configConnections = app(AnalysisConfiguration::class)->connections;
        $selectedName = $profileName;
        if (isset($configConnections[$selectedName])) {
            $conn = $configConnections[$selectedName];

            return ['context' => $conn->context, 'pricing' => $conn->pricing, 'origin' => $conn->origin];
        }

        $resolved = CatalogProfileBuilder::resolve($selectedName, ProviderCodecs::default(), 'catalog-dry-run/2');
        if ($resolved === null) {
            throw new \InvalidArgumentException("Unknown LLM profile: {$selectedName}");
        }

        return [
            'context' => $resolved['context'],
            'pricing' => $resolved['pricing'],
            'origin' => $resolved['origin'],
        ];
    }

    public function resolveActiveConnection(?string $profileName, LocalAnalysisInput $input): AnalysisProviderConnection
    {
        $registry = app(AnalysisProviderConnections::class);

        if ($profileName !== null) {
            $connections = app(AnalysisConfiguration::class)->connections;
            if (isset($connections[$profileName])) {
                return $registry->for($connections[$profileName]->context);
            }

            try {
                return $registry->named($profileName);
            } catch (\InvalidArgumentException) {
                // Attempt explicit catalog profile resolution with configured credentials.
            }

            $resolved = CatalogProfileBuilder::resolve($profileName, app(ProviderCodecs::class), 'catalog/2');
            $credentials = config('llm.credentials', []);
            $secret = is_array($credentials) && $resolved !== null ? ($credentials[$resolved['credential_key']] ?? null) : null;
            if ($resolved === null || ! is_string($secret) || $secret === '') {
                throw new OperationDenied("profile_not_provisioned:{$profileName}");
            }

            try {
                return $registry->for($resolved['context']);
            } catch (OperationDenied) {
                // Register only when this immutable connection context is not yet registered.
            }

            $connection = new AnalysisProviderConnection(
                context: $resolved['context'],
                origin: $resolved['origin'],
                pricing: $resolved['pricing'],
                periodId: '',
                profile: new RequestProfile(
                    'provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [],
                    ResponseKind::Binary, null, 1,
                ),
                apiKey: $secret,
            );
            $registry->register($connection, preferred: false, name: $profileName);

            return $registry->for($connection->context);
        }

        return $registry->for(app(RerunAnalysisAction::class)->routedContextForLocalInput($input));
    }

    /**
     * Metrics for routing a CLI source the same way admission routes a stored representation:
     * the CLI stores its prepared text as a complete RepresentationKind::Text representation.
     */
    public function localAnalysisInput(PageSourceManifest $manifest, RepresentationCoverage $coverageSpec, string $rawText): LocalAnalysisInput
    {
        return new LocalAnalysisInput(
            kind: RepresentationKind::Text,
            pageCount: $manifest->pageCount,
            sizeBytes: strlen($rawText),
            coverageManifestJson: $coverageSpec->json(),
        );
    }

    public function optionNullableString(Command $console, string $key): ?string
    {
        $value = $console->option($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}

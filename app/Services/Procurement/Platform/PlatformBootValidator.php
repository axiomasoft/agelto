<?php

declare(strict_types=1);

namespace App\Services\Procurement\Platform;

use App\Dto\Procurement\Platform\Capabilities\SupportedDocumentAccessCapability;
use App\Dto\Procurement\Platform\Capabilities\UnsupportedCapability;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\EndpointDefinition;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Services\Procurement\Network\Contracts\DiagnosticCheck;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Contracts\Config\Repository;
use ReflectionClass;

/** Pure declaration validation. No container resolution, source requests or catalog synchronization. */
final class PlatformBootValidator
{
    public function validate(PlatformDefinition $definition, string $key, Repository $config): void
    {
        $path = 'platforms.definitions.'.$key;
        if ($key !== $definition->code->value || $definition->sourceTargets->platformCode !== $key) {
            throw new InvalidPlatformDefinition($path.': platform code/key/source-target mismatch.');
        }
        $process = new ProcessPolicy($config);
        $outbound = new OutboundPolicy($config);
        if ($process->finalizationReserveSeconds < 15) {
            throw new InvalidPlatformDefinition('process.execution.finalization_reserve_seconds: expected at least 15 seconds.');
        }
        foreach ($definition->endpoints->endpoints as $endpoint) {
            $target = $definition->sourceTargets->targets[$endpoint->targetKey] ?? null;
            if ($target === null || ! $target->origin->equals(CanonicalOrigin::fromUrl($endpoint->url))
                || ! isset($target->profiles[$endpoint->profile->code])
                || $target->profiles[$endpoint->profile->code]->toArray() !== $endpoint->profile->toArray()) {
                throw new InvalidPlatformDefinition($path.'.endpoints.'.$endpoint->code.': target/origin/profile mismatch.');
            }
            // Declared download targets must fit even before the document resolver is activated.
            // Diagnostic/reference targets have no process stage; their bounds belong to Network.
            $stage = StageCode::tryFrom($target->capability);
            if ($stage !== null) {
                $this->requestFit($endpoint, $stage, $key, $process, $outbound);
            }
        }
        // These interfaces become available with their owning adapters. Unsupported declarations
        // do not pretend that a later capability has been implemented or validated.
        $contracts = [
            SourceCapability::Listing->value => 'App\\Services\\Procurement\\Platform\\Contracts\\ListingSource',
            SourceCapability::Detail->value => 'App\\Services\\Procurement\\Platform\\Contracts\\DetailSource',
            'status' => 'App\\Services\\Procurement\\Platform\\Contracts\\StatusSource',
            'documents' => 'App\\Services\\Procurement\\Platform\\Contracts\\DocumentAccessResolver',
            'partitioning' => 'App\\Services\\Procurement\\Platform\\Contracts\\ListingPartitioner',
        ];
        foreach ($contracts as $field => $contract) {
            $capability = $definition->{$field};
            if ($capability instanceof UnsupportedCapability) {
                continue;
            }
            $this->implementation($capability->implementation, $contract, $path.'.'.$field);
            foreach ($capability->endpoints as $endpoint) {
                $endpoint = $definition->endpoints->get($endpoint);
                // An endpoint shared by capabilities must fit every calling stage, not just
                // its target's primary capability. Partitioning itself performs no requests.
                $stage = match ($field) {
                    SourceCapability::Listing->value => StageCode::Listing,
                    SourceCapability::Detail->value => StageCode::Detail,
                    'status' => StageCode::StatusRefresh,
                    'documents' => StageCode::Download,
                    default => null,
                };
                if ($stage !== null) {
                    $this->requestFit($endpoint, $stage, $key, $process, $outbound);
                }
            }
        }
        if ($definition->documents instanceof SupportedDocumentAccessCapability && $definition->documents->settingsFields !== null) {
            $fields = $definition->documents->settingsFields;
            foreach ([$fields->mode, $fields->route, $fields->maxFailures, $fields->immediateFallback] as $field) {
                if (! str_starts_with($field, $key.'_') || ! property_exists(DocumentAcquisitionSettings::class, $field)) {
                    throw new InvalidPlatformDefinition($path.'.documents.settingsFields: invalid platform setting.');
                }
            }
        }
        foreach ($definition->checks->implementations as $code => $implementation) {
            $this->implementation($implementation, DiagnosticCheck::class, $path.'.checks.'.$code);
        }
        if ($definition->extension !== null) {
            $extension = $definition->extension;
            $this->implementation($extension->persister, 'App\\Services\\Procurement\\Platform\\Contracts\\ExtensionPersister', $path.'.extension.persister');
            if (! class_exists($extension->dto) || ! (new ReflectionClass($extension->dto))->isReadOnly()) {
                throw new InvalidPlatformDefinition($path.'.extension.dto: expected readonly DTO.');
            }
            $writer = new ReflectionClass($extension->persister);
            // Resolved PHPDoc generic makes the pairing unambiguous without constructing
            // the writer or calling adapter code while validating declarations.
            $doc = $writer->getDocComment() ?: '';
            if (! preg_match('/@implements\s+[^\s<]*ExtensionPersister\s*<\s*([^>\s]+)\s*>/', $doc, $match)
                || $this->resolveDocType($writer, $match[1]) !== $extension->dto) {
                throw new InvalidPlatformDefinition($path.'.extension.persister: exact fully qualified DTO generic is required.');
            }
            if ($extension->parserVersion->value !== $definition->version->value) {
                throw new InvalidPlatformDefinition($path.'.extension.parserVersion: adapter version mismatch.');
            }
        }
        if ($definition->uiExtension !== null) {
            $this->implementation($definition->uiExtension, 'App\\Contracts\\Procurement\\Platform\\PlatformUiExtension', $path.'.uiExtension');
        }
        if ($definition->documentRefererResolver !== null) {
            $this->implementation($definition->documentRefererResolver, 'App\\Services\\Procurement\\Platform\\Contracts\\DocumentRefererResolver', $path.'.documentRefererResolver');
        }
        if ($definition->challengeDetector !== null) {
            $this->implementation($definition->challengeDetector, 'App\\Services\\Procurement\\Platform\\Contracts\\PlatformChallengeDetector', $path.'.challengeDetector');
        }
    }

    /**
     * Resolve the writer's imported PHPDoc generic without instantiating it.
     *
     * @param  ReflectionClass<object>  $writer
     */
    private function resolveDocType(ReflectionClass $writer, string $type): string
    {
        if (str_starts_with($type, '\\') || (str_contains($type, '\\') && class_exists($type))) {
            return ltrim($type, '\\');
        }
        $source = file_get_contents($writer->getFileName() ?: '') ?: '';
        preg_match_all('/^use\s+([^;]+);/m', $source, $imports);
        foreach ($imports[1] as $import) {
            $parts = preg_split('/\s+as\s+/i', $import) ?: [];
            $name = $parts[0] ?? '';
            $lastSlash = strrpos($name, '\\');
            $alias = $parts[1] ?? ($lastSlash === false ? $name : substr($name, $lastSlash + 1));
            if ($type === $alias) {
                return $name;
            }
        }

        return $writer->getNamespaceName() === '' ? $type : $writer->getNamespaceName().'\\'.$type;
    }

    private function requestFit(EndpointDefinition $endpoint, StageCode $stage, string $key, ProcessPolicy $process, OutboundPolicy $outbound): void
    {
        $slice = $process->sliceSeconds($stage);
        $wait = $outbound->maxInlineWaitSeconds;
        $reserve = $process->finalizationReserveSeconds;
        // Compare by subtraction: huge positive timeout declarations cannot overflow a sum.
        // This is one physical attempt, not attempts * total or a shortened timeout.
        if ($endpoint->profile->totalSeconds > $slice - $wait - $reserve) {
            throw new InvalidPlatformDefinition(sprintf(
                'platforms.%s.endpoints.%s.profile.total_seconds: full timeout %d + outbound.scheduling.max_inline_wait_seconds %d + process.execution.finalization_reserve_seconds %d must fit process.stages.%s.slice %d.',
                $key, $endpoint->code, $endpoint->profile->totalSeconds, $wait, $reserve, $stage->value, $slice,
            ));
        }
    }

    /** @phpstan-assert class-string $class */
    public function implementation(string $class, string $contract, string $path): void
    {
        if (! interface_exists($contract) || ! class_exists($class) || ! is_a($class, $contract, true)
            || ! (new ReflectionClass($class))->isInstantiable()) {
            throw new InvalidPlatformDefinition($path.': advertised implementation must be an instantiable '.$contract.'.');
        }
    }
}

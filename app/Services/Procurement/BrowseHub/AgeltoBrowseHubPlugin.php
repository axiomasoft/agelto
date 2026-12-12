<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Repositories\Procurement\BrowseHub\AgeltoProcessCoreTaskGate;
use BrowseHub\Contracts\Challenges\PayloadValidator;
use BrowseHub\Contracts\Routing\AllowedHostsResolver;
use BrowseHub\Contracts\Storage\ArtifactStorage;
use BrowseHub\Contracts\Storage\MultipartArtifactStorage;
use BrowseHub\Contracts\Tasks\TaskLeaseGate;
use BrowseHub\Contracts\Tasks\TaskLifecycleObserver;
use Override;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

/**
 * Packman host plugin registering Agelto's storage, challenge validation, task lease gate,
 * lock-ordering observer, and redirect host resolvers for `axiomasoft.browsehub`.
 */
final class AgeltoBrowseHubPlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    #[Override]
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'agelto.browsehub',
            version: '1.0.0',
            requires: ['axiomasoft.browsehub'],
        );
    }

    #[Override]
    public function register(PluginRegistrar $registrar): void {}

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return class-string<T>
     */
    public static function adapter(string $role, string $contract): string
    {
        $class = config()->string('platforms.browsehub.'.$role);
        if (! is_a($class, $contract, true)) {
            throw new \LogicException("Invalid BrowseHub adapter for {$role}.");
        }

        return $class;
    }

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    #[Override]
    public function slotContributions(): array
    {
        return [
            [
                'slot' => ArtifactStorage::class,
                'id' => 'agelto.blob-storage',
                'key' => 'agelto',
                'implementation' => AgeltoBlobArtifactStorage::class,
                'priority' => 10,
            ],
            [
                'slot' => MultipartArtifactStorage::class,
                'id' => 'agelto.s3-multipart',
                'key' => 'agelto',
                'implementation' => AgeltoS3MultipartArtifactStorage::class,
                'priority' => 10,
            ],
            [
                'slot' => TaskLeaseGate::class,
                'id' => 'agelto.process-core-gate',
                'implementation' => AgeltoProcessCoreTaskGate::class,
                'priority' => 10,
            ],
            [
                'slot' => TaskLifecycleObserver::class,
                'id' => 'agelto.process-core-observer',
                'implementation' => AgeltoProcessCoreTaskObserver::class,
                'priority' => 10,
            ],
            [
                'slot' => AllowedHostsResolver::class,
                'id' => config()->string('platforms.browsehub.redirect_slot'),
                'implementation' => self::adapter('redirects', AllowedHostsResolver::class),
                'priority' => 10,
            ],
            [
                'slot' => PayloadValidator::class,
                'id' => 'agelto.payload-validator',
                'implementation' => AgeltoPayloadValidator::class,
                'priority' => 10,
            ],
        ];
    }
}

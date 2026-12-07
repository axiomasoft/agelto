<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Proxyma\Contracts\Extensions\ExtensionProvider;

final class AgeltoExtensionPlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'agelto.proxyma',
            version: '1.0.0',
            requires: ['axiomasoft.proxyma'],
        );
    }

    public function register(PluginRegistrar $registrar): void {}

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            [
                'slot' => ExtensionProvider::class,
                'id' => 'agelto.panel-provider',
                'implementation' => PanelProvider::class,
            ],
        ];
    }
}

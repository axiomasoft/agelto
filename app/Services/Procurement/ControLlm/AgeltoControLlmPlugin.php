<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm;

use App\Enums\Llm\BuiltinProvider;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubProviderDriver;
use App\Services\Procurement\ControLlm\Prompts\ParsingDictionaryPromptContextProvider;
use App\Services\Procurement\ControLlm\Rules\AgeltoPurposeAliasResolver;
use App\Services\Procurement\ControLlm\Rules\TerraSingleReuseScoringRule;
use App\Services\Procurement\ControLlm\Rules\WholePdfGeminiRule;
use ControLlm\Contracts\Prompts\PromptContextProvider;
use ControLlm\Contracts\Providers\ProviderDriver;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Routing\TargetScoringRule;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

/**
 * Packman host plugin registering Agelto's routing rules, purpose aliases, and prompt dictionary contributors.
 */
final class AgeltoControLlmPlugin implements ExtensionPlugin, WithSlots
{
    use ContributesToSlots;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'agelto.controllm',
            version: '1.0.0',
            requires: ['axiomasoft.controllm'],
        );
    }

    public function register(PluginRegistrar $registrar): void {}

    /** @return list<array{slot: class-string, id: string, implementation: class-string, priority?: int, key?: string|null}> */
    public function slotContributions(): array
    {
        return [
            [
                'slot' => TargetEligibilityRule::class,
                'id' => 'agelto.whole-pdf-gemini',
                'implementation' => WholePdfGeminiRule::class,
                'priority' => 10,
            ],
            [
                'slot' => TargetScoringRule::class,
                'id' => 'agelto.whole-pdf-gemini',
                'implementation' => WholePdfGeminiRule::class,
                'priority' => 10,
            ],
            [
                'slot' => TargetScoringRule::class,
                'id' => 'agelto.terra-single-reuse',
                'implementation' => TerraSingleReuseScoringRule::class,
                'priority' => 20,
            ],
            [
                'slot' => PurposeAliasResolver::class,
                'id' => 'agelto.purpose-aliases',
                'key' => 'agelto.purpose-aliases',
                'implementation' => AgeltoPurposeAliasResolver::class,
                'priority' => 10,
            ],
            [
                'slot' => PromptContextProvider::class,
                'id' => 'agelto.parsing-dictionaries',
                'implementation' => ParsingDictionaryPromptContextProvider::class,
                'priority' => 10,
            ],
            [
                'slot' => ProviderDriver::class,
                'id' => 'agelto.agenthub',
                'key' => BuiltinProvider::AgentHub->value,
                'implementation' => AgentHubProviderDriver::class,
                'priority' => 10,
            ],
        ];
    }
}

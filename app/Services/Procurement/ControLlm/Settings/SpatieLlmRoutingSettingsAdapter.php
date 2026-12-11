<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Settings;

use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;

/**
 * Bridges Agelto's Spatie-backed SafeLlmSettings into ControLlm's RoutingSettingsProvider contract.
 */
final readonly class SpatieLlmRoutingSettingsAdapter implements RoutingSettingsProvider
{
    public function __construct(
        private SafeLlmSettings $settings,
    ) {}

    public function routing(): array
    {
        return $this->settings->routing();
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Billing;

use ControLlm\Contracts\Security\CredentialResolver;
use Illuminate\Contracts\Config\Repository;
use Override;

final readonly class AgeltoBillingCredentialResolver implements CredentialResolver
{
    public function __construct(
        private CredentialResolver $package,
        private Repository $config,
    ) {}

    #[Override]
    public function resolve(?string $credentialKey): ?string
    {
        $resolved = $this->package->resolve($credentialKey);

        // An explicitly empty package setting disables the legacy billing fallback.
        if ($resolved !== null || $credentialKey !== 'openai_admin'
            || $this->config->has('controllm.credentials.openai_admin')
            || $this->config->has('controllm_credentials.openai_admin')) {
            return $resolved;
        }

        $legacy = $this->config->get('llm.credentials.openai_admin');

        return is_string($legacy) && trim($legacy) !== '' ? $legacy : null;
    }
}

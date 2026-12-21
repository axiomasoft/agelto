<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Rules;

use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Domain\Enums\PurposeAliasContext;

/**
 * Maps Agelto procurement purpose aliases cleanly between policy lookup and target selection contexts.
 */
final readonly class AgeltoPurposeAliasResolver implements PurposeAliasResolver
{
    public function canonicalPurpose(string $purpose, PurposeAliasContext $context): ?string
    {
        return match ($context) {
            PurposeAliasContext::PolicyLookup => match ($purpose) {
                'rows', 'attached_full', TaskPurpose::ExtractTechSpecProposal->value => 'extraction',
                default => null,
            },
            PurposeAliasContext::TargetSelection => match ($purpose) {
                'attached_full' => 'attached_document_dialogue',
                default => null,
            },
        };
    }
}

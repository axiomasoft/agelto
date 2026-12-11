<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Filament;

use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use ControLlm\Filament\Contracts\SubjectLinkResolver;
use Packman\Panels\Data\Subjects\SubjectNode;

/**
 * Resolves Agelto {@see AnalysisResource} URLs for subject nodes displayed in ControLlm Filament pages.
 */
final readonly class AnalysisSubjectLinkResolver implements SubjectLinkResolver
{
    public function urlFor(SubjectNode $node): ?string
    {
        return match ($node->type) {
            'analysis' => AnalysisResource::getUrl('view', ['record' => $node->id]),
            'analyses' => AnalysisResource::getUrl('index'),
            default => null,
        };
    }
}

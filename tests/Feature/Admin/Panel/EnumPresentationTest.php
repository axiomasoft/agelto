<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use ControLlm\Filament\Contracts\PromptScopePresentation;

test('панель ControLlm показывает подписи зарегистрированных типов и шагов', function (): void {
    $presentation = app(PromptScopePresentation::class);

    expect($presentation->scopeOptions())->toHaveKey(AiDocumentType::TechSpec->value, 'Техническое задание')
        ->and($presentation->stepOptionsFor(AiDocumentType::TechSpec))
        ->toHaveKey(TechSpecPromptStep::ExtractionSummary->value, 'Резюме технического задания');
});

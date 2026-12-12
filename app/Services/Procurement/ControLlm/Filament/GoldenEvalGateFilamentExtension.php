<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\Filament;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Filament\Resources\Procurement\Ai\Actions\SyncAgentHubAction;
use ControLlm\Filament\Contracts\ResourceActionExtension;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use ControLlm\Filament\Resources\ExecutionTargets\Pages\ListExecutionTargets;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\EditLlmRoutingPolicy;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ListLlmRoutingPolicies;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ViewLlmRoutingPolicy;
use ControLlm\Filament\Resources\Prompts\Pages\EditPrompt;
use ControLlm\Filament\Resources\Prompts\Pages\ListPrompts;
use ControLlm\Filament\Resources\Prompts\Pages\ViewPrompt;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Livewire\Livewire;

use function Livewire\before;

/** Добавляет оценку правил и политик и синхронизацию каталога на страницы ControLlm. */
final readonly class GoldenEvalGateFilamentExtension implements ResourceActionExtension
{
    private const array PAGES = [
        ListExecutionTargets::class,
        ListPrompts::class,
        ViewPrompt::class,
        EditPrompt::class,
        ListLlmRoutingPolicies::class,
        ViewLlmRoutingPolicy::class,
        EditLlmRoutingPolicy::class,
    ];

    /**
     * ControLlm Filament 1.1 вызывает только recordActionsFor. Пока страницы пакета
     * не вызывают headerActionsFor, регистрируем действие до восстановления модального окна.
     */
    public function registerPageActions(): void
    {
        $register = function (mixed $component): void {
            if (! $component instanceof Page || ! in_array($component::class, self::PAGES, true)) {
                return;
            }

            foreach ($this->headerActionsFor($component::getResource()) as $action) {
                $component->cacheAction($action);
            }
        };
        before('mount', $register);
        before('hydrate', $register);

        FilamentView::registerRenderHook(PanelsRenderHook::PAGE_HEADER_ACTIONS_BEFORE, static function (): string {
            $page = Livewire::current();
            if (! $page instanceof Page || ! in_array($page::class, self::PAGES, true)) {
                return '';
            }
            $name = $page instanceof ListExecutionTargets ? 'syncAgentHub' : 'runGoldenEvalGate';
            $action = $page->getAction($name, isMounting: false);

            return $action?->isVisible() ? $action->button()->toHtml() : '';
        }, scopes: self::PAGES);
    }

    /** @return list<Action> */
    public function headerActionsFor(string $resourceClass): array
    {
        return $resourceClass === ExecutionTargetResource::class
            ? [SyncAgentHubAction::make()]
            : $this->recordActionsFor($resourceClass);
    }

    /** @return list<Action> */
    public function recordActionsFor(string $resourceClass): array
    {
        return match ($resourceClass) {
            PromptResource::class,
            LlmRoutingPolicyResource::class => [GoldenEvalGateAction::make()],
            default => [],
        };
    }

    /** @return list<Action> */
    public function tableActionsFor(string $resourceClass): array
    {
        return [];
    }
}

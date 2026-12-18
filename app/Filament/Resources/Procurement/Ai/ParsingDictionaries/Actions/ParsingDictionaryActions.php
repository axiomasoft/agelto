<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Actions;

use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Llm\ParsingDictionary;
use App\Services\Procurement\ControLlm\Prompts\PromptContextGenerator;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/**
 * Повторно используемые Filament-действия для просмотра блока промпта и запуска Golden Eval Gate.
 */
final class ParsingDictionaryActions
{
    public static function previewPromptBlock(): Action
    {
        return Action::make('previewPromptBlock')
            ->label('Предпросмотр блока в промпте')
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->modalHeading(fn (ParsingDictionary $record): string => "Предпросмотр блока: {$record->code}")
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрыть')
            ->schema(function (Schema $schema, ParsingDictionary $record): Schema {
                $generator = app(PromptContextGenerator::class);
                $block = $generator->previewDictionary($record);
                $rulesHash = $generator->rulesHash($block);

                return $schema->components([
                    TextEntry::make('rules_hash')
                        ->label('rules_hash (sha1 блока)')
                        ->state($rulesHash)
                        ->copyable()
                        ->extraAttributes(['class' => 'font-mono text-xs']),
                    TextEntry::make('prompt_block')
                        ->label('Детерминированный текст для LLM-инструкции')
                        ->state($block !== '' ? $block : 'Нет активных записей с алиасами.')
                        ->extraAttributes(['class' => 'whitespace-pre-wrap font-mono text-xs']),
                ]);
            });
    }

    public static function runGoldenEvalGate(): Action
    {
        return GoldenEvalGateAction::make(defaultBackground: false)
            ->authorize(static fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
            ->visible(static fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false);
    }
}

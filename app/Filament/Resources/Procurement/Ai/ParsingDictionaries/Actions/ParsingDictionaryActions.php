<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\ParsingDictionaries\Actions;

use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Models\Llm\ParsingDictionary;
use App\Models\Procurement\Ai\EvalRun;
use App\Services\Llm\Schema\PromptContextGenerator;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Throwable;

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
        return Action::make('runGoldenEvalGate')
            ->label('Прогнать Golden Eval Gate')
            ->icon('heroicon-o-play')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Запуск Golden Eval Gate')
            ->modalDescription('Прогон команды estimate:eval:run для проверки влияния правок словаря на эталонах.')
            ->authorize(static fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false)
            ->visible(static fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false)
            ->schema([
                Select::make('split')
                    ->label('Подвыборка')
                    ->options([
                        'tune' => 'tune (рабочая подвыборка)',
                        'holdout' => 'holdout (контрольная подвыборка)',
                        'all' => 'all (все эталоны)',
                    ])
                    ->default('tune')
                    ->required(),
                Toggle::make('dry_run')
                    ->label('Dry-run (без платных LLM-вызовов)')
                    ->default(true),
            ])
            ->action(function (array $data): void {
                if (! (Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false)) {
                    Notification::make()->title('Недостаточно прав для запуска Golden Eval Gate')->danger()->send();

                    return;
                }

                $split = is_string($data['split'] ?? null) ? $data['split'] : 'tune';
                $dryRun = (bool) ($data['dry_run'] ?? true);
                $maxId = EvalRun::query()->max('id');
                $latestRunIdBefore = is_numeric($maxId) ? (int) $maxId : 0;

                try {
                    $exitCode = Artisan::call('estimate:eval:run', [
                        '--split' => $split,
                        '--dry-run' => $dryRun,
                    ]);
                    $output = trim(Artisan::output());
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('Ошибка Golden Eval Gate')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                $body = $output !== '' ? mb_substr($output, 0, 500) : null;

                if ($exitCode !== 0) {
                    Notification::make()
                        ->title("Golden Eval Gate завершился с кодом {$exitCode}")
                        ->body($body)
                        ->warning()
                        ->send();

                    return;
                }

                $latestRun = EvalRun::query()
                    ->where('id', '>', $latestRunIdBefore)
                    ->orderByDesc('id')
                    ->first();

                $isSimulation = $latestRun === null
                    || $dryRun
                    || $latestRun->provider === 'dry-run'
                    || $latestRun->metrics === null
                    || $latestRun->metrics->isEmpty()
                    || str_contains(mb_strtolower($output), 'dry-run');

                if ($isSimulation) {
                    Notification::make()
                        ->title('Пробный прогон / симуляция без метрик — шлюз не оценён')
                        ->body($body)
                        ->info()
                        ->send();

                    return;
                }

                if ($latestRun->ci_status === 'pass') {
                    Notification::make()
                        ->title('Golden Eval Gate пройден')
                        ->body($body)
                        ->success()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title("Golden Eval Gate не пройден ({$latestRun->ci_status})")
                    ->body($body)
                    ->warning()
                    ->send();
            });
    }
}

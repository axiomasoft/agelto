<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Repositories\Procurement\Ai\AnalysisCallReadRepository;
use AzGuard\Filament\Concerns\AuthorizesPage;
use ControLlm\Application\Prompts\LlmPayloadReader;
use ControLlm\Domain\Dto\Reporting\StoredPayload;
use ControLlm\Infrastructure\Eloquent\LlmCall;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/** Authorized canonical-call history and verified response body; no reconstructed request is claimed as sent. */
final class FinalPromptPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static ?string $azguardKey = 'final-prompt';

    protected static ?string $slug = 'final-prompt/{run}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.final-prompt-page';

    #[Locked]
    public string $run;

    #[Url]
    public ?string $call = null;

    public function mount(string $run): void
    {
        abort_unless(self::canAccess(), 403);
        abort_unless(Str::isUuid($run), 404);
        $this->run = $run;
    }

    public function getTitle(): string
    {
        return 'Финальный промт прогона';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => self::canAccess()
                ? app(AnalysisCallReadRepository::class)->forRun($this->run)
                : app(AnalysisCallReadRepository::class)->inaccessible())
            ->columns([
                TextColumn::make('purpose')
                    ->label('Назначение')
                    ->badge(),
                TextColumn::make('provider')
                    ->label('Провайдер')
                    ->visibleFrom('md'),
                TextColumn::make('model')
                    ->label('Модель')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(fn (?string $state): ?string => $state),
                TextColumn::make('called_at')
                    ->label('Время')
                    ->dateTime()
                    ->visibleFrom('md'),
                IconColumn::make('success')
                    ->label('Успех')
                    ->boolean(),
            ])
            ->defaultSort('called_at')
            ->recordAction('select')
            ->recordActions([
                Action::make('select')
                    ->label('Показать')
                    ->authorize(fn (): bool => self::canAccess())
                    ->action(function (LlmCall $record): void {
                        abort_unless(static::canAccess(), 403);
                        $this->call = $record->physical_call_id;
                    }),
            ]);
    }

    public function selectedCall(): ?LlmCall
    {
        if (! self::canAccess() || $this->call === null || ! Str::isUuid($this->call)) {
            return null;
        }

        return app(AnalysisCallReadRepository::class)->findInRun($this->call, $this->run);
    }

    /** @return array{selectedCall: ?LlmCall, responsePayload: ?StoredPayload} */
    protected function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);

        $call = $this->selectedCall();

        return [
            'selectedCall' => $call,
            'responsePayload' => $call !== null ? app(LlmPayloadReader::class)->receipt($call) : null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Crawler\Crawlers\Tables;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Filament\Resources\Procurement\Crawler\Crawlers\CrawlerResource;
use App\Filament\Resources\Procurement\Process\Runs\ProcessRunResource;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionInput;
use App\Filament\Support\AdminPresentation;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\User;
use App\Services\Procurement\Acquisition\Orchestration\LaunchAcquisition;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final class CrawlersTable
{
    public static function configure(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Название настройки')->searchable(),
            TextColumn::make('registry.name')->label('Реестр'),
            TextColumn::make('listing_kind')->label('Способ сбора')->formatStateUsing(AdminPresentation::formatter(AcquisitionKind::class)),
            TextColumn::make('schedule')->label('Расписание запуска')->placeholder('—')->visibleFrom('md'),
            IconColumn::make('is_active')->label('Включено')->boolean(),
        ])->filters([
            SelectFilter::make('listing_kind')->label('Способ сбора')->options(AdminPresentation::options(AcquisitionKind::class)),
            TernaryFilter::make('is_active')->label('Включён сбор'),
        ])->recordActions([
            Action::make('start')->label('Запустить')->requiresConfirmation()
                ->modalSubmitActionLabel('Запустить')
                ->modalCancelActionLabel('Отмена')
                ->authorize(fn (): bool => auth()->user()?->hasPermission(ProcessControlPermission::LaunchRun, panelId: 'admin') ?? false)
                ->visible(fn (Crawler $record): bool => $record->is_active && (Auth::user()?->hasPermission(ProcessControlPermission::LaunchRun, panelId: 'admin') ?? false))
                ->schema([
                    OperatorActionInput::versionField('launch_acquisition', 'profile_version'),
                    Hidden::make('command_id')->required()->default(fn (): string => (string) Str::uuid()),
                ])
                ->action(function (Action $action, Crawler $record, array $data): void {
                    $actor = Auth::user();
                    abort_unless($actor instanceof User && $actor->hasPermission(ProcessControlPermission::LaunchRun, panelId: 'admin'), 403);
                    $version = OperatorActionInput::confirmedVersion($action, 'launch_acquisition', (string) $record->id, $data);
                    try {
                        $commandId = $data['command_id'] ?? null;
                        if (! is_string($commandId)) {
                            throw new \InvalidArgumentException('Missing acquisition command identity.');
                        }
                        $id = app(LaunchAcquisition::class)->execute($actor, $record, $version, new ProcessUuid($commandId));
                    } catch (\InvalidArgumentException $failure) {
                        Notification::make()->title($failure->getMessage())->danger()->send();
                        $action->halt();

                        return;
                    }
                    Notification::make()->title('Запуск зарегистрирован')->body($id->value)->success()->send();
                }),
            Action::make('runs')->label('Прогоны')
                ->authorize(fn (): bool => ProcessRunResource::canViewAny())
                ->url(ProcessRunResource::getUrl()),
            CrawlerResource::searchAction(),
            EditAction::make(),
        ]);
    }
}

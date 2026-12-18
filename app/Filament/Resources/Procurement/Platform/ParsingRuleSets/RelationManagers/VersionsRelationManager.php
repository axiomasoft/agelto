<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Platform\ParsingRuleSets\RelationManagers;

use App\Enums\Procurement\Parsing\ParsingRuleActorType;
use App\Enums\Procurement\Parsing\ParsingRuleSource;
use App\Enums\Procurement\Parsing\ParsingRuleVersionStatus;
use App\Filament\Resources\Procurement\Platform\ParsingRuleSets\ParsingRuleSetResource;
use App\Filament\Support\AdminPresentation;
use App\Guards\Admin\Permissions\Procurement\ParsingRuleSetPermission;
use App\Models\Procurement\Parsing\ParsingRuleVersion;
use App\Services\Procurement\Parsing\ParsingRuleManager;
use App\Support\SecretRedactor;
use AzGuard\Filament\Concerns\AuthorizesRelationManager;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;

class VersionsRelationManager extends RelationManager
{
    use AuthorizesRelationManager;

    protected static ?string $azguardResource = ParsingRuleSetResource::class;

    protected static string $relationship = 'versions';

    protected static ?string $title = 'Версии правил';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('version')
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->orderByDesc('version'))
            ->columns([
                TextColumn::make('version')
                    ->label('Версия')
                    ->formatStateUsing(static fn (int $state): string => 'v'.$state)
                    ->sortable(),
                TextColumn::make('status')
                    ->label('Статус')->formatStateUsing(AdminPresentation::formatter(ParsingRuleVersionStatus::class))
                    ->badge(),
                TextColumn::make('source')
                    ->label('Как создана')->formatStateUsing(AdminPresentation::formatter(ParsingRuleSource::class))
                    ->badge(),
                TextColumn::make('change_summary')
                    ->label('Что изменилось')
                    ->wrap()
                    ->lineClamp(2)
                    ->tooltip(static fn (?string $state): ?string => $state),
                TextColumn::make('created_at')
                    ->label('Создана')
                    ->dateTime()
                    ->visibleFrom('md')
                    ->sortable(),
                TextColumn::make('activated_at')
                    ->label('Активирована')
                    ->dateTime()
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('activate')
                    ->label('Активировать')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Активировать')
                    ->modalCancelActionLabel('Отмена')
                    ->authorize(static fn (): bool => Auth::user()?->hasPermission(ParsingRuleSetPermission::Activate, panelId: 'admin') ?? false)
                    ->visible(static fn (ParsingRuleVersion $record): bool => (Auth::user()?->hasPermission(ParsingRuleSetPermission::Activate, panelId: 'admin') ?? false)
                        && $record->status === ParsingRuleVersionStatus::Validated)
                    ->form([
                        TextInput::make('reason')
                            ->label('Причина активации')
                            ->default('Активация через админ-панель')
                            ->required()
                            ->maxLength(255),
                    ])
                    ->action(function (ParsingRuleVersion $record, array $data): void {
                        abort_unless(Auth::user()?->hasPermission(ParsingRuleSetPermission::Activate, panelId: 'admin') ?? false, 403);
                        abort_unless($record->rule_set_id === $this->getOwnerRecord()->getKey(), 403);

                        $userId = Auth::id();
                        $reason = is_string($data['reason'] ?? null) ? $data['reason'] : 'Активация через админ-панель';
                        try {
                            app(ParsingRuleManager::class)->activate(
                                ruleSetId: $record->rule_set_id,
                                versionId: $record->id,
                                actorType: ParsingRuleActorType::User,
                                actorId: is_int($userId) ? $userId : null,
                                reason: $reason,
                            );
                        } catch (DomainException|InvalidArgumentException|RuntimeException $e) {
                            Notification::make()
                                ->title('Не удалось активировать версию')
                                ->body(SecretRedactor::text($e->getMessage()))
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(sprintf('Версия v%d активирована', $record->version))
                            ->success()
                            ->send();
                    }),
                Action::make('rollback')
                    ->label('Откатить к этой версии')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel('Выполнить откат')
                    ->modalCancelActionLabel('Отмена')
                    ->authorize(static fn (): bool => Auth::user()?->hasPermission(ParsingRuleSetPermission::Rollback, panelId: 'admin') ?? false)
                    ->visible(static fn (ParsingRuleVersion $record): bool => (Auth::user()?->hasPermission(ParsingRuleSetPermission::Rollback, panelId: 'admin') ?? false)
                        && in_array($record->status, [ParsingRuleVersionStatus::Superseded], true))
                    ->form([
                        TextInput::make('reason')
                            ->label('Причина отката')
                            ->required()
                            ->maxLength(255),
                    ])
                    ->action(function (ParsingRuleVersion $record, array $data): void {
                        abort_unless(Auth::user()?->hasPermission(ParsingRuleSetPermission::Rollback, panelId: 'admin') ?? false, 403);
                        abort_unless($record->rule_set_id === $this->getOwnerRecord()->getKey(), 403);

                        $userId = Auth::id();
                        $reason = is_string($data['reason'] ?? null) ? $data['reason'] : 'Откат через админ-панель';
                        try {
                            app(ParsingRuleManager::class)->rollback(
                                ruleSetId: $record->rule_set_id,
                                targetVersionId: $record->id,
                                actorType: ParsingRuleActorType::User,
                                actorId: is_int($userId) ? $userId : null,
                                reason: $reason,
                            );
                        } catch (DomainException|InvalidArgumentException|RuntimeException $e) {
                            Notification::make()
                                ->title('Не удалось выполнить откат')
                                ->body(SecretRedactor::text($e->getMessage()))
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title(sprintf('Выполнен откат к версии v%d', $record->version))
                            ->success()
                            ->send();
                    }),
            ]);
    }
}

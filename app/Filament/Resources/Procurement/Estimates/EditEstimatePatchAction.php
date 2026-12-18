<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates;

use App\Actions\Procurement\Estimate\ReviewEstimatePatch;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Estimate\Estimate;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class EditEstimatePatchAction
{
    public static function make(Estimate $estimate): Action
    {
        return Action::make('reviewEstimate')
            ->label('Сверить и исправить')
            ->authorize(fn (): bool => Auth::user()?->hasPermission(EstimatePermission::Update, panelId: 'admin') ?? false)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitActionLabel('Сохранить версию')
            ->modalCancelActionLabel('Отмена')
            ->fillForm(function () use ($estimate): array {
                $state = app(ReviewEstimatePatch::class)->read($estimate);
                $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

                return [
                    'revision' => $state['revision'],
                    'hash' => $state['hash'],
                    'original' => json_encode($state['original'], $flags),
                    'current' => json_encode($state['current'], $flags),
                    'history' => implode("\n", $state['history']) ?: 'Исправлений ещё нет',
                ];
            })
            ->schema([
                Hidden::make('revision')->required()->rules(['integer', 'min:0']),
                Hidden::make('hash')->required()->regex('/^[0-9a-f]{64}$/D'),
                Grid::make(2)->schema([
                    Textarea::make('original')->label('Исходная смета')->rows(16)->disabled()->dehydrated(false),
                    Textarea::make('current')->label('С учётом исправлений')->rows(16)->disabled()->dehydrated(false),
                ]),
                Textarea::make('history')->label('История')->rows(3)->disabled()->dehydrated(false),
                Textarea::make('operations')->label('Изменения в формате JSON Patch')->rows(5)->required()
                    ->placeholder('[{"op":"replace","path":"/total_amount","value":"1200.00"}]')
                    ->helperText('Доступны test, replace, add и remove. Исходная смета и результат анализа сохранятся без изменений.'),
                Textarea::make('reason')->label('Обоснование')->required()->maxLength(512),
            ])
            ->action(function (array $data) use ($estimate): void {
                $actor = Auth::user();
                abort_if($actor === null, 403);
                $hash = $data['hash'] ?? null;
                $revision = $data['revision'] ?? null;
                $operations = $data['operations'] ?? null;
                $reason = $data['reason'] ?? null;
                if (! is_string($hash) || ! is_numeric($revision) || ! is_string($operations) || ! is_string($reason)) {
                    throw ValidationException::withMessages(['operations' => 'Проверьте данные исправления.']);
                }
                try {
                    app(ReviewEstimatePatch::class)->save($estimate, $actor, $hash, (int) $revision, $operations, $reason);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['operations' => $exception->getMessage()]);
                }
                Notification::make()->title('Новая версия сохранена')->success()->send();
            });
    }
}

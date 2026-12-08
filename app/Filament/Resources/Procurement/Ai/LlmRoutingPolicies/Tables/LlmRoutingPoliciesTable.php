<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Tables;

use App\Enums\Llm\ComplexityTier;
use App\Filament\Resources\Procurement\Ai\Actions\GoldenEvalGateAction;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Schemas\LlmRoutingPolicyForm;
use App\Models\Llm\LlmModel;
use App\Models\Llm\LlmRoutingPolicy;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class LlmRoutingPoliciesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['model', 'pinnedAccount']))
            ->defaultSort('priority')
            ->columns([
                TextColumn::make('document_type')
                    ->label('Документ')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmRoutingPolicyForm::DOCUMENT_TYPES[$state] ?? $state))
                    ->badge()
                    ->sortable(),
                TextColumn::make('purpose')
                    ->label('Назначение')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmRoutingPolicyForm::PURPOSES[$state] ?? $state))
                    ->badge()
                    ->sortable(),
                TextColumn::make('complexity_tier')
                    ->label('Тир')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (ComplexityTier::tryFrom($state)?->label() ?? $state))
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        'triage' => 'gray',
                        'low' => 'info',
                        'medium' => 'warning',
                        'high' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('priority')
                    ->label('Приор.')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('model.model_key')
                    ->label('Модель')
                    ->searchable()
                    ->description(static fn (LlmRoutingPolicy $record): string => $record->model->display_name),
                TextColumn::make('preferred_execution_via')
                    ->label('Канал')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? 'Любой' : (LlmRoutingPolicyForm::EXECUTION_VIA[$state] ?? $state))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('input_mode')
                    ->label('Вход')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmRoutingPolicyForm::INPUT_MODES[$state] ?? $state))
                    ->visibleFrom('lg'),
                TextColumn::make('effort')
                    ->label('Effort')
                    ->placeholder('default')
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('pages_range')
                    ->label('Страницы')
                    ->state(static function (LlmRoutingPolicy $record): string {
                        if ($record->min_pages === null && $record->max_pages === null) {
                            return 'Любые';
                        }

                        return sprintf('%s–%s', $record->min_pages ?? 1, $record->max_pages ?? '∞');
                    })
                    ->visibleFrom('lg'),
                TextColumn::make('max_cost_usd_micros')
                    ->label('Лимит ($)')
                    ->formatStateUsing(static fn (mixed $state): string => is_numeric($state)
                        ? '$'.bcdiv((string) $state, '1000000', 2)
                        : '—')
                    ->visibleFrom('xl'),
                TextColumn::make('pinnedAccount.label')
                    ->label('Аккаунт')
                    ->placeholder('Авто')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('requires_raw_pdf_vision')
                    ->label('PDF Vision')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label('Активна')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('document_type')
                    ->label('Тип документа')
                    ->options(LlmRoutingPolicyForm::DOCUMENT_TYPES),
                SelectFilter::make('purpose')
                    ->label('Назначение')
                    ->options(LlmRoutingPolicyForm::PURPOSES),
                SelectFilter::make('complexity_tier')
                    ->label('Тир сложности')
                    ->options(LlmRoutingPolicyForm::complexityTierOptions()),
                SelectFilter::make('model_id')
                    ->label('Модель')
                    ->options(static fn (): array => LlmModel::query()
                        ->orderBy('sort_order')
                        ->orderBy('model_key')
                        ->pluck('model_key', 'id')
                        ->all()),
                SelectFilter::make('preferred_execution_via')
                    ->label('Канал')
                    ->options(LlmRoutingPolicyForm::EXECUTION_VIA),
                TernaryFilter::make('is_active')
                    ->label('Активность'),
            ])
            ->recordActions([
                GoldenEvalGateAction::make(defaultBackground: true),
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}

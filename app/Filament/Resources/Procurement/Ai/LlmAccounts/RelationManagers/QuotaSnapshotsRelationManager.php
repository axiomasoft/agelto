<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts\RelationManagers;

use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\LlmAccountResource;
use App\Models\Llm\LlmAccountQuotaSnapshot;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Снимки квот аккаунта (`llm_account_quota_snapshots`): окна 5h/7d, сбросы и дневной бюджет.
 */
class QuotaSnapshotsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = LlmAccountResource::class;

    protected static string $relationship = 'quotaSnapshots';

    protected static ?string $title = 'Снимки квот (5h / 7d)';

    /**
     * Composite PK (account_id, quota_group): provide unique Livewire table record key.
     *
     * @param  Model|array<string, mixed>  $record
     */
    public function getTableRecordKey(Model|array $record): string
    {
        if ($record instanceof LlmAccountQuotaSnapshot) {
            return $record->account_id.':'.$record->quota_group;
        }

        if (is_array($record)) {
            $accountId = is_scalar($record['account_id'] ?? null) ? (string) $record['account_id'] : '';
            $quotaGroup = is_scalar($record['quota_group'] ?? null) ? (string) $record['quota_group'] : '';

            return $accountId.':'.$quotaGroup;
        }

        $key = $record->getKey();

        return is_scalar($key) ? (string) $key : '';
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('quota_group')
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->orderByDesc('synced_at')->orderBy('quota_group'))
            ->columns([
                TextColumn::make('quota_group')
                    ->label('Группа квот')
                    ->badge(),
                TextColumn::make('window_5h_state')
                    ->label('Окно 5h')
                    ->formatStateUsing(static function (?string $state, LlmAccountQuotaSnapshot $record): string {
                        if ($record->window_5h_used_fraction !== null) {
                            return sprintf('%.1f%% (%s)', $record->window_5h_used_fraction * 100, $state ?? 'unknown');
                        }

                        return $state ?? 'unknown';
                    })
                    ->badge()
                    ->color(static fn (LlmAccountQuotaSnapshot $record): string => match (true) {
                        ($record->window_5h_used_fraction ?? 0.0) >= 0.94 => 'danger',
                        ($record->window_5h_used_fraction ?? 0.0) >= 0.80 => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('window_5h_resets_at')
                    ->label('Сброс 5h')
                    ->dateTime()
                    ->placeholder('—'),
                TextColumn::make('window_7d_state')
                    ->label('Окно 7d')
                    ->formatStateUsing(static function (?string $state, LlmAccountQuotaSnapshot $record): string {
                        if ($record->window_7d_used_fraction !== null) {
                            return sprintf('%.1f%% (%s)', $record->window_7d_used_fraction * 100, $state ?? 'unknown');
                        }

                        return $state ?? 'unknown';
                    })
                    ->badge()
                    ->color(static fn (LlmAccountQuotaSnapshot $record): string => match (true) {
                        ($record->window_7d_used_fraction ?? 0.0) >= 0.96 => 'danger',
                        ($record->window_7d_used_fraction ?? 0.0) >= 0.85 => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('window_7d_resets_at')
                    ->label('Сброс 7d')
                    ->dateTime()
                    ->placeholder('—'),
                TextColumn::make('daily_budget_summary')
                    ->label('Суточный бюджет')
                    ->state(static function (LlmAccountQuotaSnapshot $record): string {
                        if ($record->daily_budget_used_micros === null && $record->daily_budget_limit_micros === null) {
                            return '—';
                        }
                        $used = '$'.bcdiv((string) ($record->daily_budget_used_micros ?? 0), '1000000', 2);
                        $limit = $record->daily_budget_limit_micros === null
                            ? '∞'
                            : '$'.bcdiv((string) $record->daily_budget_limit_micros, '1000000', 2);

                        return "{$used} / {$limit}";
                    })
                    ->visibleFrom('md'),
                TextColumn::make('probed_at')
                    ->label('Проба')
                    ->dateTime()
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('synced_at')
                    ->label('Синхронизирован')
                    ->dateTime()
                    ->sortable(),
            ]);
    }
}

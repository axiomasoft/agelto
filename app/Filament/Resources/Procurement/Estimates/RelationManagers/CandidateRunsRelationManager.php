<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\RelationManagers;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\Related\EstimateRunResource;
use App\Filament\Resources\Procurement\Estimates\SelectPrimaryAction;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use ControLlm\Application\Billing\ReportMoney;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

class CandidateRunsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = EstimateRunResource::class;

    protected static string $relationship = 'candidateRuns';

    protected static ?string $title = 'Варианты разбора';

    #[Locked]
    public string $selectionToken;

    #[Locked]
    public int $selectionRevision;

    public function mount(): void
    {
        parent::mount();
        $this->selectionToken = ProcessUuid::random()->value;
        $this->selectionRevision = app(AnalysisPromotionRepository::class)->selectionRevision($this->estimate()->document_version_id);
    }

    private function estimate(): Estimate
    {
        $record = $this->getOwnerRecord();
        assert($record instanceof Estimate);

        return $record;
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(function (Builder $query): Builder {
            /** @var Builder<AnalysisRun> $query */
            return app(AnalysisRunReadRepository::class)->estimateSummary($query);
        })->columns([
            TextColumn::make('is_primary')->label('Роль')->badge()->state(fn (AnalysisRun $record): string => $record->is_primary ? 'Основная' : 'Кандидат'),
            TextColumn::make('model_label')->label('Модель ИИ'),
            TextColumn::make('input_mode')->label('Способ разбора')->formatStateUsing(AdminPresentation::formatter(AnalysisInputMode::class)),
            TextColumn::make('execution_state')->label('Состояние разбора')->badge()
                ->formatStateUsing(AdminPresentation::formatter(WorkState::class))
                ->color(fn (mixed $state): string => $state instanceof WorkState ? AdminPresentation::color(WorkState::class, $state) : 'gray'),
            TextColumn::make('estimate_count')->label('Найдено смет'),
            TextColumn::make('extracted')->label('Извлечено позиций'),
            TextColumn::make('total')->label('Всего позиций')->placeholder('—'),
            TextColumn::make('notes')
                ->label('Замечания')
                ->badge()
                ->color('warning')
                ->state(static fn (AnalysisRun $record): ?string => self::hasNotes($record) ? 'Есть замечания' : null)
                ->placeholder('—'),
            TextColumn::make('total_tokens')
                ->label('Токены')
                ->numeric()
                ->placeholder('—')
                ->tooltip(static function (AnalysisRun $record): ?string {
                    if ($record->total_tokens === null) {
                        return null;
                    }
                    $rawThinking = $record->getAttribute('thinking_tokens');

                    return sprintf(
                        'in: %d · cached: %d · out: %d · think: %d',
                        (int) ($record->prompt_tokens ?? 0),
                        (int) ($record->cached_tokens ?? 0),
                        (int) ($record->completion_tokens ?? 0),
                        is_numeric($rawThinking) ? (int) $rawThinking : 0,
                    );
                })
                ->toggleable(),
            TextColumn::make('cost_micros')->label('Стоимость')->placeholder('—')
                ->state(static function (AnalysisRun $record): ?string {
                    if ((bool) $record->getAttribute('is_subscription')) {
                        return '— (подписка)';
                    }
                    if ($record->cost_micros === null || $record->cost_currency === null) {
                        return null;
                    }

                    return ReportMoney::format((int) $record->cost_micros, $record->cost_currency);
                }),
        ])->defaultSort('started_at', 'desc')->recordActions([
            Action::make('viewNotes')
                ->label('Посмотреть')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->visible(fn (AnalysisRun $record): bool => self::hasNotes($record))
                ->modalHeading('Замечания по разбору')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Закрыть')
                ->modalContent(fn (AnalysisRun $record): HtmlString => AdminPresentation::jsonPreBlock(
                    AdminPresentation::prettyJson($record->getAttribute('notes')),
                ) ?? new HtmlString('<p class="text-sm text-gray-500">Замечания отсутствуют.</p>')),
            Action::make('compare')->label('Сравнить с основной')
                ->authorize(fn (): bool => EstimateResource::canView($this->estimate()))
                ->visible(fn (AnalysisRun $record): bool => ! $record->is_primary
                    && $record->publication_status === 'published' && $this->estimate()->documentVersion?->published_analysis_run_id !== null)
                ->url(fn (AnalysisRun $record): string => EstimateResource::getUrl('compare', ['record' => $this->estimate(), 'right_run_id' => $record->id])),
            SelectPrimaryAction::make(fn (): Estimate => $this->estimate(), fn (): int => $this->selectionRevision, fn (): string => $this->selectionToken),
        ]);
    }

    private static function hasNotes(AnalysisRun $record): bool
    {
        return AdminPresentation::prettyJson($record->getAttribute('notes')) !== null;
    }
}

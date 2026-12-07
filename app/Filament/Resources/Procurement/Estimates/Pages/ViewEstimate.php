<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Pages;

use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Exceptions\Llm\OperationDenied;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\SelectPrimaryAction;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Models\Llm\ExecutionTarget;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** @extends ViewRecord<Estimate> */
class ViewEstimate extends ViewRecord
{
    protected static string $resource = EstimateResource::class;

    #[Locked]
    public string $selectionToken;

    #[Locked]
    public int $selectionRevision;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->selectionToken = ProcessUuid::random()->value;
        $this->selectionRevision = app(AnalysisPromotionRepository::class)->selectionRevision($this->getRecord()->document_version_id);
    }

    public function getBreadcrumb(): string
    {
        $title = $this->getRecordTitle();

        return Str::limit($title instanceof Htmlable ? strip_tags($title->toHtml()) : $title, 60);
    }

    protected function getHeaderActions(): array
    {
        $estimate = $this->getRecord();

        return [
            Action::make('launchCandidate')->label('Прогнать другой моделью / агентом')
                ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false)
                ->visible($estimate->analysis_run_id !== null)
                ->schema($this->candidateFields())
                ->action(function (array $data) use ($estimate): void {
                    $actor = auth()->id();
                    $agentHub = ($data['source'] ?? 'local') === 'agenthub';
                    $field = $agentHub ? 'target' : 'profile';
                    if (! is_string($data['command'] ?? null) || ! is_string($data[$field] ?? null)) {
                        throw ValidationException::withMessages([$field => 'Выберите цель анализа.']);
                    }
                    $rawMode = $data['mode'] ?? null;
                    $effort = $agentHub ? ($data['effort'] ?? null) : null;
                    $mode = $agentHub
                        ? (is_string($rawMode) ? AnalysisInputMode::tryFrom($rawMode) : null)
                        : AnalysisInputMode::WindowedStructured;
                    if ($mode === null) {
                        throw ValidationException::withMessages(['mode' => 'Выберите режим анализа.']);
                    }
                    if ($effort !== null && ! is_string($effort)) {
                        throw ValidationException::withMessages(['effort' => 'Выберите допустимое усилие.']);
                    }
                    try {
                        app(LaunchCandidateAnalysisAction::class)->launch(new CandidateLaunchCommand($data['command'], $estimate->document_version_id,
                            $estimate->analysis_run_id, $mode, $data[$field], $effort,
                            actorId: is_int($actor) ? $actor : null));
                    } catch (\InvalidArgumentException|OperationDenied $error) {
                        Notification::make()->title($error->getMessage())->warning()->send();

                        return;
                    }
                    Notification::make()->title('Разбор поставлен в очередь')->success()->send();
                    $this->redirect(EstimateResource::getUrl('view', ['record' => $estimate]));
                }),
            SelectPrimaryAction::make($estimate, $this->selectionRevision, $this->selectionToken, $estimate->analysis_run_id),
        ];
    }

    /** @return list<Select|Hidden> */
    private function candidateFields(): array
    {
        $hub = fn (Get $get): bool => $get('source') === 'agenthub';
        $efforts = static function (Get $get): array {
            $target = $get('target');

            if (! is_string($target) || ! Str::isUuid($target)) {
                return [];
            }

            $record = ExecutionTarget::query()->with('model')->agentHubSelectable()->find($target);

            return $record?->effectiveAllowedEfforts() ?? [];
        };

        return [
            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
            Select::make('source')->label('Источник')->default('local')->required()->live()
                ->options(fn (): array => ['local' => 'Локальный ENV-профиль',
                    ...(config('llm.agenthub.enabled') === true ? ['agenthub' => 'AgentHub'] : [])]),
            Select::make('profile')->label('Профиль')->visible(fn (Get $get): bool => ! $hub($get))
                ->required(fn (Get $get): bool => ! $hub($get))
                ->options(fn (): array => app(AnalysisProviderConnections::class)->profileOptions()),
            Select::make('account')->label('Аккаунт')->visible($hub)->required($hub)->live()
                ->options(fn (): array => ExecutionTarget::query()->with('account')->agentHubSelectable()
                    ->get()
                    ->filter(fn (ExecutionTarget $target): bool => $target->account !== null)
                    ->unique(fn (ExecutionTarget $target): string => ($target->account->remote_connection_id ?? 'default').'|'.$target->account_id)
                    ->sortBy(fn (ExecutionTarget $target): string => $target->account->label ?? '')
                    ->mapWithKeys(fn (ExecutionTarget $target): array => [
                        ($target->account->remote_connection_id ?? 'default').'|'.$target->account_id => ($target->account->label ?? $target->account_id)
                            .' / '.($target->account->remote_provider ?? 'agenthub')
                            .' ('.($target->account->remote_connection_id ?? 'default').')',
                    ])->all())
                ->afterStateUpdated(function (Set $set): void {
                    $set('target', null);
                    $set('effort', null);
                }),
            Select::make('target')->label('Модель')->visible($hub)->required($hub)->live()
                ->options(function (Get $get): array {
                    $selection = $get('account');
                    if (! is_string($selection)) {
                        return [];
                    }
                    [$connection, $account] = array_pad(explode('|', $selection, 2), 2, '');
                    if (! Str::isUuid($account)) {
                        return [];
                    }

                    return ExecutionTarget::query()->with(['account', 'model'])->agentHubSelectable()
                        ->where('account_id', $account)
                        ->whereHas('account', static fn ($aq) => $aq->where('remote_connection_id', $connection))
                        ->orderBy('priority')
                        ->get()
                        ->mapWithKeys(function (ExecutionTarget $target): array {
                            $pricing = $target->effectivePricing();
                            $input = $pricing['input_per_million_usd'] ?? null;
                            $output = $pricing['output_per_million_usd'] ?? null;
                            $price = ($target->account?->billing_mode === 'metered_api') && is_string($input) && is_string($output)
                                ? ' (≈ $'.$input.' вход / $'.$output.' выход за 1 млн токенов)' : '';
                            $name = $target->model->display_name ?? $target->remote_model_id;

                            return [$target->id => $name.$price];
                        })->all();
                })
                ->afterStateUpdated(fn (Set $set) => $set('effort', null)),
            Select::make('effort')->label('Глубина анализа')->visible(fn (Get $get): bool => $hub($get) && $efforts($get) !== [])
                ->placeholder('По умолчанию для модели')
                ->options(fn (Get $get): array => array_combine($efforts($get), $efforts($get))),
            Select::make('mode')->label('Режим')->visible($hub)->required($hub)
                ->default(AnalysisInputMode::AttachedDocumentDialogue->value)
                ->options([AnalysisInputMode::AttachedDocumentDialogue->value => 'Диалог с исходным документом',
                    AnalysisInputMode::WindowedStructured->value => 'Оконный разбор']),
        ];
    }
}

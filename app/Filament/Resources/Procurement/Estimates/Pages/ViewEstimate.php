<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Pages;

use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Filament\Resources\Procurement\Estimates\EditEstimatePatchAction;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\SiblingDocumentsRelationManager;
use App\Filament\Resources\Procurement\Estimates\SelectPrimaryAction;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\AnalysisTargetFields;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\Execution\TargetOptionsRepository;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\DirectAnalysisModels;
use Closure;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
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

    public function getTitle(): string
    {
        return 'Просмотр сметы';
    }

    public function getBreadcrumb(): string
    {
        $title = $this->getRecordTitle();

        return Str::limit($title instanceof Htmlable ? strip_tags($title->toHtml()) : $title, 60);
    }

    /** @return array<class-string|RelationGroup|RelationManagerConfiguration> */
    public function getRelationManagers(): array
    {
        $managers = parent::getRelationManagers();

        if ($this->getRecord()->documentVersion?->document?->parent_document_id === null) {
            return array_values(array_filter(
                $managers,
                static fn (string|RelationGroup|RelationManagerConfiguration $manager): bool => $manager !== SiblingDocumentsRelationManager::class,
            ));
        }

        return $managers;
    }

    protected function getHeaderActions(): array
    {
        $estimate = $this->getRecord();

        return [
            Action::make('launchCandidate')->label('Разобрать другой моделью')
                ->modalSubmitActionLabel('Запустить')
                ->modalCancelActionLabel('Отмена')
                ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false)
                ->visible($estimate->analysis_run_id !== null)
                ->schema($this->candidateFields())
                ->action(function (array $data) use ($estimate): void {
                    abort_unless(Auth::user()?->hasPermission(AnalysisPermission::Create, panelId: 'admin') ?? false, 403);
                    $actor = auth()->id();
                    $agentHub = ($data['source'] ?? 'local') === 'agenthub';
                    $field = $agentHub ? 'target' : 'profile';
                    if (! is_string($data['command'] ?? null) || ! is_string($data[$field] ?? null)) {
                        throw ValidationException::withMessages([$field => 'Выберите цель анализа.']);
                    }
                    if ($agentHub) {
                        $selection = self::parseAccountSelection($data['account'] ?? null);
                        if ($selection === null) {
                            throw ValidationException::withMessages(['account' => 'Выберите доступный аккаунт AgentHub.']);
                        }
                        if (! Str::isUuid($data[$field]) || ! app(TargetOptionsRepository::class)->hasTarget($selection, $data[$field])) {
                            throw ValidationException::withMessages(['target' => 'Выбранная модель не принадлежит выбранному аккаунту или недоступна.']);
                        }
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
            EditEstimatePatchAction::make($estimate),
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

            $record = app(TargetOptionsRepository::class)->scopedTarget(self::parseAccountSelection($get('account')), $target);

            return $record?->effectiveAllowedEfforts() ?? [];
        };

        return [
            Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
            Select::make('source')->label('Способ подключения')->placeholder('Выберите значение')->selectablePlaceholder(false)->visible(fn (): bool => config('llm.agenthub.enabled') === true)->default('local')->required()->live()
                ->options(fn (): array => ['local' => 'Модель через API или настроенный профиль',
                    ...(config('llm.agenthub.enabled') === true ? ['agenthub' => 'AgentHub'] : [])]),
            Select::make('profile')->label('Модель для повторного разбора')->placeholder('Выберите значение')->searchable()->visible(fn (Get $get): bool => ! $hub($get))
                ->required(fn (Get $get): bool => ! $hub($get))
                ->options(fn (): array => array_filter(['Модели по API' => DirectAnalysisModels::options(), 'Настроенные модели' => app(AnalysisProviderConnections::class)->profileOptions()])),
            Select::make('account')->label('Аккаунт')->placeholder('Выберите значение')->visible($hub)->required($hub)->live()
                ->searchable()
                ->optionsLimit(50)
                ->options(static fn (): array => self::accountOptions())
                ->getSearchResultsUsing(static fn (string $search): array => self::accountOptions($search))
                ->getOptionLabelUsing(static fn (?string $value): ?string => self::accountOptionLabel($value))
                ->afterStateUpdated(function (Set $set): void {
                    $set('target', null);
                    $set('effort', null);
                }),
            Select::make('target')->label('Модель')->placeholder('Выберите значение')->visible($hub)->required($hub)->live()
                ->searchable()
                ->optionsLimit(50)
                ->options(static fn (Get $get): array => self::targetOptions($get('account')))
                ->getSearchResultsUsing(static fn (string $search, Get $get): array => self::targetOptions($get('account'), $search))
                ->getOptionLabelUsing(static fn (?string $value, Get $get): ?string => self::targetOptionLabel($get('account'), $value))
                ->rule(static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if ($get('source') !== 'agenthub') {
                        return;
                    }

                    if (! is_string($value) || ! Str::isUuid($value) || ! app(TargetOptionsRepository::class)->hasTarget(self::parseAccountSelection($get('account')), $value)) {
                        $fail('Выбранная модель не принадлежит выбранному аккаунту или недоступна.');
                    }
                })
                ->afterStateUpdated(fn (Set $set) => $set('effort', null)),
            Select::make('effort')->label('Глубина анализа')->visible(fn (Get $get): bool => $hub($get) && $efforts($get) !== [])
                ->placeholder('По умолчанию для модели')
                ->hintIcon('heroicon-o-question-mark-circle', tooltip: AnalysisTargetFields::effortTooltip())
                ->options(fn (Get $get): array => array_combine($efforts($get), $efforts($get))),
            Select::make('mode')->label('Режим')->placeholder('Выберите значение')->visible($hub)->required($hub)
                ->default(AnalysisInputMode::AttachedDocumentDialogue->value)
                ->hintIcon('heroicon-o-question-mark-circle', tooltip: AnalysisTargetFields::modeTooltip())
                ->options([AnalysisInputMode::AttachedDocumentDialogue->value => 'Диалог с исходным документом',
                    AnalysisInputMode::WindowedStructured->value => 'Оконный разбор']),
        ];
    }

    /** @return array<string, string> */
    private static function accountOptions(?string $search = null, int $limit = 50): array
    {
        $needle = is_string($search) ? trim($search) : '';
        $pattern = $needle !== '' ? '%'.AdminPresentation::escapeLike($needle).'%' : null;

        return app(TargetOptionsRepository::class)->remoteAccounts($pattern, $limit)
            ->mapWithKeys(static fn (LlmAccount $account): array => [
                ($account->remote_connection_id ?? 'default').'|'.$account->id => self::formatAccountLabel($account),
            ])
            ->all();
    }

    private static function accountOptionLabel(?string $value): ?string
    {
        $parsed = self::parseAccountSelection($value);
        if ($parsed === null) {
            return null;
        }

        [$connection, $accountId] = $parsed;

        $account = app(TargetOptionsRepository::class)->remoteAccount($accountId, $connection);

        return $account !== null ? self::formatAccountLabel($account) : null;
    }

    private static function formatAccountLabel(LlmAccount $account): string
    {
        return ($account->label !== '' ? $account->label : $account->id)
            .' / '.($account->remote_provider ?? 'agenthub')
            .' ('.($account->remote_connection_id ?? 'default').')';
    }

    /** @return array{0: string, 1: string}|null */
    private static function parseAccountSelection(mixed $accountSelection): ?array
    {
        if (! is_string($accountSelection) || ! str_contains($accountSelection, '|')) {
            return null;
        }

        [$connection, $accountId] = explode('|', $accountSelection, 2);
        if ($connection === '' || ! Str::isUuid($accountId)) {
            return null;
        }

        return [$connection, $accountId];
    }

    /** @return array<string, string> */
    private static function targetOptions(mixed $accountSelection, ?string $search = null, int $limit = 50): array
    {
        $selection = self::parseAccountSelection($accountSelection);
        if ($selection === null) {
            return [];
        }

        $needle = is_string($search) ? trim($search) : '';
        $pattern = $needle !== '' ? '%'.AdminPresentation::escapeLike($needle).'%' : null;

        return app(TargetOptionsRepository::class)->forAccount($selection, $pattern, $limit)
            ->mapWithKeys(static fn (ExecutionTarget $target): array => [
                $target->id => self::formatTargetLabel($target),
            ])
            ->all();
    }

    private static function targetOptionLabel(mixed $accountSelection, ?string $value): ?string
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            return null;
        }

        $target = app(TargetOptionsRepository::class)->scopedTarget(self::parseAccountSelection($accountSelection), $value);

        return $target !== null ? self::formatTargetLabel($target) : null;
    }

    private static function formatTargetLabel(ExecutionTarget $target): string
    {
        return ($target->model->display_name ?? $target->remote_model_id)
            .AnalysisTargetFields::formatTargetPricingSuffix($target);
    }
}

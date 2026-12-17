<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Procurement\Estimate\RecordLlmAccountTopUpAction;
use App\Actions\Procurement\Estimate\RetryPipelineFailuresAction;
use App\Actions\Procurement\Estimate\TogglePipelineAutomationAction;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Filament\Support\AdminNavigationGroup;
use App\Filament\Support\AdminPresentation;
use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Guards\Admin\Permissions\ProviderPermission;
use App\Models\User;
use App\Repositories\Procurement\Ai\Execution\TargetOptionsRepository;
use App\Services\Procurement\ControLlm\AgentHub\SyncAgentHubCatalogJob;
use App\Services\Procurement\Estimate\EstimatePipelineTelemetryService;
use AzGuard\Filament\Concerns\AuthorizesPage;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\WithPagination;

/**
 * Operator control center for estimate parsing pipeline telemetry, queue/lane pools,
 * LLM account balances & AgentHub quotas, desktop workers, and safe bulk retry controls.
 *
 * @phpstan-import-type ExtractionIssue from EstimatePipelineTelemetryService
 */
final class EstimatePipelineControlPage extends Page
{
    use AuthorizesPage;
    use WithPagination;

    protected static ?string $slug = 'estimate-pipeline-control';

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Processing;

    protected static ?int $navigationSort = 5;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static ?string $navigationLabel = 'Управление парсингом смет';

    protected string $view = 'filament.pages.estimate-pipeline-control-page';

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    public function getTitle(): string
    {
        return 'Управление парсингом смет';
    }

    /**
     * @return array{
     *     automation: array{auto_download_enabled: bool, auto_analysis_enabled: bool, download_max_parallel: int, prepare_max_parallel: int, analysis_max_parallel_documents: int, publication_max_parallel: int},
     *     lanes: list<array{lane_key: string, active: int, outstanding: int, max_running: int, max_outstanding: int}>,
     *     queues: list<array{stage: string, ready: int, admitted: int, running: int, deferred: int, blocked: int, failed_item: int, total_pending: int}>,
     *     document_statuses: array<string, int>,
     *     track_distribution: array<string, int>,
     *     dedup_reuse: array{
     *         prepare_reused: int,
     *         analysis_reused: int,
     *         sibling_docs_dedup: int,
     *         sibling_estimates_dedup: int,
     *         estimated_saved_usd: ?string,
     *         estimated_saved_by_currency: array<string, string>,
     *         estimated_saved_by_currency_exact: array<string, string>,
     *         estimated_saved_unknown_calls: int,
     *     },
     *     recent_failures: list<array{id: string, stage: string, state: string, reason_code: string, document_id: ?int, updated_at: string, transition_seq: int}>,
     *     extraction_issues: list<ExtractionIssue>,
     *     discrepancy_flagged_count: int,
     *     recent_discrepancy_estimates: list<array{id: int, estimate_number: ?string, total_amount: ?string, currency: ?string, procurement_id: ?int, document_id: ?int, updated_at: string}>,
     *     workstations: LengthAwarePaginator<int, array{id: string, name: string, route_profile_key: ?string, enabled: bool, is_online: bool, last_seen_at: ?string}>,
     *     desktop_queue: array{pending: int, leased: int, uploaded: int, completed: int, failed: int, active_total: int},
     *     llm_accounts: LengthAwarePaginator<int, LlmAccount>,
     * }
     */
    public function telemetry(): array
    {
        abort_unless(self::canAccess(), 403);

        $rawAccountsPage = $this->getPage('accountsPage');
        $rawWorkstationsPage = $this->getPage('workstationsPage');

        return app(EstimatePipelineTelemetryService::class)->snapshot(
            accountsPage: is_numeric($rawAccountsPage) ? max(1, (int) $rawAccountsPage) : 1,
            accountsPerPage: 12,
            workstationsPage: is_numeric($rawWorkstationsPage) ? max(1, (int) $rawWorkstationsPage) : 1,
            workstationsPerPage: 15,
        );
    }

    public function setAutoDownload(bool $enabled): void
    {
        abort_unless(self::canAccess(), 403);
        $actor = $this->actor();

        try {
            $actual = app(TogglePipelineAutomationAction::class)->setAutoDownload($actor, $enabled);
        } catch (AuthorizationException) {
            abort(403);
        }

        Notification::make()
            ->title($actual ? 'Автоскачивание документов включено' : 'Автоскачивание документов поставлено на паузу')
            ->success()
            ->send();
    }

    public function setAutoAnalysis(bool $enabled): void
    {
        abort_unless(self::canAccess(), 403);
        $actor = $this->actor();

        try {
            $actual = app(TogglePipelineAutomationAction::class)->setAutoAnalysis($actor, $enabled);
        } catch (AuthorizationException) {
            abort(403);
        }

        Notification::make()
            ->title($actual ? 'Автопарсинг смет включён' : 'Автопарсинг смет поставлен на паузу')
            ->success()
            ->send();
    }

    public function syncAgentHubCatalog(string $connectionId = 'default'): void
    {
        abort_unless(self::canAccess(), 403);
        $actor = $this->actor();
        abort_unless($actor->hasPermission(ProviderPermission::Update, panelId: 'admin'), 403);

        $connections = array_map('strval', array_keys(config()->array('llm.agenthub.connections', [])));
        if ($connections === [] || ! in_array($connectionId, $connections, true)) {
            Notification::make()
                ->title("Подключение AgentHub «{$connectionId}» не найдено в конфигурации")
                ->warning()
                ->send();

            return;
        }

        SyncAgentHubCatalogJob::dispatch($connectionId);

        Notification::make()
            ->title("Синхронизация каталога AgentHub ({$connectionId}) поставлена в очередь")
            ->success()
            ->send();
    }

    public function recordAccountTopUp(string $accountId, string $amountUsd, string $reason, ?string $submissionId = null): void
    {
        abort_unless(self::canAccess(), 403);
        $actor = $this->actor();

        try {
            app(RecordLlmAccountTopUpAction::class)->execute($actor, $accountId, $amountUsd, $reason, $submissionId);
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvalidArgumentException $error) {
            Notification::make()->title($error->getMessage())->warning()->send();

            return;
        }

        Notification::make()->title('Пополнение аккаунта зафиксировано')->success()->send();
    }

    public function retryFlaggedAndFailed(?string $commandId = null, string $reason = 'Массовый повтор оператором с панели управления'): void
    {
        abort_unless(self::canAccess(), 403);
        $actor = $this->actor();

        $uuid = is_string($commandId) && Str::isUuid($commandId)
            ? new ProcessUuid($commandId)
            : ProcessUuid::random();

        try {
            $summary = app(RetryPipelineFailuresAction::class)->execute($actor, $uuid, $reason);
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvalidArgumentException $error) {
            Notification::make()->title($error->getMessage())->warning()->send();

            return;
        }

        $notification = Notification::make()
            ->title(sprintf(
                'Поставлено в повтор: задач=%d, смет с расхождением=%d (пропущено=%d)',
                $summary['retried_work_items'],
                $summary['requeued_discrepancy_estimates'],
                $summary['skipped'],
            ))
            ->success();

        if ($summary['skip_reasons'] !== []) {
            $labels = [
                'missing_representation' => 'нет подготовленного представления',
                'routes_exhausted' => 'исчерпаны маршруты ИИ',
                'already_active' => 'уже в обработке',
                'work_not_retried' => 'задача не принята к повтору',
            ];
            $parts = [];
            foreach ($summary['skip_reasons'] as $code => $count) {
                $parts[] = sprintf('%s: %d', $labels[$code] ?? $code, $count);
            }
            $notification->body('Причины пропуска: '.implode(', ', $parts));
        }

        $notification->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncAgentHub')
                ->label('Синхронизировать AgentHub')
                ->modalSubmitActionLabel('Синхронизировать')
                ->modalCancelActionLabel('Отмена')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->authorize(fn (): bool => self::canAccess() && (auth()->user()?->hasPermission(ProviderPermission::Update, panelId: 'admin') ?? false))
                ->visible(fn (): bool => config('llm.agenthub.enabled') === true)
                ->schema([
                    Select::make('connection')
                        ->label('Подключение AgentHub')
                        ->default('default')
                        ->required()
                        ->options(fn (): array => collect(config()->array('llm.agenthub.connections', ['default' => []]))
                            ->keys()
                            ->mapWithKeys(fn (int|string $key): array => [(string) $key => (string) $key])
                            ->all()),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $connection = is_string($data['connection'] ?? null) ? $data['connection'] : 'default';
                    $this->syncAgentHubCatalog($connection);
                }),
            Action::make('recordTopUp')
                ->label('Зафиксировать пополнение')
                ->modalSubmitActionLabel('Сохранить')
                ->modalCancelActionLabel('Отмена')
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('info')
                ->authorize(fn (): bool => self::canAccess() && (auth()->user()?->hasPermission(ProviderPermission::Update, panelId: 'admin') ?? false))
                ->schema([
                    Hidden::make('submission_id')
                        ->default(fn (): string => (string) Str::uuid7())
                        ->required(),
                    Select::make('account_id')
                        ->label('Аккаунт LLM')
                        ->required()
                        ->searchable()
                        ->optionsLimit(50)
                        ->options(static fn (): array => self::topUpAccountOptions())
                        ->getSearchResultsUsing(static fn (string $search): array => self::topUpAccountOptions($search))
                        ->getOptionLabelUsing(static fn (?string $value): ?string => self::topUpAccountLabel($value)),
                    TextInput::make('amount_usd')
                        ->label('Сумма пополнения, USD')
                        ->required()
                        ->numeric()
                        ->minValue('0.01')
                        ->placeholder('50.00'),
                    Textarea::make('reason')
                        ->label('Комментарий / номер платежа')
                        ->required()
                        ->maxLength(300),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $this->recordAccountTopUp(
                        accountId: is_string($data['account_id'] ?? null) ? $data['account_id'] : '',
                        amountUsd: is_string($data['amount_usd'] ?? null) || is_numeric($data['amount_usd'] ?? null) ? (string) $data['amount_usd'] : '',
                        reason: is_string($data['reason'] ?? null) ? $data['reason'] : '',
                        submissionId: is_string($data['submission_id'] ?? null) ? $data['submission_id'] : null,
                    );
                }),
            Action::make('retryAllFailures')
                ->label('Повторить сбойные и расхождения')
                ->modalSubmitActionLabel('Запустить повтор')
                ->modalCancelActionLabel('Отмена')
                ->icon(Heroicon::OutlinedArrowPathRoundedSquare)
                ->color('warning')
                ->requiresConfirmation()
                ->authorize(fn (): bool => self::canAccess() && (auth()->user()?->hasPermission(ProcessControlPermission::RetryFailedItem, panelId: 'admin') ?? false))
                ->schema([
                    Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value),
                    Textarea::make('reason')
                        ->label('Причина повторного запуска')
                        ->default('Массовый повтор сбойных задач и расхождений арифметики')
                        ->required()
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    abort_unless(static::canAccess(), 403);
                    $this->retryFlaggedAndFailed(
                        commandId: is_string($data['command'] ?? null) ? $data['command'] : null,
                        reason: is_string($data['reason'] ?? null) ? $data['reason'] : '',
                    );
                }),
        ];
    }

    public static function trackLabel(string $track): string
    {
        return AdminPresentation::analysisTrackLabel($track);
    }

    public static function formatMicrosUsd(?int $micros): string
    {
        if ($micros === null) {
            return 'Подписка / без лимита';
        }

        return '$'.bcdiv((string) $micros, '1000000', 2);
    }

    /** @return array<string, string> */
    private static function topUpAccountOptions(?string $search = null, int $limit = 50): array
    {
        $needle = is_string($search) ? trim($search) : '';
        $pattern = $needle !== '' ? '%'.AdminPresentation::escapeLike($needle).'%' : null;
        $accounts = app(TargetOptionsRepository::class)->topUpAccounts($pattern, $limit);

        $options = [];
        foreach ($accounts as $account) {
            $options[$account->id] = $account->label.' ('.$account->execution_via.')';
        }

        return $options;
    }

    private static function topUpAccountLabel(?string $value): ?string
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            return null;
        }

        $account = app(TargetOptionsRepository::class)->topUpAccount($value);

        return $account !== null ? $account->label.' ('.$account->execution_via.')' : null;
    }

    private function actor(): User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : throw new AuthorizationException('Требуется аутентифицированный пользователь.');
    }
}

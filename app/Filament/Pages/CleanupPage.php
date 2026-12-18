<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\Telemetry\LogChannel;
use App\Filament\Support\AdminNavigationGroup;
use App\Repositories\Cleanup\CleanupHistory;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupRegistry;
use AzGuard\Filament\Concerns\AuthorizesPage;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;

/** @property-read Schema $form */
final class CleanupPage extends Page
{
    use AuthorizesPage;

    protected static ?string $azguardKey = 'cleanup';

    protected static ?string $slug = 'cleanup';

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::System;

    protected static ?int $navigationSort = 11;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTrash;

    protected static ?string $title = 'Очистка данных';

    protected string $view = 'filament.pages.cleanup';

    #[Locked]
    public string $handler = '';

    /** @var array<string,mixed> */
    public array $data = [];

    public function mount(): void
    {
        $first = array_key_first(app(CleanupRegistry::class)->all());
        if ($first !== null) {
            $this->edit($first);
        }
    }

    public function edit(string $key): void
    {
        abort_unless(self::canAccess(), 403);
        $policy = app(CleanupPolicyRepository::class)->get($key);
        $this->handler = $key;
        $this->form->fill($policy->toArray());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(3)->components([
            Toggle::make('enabled')->label('Включено'),
            Select::make('retention_mode')->label('Режим')->required()->options([
                'ttl' => 'По сроку хранения', 'immediate' => 'Сразу', 'disabled' => 'Отключено',
            ]),
            TextInput::make('ttl_hours')->label('Хранить, ч')->helperText('0 — сразу после допуска к очистке')->integer()->required()->minValue(0)->maxValue(876000),
            TextInput::make('interval_minutes')->label('Интервал, мин')->integer()->required()->minValue(1)->maxValue(43200),
            TextInput::make('batch_limit')->label('Размер партии')->integer()->required()->minValue(1)->maxValue(5000),
        ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);
        $policy = CleanupPolicy::from($this->form->getState());
        app(CleanupPolicyRepository::class)->save($this->handler, $policy);
        LogChannel::Process->info('settings.cleanup_updated', [
            'user_id' => auth()->id(), 'handler' => $this->handler, 'policy' => $policy->toArray(),
        ]);
        Notification::make()->title('Политика очистки сохранена')->success()->send();
    }

    /** @return array<string,mixed> */
    protected function getViewData(): array
    {
        $repository = app(CleanupPolicyRepository::class);
        $overrides = $repository->overrides();
        $handlers = app(CleanupRegistry::class)->all();
        $policies = [];
        foreach (array_keys($handlers) as $key) {
            $policies[$key] = $repository->get($key, $overrides);
        }

        return ['handlers' => $handlers, 'policies' => $policies, 'runs' => app(CleanupHistory::class)->recent()];
    }
}

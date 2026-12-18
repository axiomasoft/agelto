<?php

declare(strict_types=1);

namespace App\Filament\Pages\Ops;

use App\Filament\Resources\Procurement\Process\Support\OperatorActionInput;
use App\Filament\Resources\Procurement\Process\Support\OperatorActionReporter;
use App\Filament\Support\AdminNavigationGroup;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\Ops\Incident;
use App\Models\User;
use App\Services\Ops\Data\OperatorAction;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\State;
use App\Services\Ops\IncidentLifecycle;
use App\Support\Database\SqlRow;
use App\Support\SecretRedactor;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use UnitEnum;

final class OpsIncidents extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = AdminNavigationGroup::System;

    protected static ?string $title = 'Инциденты Ops';

    private const array STATES = [
        'pending' => 'Ожидает проверки', 'open' => 'Открыт',
        'recovering' => 'Восстановление', 'resolved' => 'Закрыт',
    ];

    public static function canAccess(): bool
    {
        return OperatorActionReporter::canPerform(ProcessControlPermission::ViewAny);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $environment = app()->environment();

        return $table
            ->query(Incident::query()->whereIn('environment', [$environment, 'shadow:'.$environment]))
            ->defaultSort('last_seen', 'desc')
            ->columns([
                TextColumn::make('rule_id')->label('Правило')->searchable(),
                TextColumn::make('scope')->label('Область')->searchable()->wrap()
                    ->formatStateUsing(static fn (string $state): string => SecretRedactor::text($state)),
                TextColumn::make('environment')->label('Среда'),
                TextColumn::make('severity')->label('Уровень')->badge()
                    ->color(static fn (Severity $state): string => $state === Severity::Critical ? 'danger' : 'warning'),
                TextColumn::make('state')->label('Статус')->badge()
                    ->formatStateUsing(static fn (State $state): string => self::STATES[$state->value]),
                TextColumn::make('last_seen')->label('Последняя проверка')->dateTime()->sortable(),
                TextColumn::make('acknowledged_at')->label('Принят')->dateTime()->placeholder('—'),
                TextColumn::make('resolved_at')->label('Закрыт')->dateTime()->placeholder('—'),
            ])
            ->filters([SelectFilter::make('state')->label('Статус')->options(self::STATES)])
            ->recordActions([
                Action::make('history')->label('История')->modalHeading('События и доставки')
                    ->authorize(static fn (): bool => self::canAccess())
                    ->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
                    ->schema([
                        TextEntry::make('id')->label('Инцидент')->copyable(),
                        TextEntry::make('first_seen')->label('Первое наблюдение')->dateTime(),
                        TextEntry::make('history')->label('Последние 100 записей')->listWithLineBreaks()
                            ->state(static fn (Incident $record): array => self::history($record)),
                    ]),
                self::operatorAction(OperatorAction::Ack, 'Принять'),
                self::operatorAction(OperatorAction::Resolve, 'Закрыть вручную')->color('danger'),
            ]);
    }

    /** @return list<string> */
    private static function history(Incident $incident): array
    {
        $rows = SqlRow::all(<<<'SQL'
            SELECT e.incident_version, e.event_type, e.occurred_at, CAST(e.snapshot->>'actor_id' AS text) AS actor,
                   e.snapshot->>'reason' AS reason, d.channel, d.state, d.attempts, d.recipient_id
            FROM prc_ops_events e LEFT JOIN prc_ops_deliveries d ON d.event_id = e.id
            WHERE e.incident_id = ?
            ORDER BY e.incident_version DESC, d.id LIMIT 100
            SQL, [$incident->id]);

        $lines = [];
        foreach ($rows as $row) {
            $line = sprintf('#%d · %s · %s', $row->int('incident_version'), $row->string('occurred_at'), $row->string('event_type'));
            if ($row->nullableString('actor') !== null) {
                $line .= ' · оператор #'.$row->string('actor').' · '.SecretRedactor::text($row->string('reason'));
            }
            if ($row->nullableString('channel') !== null) {
                $line .= sprintf(' · %s #%s · %s · попыток %d', $row->string('channel'),
                    substr($row->string('recipient_id'), 0, 8), $row->string('state'), $row->int('attempts'));
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private static function operatorAction(OperatorAction $operation, string $label): Action
    {
        $name = $operation->value;

        return Action::make($name)->label($label)
            ->visible(static fn (Incident $record): bool => $operation->applicable($record))
            ->authorize(static function () use ($operation): bool {
                $user = Auth::user();

                return $user instanceof User && $operation->allowed($user);
            })
            ->schema([
                OperatorActionInput::versionField($name, 'version'),
                TextInput::make('reason')->label('Причина')->required()->maxLength(OperatorActionInput::REASON_LIMIT),
            ])
            ->action(static function (Action $action, Incident $record, array $data) use ($operation, $name): void {
                $actor = OperatorActionReporter::authorizeActor(ProcessControlPermission::ViewAny);
                $version = OperatorActionInput::confirmedVersion($action, $name, $record->id, $data);
                try {
                    $applied = app(IncidentLifecycle::class)->act($actor, $operation, $record->id, $version, OperatorActionInput::reason($data));
                } catch (InvalidArgumentException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }
                if (! $applied) {
                    Notification::make()->title('Инцидент изменился. Обновите список.')->warning()->send();

                    return;
                }
                Notification::make()->title($operation === OperatorAction::Ack ? 'Инцидент принят' : 'Инцидент закрыт')->success()->send();
            });
    }
}

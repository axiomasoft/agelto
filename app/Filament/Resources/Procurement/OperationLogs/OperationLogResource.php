<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\OperationLogs;

use App\Filament\Resources\Procurement\OperationLogs\Pages\ListOperationLogs;
use App\Filament\Resources\Procurement\OperationLogs\Tables\OperationLogsTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Process\Transition;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

final class OperationLogResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'operation_log';

    protected static ?string $model = Transition::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Processing;

    protected static ?int $navigationSort = 60;

    protected static ?string $navigationLabel = 'Журнал обработки';

    protected static ?string $modelLabel = 'запись журнала процессов';

    protected static ?string $pluralModelLabel = 'журнал процессов';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    public static function table(Table $table): Table
    {
        return OperationLogsTable::configure($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListOperationLogs::route('/')];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Resources\Organization\Organizations\RelationManagers;

use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Resources\Procurement\Procurements\Tables\ProcurementsTable;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class ProcurementsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = ProcurementResource::class;

    protected static string $relationship = 'procurementParties';

    protected static ?string $title = 'Закупки организации';

    public function table(Table $table): Table
    {
        return ProcurementsTable::configure($table, includeOrganizationFilter: false)
            ->relationship(null)
            // Участий может быть несколько (по ролям), строка в таблице — одна на закупку.
            ->query(fn (): Builder => ProcurementResource::getEloquentQuery()->whereIn(
                'prc_procurements.id',
                $this->getRelationship()->select('procurement_id'),
            ));
    }
}

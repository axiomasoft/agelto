<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Procurements;

use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Enums\Platforms\Eis\EisProcedureType;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Filament\Resources\Procurement\Procurements\Pages\ListProcurements;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\Related\DocumentsRelationManager;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\RevisionsRelationManager;
use App\Filament\Resources\Procurement\Procurements\Schemas\ProcurementInfolist;
use App\Filament\Resources\Procurement\Procurements\Tables\ProcurementsTable;
use App\Models\Procurement\Procurement;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Реестр закупок — read-only (index + view). Продукт пайплайна: оператор
 * просматривает сведения, документы и историю.
 */
class ProcurementResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'procurement';

    protected static ?string $model = Procurement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Закупки';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Реестр закупок';

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $modelLabel = 'закупка';

    protected static ?string $pluralModelLabel = 'закупки';

    public static function infolist(Schema $schema): Schema
    {
        return ProcurementInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProcurementsTable::configure($table);
    }

    // Eager-load связи, показанной в таблице (registry.name) — против N+1 в реестре.
    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        /** @var Builder<Procurement> $baseQuery */
        $baseQuery = $query;

        $latestDetailWork = DB::table('prc_process_work')
            ->select(['state as detail_work_state', 'reason_code as detail_work_reason_code', 'due_at as detail_work_due_at'])
            ->whereColumn(first: 'procurement_id', operator: '=', second: 'prc_procurements.id')
            ->where(column: 'stage', operator: '=', value: StageCode::Detail->value)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1);

        $latestPublishedSnapshot = DB::table('prc_detail_snapshots')
            ->select('created_at as detail_fetched_at')
            ->whereColumn(first: 'procurement_id', operator: '=', second: 'prc_procurements.id')
            ->where(column: 'part_key', operator: 'like', value: '%:published')
            ->where(column: 'completeness', operator: '=', value: 'complete')
            ->orderByDesc('created_at')
            ->limit(1);

        // Eloquent builder calls mutate and return the same instance, so the scoped query is $query itself.
        $baseQuery->publicPlatform()->with('registry.platform')
            ->withCount([
                'documents' => fn (Builder $query): Builder => $query->whereNull('removed_at'),
                'estimates',
            ])
            ->addSelect(['prc_procurements.*', 'detail_work.*', 'published_snapshot.detail_fetched_at'])
            ->leftJoinLateral(query: $latestDetailWork, as: 'detail_work')
            ->leftJoinLateral(query: $latestPublishedSnapshot, as: 'published_snapshot')
            ->withCasts(['detail_fetched_at' => 'datetime', 'detail_work_due_at' => 'datetime']);

        return $query;
    }

    public static function externalCardUrl(Procurement $record): ?string
    {
        if (is_string($record->detail_url) && $record->detail_url !== '') {
            try {
                new SafeUrl($record->detail_url);

                return $record->detail_url;
            } catch (InvalidArgumentException) {
                return null;
            }
        }

        $identity = $record->source_identity_value;
        if (! is_string($identity) || $identity === '') {
            return null;
        }

        $settings = $record->registry?->settings;
        if (is_array($settings)) {
            $procedureKey = self::resolveEisProcedureKey($record, $settings);
            $template = $procedureKey === null
                ? null
                : ($settings['card_url_templates'][$procedureKey]['common-info'] ?? null);

            if (is_string($template) && str_contains($template, '{regNumber}')) {
                $candidate = str_replace('{regNumber}', rawurlencode($identity), $template);

                try {
                    new SafeUrl($candidate);

                    return $candidate;
                } catch (InvalidArgumentException) {
                    return null;
                }
            }
        }

        if ($record->registry?->platform?->code === 'eis') {
            return 'https://zakupki.gov.ru/epz/order/extendedsearch/results.html?searchString='.rawurlencode($identity);
        }

        return null;
    }

    /** @param array<string, mixed> $settings */
    private static function resolveEisProcedureKey(Procurement $record, array $settings): ?string
    {
        $urlTypes = $settings['procedure_url_types'] ?? null;
        if (is_array($urlTypes) && is_string($record->procedure_type_raw) && $record->procedure_type_raw !== '') {
            $mapped = $urlTypes[$record->procedure_type_raw] ?? null;
            if (is_string($mapped) && $mapped !== '') {
                return $mapped;
            }
        }

        return match (EisProcedureType::tryFrom($record->procedure_type ?? '')) {
            EisProcedureType::ElectronicAuction => 'ea20',
            EisProcedureType::OpenCompetition,
            EisProcedureType::LimitedParticipationCompetition,
            EisProcedureType::TwoStageCompetition => 'ok20',
            EisProcedureType::QuotationRequest,
            EisProcedureType::ProposalRequest => 'zk20',
            EisProcedureType::CapitalRepairAuction => 'ea615',
            EisProcedureType::Part12Article93Purchase => 'ezt20',
            EisProcedureType::PreliminarySelection => 'po615',
            default => null,
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProcurements::route('/'),
            'view' => ViewProcurement::route('/{record}'),
        ];
    }

    /** @return array<class-string> */
    public static function getRelations(): array
    {
        return [
            DocumentsRelationManager::class,
            EventsRelationManager::class,
            RevisionsRelationManager::class,
        ];
    }
}

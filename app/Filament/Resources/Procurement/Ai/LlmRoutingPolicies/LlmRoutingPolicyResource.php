<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies;

use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Pages\CreateLlmRoutingPolicy;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Pages\EditLlmRoutingPolicy;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Pages\ListLlmRoutingPolicies;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Pages\ViewLlmRoutingPolicy;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Schemas\LlmRoutingPolicyForm;
use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Tables\LlmRoutingPoliciesTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Llm\LlmRoutingPolicy;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;

/**
 * Политики маршрутизации LLM: приоритетные цепочки failover по (document_type, purpose, complexity_tier).
 */
class LlmRoutingPolicyResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'llm_routing_policy';

    protected static ?string $slug = 'ai/llm-routing-policies';

    protected static ?string $model = LlmRoutingPolicy::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::AiRouting;

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Правила выбора модели';

    protected static ?string $modelLabel = 'правило выбора модели';

    protected static ?string $pluralModelLabel = 'правила выбора модели';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    public static function form(Schema $schema): Schema
    {
        return LlmRoutingPolicyForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LlmRoutingPoliciesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLlmRoutingPolicies::route('/'),
            'create' => CreateLlmRoutingPolicy::route('/create'),
            'view' => ViewLlmRoutingPolicy::route('/{record}'),
            'edit' => EditLlmRoutingPolicy::route('/{record}/edit'),
        ];
    }
}

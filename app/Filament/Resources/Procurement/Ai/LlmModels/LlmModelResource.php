<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmModels;

use App\Filament\Resources\Procurement\Ai\LlmModels\Pages\CreateLlmModel;
use App\Filament\Resources\Procurement\Ai\LlmModels\Pages\EditLlmModel;
use App\Filament\Resources\Procurement\Ai\LlmModels\Pages\ListLlmModels;
use App\Filament\Resources\Procurement\Ai\LlmModels\Schemas\LlmModelForm;
use App\Filament\Resources\Procurement\Ai\LlmModels\Tables\LlmModelsTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Llm\LlmModel;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;

/**
 * Канонический каталог LLM-моделей: тарифы (microUSD/1M), лимиты контекста, allowed_efforts и EOL.
 */
class LlmModelResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'llm_model';

    protected static ?string $slug = 'ai/llm-models';

    protected static ?string $model = LlmModel::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::AiConnections;

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Модели';

    protected static ?string $modelLabel = 'модель ИИ';

    protected static ?string $pluralModelLabel = 'модели ИИ';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static ?string $recordTitleAttribute = 'display_name';

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    public static function form(Schema $schema): Schema
    {
        return LlmModelForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LlmModelsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLlmModels::route('/'),
            'create' => CreateLlmModel::route('/create'),
            'edit' => EditLlmModel::route('/{record}/edit'),
        ];
    }
}

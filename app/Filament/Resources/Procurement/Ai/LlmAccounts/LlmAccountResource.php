<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmAccounts;

use App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages\CreateLlmAccount;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages\EditLlmAccount;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages\ListLlmAccounts;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Pages\ViewLlmAccount;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\RelationManagers\QuotaSnapshotsRelationManager;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Schemas\LlmAccountForm;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Schemas\LlmAccountInfolist;
use App\Filament\Resources\Procurement\Ai\LlmAccounts\Tables\LlmAccountsTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Llm\LlmAccount;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;

/**
 * Аккаунты LLM-провайдеров (Direct API и AgentHub CLI/API), расчётные балансы, пополнения и квоты 5h/7d.
 */
class LlmAccountResource extends Resource
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'llm_account';

    protected static ?string $slug = 'ai/llm-accounts';

    protected static ?string $model = LlmAccount::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::AiConnections;

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Аккаунты и квоты';

    protected static ?string $modelLabel = 'аккаунт ИИ';

    protected static ?string $pluralModelLabel = 'аккаунты ИИ';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $recordTitleAttribute = 'label';

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    public static function form(Schema $schema): Schema
    {
        return LlmAccountForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return LlmAccountInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LlmAccountsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            QuotaSnapshotsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLlmAccounts::route('/'),
            'create' => CreateLlmAccount::route('/create'),
            'view' => ViewLlmAccount::route('/{record}'),
            'edit' => EditLlmAccount::route('/{record}/edit'),
        ];
    }
}

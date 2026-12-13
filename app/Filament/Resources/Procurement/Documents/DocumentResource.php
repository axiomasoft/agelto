<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents;

use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Filament\Concerns\HasOwnerVisibilityQuery;
use App\Filament\Resources\Procurement\Documents\Pages\ListDocuments;
use App\Filament\Resources\Procurement\Documents\Pages\ViewDocument;
use App\Filament\Resources\Procurement\Documents\RelationManagers\AnalysisHistoryRelationManager;
use App\Filament\Resources\Procurement\Documents\RelationManagers\ChildDocumentsRelationManager;
use App\Filament\Resources\Procurement\Documents\Schemas\DocumentInfolist;
use App\Filament\Resources\Procurement\Documents\Tables\DocumentsTable;
use App\Filament\Support\AdminNavigationGroup;
use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Document\DocumentTableRepository;
use AzGuard\Filament\Authorization\FilamentGate;
use AzGuard\Filament\Concerns\AuthorizesResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class DocumentResource extends Resource implements HasOwnerVisibilityQuery
{
    use AuthorizesResource;

    protected static ?string $azguardKey = 'document';

    protected static ?string $model = Document::class;

    protected static ?string $recordTitleAttribute = 'title';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentDuplicate;

    protected static string|\UnitEnum|null $navigationGroup = AdminNavigationGroup::Procurements;

    protected static ?int $navigationSort = 15;

    protected static ?string $navigationLabel = 'Документы закупок';

    protected static ?string $modelLabel = 'документ закупки';

    protected static ?string $pluralModelLabel = 'документы закупок';

    public static function table(Table $table): Table
    {
        return DocumentsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DocumentInfolist::configure($schema);
    }

    /** @param Builder<Model> $query
     * @return Builder<Model>
     */
    protected static function modifyEloquentQuery(Builder $query): Builder
    {
        /** @var Builder<Document> $documents */
        $documents = $query;
        $documents->procurementCatalog()
            ->with([
                'procurement.registry.platform',
                'platform',
                'parentDocument.parentDocument.parentDocument',
                'deduplicatedByDocument',
                'currentVersion.currentAnalysisRun',
                'latestVersion',
            ])
            ->withCount(['estimates', 'childDocuments']);

        return $query;
    }

    /**
     * @return Builder<Document>
     */
    public static function ownerVisibilityQuery(): Builder
    {
        return FilamentGate::visible(self::class, app(DocumentTableRepository::class)->catalog());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDocuments::route('/'),
            'view' => ViewDocument::route('/{record}'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            ChildDocumentsRelationManager::class,
            RelationManagers\EstimatesRelationManager::class,
            AnalysisHistoryRelationManager::class,
        ];
    }

    public static function downloadColumn(): TextColumn
    {
        /** @var \WeakMap<Document, array{source: ?string, best: ?string, inherited: bool, downloadable: bool}> $cache */
        $cache = new \WeakMap;
        $resolve = static function (Document $record) use ($cache): array {
            if (isset($cache[$record])) {
                return $cache[$record];
            }

            $own = self::ownSourceDownloadUrl($record);
            $source = $own ?? self::sourceDownloadUrl($record);
            $downloadable = $source === null && $record->downloadableVersion() !== null;
            $best = $source ?? ($downloadable ? self::downloadUrl($record) : null);

            return $cache[$record] = [
                'source' => $source,
                'best' => $best,
                'inherited' => $own === null && $source !== null,
                'downloadable' => $downloadable,
            ];
        };

        return TextColumn::make('file_download')
            ->label('Файл')
            ->state(static fn (Document $record): ?string => $resolve($record)['best'] !== null ? 'Скачать' : null)
            ->tooltip(static function (Document $record) use ($resolve): ?string {
                $info = $resolve($record);

                return match (true) {
                    $info['source'] !== null => $info['inherited']
                        ? 'Скачать архив с площадки'
                        : 'Скачать с площадки',
                    $info['downloadable'] => 'Скачать сохранённый файл',
                    default => null,
                };
            })
            ->color('primary')
            ->placeholder('—')
            ->url(static fn (Document $record): ?string => $resolve($record)['best'])
            ->openUrlInNewTab(static fn (Document $record): bool => $resolve($record)['source'] !== null);
    }

    public static function bestDownloadUrl(Document $document): ?string
    {
        return self::sourceDownloadUrl($document)
            ?? ($document->downloadableVersion() === null ? null : self::downloadUrl($document));
    }

    public static function isInheritedSourceDownload(Document $document): bool
    {
        return self::ownSourceDownloadUrl($document) === null && self::sourceDownloadUrl($document) !== null;
    }

    public static function sourceDownloadUrl(Document $document): ?string
    {
        $target = self::sourceDownloadTarget($document);

        return $target === null ? null : self::ownSourceDownloadUrl($target);
    }

    public static function sourceDownloadTarget(Document $document): ?Document
    {
        $visited = [];
        $current = $document;

        for ($depth = 0; $depth < 10 && $current !== null; $depth++) {
            $id = $current->id;
            if (isset($visited[$id])) {
                break;
            }
            $visited[$id] = true;

            if (self::ownSourceDownloadUrl($current) !== null) {
                return $current;
            }

            if ($current->parent_document_id === null) {
                break;
            }

            if ($current->relationLoaded('parentDocument')) {
                $current = $current->parentDocument;
            } else {
                $current = self::ownerVisibilityQuery()->with('parentDocument')->find($current->parent_document_id);
            }
        }

        return null;
    }

    public static function ownSourceDownloadUrl(Document $document): ?string
    {
        $raw = $document->getRawOriginal('access_descriptor');
        $descriptor = is_string($raw) ? json_decode($raw, associative: true) : null;
        if ($raw !== null && ! is_array($descriptor)) {
            return null;
        }

        $url = $descriptor === null ? $document->source_url : ($descriptor['url'] ?? null);

        // Only publish permanent URLs. Signed descriptors stay inside the download workflow.
        if (! is_string($url) || (is_array($descriptor) && (! array_key_exists('expires_at', $descriptor) || $descriptor['expires_at'] !== null))) {
            return null;
        }

        try {
            new SafeUrl($url);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $url;
    }

    public static function downloadUrl(Document $document): string
    {
        return route('filament.admin.procurement.documents.download', ['document' => $document->getKey()]);
    }
}

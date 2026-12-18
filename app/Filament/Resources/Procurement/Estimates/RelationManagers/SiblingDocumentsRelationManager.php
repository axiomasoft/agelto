<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\RelationManagers;

use App\Filament\Concerns\AuthorizesReadOnlyRelation;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Filament\Resources\Procurement\Documents\Tables\DocumentsTable;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Document\DocumentTableRepository;
use AzGuard\Filament\Authorization\FilamentGate;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;

final class SiblingDocumentsRelationManager extends RelationManager
{
    use AuthorizesReadOnlyRelation;

    protected static ?string $azguardResource = DocumentResource::class;

    protected static string $relationship = 'siblingDocuments';

    protected static ?string $title = 'Смежные документы';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        if (! $ownerRecord instanceof Estimate) {
            return null;
        }

        $parentDocumentId = $ownerRecord->documentVersion?->document?->parent_document_id;
        if ($parentDocumentId === null) {
            return null;
        }

        return (string) self::visibleSiblingsQuery($parentDocumentId)->count();
    }

    /** @return Relation<Document, Document, Collection<int, Document>> */
    public function getRelationship(): Relation
    {
        $owner = $this->getOwnerRecord();
        assert($owner instanceof Estimate);

        $parentDocument = $owner->documentVersion?->document?->parentDocument;
        if ($parentDocument === null) {
            /** @var HasMany<Document, Document> $empty */
            $empty = (new Document)->childDocuments();
            $empty->getQuery()->whereIn('id', []);

            return $empty;
        }

        /** @var HasMany<Document, Document> $relation */
        $relation = $parentDocument->childDocuments();
        $relation->getQuery()
            ->publicPlatform()
            ->with([
                'platform',
                'parentDocument.parentDocument.parentDocument',
                'deduplicatedByDocument',
                'latestVersion',
            ])
            ->withCount('estimates');

        return $relation;
    }

    public function table(Table $table): Table
    {
        return DocumentsTable::configure(
            $table,
            includeProcurementColumn: false,
            includeToolbarActions: false,
        );
    }

    /** @return Builder<Document> */
    private static function visibleSiblingsQuery(int $parentDocumentId): Builder
    {
        return FilamentGate::visible(
            DocumentResource::class,
            app(DocumentTableRepository::class)->children()
                ->publicPlatform()
                ->where('parent_document_id', $parentDocumentId),
        );
    }
}

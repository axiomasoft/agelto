<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Pages;

use App\Filament\Resources\Procurement\Documents\DocumentReviewActions;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Arr;

trait GuardsDocumentReview
{
    /** Filament снимает недоступное действие без ошибки. Явно отклоняем вызов после отзыва прав. */
    #[Unexposed]
    public function hydrate(): void
    {
        parent::hydrate();

        $mounted = Arr::last($this->mountedActions ?? []);
        $name = is_array($mounted) ? ($mounted['name'] ?? null) : null;
        if ($name === 'reviewStored' || $name === 'reviewUpload') {
            abort_unless(DocumentReviewActions::allowed() && ($name !== 'reviewUpload' || DocumentReviewActions::localUploads()), 403);
        }
    }
}

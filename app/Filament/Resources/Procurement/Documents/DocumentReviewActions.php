<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents;

use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

final class DocumentReviewActions
{
    private const int MAX_KIB = LocalDocumentReview::UPLOAD_KIB;

    public static function upload(): Action
    {
        return Action::make('reviewUpload')
            ->label('Проверить файл на смету')
            ->authorize(static fn (): bool => self::allowed() && self::localUploads())
            ->modalDescription('Локальная проверка без платного ИИ и публикации. До двух минут. Файл не добавляется в закупки или эталоны. После проверки временная копия удаляется. Позиции из текстовых документов и PDF требуют ручной проверки.')
            ->modalSubmitActionLabel('Проверить')
            ->schema([
                FileUpload::make('source')->label('Документ')
                    ->helperText('XLS, XLSX, GSFX, GGE, ARPS, TXT, CSV. Для PDF, DOC, DOCX, ODT и RTF до 16 страниц. Размер до 12 МиБ.')
                    ->disk('local')->visibility('private')->previewable(false)->fetchFileInformation(false)
                    ->mutateStateForValidationUsing(static fn (mixed $state): array => is_array($state)
                        && count($state) === 1 && reset($state) instanceof TemporaryUploadedFile ? $state : [])
                    ->preventFilePathTampering()->required()->maxSize(self::MAX_KIB)->storeFiles(false),
            ])
            ->action(static fn (array $data) => self::reviewUpload($data['source'] ?? null));
    }

    public static function replay(Document $document): Action
    {
        return Action::make('reviewStored')
            ->label('Проверить смету по слепку')
            ->authorize(static fn (): bool => self::allowed() && DocumentResource::canView($document))
            ->visible(static fn (): bool => $document->removed_at === null && $document->currentVersion !== null
                && $document->deduplicated_by_document_id === null)
            ->requiresConfirmation()
            ->modalDescription('Используется сохранённая структура текущей версии. Повторной загрузки, распознавания и публикации не будет.')
            ->modalSubmitActionLabel('Проверить слепок')
            ->action(static fn () => self::reviewStored($document));
    }

    public static function allowed(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && DocumentResource::canViewAny()
            && $actor->hasPermission(DocumentPermission::View, panelId: 'admin')
            && $actor->hasPermission(AnalysisPermission::Create, panelId: 'admin')
            && $actor->hasPermission(AnalysisPermission::View, panelId: 'admin')
            && $actor->hasPermission(EstimatePermission::View, panelId: 'admin');
    }

    public static function localUploads(): bool
    {
        $disk = config('livewire.temporary_file_upload.disk') ?: config('filesystems.default');

        return $disk === 'local' && config('filesystems.disks.local.driver') === 'local';
    }

    private static function reviewUpload(mixed $upload): void
    {
        abort_unless(self::allowed() && self::localUploads(), 403);
        abort_unless($upload instanceof TemporaryUploadedFile, 422);
        $path = $upload->getRealPath();
        $disk = FileUploadConfiguration::disk();
        $directory = FileUploadConfiguration::directory();
        abort_unless(is_string($disk) && is_string($directory) && $directory !== '', 422);
        $root = realpath(Storage::disk($disk)->path($directory));
        abort_unless($root !== false && ! is_link($path) && is_file($path)
            && realpath($path) === $root.DIRECTORY_SEPARATOR.$upload->getFilename(), 422);

        try {
            $size = filesize($path);
            abort_unless($size !== false && $size > 0 && $size <= self::MAX_KIB * 1024, 422);
            self::run('upload', null, static fn () => app(LocalDocumentReview::class)->file($path));
        } finally {
            $upload->delete();
            if (is_file($path.'.json')) {
                @unlink($path.'.json');
            }
            if (is_file($path) || is_file($path.'.json')) {
                Log::warning('document.local_review.cleanup_failed', ['actor_id' => auth()->id()]);
                Notification::make()->title('Не удалось удалить временный файл')->danger()->persistent()->send();
            }
        }
    }

    private static function reviewStored(Document $document): void
    {
        abort_unless(self::allowed(), 403);
        $current = DocumentResource::ownerVisibilityQuery()->with('currentVersion')->find($document->id);
        abort_unless($current !== null && DocumentResource::canView($current) && $current->removed_at === null
            && $current->deduplicated_by_document_id === null, 403);
        $version = $current->currentVersion;
        abort_unless($version !== null && $version->document_id === $current->id && $version->id === $document->currentVersion?->id, 403);

        self::run('ir', $version->id, static fn () => app(LocalDocumentReview::class)->stored($version->id, $version->content_hash));
    }

    /** @param callable():array{status:string, positions:int, resources:int, signals:int, gaps:int, digest:?string} $analyse */
    private static function run(string $source, ?int $version, callable $analyse): void
    {
        $audit = ['review_id' => (string) Str::uuid(), 'actor_id' => auth()->id(), 'source' => $source, 'document_version_id' => $version];
        Log::notice('document.local_review.started', $audit);
        try {
            $result = $analyse();
        } catch (Throwable $error) {
            Log::warning('document.local_review.failed', $audit + ['failure' => $error::class]);
            Notification::make()->title('Не удалось проверить документ')
                ->body($source === 'ir' ? 'Проверьте наличие и целостность слепка этой версии.' : 'Проверьте формат, размер, число страниц и доступность локального распознавания.')
                ->warning()->persistent()->send();

            return;
        }
        Log::notice('document.local_review.finished', $audit + ['status' => $result['status'], 'digest' => $result['status'] === 'private_review' ? null : $result['digest']]);
        $summary = match ($result['status']) {
            'provisional' => 'Предварительный разбор',
            'review' => 'Нужна ручная проверка',
            'private_review' => 'Частичная проверка закрытой копии',
            default => 'Недостаточно данных для разбора',
        };
        $origin = $version === null ? 'Временный файл' : 'Слепок версии №'.$version;
        $counts = $result['digest'] === null
            ? 'Позиции и ресурсы не определены'
            : 'Позиций — '.$result['positions'].', ресурсов — '.$result['resources'];
        Notification::make()->title($summary)
            ->body($origin.'. '.$counts.'. Групп признаков — '.$result['signals'].', пробелов — '.$result['gaps']
                .'. Полнота не подтверждена. Результат не опубликован.')
            ->warning()->persistent()->send();
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Http\Controllers\Controller;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DownloadDocumentController extends Controller
{
    public function __construct(private DocumentActionRepository $documents = new DocumentActionRepository) {}

    public function __invoke(int $document): StreamedResponse
    {
        abort_unless(DocumentResource::canViewAny(), 403);

        $record = $this->documents->catalogDocument($document);
        abort_unless(DocumentResource::canView($record), 403);

        $version = $record->downloadableVersion();
        $blob = $this->documents->downloadableBlob($version);
        abort_if($version === null || $blob === null, 404);

        try {
            $stream = Storage::disk($blob->disk)->readStream($blob->object_key);
        } catch (UnableToReadFile) {
            abort(404);
        } catch (FilesystemException) {
            abort(503);
        }
        abort_unless(is_resource($stream), 404);

        $filename = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '_', $version->filename) ?? '');
        if ($filename === '' || $filename === '.' || $filename === '..') {
            $filename = 'document';
        }

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Http\Controllers\Controller;
use App\Repositories\Procurement\Intelligence\Ir\InspectionAccess;
use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentValueLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LocateDocumentValueController extends Controller
{
    public function __invoke(int $document, Request $request, CurrentDocumentIr $reader): JsonResponse
    {
        abort_unless(DocumentResource::canViewAny(), 403);
        $record = DocumentResource::ownerVisibilityQuery()->findOrFail($document);
        abort_unless(DocumentResource::canView($record), 403);
        $actor = $request->user()?->getAuthIdentifier();
        abort_unless($request->isJson(), 415);
        $version = $request->json('version');
        $needle = $request->json('value');
        abort_unless(is_int($version) && $version > 0 && is_string($needle) && DocumentValueLookup::valid($needle), 422);
        $owner = $record->procurement_id;
        abort_unless(is_int($actor) && $owner !== null && $record->getAttribute('current_version_id') === $version, 404);
        try {
            $sha = InspectionAccess::owner($actor, $owner, $version);
            $ir = $reader->read($version, $sha, requireExact: true);
            $result = $ir === null ? null : DocumentValueLookup::locate($ir, $needle);
            unset($ir);
            if ($result === null || $result['scanned'] === 0 || InspectionAccess::owner($actor, $owner, $version) !== $sha
                || $reader->read($version, $sha, requireExact: true) === null) {
                abort(404);
            }
        } catch (\Throwable) {
            abort(404);
        }

        return response()->json(['version' => $version, 'scope' => 'display_cells_and_page_blocks', ...$result],
            headers: ['Cache-Control' => 'private, no-store']);
    }
}

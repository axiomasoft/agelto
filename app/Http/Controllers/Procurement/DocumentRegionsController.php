<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Http\Controllers\Controller;
use App\Repositories\Procurement\Intelligence\Regions\RegionReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DocumentRegionsController extends Controller
{
    public function __invoke(int $document, RegionReport $reports, Request $request): JsonResponse
    {
        abort_unless(DocumentResource::canViewAny(), 403);
        $record = DocumentResource::ownerVisibilityQuery()->findOrFail($document);
        abort_unless(DocumentResource::canView($record), 403);
        $report = $reports->read($record);
        abort_if($report === null, 404);

        $headers = ['Cache-Control' => 'private, no-store'];
        if ($request->boolean('export')) {
            $headers['Content-Disposition'] = 'attachment; filename="regions.json"';
        }
        if ($request->query('scope') !== 'package') {
            return response()->json($report, headers: $headers);
        }

        // Поиск ограничен видимыми документами одной закупки. Отозванные
        // документы исключаются до фильтрации, даже если SHA совпадает.
        $role = $request->query('analyzer');
        abort_if($role !== null && (! is_string($role) || ! preg_match('/^[a-z_]{1,32}$/D', $role)), 422);
        $kind = $request->query('fact_kind');
        abort_if($kind !== null && (! is_string($kind) || ! preg_match('/^[a-z_]{1,64}$/D', $kind)), 422);
        $page = $request->integer('page', 1);
        abort_unless($page > 0 && $page <= 10000, 422);
        $records = DocumentResource::ownerVisibilityQuery()
            ->where('prc_documents.procurement_id', $record->procurement_id)
            ->whereNull('prc_documents.removed_at')->orderBy('prc_documents.id')
            ->offset(($page - 1) * 10)->limit(11)->get();
        $documents = [];
        foreach ($records->take(10) as $candidate) {
            if (! DocumentResource::canView($candidate)) {
                continue;
            }
            $item = $candidate->id === $record->id ? $report : $reports->read($candidate);
            if ($item === null) {
                continue;
            }
            if (($role !== null || $kind !== null) && ! array_any($item['regions'], static fn (array $region): bool => ($role === null || $role === $region['analyzer'])
                && ($kind === null || ($region['current'] && in_array($kind, $region['fact_kinds'], true))))) {
                continue;
            }
            $documents[] = ['document' => $candidate->id, ...$item];
        }

        abort_if($record->procurement_id === null, 404);
        $copies = $reports->copies($record->procurement_id, array_column($documents, 'version'));
        foreach ($documents as $i => $item) {
            $documents[$i]['same_content_as'] = $copies[$item['version']] ?? null;
        }

        return response()->json(['documents' => $documents, 'next_page' => $records->count() > 10 ? $page + 1 : null], headers: $headers);
    }
}

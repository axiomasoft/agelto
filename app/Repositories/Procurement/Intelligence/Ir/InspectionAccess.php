<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Services\Procurement\Intelligence\Ir\Replay\RegionReplayPublication;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class InspectionAccess
{
    public static function owner(int $actor, int $procurement, int $version): string
    {
        $doc = self::document($procurement, $version);
        if (! $doc || ! RegionReplayPublication::allowed($actor) || User::query()->find($actor)?->hasPermission(DocumentPermission::View, $doc) !== true) {
            throw new RuntimeException('Source access denied.');
        }

        return self::sha($doc);
    }

    private static function document(int $procurement, int $version): ?Document
    {
        return Document::query()->publicPlatform()->join('prc_document_versions as v', 'v.id', '=', 'prc_documents.current_version_id')
            ->where('prc_documents.procurement_id', $procurement)->whereNull('prc_documents.removed_at')->where('v.id', $version)
            ->whereColumn('v.document_id', 'prc_documents.id')->whereNull('prc_documents.deduplicated_by_document_id')->select('prc_documents.*')->selectRaw("encode(v.content_hash,'hex') AS content_sha")->first();
    }

    public static function current(int $procurement, int $version): string
    {
        return self::sha(self::document($procurement, $version) ?? throw new RuntimeException('Stale inspection.'));
    }

    private static function sha(Document $doc): string
    {
        $sha = $doc->getAttribute('content_sha');
        if (! is_string($sha)) {
            throw new RuntimeException('Workbook not current.');
        }

        return $sha;
    }

    public static function paused(int $version): bool
    {
        $platform = DB::table('prc_documents as d')->join('prc_platforms as p', 'd.platform_id', '=', 'p.id')
            ->where('d.current_version_id', $version)->soleValue('p.code');
        if (! is_string($platform)) {
            throw new RuntimeException('Missing workbook platform.');
        }
        $keys = [ScopeKind::System->value, ScopeKind::Documents->value, ControlScopeKey::stage(StageCode::Extraction)->value, ControlScopeKey::platform(ScopeKind::Documents, $platform)->value];
        foreach (DB::table('prc_control_scopes')->whereIn('scope_key', $keys)->orderBy('scope_key')->sharedLock()->get(['desired_mode']) as $scope) {
            if ($scope->desired_mode !== 'enabled') {
                return true;
            }
        }

        return false;
    }
}

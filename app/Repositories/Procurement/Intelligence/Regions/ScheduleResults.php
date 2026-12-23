<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayCandidate;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Intelligence\Regions\ScheduleIntervals;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** @phpstan-import-type Schedule from ScheduleIntervals */
final class ScheduleResults
{
    /** @param non-empty-list<Schedule> $tables */
    public static function publish(IrReplayCandidate $candidate, string $digest, array $tables): void
    {
        DB::transaction(static function () use ($candidate, $digest, $tables): void {
            $owner = DB::table('prc_documents as d')->join('prc_document_versions as v', 'v.id', '=', 'd.current_version_id')
                ->join('prc_document_version_runtime_states as s', 's.document_version_id', '=', 'v.id')
                ->where('v.id', $candidate->versionId)->where('d.id', $candidate->documentId)
                ->where('d.procurement_id', $candidate->procurementId)->whereNull('d.removed_at')
                ->where('s.namespace', DocumentIrProof::KEY)->whereNull('s.expires_at')
                ->whereRaw("encode(v.content_hash, 'hex')=? AND s.payload->>'source'=? AND s.payload->>'version'=v.id::text
                    AND s.payload->>'digest'=? AND s.payload @> '{\"exact\":true,\"structure_checked\":true}'::jsonb",
                    [$candidate->contentSha256, $candidate->contentSha256, $digest])
                ->lockForUpdate()->first(['v.id']);
            if (! $owner) {
                throw new RuntimeException('Stale schedule source.');
            }
            $key = self::key($candidate->versionId, $digest);
            $rows = self::rows($key, $tables);
            $query = DB::table('prc_schedule_intervals')->where($key);
            if (! $query->exists()) {
                DB::table('prc_schedule_intervals')->insert($rows);
            }
            if (! self::matches($key, $rows)) {
                throw new RuntimeException('Schedule publication mismatch.');
            }
        });
    }

    /**
     * Recompute from a visible snapshot before returning addresses. An old
     * persisted row on its own cannot assert a current term of the contract.
     *
     * @return array<string,list<string>>
     */
    public static function sources(int $version, string $sha, string $digest): array
    {
        $key = self::key($version, $digest);
        if (! config()->boolean('intel.ir.schedule_replay') || ! DB::table('prc_schedule_intervals')->where($key)->exists()) {
            return [];
        }
        $ir = app(CurrentDocumentIr::class)->read($version, $sha);
        if ($ir === null || hash('sha256', $ir->toCanonicalJson()) !== $digest) {
            return [];
        }
        $tables = ScheduleIntervals::parse($ir);
        if ($tables === [] || ! self::matches($key, self::rows($key, $tables))) {
            return [];
        }
        $sources = [];
        foreach ($tables as $table) {
            $sources[$table['addresses'][0]] = array_column($table['rows'], 'address');
        }

        return $sources;
    }

    /** @return array<string,int|string> */
    private static function key(int $version, string $digest): array
    {
        return ['document_version_id' => $version, 'ir_hash' => $digest,
            'recipe' => RegionPlanner::VERSION.'/'.ScheduleIntervals::RECIPE];
    }

    /**
     * @param  array<string,int|string>  $key
     * @param  list<Schedule>  $tables
     * @return list<array<string,int|string>>
     */
    private static function rows(array $key, array $tables): array
    {
        $rows = [];
        foreach ($tables as $table) {
            foreach ($table['rows'] as $row) {
                $rows[] = $key + ['region_address' => $table['addresses'][0], 'source_address' => $row['address'],
                    'activity' => $row['name'], 'first_day' => $row['first_day'], 'last_day' => $row['last_day'], 'days' => $row['days']];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string,int|string>  $key
     * @param  list<array<string,int|string>>  $rows
     */
    private static function matches(array $key, array $rows): bool
    {
        $expected = array_column($rows, null, 'source_address');
        $saved = DB::table('prc_schedule_intervals')->where($key)->limit(1001)->get();
        if (count($rows) !== $saved->count()) {
            return false;
        }
        foreach ($saved as $item) {
            $data = get_object_vars($item);
            if (! is_string($data['source_address'] ?? null) || ($expected[$data['source_address']] ?? null) !== $data) {
                return false;
            }
        }

        return true;
    }
}

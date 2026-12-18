<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Models\Procurement\Crawler\RawArtifact;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class RawArtifactRepository
{
    /** @return Collection<int, \stdClass> */
    public function retired(int $limit, int $hours = 720): Collection
    {
        return DB::table('prc_raw_artifacts')->whereRaw('last_seen_at < clock_timestamp() - make_interval(hours => ?::int)', [max(720, $hours)])
            ->where('path', 'not like', 'raw/acquisition/%')->orderBy('last_seen_at')->orderBy('id')->limit($limit)->get();
    }

    public function unchanged(\stdClass $row, int $hours = 720): bool
    {
        return DB::table('prc_raw_artifacts')->where('id', $row->id)
            ->where('last_seen_at', $row->last_seen_at)
            ->whereRaw('last_seen_at < clock_timestamp() - make_interval(hours => ?::int)', [max(720, $hours)])->exists();
    }

    public function deleteUnchanged(\stdClass $row): int
    {
        return DB::table('prc_raw_artifacts')->where('id', $row->id)->where('last_seen_at', $row->last_seen_at)->delete();
    }

    public static function tryLockAddress(string $key): ?object
    {
        $row = DB::selectOne('SELECT pg_try_advisory_lock(317, hashtext(?)) AS locked', [$key]);

        return is_object($row) ? $row : null;
    }

    public static function unlockAddress(string $key): void
    {
        DB::select('SELECT pg_advisory_unlock(317, hashtext(?))', [$key]);
    }

    public function observe(string $disk, string $path): void
    {
        DB::table((new RawArtifact)->getTable())->upsert([
            ['id' => hash('sha256', $disk.':'.$path), 'disk' => $disk, 'path' => $path, 'last_seen_at' => DB::raw('clock_timestamp()')],
        ], ['id'], ['last_seen_at' => DB::raw('GREATEST(prc_raw_artifacts.last_seen_at, EXCLUDED.last_seen_at)')]);
    }
}

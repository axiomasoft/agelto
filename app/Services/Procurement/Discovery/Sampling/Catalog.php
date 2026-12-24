<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Sampling;

use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\Outcome;
use App\Support\Database\SqlRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * @phpstan-import-type History from NoveltySampler
 * @phpstan-import-type Pick from NoveltySampler
 */
final class Catalog
{
    /** @return array{windows:list<array{lo:int,hi:int,reverse:bool}>,algorithm:string,read:int,previews:int,skipped:array<string,int>,picks:list<Pick>} */
    public function sample(int $year, int $seed, int $limit, bool $documents): array
    {
        $windows = self::windows($year, $seed);
        $pool = DB::transaction(function () use ($windows): array {
            $timeout = SqlRow::one('SHOW statement_timeout')?->string('statement_timeout');
            DB::statement("SET LOCAL statement_timeout = '5s'");
            $rows = SqlRow::all(self::POOL, [Text::json($windows)]);
            DB::select("SELECT set_config('statement_timeout',?,true)", [$timeout]);

            return array_map(self::candidate(...), $rows);
        });

        return ['windows' => $windows, ...(new NoveltySampler)->select($pool, $seed, $limit,
            fn (Candidate $item) => $this->fragment($item->version, $item->representation)['text'] ?? null,
            $this->history(...), $documents)];
    }

    /** @return list<array{lo:int,hi:int,reverse:bool}> */
    public static function windows(int $year, int $seed): array
    {
        if (! in_array($year, [2025, 2026], true)) {
            throw new InvalidArgumentException('invalid_year');
        }
        $start = gmmktime(0, 0, 0, 1, 1, $year);
        $end = gmmktime(0, 0, 0, 1, 1, $year + 1);
        $width = intdiv((int) $end - (int) $start, 100);
        $windows = [];
        for ($i = 0; $i < 100; $i++) {
            $lo = (int) $start + $i * $width;
            $pivot = $lo + crc32($seed.':'.$i) % $width;
            $windows[] = ['lo' => $lo, 'hi' => $pivot, 'reverse' => true];
            $windows[] = ['lo' => $pivot, 'hi' => $lo + $width, 'reverse' => false];
        }

        return $windows;
    }

    // Each half-window seeks from its pivot. Bound links and archive descendants before fetching versions.
    private const string POOL = <<<'SQL'
        WITH purchases AS MATERIALIZED (
            SELECT p.* FROM jsonb_to_recordset(?::jsonb) w(lo bigint,hi bigint,reverse boolean)
            CROSS JOIN LATERAL (
                (SELECT id,platform_id FROM prc_procurements
                 WHERE NOT w.reverse AND published_at>=to_timestamp(w.lo) AND published_at<to_timestamp(w.hi)
                 ORDER BY published_at,id LIMIT 5)
                UNION ALL
                (SELECT id,platform_id FROM prc_procurements
                 WHERE w.reverse AND published_at>=to_timestamp(w.lo) AND published_at<to_timestamp(w.hi)
                 ORDER BY published_at DESC,id DESC LIMIT 5)
            ) p JOIN prc_platforms pf ON pf.id=p.platform_id AND pf.is_public
        ), selected AS MATERIALIZED (
            SELECT p.id AS procurement_id, p.platform_id, doc.* FROM purchases p
            CROSS JOIN LATERAL (
                WITH RECURSIVE tree AS (
                    SELECT d.id,d.current_version_id,d.status,0 AS depth,NULL::bigint AS parent_version
                    FROM (SELECT document_id,removed_at FROM prc_procurement_documents
                          WHERE procurement_id=p.id ORDER BY document_id LIMIT 16) link
                    JOIN prc_documents d ON d.id=link.document_id
                    WHERE link.removed_at IS NULL AND d.removed_at IS NULL AND d.platform_id=p.platform_id
                    UNION ALL
                    SELECT c.id,c.current_version_id,c.status,t.depth+1,t.current_version_id
                    FROM tree t CROSS JOIN LATERAL (
                        SELECT id,current_version_id,status FROM prc_documents
                        WHERE parent_document_id=t.id AND platform_id=p.platform_id AND removed_at IS NULL
                        ORDER BY id LIMIT 2
                    ) c WHERE t.depth<2 AND t.status='expanded'
                )
                SELECT id,current_version_id,parent_version FROM tree
                WHERE current_version_id IS NOT NULL AND status IN ('prepared','downloaded')
                ORDER BY (status='prepared') DESC,depth,id LIMIT 2
            ) doc
        ), unique_versions AS MATERIALIZED (
            SELECT v.id,v.document_id,v.content_hash,v.size_bytes,v.filename,v.extension,v.mime,d.platform_id,
                   array_agg(DISTINCT d.procurement_id ORDER BY d.procurement_id) AS purchases
            FROM selected d JOIN prc_document_versions v ON v.id=d.current_version_id AND v.document_id=d.id
            WHERE d.parent_version IS NULL OR v.parent_version_id=d.parent_version
            GROUP BY v.id,v.document_id,v.content_hash,v.size_bytes,v.filename,v.extension,v.mime,d.platform_id
        )
        SELECT v.id,v.document_id,v.platform_id,array_to_json(v.purchases) AS purchases,
               encode(v.content_hash,'hex') AS hash,v.size_bytes,v.filename,v.extension,v.mime,
               r.id AS representation,coalesce(r.complete,false) AS complete,coalesce(s.document_type,'none') AS screening,
               EXISTS(SELECT FROM discovery.jobs j WHERE j.content_hash=encode(v.content_hash,'hex') AND j.size_bytes<>v.size_bytes) AS mismatch,
               EXISTS(SELECT FROM discovery.jobs j JOIN discovery.analyses a ON a.job_id=j.id
                  WHERE j.content_hash=encode(v.content_hash,'hex') AND a.coverage->'complete'='true'::jsonb
                  AND a.clean_result->>'outcome'='found' AND a.review_state<>'disputed') AS studied,
               EXISTS(SELECT FROM discovery.analyses a JOIN discovery.blacklist b
                  ON b.code=a.clean_result->>'excluded_code' AND b.kind='type'
                  WHERE a.document_version_id=v.id AND a.review_state='verified' AND a.superseded_at IS NULL
                  AND a.coverage->'complete'='true'::jsonb AND a.clean_result->>'outcome'='excluded') AS blocked
        FROM unique_versions v
        LEFT JOIN LATERAL (
            SELECT x.id,(x.range_key='complete' AND x.coverage_manifest->'complete'='true'::jsonb
                AND x.coverage_manifest->'missing'='[]'::jsonb AND x.size_bytes<=32768) AS complete
            FROM prc_document_representations x JOIN prc_document_blobs b ON b.id=x.blob_id
            WHERE x.document_version_id=v.id AND x.kind IN ('text','text_grid') AND b.deletion_marked_at IS NULL
            AND b.content_hash=x.content_hash AND b.size_bytes=x.size_bytes AND b.disk=x.disk AND b.object_key=x.storage_path
            ORDER BY complete DESC NULLS LAST,x.id DESC LIMIT 1
        ) r ON true
        LEFT JOIN prc_ai_analyses s ON s.document_version_id=v.id AND s.step='screening' AND s.superseded_at IS NULL
        ORDER BY v.id LIMIT 2000
        SQL;

    /** @param Pick $pick */
    public function check(array $pick): ?string
    {
        $documentExpanded = DocumentStatus::Expanded->value;
        $documentDownloaded = DocumentStatus::Downloaded->value;
        $documentPrepared = DocumentStatus::Prepared->value;
        $row = SqlRow::one(<<<SQL
            WITH RECURSIVE source AS (
                SELECT d.id,d.platform_id,d.parent_document_id,v.parent_version_id,0 AS depth
                FROM prc_documents d JOIN prc_document_versions v ON v.document_id=d.id AND d.current_version_id=v.id
                WHERE v.id=? AND d.id=? AND v.content_hash=decode(?,'hex') AND v.size_bytes=? AND d.removed_at IS NULL
                    AND d.status IN ('{$documentPrepared}','{$documentDownloaded}')
                UNION ALL
                SELECT d.id,d.platform_id,d.parent_document_id,v.parent_version_id,s.depth+1
                FROM source s JOIN prc_documents d ON d.id=s.parent_document_id AND d.platform_id=s.platform_id
                JOIN prc_document_versions v ON v.id=s.parent_version_id AND d.current_version_id=v.id AND v.document_id=d.id
                WHERE s.depth<2 AND d.removed_at IS NULL AND d.status='{$documentExpanded}'
            )
            SELECT count(DISTINCT p.id) AS links FROM source s JOIN prc_platforms pf ON pf.id=s.platform_id AND pf.is_public
            JOIN prc_procurement_documents l ON l.document_id=s.id AND l.removed_at IS NULL
            JOIN prc_procurements p ON p.id=l.procurement_id AND p.platform_id=pf.id
            WHERE p.id IN (SELECT jsonb_array_elements_text(?::jsonb)::bigint)
            SQL, [$pick['version'], $pick['document'], $pick['hash'], $pick['bytes'], Text::json($pick['procurements'])]);
        if ($row?->int('links') !== count($pick['procurements'])) {
            return 'version_changed';
        }
        $outcomeExcluded = Outcome::Excluded->value;
        $outcomeFound = Outcome::Found->value;
        $known = SqlRow::one(<<<SQL
            SELECT 1 FROM discovery.analyses a JOIN discovery.jobs j ON j.id=a.job_id
            LEFT JOIN discovery.clusters c ON c.id=j.cluster_id
            WHERE a.coverage->'complete'='true'::jsonb AND a.review_state<>'disputed' AND (
                (a.clean_result->>'outcome'='{$outcomeFound}' AND (j.content_hash=? OR
                    (c.signature=? AND c.algorithm_version=? AND (?<>'control' OR j.selection_reason='control'))))
                OR (a.clean_result->>'outcome'='{$outcomeExcluded}' AND a.document_version_id=? AND a.review_state='verified'
                    AND a.superseded_at IS NULL AND EXISTS (SELECT FROM discovery.blacklist b WHERE b.kind='type' AND b.code=a.clean_result->>'excluded_code'))
            ) LIMIT 1
            SQL, [$pick['hash'], $pick['profile']->signature, Profile::VERSION, $pick['reason'], $pick['version']]);

        return $known ? 'already_studied' : null;
    }

    private static function candidate(SqlRow $row): Candidate
    {
        /** @var list<int> $purchases */
        $purchases = json_decode($row->string('purchases'), true, flags: JSON_THROW_ON_ERROR);

        return new Candidate($row->int('id'), $row->int('document_id'), $purchases, $row->int('platform_id'),
            $row->string('hash'), $row->int('size_bytes'), $row->string('filename'), $row->string('extension'),
            $row->string('mime'), $row->nullableInt('representation'), $row->bool('complete'), $row->string('screening'),
            $row->bool('blocked'), $row->bool('studied'), $row->bool('mismatch'));
    }

    /** @return array{text:string,filename:string,hash:string,complete:bool}|null */
    public function fragment(int $version, ?int $representation): ?array
    {
        if ($representation === null) {
            return null;
        }
        $kindTextGrid = RepresentationKind::TextGrid->value;
        $kindText = RepresentationKind::Text->value;
        $row = SqlRow::one(<<<SQL
            SELECT r.disk,r.storage_path,r.size_bytes,encode(r.content_hash,'hex') AS hash,v.filename
            FROM prc_document_representations r JOIN prc_document_blobs b ON b.id=r.blob_id
            JOIN prc_document_versions v ON v.id=r.document_version_id
            WHERE r.id=? AND r.document_version_id=? AND r.kind IN ('{$kindText}','{$kindTextGrid}')
            AND b.deletion_marked_at IS NULL AND b.disk=r.disk AND b.object_key=r.storage_path
            AND b.size_bytes=r.size_bytes AND b.content_hash=r.content_hash
            SQL, [$representation, $version]);
        if (! $row) {
            return null;
        }
        $disk = $row->string('disk');
        $bytes = $row->int('size_bytes');
        if ($bytes > 32768 && config("filesystems.disks.$disk.driver") !== 'local') {
            return null;
        }
        try {
            $stream = Storage::disk($disk)->readStream($row->string('storage_path'));
            if (! is_resource($stream)) {
                return null;
            }
            try {
                $text = stream_get_contents($stream, 32768);
            } finally {
                fclose($stream);
            }
        } catch (Throwable) {
            return null;
        }
        if ($text === false || strlen($text) !== min(32768, $bytes) ||
            ($bytes <= 32768 && hash('sha256', $text) !== $row->string('hash'))) {
            return null;
        }
        // A byte-limited prefix may end in the middle of a multibyte character.
        if ($bytes > 32768) {
            for ($cut = 0; $cut < 3 && ! mb_check_encoding($text); $cut++) {
                $text = substr($text, 0, -1);
            }
        }
        if (! mb_check_encoding($text) || trim($text) === '' || str_contains($text, "\0")) {
            return null;
        }

        return ['text' => mb_substr($text, 0, 16000), 'filename' => $row->string('filename'), 'hash' => $row->string('hash'),
            'complete' => $bytes <= 32768 && mb_strlen($text) <= 16000];
    }

    /** @param list<Profile> $profiles
     * @param  list<string>  $families
     * @return list<History>
     */
    private function history(array $profiles, array $families): array
    {
        if ($profiles === []) {
            return [];
        }
        $tokens = [];
        foreach ($profiles as $profile) {
            $tokens = array_merge($tokens, array_slice($profile->tokens, 0, 4));
        }
        $outcomeFound = Outcome::Found->value;
        $rows = SqlRow::all(<<<SQL
            SELECT c.family,c.features, bool_or(j.selection_reason='control') AS controlled
            FROM discovery.clusters c JOIN discovery.jobs j ON j.cluster_id=c.id
            JOIN discovery.analyses a ON a.job_id=j.id
            WHERE c.algorithm_version=? AND (c.family IN (SELECT jsonb_array_elements_text(?::jsonb))
               OR c.signature IN (SELECT jsonb_array_elements_text(?::jsonb))
               OR c.features->'tokens' ??| ARRAY(SELECT jsonb_array_elements_text(?::jsonb)))
               AND a.coverage->'complete'='true'::jsonb AND a.clean_result->>'outcome'='{$outcomeFound}' AND a.review_state<>'disputed'
            GROUP BY c.id ORDER BY c.id LIMIT 500
            SQL, [Profile::VERSION, Text::json($families), Text::json(array_column($profiles, 'signature')), Text::json($tokens)]);
        $result = [];
        foreach ($rows as $row) {
            /** @var array{signature:string,structure:string,tokens:list<string>,demand:bool,weak:bool} $features */
            $features = json_decode($row->string('features'), true, flags: JSON_THROW_ON_ERROR);
            $result[] = ['profile' => new Profile(...$features), 'family' => $row->string('family'), 'controlled' => $row->bool('controlled')];
        }

        return $result;
    }
}

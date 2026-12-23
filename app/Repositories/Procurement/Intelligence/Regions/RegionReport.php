<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Repositories\Procurement\Intelligence\Ir\InspectionResults;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\ZipTreeReader;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;

/** Только опись, адреса и состояние. Вызывающий проверяет право просмотра документа. */
final readonly class RegionReport
{
    public function __construct(
        private PipelineRunStateRepository $states,
        private IntelTakedownRepository $takedowns,
        private DocumentIrRepository $store,
        private ZipTreeReader $zip,
    ) {}

    /**
     * @return array{version:int,revision:int,bytes:?int,members:list<array<array-key,mixed>>,issues:list<array{code:string,address:string}>,parts:int,
     *     observations?:array<string,array{sources:list<string>,unresolved:int}>,coverage:string,builder?:?string,exact_replay?:bool,directory_coverage?:string,
     *     regions:list<array{analyzer:string,evidence:string,addresses:list<string>,status:string,reason:?string,run:?string,work:?string,last_published:?string,current:bool,sources:list<string>,fact_kinds:list<string>,next_address:?int}>}|null
     */
    public function read(Document $document): ?array
    {
        $id = $document->getAttribute('current_version_id');
        if (! config()->boolean('intel.ir.enabled') || ! is_int($id)
            || $document->procurement_id === null || $document->removed_at !== null) {
            return null;
        }
        $version = LedgerRow::one("SELECT encode(v.content_hash,'hex') AS sha,v.revision_no,v.size_bytes,v.current_analysis_run_id
            FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id
            WHERE v.id=? AND d.id=? AND d.procurement_id=? AND d.removed_at IS NULL AND v.content_hash IS NOT NULL",
            [$id, $document->id, $document->procurement_id]);
        if ($version === null) {
            return null;
        }
        $sha = $version->string('sha');
        try {
            if ($this->takedowns->isTakedownActive($document->procurement_id, $id)) {
                return null;
            }
            $meta = $this->store->findMetaBySha256($sha);
        } catch (\Throwable) {
            return null;
        }
        if ($meta !== null && $meta['redacted']) {
            return null;
        }
        $receipt = $this->state($id, DocumentIrProof::KEY);
        if ((array_key_exists('version', $receipt) || ($receipt['builder'] ?? null) === DocumentIrEnvelope::BUILDER_VERSION)
            && ($receipt['version'] ?? null) !== $id) {
            return null;
        }
        $issues = $this->state($id, 'document_ir_issues');
        $archive = $this->state($id, 'archive_inventory');
        $members = self::members($archive['members'] ?? []);
        $problems = [];
        foreach (is_array($issues['issues'] ?? null) ? $issues['issues'] : [] as $issue) {
            if (is_array($issue) && is_string($issue['code'] ?? null) && is_string($issue['address'] ?? null)) {
                $problems[] = ['code' => $issue['code'], 'address' => $issue['address']];
            }
        }
        $report = ['version' => $id, 'revision' => $version->int('revision_no'), 'bytes' => $version->nullableInt('size_bytes'), 'members' => $members,
            'issues' => $problems, 'parts' => 0, 'coverage' => 'unverified', 'regions' => []];
        if ($meta === null || ($receipt['source'] ?? null) !== $sha || ($receipt['digest'] ?? null) !== $meta['ir_sha256']) {
            return $members !== [] || $issues !== [] ? $report : null;
        }
        $report['builder'] = is_string($receipt['builder'] ?? null) ? $receipt['builder'] : null;
        $report['parts'] = is_int($receipt['parts'] ?? null) ? $receipt['parts'] : 0;
        $report['coverage'] = ($receipt['structure_checked'] ?? false) === true ? 'checked' : 'partial';
        $report['exact_replay'] = ($receipt['exact'] ?? null) === true;
        if (($receipt['directory_verified'] ?? false) === true) {
            $tree = $this->zip->read($id, $sha);
            if ($tree === null) {
                return null;
            }
            $report['members'] = self::members($tree['parts']);
            $report['parts'] = count($report['members']);
            $report['directory_coverage'] = $tree['coverage'];
            $report['exact_replay'] = false;
            foreach ($tree['gaps'] as $gap) {
                $issue = ['code' => $gap['reason'], 'address' => $gap['address']];
                if (! in_array($issue, $problems, true)) {
                    $report['issues'][] = $issue;
                }
            }

            return $report;
        }
        if (config()->boolean('intel.ir.region_dispatch') && ($receipt['version'] ?? null) === $id) {
            $report['observations'] = InspectionResults::addresses($id, $meta['ir_sha256']);
        }
        $regions = LedgerRow::all("SELECT r.id,r.analyzer,r.addresses::text AS addresses,r.evidence,
            b.reason,b.analysis_run_id,a.publication_status,w.id AS work_id,w.state,w.reason_code,p.id AS published
            FROM prc_analysis_regions r
            LEFT JOIN prc_region_runs b ON b.region_id=r.id AND b.parent_run_id=?
            LEFT JOIN prc_analysis_runs a ON a.id=b.analysis_run_id
            LEFT JOIN LATERAL (SELECT id,state,reason_code FROM prc_process_work
                WHERE analysis_run_id=a.id ORDER BY updated_at DESC, id LIMIT 1) w ON true
            LEFT JOIN LATERAL (SELECT z.id FROM prc_region_runs h JOIN prc_analysis_runs z ON z.id=h.analysis_run_id
                WHERE h.region_id=r.id AND z.publication_status='published'
                ORDER BY z.expected_analysis_generation DESC, z.id LIMIT 1) p ON true
            WHERE r.document_version_id=? AND r.ir_hash=? AND r.planner=? ORDER BY r.id",
            [$version->nullableString('current_analysis_run_id'), $id, $receipt['digest'], RegionPlanner::VERSION]);
        $intervals = ScheduleResults::sources($id, $sha, $meta['ir_sha256']);
        $snapshots = [];
        foreach ($regions as $row) {
            $run = $row->nullableString('analysis_run_id');
            $published = $row->nullableString('published');
            $checkpoint = null;
            if ($published !== null) {
                $snapshots[$published] ??= RegionCheckpoint::verified($published);
                $checkpoint = $snapshots[$published][$row->int('id')] ?? null;
            }
            $unverified = $published !== null && $checkpoint === null;
            /** @var list<string> $addresses */
            $addresses = json_decode($row->string('addresses'), true, flags: JSON_THROW_ON_ERROR);
            if ($row->string('analyzer') === 'schedule' && count($addresses) === 1 && isset($intervals[$addresses[0]])) {
                $sources = $intervals[$addresses[0]];
                $report['regions'][] = [
                    'analyzer' => 'schedule', 'evidence' => $row->string('evidence'), 'addresses' => $addresses,
                    'status' => 'published', 'reason' => null, 'run' => null, 'work' => null, 'last_published' => null,
                    'current' => true, 'sources' => $sources, 'fact_kinds' => ['relative_days'], 'next_address' => count($sources),
                ];

                continue;
            }
            $report['regions'][] = [
                'analyzer' => $row->string('analyzer'), 'evidence' => $row->string('evidence'),
                'addresses' => $addresses,
                'status' => $row->nullableString('publication_status') === 'published' ? ($unverified ? 'unverified' : 'published')
                    : ($row->nullableString('state') ?? ($row->nullableString('reason') === null ? 'planned' : 'skipped')),
                'reason' => $row->nullableString('reason') ?? $row->nullableString('reason_code') ?? ($unverified ? 'checkpoint_mismatch' : null),
                'run' => $run, 'work' => $row->nullableString('work_id'), 'last_published' => $published,
                'current' => $published === $run && ($checkpoint['current'] ?? false),
                'sources' => $checkpoint['sources'] ?? [], 'fact_kinds' => $checkpoint['kinds'] ?? [],
                'next_address' => $checkpoint['cursor'] ?? null,
            ];
        }

        return $report;
    }

    /**
     * Only structural addresses and scalar observations may be exported.
     * In particular, nested paths, content fingerprints and version IDs are private.
     *
     * @return list<array<array-key,mixed>>
     */
    private static function members(mixed $entries): array
    {
        $members = [];
        $pattern = '~^(?:member:[1-9]\d*/)*(?:member:[1-9]\d*|bytes:0-\d+)$~D';
        foreach (is_array($entries) ? $entries : [] as $member) {
            if (! is_array($member) || ! is_string($member['address'] ?? null) || ! preg_match($pattern, $member['address'])
                || ! in_array($member['status'] ?? null, ['read', 'missing', 'crc_mismatch', 'skipped', 'unreadable',
                    'duplicate', 'nested', 'directory', 'truncated'], true)) {
                continue;
            }
            $public = ['address' => $member['address'], 'status' => $member['status']];
            foreach (['depth', 'bytes', 'declared_size', 'available_size'] as $key) {
                if (is_int($member[$key] ?? null) && $member[$key] >= 0) {
                    $public[$key] = $member[$key];
                }
            }
            if (is_string($member['same_as'] ?? null) && preg_match($pattern, $member['same_as'])) {
                $public['same_as'] = $member['same_as'];
            }
            $members[] = $public;
        }

        return $members;
    }

    /**
     * Only compare visible versions from the same response. No SHA or hidden ID escapes.
     *
     * @param  list<int>  $versions
     * @return array<int,int>
     */
    public function copies(int $procurement, array $versions): array
    {
        if (count($versions) < 2) {
            return [];
        }
        $rows = LedgerRow::all('SELECT v.id,first_value(v.id) OVER (PARTITION BY v.content_hash
                ORDER BY v.parent_version_id IS NOT NULL,v.id) AS original
            FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id AND d.current_version_id=v.id
            WHERE d.procurement_id=? AND v.id IN (SELECT value::bigint FROM jsonb_array_elements_text(?::jsonb))
              AND d.removed_at IS NULL AND v.content_hash IS NOT NULL',
            [$procurement, json_encode($versions, JSON_THROW_ON_ERROR)]);
        $copies = [];
        foreach ($rows as $row) {
            if ($row->int('id') !== $row->int('original')) {
                $copies[$row->int('id')] = $row->int('original');
            }
        }

        return $copies;
    }

    /** @return array<array-key,mixed> */
    private function state(int $version, string $key): array
    {
        $raw = $this->states->getDocumentVersionState($version, $key, true);
        $data = $raw === null ? null : json_decode($raw, true);

        return is_array($data) ? $data : [];
    }
}

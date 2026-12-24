<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Services\Procurement\Intelligence\Ir\CurrentDocumentIr;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Intelligence\Regions\RegionRequirements;
use App\Services\Procurement\Intelligence\Regions\Specification;
use App\Services\Procurement\Intelligence\Regions\VorDimensions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Diagnostic observations only. A partial representation can explain an
 * unresolved field but cannot authorize publication or release an original.
 */
final readonly class InspectionResults
{
    public const array TABLES = [
        'vor' => 'prc_vor_observations',
        'tech_spec' => 'prc_requirement_observations',
        'specification' => 'prc_specification_observations',
    ];

    public function __construct(private CurrentDocumentIr $reader) {}

    /** @return array{document_version_id:int,ir_hash:string,recipe:string} */
    private static function key(int $version, string $digest, string $scope): array
    {
        return ['document_version_id' => $version, 'ir_hash' => $digest, 'recipe' => RegionPlanner::VERSION.'/'.$scope.'/1'];
    }

    /**
     * Called only for a visible report with a current receipt. Validate the whole
     * sealed sequence before exposing addresses. Never return names or values.
     *
     * @return array<string,array{sources:list<string>,unresolved:int}>
     */
    public static function addresses(int $version, string $digest): array
    {
        $summary = [];
        foreach (self::TABLES as $scope => $table) {
            $key = self::key($version, $digest, $scope);
            $sources = [];
            $issues = 0;
            $budget = 12582912;
            $count = null;
            try {
                foreach (DB::table($table)->where($key)->orderBy('ordinal')->limit(4097)->cursor() as $row) {
                    if (! is_string($row->sealed) || ($budget -= strlen($row->sealed)) < 0 || ! is_string($row->source_address)) {
                        continue 2;
                    }
                    $expected = $key + ['ordinal' => count($sources), 'source_address' => $row->source_address];
                    $payload = json_decode(Crypt::decryptString($row->sealed), true, 12, JSON_THROW_ON_ERROR);
                    if (! is_array($payload) || ($payload[0] ?? null) !== $expected || $row->ordinal !== count($sources)
                        || ! is_array($payload[2] ?? null) || ($payload[2]['address'] ?? null) !== $row->source_address
                        || ! is_int($payload[3] ?? null) || ($count !== null && $count !== $payload[3])) {
                        continue 2;
                    }
                    $count = $payload[3];
                    $issues += (int) isset($payload[2]['reason']);
                    $sources[] = $row->source_address;
                }
            } catch (\Throwable) {
                continue;
            }
            if ($sources !== [] && count($sources) === $count && $count <= 4096) {
                $summary[$scope] = ['sources' => $sources, 'unresolved' => $issues];
            }
        }

        return $summary;
    }

    /** @return array{checked:int,gaps:int,unresolved:int,stored:bool} */
    public function run(int $actor, int $procurement, int $version, string $scope): array
    {
        $table = self::TABLES[$scope] ?? throw new RuntimeException('Unknown inspection.');
        $sha = InspectionAccess::owner($actor, $procurement, $version);
        $ir = $this->reader->read($version, $sha);
        if (! $ir || ! is_array($ir->meta['gaps'] ?? null)) {
            throw new RuntimeException('Unavailable source.');
        }
        $digest = hash('sha256', $ir->toCanonicalJson());
        $key = self::key($version, $digest, $scope);
        $observations = match ($scope) {
            'vor' => VorDimensions::inspect($ir),
            'tech_spec' => RegionRequirements::inspect($ir),
            'specification' => Specification::inspect($ir),
        };
        $size = 0;
        foreach ($observations as $region) {
            $size += count($region['rows']) + count($region['unresolved'] ?? []);
        }
        $rows = [];
        $unresolved = 0;
        $budget = 4194304;
        foreach ($observations as $region) {
            $facts = $region['rows'];
            foreach ($region['unresolved'] ?? [] as $address) {
                $facts[] = ['address' => $address, 'reason' => 'unresolved', 'keep_original' => true];
            }
            foreach ($facts as $fact) {
                $unresolved += (int) isset($fact['reason']);
                $ordinal = count($rows);
                $identity = $key + ['ordinal' => $ordinal, 'source_address' => $fact['address']];
                $encoded = json_encode([$identity, $region['addresses'], $fact, $size], JSON_THROW_ON_ERROR);
                $budget -= strlen($encoded);
                if ($ordinal >= 4096 || $budget < 0 || strlen($encoded) > 24576) {
                    throw new RuntimeException('Inspection limit.');
                }
                $rows[] = ['identity' => $identity, 'payload' => $encoded];
            }
        }
        $stored = DB::transaction(static function () use ($key, $rows, $table, $procurement, $version, $sha, $digest): bool {
            $owner = DB::table('prc_documents as d')->join('prc_document_versions as v', 'v.id', '=', 'd.current_version_id')
                ->join('prc_document_version_runtime_states as s', 's.document_version_id', '=', 'v.id')
                ->where('s.namespace', DocumentIrProof::KEY)->whereNull('s.expires_at')->where('v.id', $version)
                ->whereRaw("s.payload->>'digest'=? AND s.payload->>'source'=? AND s.payload->>'version'=v.id::text", [$digest, $sha])
                ->lockForUpdate()->first(['d.id']);
            if (! $owner || InspectionAccess::current($procurement, $version) !== $sha || InspectionAccess::paused($version)) {
                throw new RuntimeException('Source no longer available.');
            }
            $query = DB::table($table)->where($key);
            $insert = $rows !== [] && ! $query->exists();
            if ($insert) {
                foreach (array_chunk($rows, 100) as $chunk) {
                    DB::table($table)->insert(array_map(static fn (array $row): array => $row['identity'] + ['sealed' => Crypt::encryptString($row['payload'])], $chunk));
                }
            }
            $count = 0;
            foreach ($query->orderBy('ordinal')->limit(4097)->cursor() as $item) {
                $expected = $rows[$count++] ?? null;
                if (! $expected || ! is_string($item->sealed) || $item->ordinal !== $expected['identity']['ordinal']
                    || $item->source_address !== $expected['identity']['source_address']
                    || ! hash_equals($expected['payload'], Crypt::decryptString($item->sealed))) {
                    throw new RuntimeException('Inspection mismatch.');
                }
            }
            if ($count !== count($rows)) {
                throw new RuntimeException('Incomplete inspection.');
            }

            return $insert;
        });

        return ['checked' => count($rows), 'gaps' => count($ir->meta['gaps']), 'unresolved' => $unresolved, 'stored' => $stored];
    }
}

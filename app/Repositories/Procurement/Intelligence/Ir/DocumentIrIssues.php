<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Document\UnprocessableReason;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Current diagnostic per immutable source. No document text, exception text, paths or automatic retries. */
final class DocumentIrIssues
{
    public const string KEY = 'document_ir_issues';

    private const array SHEET_CODES = [
        'sheet_catalog_mismatch', 'sheet_mismatch', 'row_count_mismatch', 'ambiguous_grid_anchors',
        'cell_inventory_incomplete', 'invalid_cell', 'missing_cell', 'numeric_mismatch', 'cell_error',
        'missing_cache', 'unresolved_formula', 'supplemental_sheet',
    ];

    private const array FLOW_CODES = [
        'folio_conflict', 'unparsed_record', 'missing_geometry', 'unmapped', 'new_header', 'unlinked_row', 'uncertain_split',
    ];

    public static function snapshot(int $version, DocumentIrEnvelope $ir, bool $exact): void
    {
        $gaps = is_array($ir->meta['gaps'] ?? null) ? $ir->meta['gaps'] : [];
        $issues = [];
        $specific = array_any($gaps, static fn (mixed $gap): bool => is_string($gap) && str_starts_with($gap, 'sheet_catalog_mismatch:'));
        foreach ($gaps as $gap) {
            if (! is_string($gap) || ! preg_match('/^([a-z_]{1,48})(?::([0-9]{1,7})(?::([A-Z]{0,3}[0-9]{1,7}))?)?$/D', $gap, $m)) {
                $issues[] = ['unknown_gap', 'document'];

                continue;
            }
            $code = $m[1];
            $address = 'document';
            if (isset($m[2]) && in_array($code, self::SHEET_CODES, true)) {
                $address = 'sheet:'.$m[2].(isset($m[3]) ? '!'.$m[3] : '');
            } elseif (isset($m[2]) && in_array($code, self::FLOW_CODES, true)) {
                $address = 'page:'.((int) $m[2] + 1).(isset($m[3]) ? ':block:'.((int) $m[3] + 1) : '');
            } elseif (isset($m[2]) && str_starts_with($code, 'embedded_object_')) {
                $address = 'member:'.$m[2];
            } elseif ($code === 'sheet_catalog_mismatch' && $specific) {
                continue;
            }
            $issues[] = [$code, $address];
        }
        if (! $exact) {
            $issues[] = ['replay_unverified', 'document'];
        }
        self::record($version, 'ir', $ir->structuralFingerprint, 'all_source_parts', $issues, $ir->builderVersion);
    }

    /** @param list<array<string,mixed>> $members */
    public static function archive(int $version, array $members): void
    {
        $issues = [];
        foreach ($members as $member) {
            if (in_array($member['status'], ['skipped', 'missing', 'crc_mismatch'], true) && is_string($member['address'])) {
                $issues[] = [$member['status'], $member['address']];
            }
        }
        self::record($version, 'archive', (string) count($members), 'all_members_verified', $issues);
    }

    public static function unsupported(int $version, UnprocessableReason $reason): void
    {
        $size = DB::table('prc_document_versions')->where('id', $version)->value('size_bytes');
        $address = is_int($size) && $size > 0 ? 'bytes:0-'.($size - 1) : 'document';
        self::record($version, 'prepare', $reason->value, 'readable_source', [[$reason->value, $address]]);
    }

    public static function failure(int $version, Throwable $failure): void
    {
        $code = match (true) {
            $failure instanceof PayloadIntegrityException => 'integrity_error',
            $failure->getMessage() === 'IR revoked or builder/content conflict.' => 'snapshot_conflict',
            $failure->getMessage() === 'Prepared IR input mismatch.' => 'input_mismatch',
            default => 'publication_failed',
        };
        self::record($version, 'storage', $failure::class, 'verified_receipt', [[$code, 'document']]);
    }

    public static function directoryVerified(int $version): void
    {
        DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
            ->where('namespace', self::KEY)->whereNull('expires_at')->where('payload->stage', 'storage')
            ->update(['expires_at' => now()]);
    }

    /** @param list<array{string,string}> $observations */
    private static function record(int $version, string $stage, string $shape, string $expected, array $observations, string $builder = DocumentIrEnvelope::BUILDER_VERSION): void
    {
        if ($observations === []) {
            $current = DB::table('prc_document_version_runtime_states')->where('document_version_id', $version)
                ->where('namespace', self::KEY)->whereNull('expires_at');
            if ($stage === 'archive') {
                // Expansion can succeed without an intel receipt.
                $current->where('payload->stage', '<>', 'storage');
            }
            $current->update(['expires_at' => now()]);

            return;
        }
        $grouped = [];
        foreach ($observations as [$code, $address]) {
            $category = match ($code) {
                'unsupported_format', 'archive_unsupported', 'signature_file' => 'unsupported',
                'publication_failed' => 'transient',
                'crc_mismatch', 'missing', 'missing_cell', 'sheet_mismatch', 'sheet_catalog_mismatch', 'row_count_mismatch',
                'numeric_mismatch', 'invalid_cell', 'integrity_error', 'snapshot_conflict', 'input_mismatch' => 'defect',
                default => 'limitation',
            };
            $grouped[$code] ??= compact('code', 'address', 'category') + ['occurrences' => 0];
            $grouped[$code]['occurrences']++;
        }
        $signature = hash('sha256', json_encode([$stage, $builder, $shape, array_keys($grouped)], JSON_THROW_ON_ERROR));
        $issues = array_slice(array_values($grouped), 0, 16);
        $omitted = count($grouped) - count($issues);
        $payload = compact('builder', 'stage', 'signature', 'expected', 'issues', 'omitted') + ['count' => 1];
        DB::insert(<<<'SQL'
            INSERT INTO prc_document_version_runtime_states AS current_issue
              (document_version_id, namespace, payload)
            VALUES (?, ?, ?::jsonb)
            ON CONFLICT (document_version_id, namespace) DO UPDATE SET
              payload=CASE WHEN current_issue.payload->>'signature'=EXCLUDED.payload->>'signature'
                THEN jsonb_set(EXCLUDED.payload, '{count}', to_jsonb((current_issue.payload->>'count')::bigint+1))
                ELSE EXCLUDED.payload END,
              expires_at=NULL, updated_at=clock_timestamp()
            SQL, [$version, self::KEY, json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
}

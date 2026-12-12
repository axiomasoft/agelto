<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Work\IntentRepository;
use App\Services\Procurement\Prepare\PrepareReuseService;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\EstimateParsingSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Cross-format sibling deduplicator (Barrier 1 pre-LLM + Barrier 2 post-extraction).
 *
 * Format priority matrix (smaller = higher fidelity):
 * 1: gge/xml -> 2: gsfx -> 3: arps -> 4: xlsx/xls/ods -> 5: pdf (digital) -> 6: pdf (scanned) -> 7: docx/doc/rtf.
 */
final readonly class ProcurementSiblingDeduplicator
{
    public const string REASON_HIGHER_FIDELITY_SIBLING = 'higher_fidelity_format_sibling';

    private const float SCANNED_PDF_OCR_RATIO_THRESHOLD = 0.5;

    private const int IDENTITY_PEEK_BYTES = 16384;

    /** @var list<string> */
    private const array GENERIC_STEM_TOKENS = [
        'смета', 'сметы', 'лср', 'локал', 'локальная', 'локальный', 'сметный', 'расчет', 'расчёт',
        'объектная', 'сводный', 'ведомость', 'вор', 'кац', 'кс', 'акт', 'estimate', 'estimates',
        'приложение', 'вложение', 'документ', 'файл', 'лист', 'таблица', 'attachment', 'document',
        'file', 'export', 'grand', 'smeta',
    ];

    public function __construct(
        private ?EstimateParsingSettings $settings = null,
        private ?ProcessTransaction $transactions = null,
        private ?IntentRepository $intents = null,
    ) {}

    public function isEnabled(): bool
    {
        try {
            $settings = $this->settings ?? app(EstimateParsingSettings::class);

            return $settings->enable_sibling_format_dedup;
        } catch (MissingSettings) {
            return true;
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read sibling dedup policy from database.', previous: $failure);
        }
    }

    public static function formatPriority(?string $extension, string $title = '', ?string $representationMetaJson = null): int
    {
        $ext = self::resolveExtension($extension, $title);

        return match ($ext) {
            'gge', 'xml' => 1,
            'gsfx' => 2,
            'arps' => 3,
            'xlsx', 'xls', 'ods' => 4,
            'pdf' => self::isScannedPdfMeta($representationMetaJson) ? 6 : 5,
            'docx', 'doc', 'rtf' => 7,
            default => 99,
        };
    }

    public static function versionBoundReason(int $siblingVersionId, int $canonicalVersionId): string
    {
        return self::REASON_HIGHER_FIDELITY_SIBLING.':v'.$siblingVersionId.':by_v'.$canonicalVersionId;
    }

    public static function normalizeStem(string $title, ?string $extension = null): string
    {
        $base = basename(str_replace('\\', '/', trim($title)));
        $lower = mb_strtolower($base, 'UTF-8');

        $ext = self::resolveExtension($extension, $lower);
        if ($ext !== '' && str_ends_with($lower, '.'.$ext)) {
            $lower = substr($lower, 0, -(strlen($ext) + 1));
        } else {
            $stripped = preg_replace('/\.[a-z0-9]{1,8}$/u', '', $lower);
            if (is_string($stripped)) {
                $lower = $stripped;
            }
        }

        // Strip repeated trailing copy/revision/explicit formatted date suffixes while preserving identifying numbers.
        do {
            $previous = $lower;
            $patterns = [
                '/\s*[\(\[]\s*(?:\d{1,2}|(?:копия|copy)(?:\s+\d{1,2})?)\s*[\)\]]\s*$/u',
                '/[\s._-]*(?:ред|rev|версия|вер|изм)\.?\s*\d+\s*$/u',
                '/[\s._-]+v\d+\s*$/u',
                '/[\s._-]*(?:(?:19|20)\d{2}[-._](?:0[1-9]|1[0-2])[-._](?:0[1-9]|[12]\d|3[01])|(?:0[1-9]|[12]\d|3[01])[-._](?:0[1-9]|1[0-2])[-._](?:19|20)\d{2})\s*$/u',
                '/[\s._-]*(?:копия|copy)(?:\s*\d{1,2})?\s*$/u',
            ];
            foreach ($patterns as $pattern) {
                $next = preg_replace($pattern, '', $lower);
                if (is_string($next)) {
                    $lower = $next;
                }
            }
        } while ($lower !== $previous);

        $normalized = preg_replace('/[\s_\-]+/u', ' ', $lower);

        return trim(is_string($normalized) ? $normalized : $lower);
    }

    public static function normalizeEstimateNumber(?string $estimateNumber): string
    {
        if ($estimateNumber === null) {
            return '';
        }
        $normalized = mb_strtolower(trim($estimateNumber), 'UTF-8');
        $normalized = str_replace(['—', '–', '−'], '-', $normalized);
        $normalized = preg_replace('/^(?:№|no\.?|#)\s*/u', '', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/u', '', $normalized) ?? $normalized;

        return trim($normalized);
    }

    /**
     * Structural-numeric fingerprint for matching renamed PDF duplicates against Excel/XML siblings
     * (total amount rounded to 1 RUB + first 3 normalized normative codes + item count bucket).
     *
     * @param  list<string>  $firstCodes
     */
    public static function structuralEstimateFingerprint(?string $totalAmount, array $firstCodes, int $itemCount): ?string
    {
        if ($totalAmount === null || trim($totalAmount) === '' || $itemCount < 1) {
            return null;
        }
        $cleanTotal = preg_replace('/[^\d.-]/', '', str_replace(',', '.', trim($totalAmount)));
        if (! is_string($cleanTotal) || ! is_numeric($cleanTotal)) {
            return null;
        }
        $roundedRub = (string) round((float) $cleanTotal);

        $normalizedCodes = [];
        foreach ($firstCodes as $code) {
            $norm = mb_strtolower((string) preg_replace('/[\s._-]+/u', '', trim($code)), 'UTF-8');
            if ($norm !== '') {
                $normalizedCodes[] = $norm;
            }
            if (count($normalizedCodes) >= 3) {
                break;
            }
        }
        if ($normalizedCodes === []) {
            return null;
        }

        return hash('sha256', implode('|', [$roundedRub, implode(',', $normalizedCodes), (string) $itemCount]));
    }

    /**
     * Restores any version-bound Barrier 1 suppressions whose matched heads changed or whose canonical
     * document was removed/invalidated.
     */
    public function restoreStaleSuppressions(): int
    {
        $procurementRows = LedgerRow::all(
            'SELECT DISTINCT procurement_id
             FROM prc_documents
             WHERE procurement_id IS NOT NULL
               AND (status = ? OR deduplicated_by_document_id IS NOT NULL)',
            [DocumentStatus::DeduplicatedSibling->value],
        );

        $transactions = $this->transactions ?? app(ProcessTransaction::class);
        $restored = 0;

        foreach ($procurementRows as $row) {
            $procurementId = $row->int('procurement_id');
            $restored += $transactions->run(fn (): int => $this->restoreStaleSuppressionsForProcurementLocked($procurementId));
        }

        return $restored;
    }

    /**
     * Barrier 1 (Pre-LLM): Marks lower-fidelity eligible PDF siblings in the same procurement & parent
     * sharing an unambiguous or corroborated stem with an eligible native/text_grid canonical document.
     *
     * @param  list<int>  $procurementIds
     * @return list<int> Document IDs newly marked as `deduplicated_sibling`
     */
    public function deduplicatePreparedForProcurements(array $procurementIds): array
    {
        if (! $this->isEnabled()) {
            return [];
        }

        $ids = array_values(array_unique(array_filter($procurementIds, static fn (int $id): bool => $id > 0)));
        sort($ids, SORT_NUMERIC);
        if ($ids === []) {
            return [];
        }

        $transactions = $this->transactions ?? app(ProcessTransaction::class);
        $intents = $this->intents ?? app(IntentRepository::class);
        $deduplicated = [];

        foreach ($ids as $procurementId) {
            $marked = $transactions->run(function () use ($procurementId, $intents): array {
                return $this->deduplicatePreparedProcurementLocked($procurementId, $intents);
            });
            foreach ($marked as $docId) {
                $deduplicated[] = $docId;
            }
        }

        return $deduplicated;
    }

    /**
     * Barrier 2 (Post-Extraction): Semantic deduplication across different files within a procurement.
     *
     * Serialized via procurement-level `pg_advisory_xact_lock`, excludes superseded/shadow analyses
     * per primary-selection rules, and recomputes `duplicate_of_estimate_id` for every active estimate
     * including singleton clusters.
     */
    public function deduplicateEstimatesForProcurementLocked(int $procurementId): int
    {
        CallerTransaction::require('Procurement estimate deduplication');
        if (! $this->isEnabled() || $procurementId < 1) {
            return 0;
        }

        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['agelto.procurement_estimate_dedup:'.$procurementId]);

        $primaryFilter = self::activePrimaryEstimateSqlFilter();
        $rows = LedgerRow::all(
            "SELECT e.id, e.document_version_id, e.analysis_run_id, e.estimate_number,
                    e.total_amount::text AS total_amount, e.currency, e.rows_extracted,
                    e.duplicate_of_estimate_id,
                    d.id AS document_id, d.title AS document_title, d.extension AS document_extension,
                    (SELECT r.meta::text FROM prc_document_representations r
                     WHERE r.document_version_id = e.document_version_id AND r.range_key = 'complete'
                     ORDER BY CASE r.kind WHEN 'structured_xml' THEN 1 WHEN 'text_grid' THEN 2 ELSE 3 END, r.id DESC LIMIT 1) AS repr_meta,
                    (SELECT count(*) FROM prc_estimate_items i WHERE i.estimate_id = e.id) AS item_count
             FROM prc_estimates e
             JOIN prc_document_versions v ON v.id = e.document_version_id
             JOIN prc_documents d ON d.id = v.document_id
             WHERE e.procurement_id = ?
               AND d.removed_at IS NULL
               AND d.current_version_id = v.id
               AND {$primaryFilter}
             ORDER BY e.id ASC
             FOR UPDATE OF e",
            [$procurementId],
        );

        if ($rows === []) {
            return 0;
        }

        /** @var array<int, array{id: int, document_id: int, estimate_number: string, total_amount: numeric-string|null, currency: string, rows: int, priority: int, current_duplicate_of: ?int}> $entries */
        $entries = [];
        foreach ($rows as $row) {
            $id = $row->int('id');
            $entries[$id] = [
                'id' => $id,
                'document_id' => $row->int('document_id'),
                'estimate_number' => self::normalizeEstimateNumber($row->nullableString('estimate_number')),
                'total_amount' => $this->normalizeDecimal($row->nullableString('total_amount')),
                'currency' => self::normalizeCurrency($row->nullableString('currency')),
                'rows' => max(0, $row->nullableInt('rows_extracted') ?? $row->int('item_count')),
                'priority' => self::formatPriority(
                    $row->nullableString('document_extension'),
                    $row->string('document_title'),
                    $row->nullableString('repr_meta'),
                ),
                'current_duplicate_of' => $row->nullableInt('duplicate_of_estimate_id'),
            ];
        }

        // Sort highest-fidelity candidates first so each duplicate matches directly against a canonical anchor.
        $orderedIds = array_keys($entries);
        usort($orderedIds, static function (int $leftId, int $rightId) use ($entries): int {
            return ($entries[$leftId]['priority'] <=> $entries[$rightId]['priority'])
                ?: ($leftId <=> $rightId);
        });

        /** @var list<int> $clusterAnchors */
        $clusterAnchors = [];
        /** @var list<non-empty-list<int>> $clusterMembers */
        $clusterMembers = [];
        /** @var array<int, array<string, true>> $fingerprints */
        $fingerprints = [];
        foreach ($orderedIds as $candidateId) {
            $matchedIndex = null;
            foreach ($clusterAnchors as $idx => $anchorId) {
                if ($entries[$candidateId]['document_id'] === $entries[$anchorId]['document_id']) {
                    continue;
                }
                if ($this->estimatesMatch($entries[$anchorId], $entries[$candidateId], $fingerprints)) {
                    $matchedIndex = $idx;
                    break;
                }
            }
            if ($matchedIndex === null) {
                $clusterAnchors[] = $candidateId;
                $clusterMembers[] = [$candidateId];
            } else {
                $clusterMembers[$matchedIndex][] = $candidateId;
            }
        }

        $updated = 0;
        foreach ($clusterAnchors as $idx => $canonicalId) {
            $members = $clusterMembers[$idx];
            if ($entries[$canonicalId]['current_duplicate_of'] !== null) {
                $updated += DB::update(
                    'UPDATE prc_estimates SET duplicate_of_estimate_id = NULL, updated_at = clock_timestamp() WHERE id = ?',
                    [$canonicalId],
                );
            }
            for ($k = 1, $m = count($members); $k < $m; $k++) {
                $dupId = $members[$k];
                if ($entries[$dupId]['current_duplicate_of'] !== $canonicalId) {
                    $updated += DB::update(
                        'UPDATE prc_estimates SET duplicate_of_estimate_id = ?, updated_at = clock_timestamp() WHERE id = ?',
                        [$canonicalId, $dupId],
                    );
                }
            }
        }

        return $updated;
    }

    /**
     * Canonical procurement totals grouped by currency (`duplicate_of_estimate_id IS NULL`),
     * excluding superseded/shadow analyses.
     *
     * @return array<string, numeric-string>
     */
    public function procurementCanonicalTotalsByCurrency(int $procurementId): array
    {
        $primaryFilter = self::activePrimaryEstimateSqlFilter();
        $rows = LedgerRow::all(
            "SELECT e.total_amount::text AS total_amount, e.currency
             FROM prc_estimates e
             JOIN prc_document_versions v ON v.id = e.document_version_id
             JOIN prc_documents d ON d.id = v.document_id
             WHERE e.procurement_id = ?
               AND e.duplicate_of_estimate_id IS NULL
               AND e.total_amount IS NOT NULL
               AND d.removed_at IS NULL
               AND d.current_version_id = v.id
               AND {$primaryFilter}",
            [$procurementId],
        );

        /** @var array<string, numeric-string> $totals */
        $totals = [];
        foreach ($rows as $row) {
            $normalized = $this->normalizeDecimal($row->nullableString('total_amount'));
            if ($normalized === null) {
                continue;
            }
            $currency = self::normalizeCurrency($row->nullableString('currency'));
            $totals[$currency] = bcadd($totals[$currency] ?? '0.00', $normalized, 2);
        }
        ksort($totals, SORT_STRING);

        return $totals;
    }

    /**
     * Scalar canonical procurement total when all active estimates share a single currency.
     * Refuses to sum mixed currencies into a single number.
     */
    public function procurementCanonicalTotal(int $procurementId): string
    {
        $totals = $this->procurementCanonicalTotalsByCurrency($procurementId);
        if ($totals === []) {
            return '0.00';
        }
        if (count($totals) > 1) {
            throw new \InvalidArgumentException(
                'Cannot sum canonical totals across mixed currencies: '.implode(', ', array_keys($totals)).'.',
            );
        }

        return reset($totals);
    }

    private static function activePrimaryEstimateSqlFilter(): string
    {
        return "NOT EXISTS (
                    SELECT 1 FROM prc_procurement_documents pd
                    WHERE pd.procurement_id = e.procurement_id
                      AND pd.document_id = d.id
                      AND pd.removed_at IS NOT NULL
                )
                AND (
                    (
                        e.analysis_run_id IS NOT NULL
                        AND v.published_analysis_run_id = e.analysis_run_id
                        AND EXISTS (
                            SELECT 1 FROM prc_analysis_runs ar
                            WHERE ar.id = e.analysis_run_id
                              AND ar.publication_status = 'published'
                        )
                    )
                    OR (
                        e.analysis_run_id IS NULL
                        AND e.analysis_id IS NOT NULL
                        AND v.published_analysis_run_id IS NULL
                        AND EXISTS (
                            SELECT 1 FROM prc_ai_analyses a
                            WHERE a.id = e.analysis_id
                              AND a.superseded_at IS NULL
                        )
                    )
                )";
    }

    private function restoreStaleSuppressionsForProcurementLocked(int $procurementId): int
    {
        CallerTransaction::require('Procurement sibling suppression validation');
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['agelto.procurement_prepared_dedup:'.$procurementId]);

        $suppressedRows = LedgerRow::all(
            'SELECT d.id, d.status, d.current_version_id, d.deduplicated_by_document_id, d.deduplication_reason
             FROM prc_documents d
             WHERE d.procurement_id = ?
               AND (d.status = ? OR d.deduplicated_by_document_id IS NOT NULL)
             ORDER BY d.id ASC
             FOR UPDATE OF d',
            [$procurementId, DocumentStatus::DeduplicatedSibling->value],
        );

        $restored = 0;
        foreach ($suppressedRows as $row) {
            $docId = $row->int('id');
            $status = $row->string('status');
            $versionId = $row->nullableInt('current_version_id');
            $canonId = $row->nullableInt('deduplicated_by_document_id');
            $reason = $row->nullableString('deduplication_reason');

            if ($status !== DocumentStatus::DeduplicatedSibling->value) {
                $restored += DB::update(
                    'UPDATE prc_documents SET deduplicated_by_document_id = NULL, deduplication_reason = NULL, updated_at = clock_timestamp() WHERE id = ?',
                    [$docId],
                );

                continue;
            }

            $valid = false;
            if ($versionId !== null && $canonId !== null && $reason !== null
                && preg_match('/^'.preg_quote(self::REASON_HIGHER_FIDELITY_SIBLING, '/').':v(\d+):by_v(\d+)$/', $reason, $match) === 1
                && (int) $match[1] === $versionId) {
                $boundCanonVersionId = (int) $match[2];
                $canon = LedgerRow::one(
                    'SELECT d.current_version_id, d.status, d.removed_at,
                            EXISTS (
                                SELECT 1 FROM prc_procurement_documents pd
                                WHERE pd.procurement_id = ? AND pd.document_id = d.id AND pd.removed_at IS NOT NULL
                            ) AS link_removed
                     FROM prc_documents d
                     WHERE d.id = ?',
                    [$procurementId, $canonId],
                );
                if ($canon !== null
                    && $canon->nullableString('removed_at') === null
                    && ! $canon->bool('link_removed')
                    && $canon->nullableInt('current_version_id') === $boundCanonVersionId
                    && $canon->string('status') === DocumentStatus::Prepared->value) {
                    $canonRepr = LedgerRow::one(
                        "SELECT r.kind, r.coverage_manifest::text AS coverage_manifest, r.meta::text AS meta_json
                         FROM prc_document_representations r
                         WHERE r.document_version_id = ? AND r.range_key = 'complete'
                           AND r.kind IN ('structured_xml', 'text_grid')
                           AND r.coverage_manifest_schema_version = 1
                         ORDER BY CASE r.kind WHEN 'structured_xml' THEN 1 ELSE 2 END, r.id DESC
                         LIMIT 1",
                        [$boundCanonVersionId],
                    );
                    if ($canonRepr !== null && $this->isCanonicalRepresentationEligible(
                        $canonRepr->string('kind'),
                        $canonRepr->string('coverage_manifest'),
                        $canonRepr->nullableString('meta_json'),
                    )) {
                        $valid = true;
                    }
                }
            }

            if (! $valid) {
                $targetStatus = $versionId !== null ? DocumentStatus::Prepared->value : DocumentStatus::Discovered->value;
                $restored += DB::update(
                    'UPDATE prc_documents
                     SET status = ?, deduplicated_by_document_id = NULL, deduplication_reason = NULL, updated_at = clock_timestamp()
                     WHERE id = ?',
                    [$targetStatus, $docId],
                );
            }
        }

        return $restored;
    }

    /**
     * @return list<int>
     */
    private function deduplicatePreparedProcurementLocked(int $procurementId, IntentRepository $intents): array
    {
        $this->restoreStaleSuppressionsForProcurementLocked($procurementId);

        $rows = LedgerRow::all(
            "SELECT d.id, d.parent_document_id, d.title, d.extension, d.current_version_id,
                    v.current_analysis_run_id,
                    r.kind AS repr_kind, r.disk AS repr_disk, r.storage_path AS repr_path,
                    r.size_bytes AS repr_size, r.coverage_manifest::text AS coverage_manifest,
                    r.meta::text AS repr_meta
             FROM prc_documents d
             JOIN prc_document_versions v ON v.id = d.current_version_id
             JOIN prc_document_representations r ON r.id = (
                 SELECT s.id FROM prc_document_representations s
                 WHERE s.document_version_id = v.id
                   AND s.range_key = 'complete'
                   AND s.kind IN ('structured_xml', 'text_grid', 'text')
                   AND s.coverage_manifest_schema_version = 1
                 ORDER BY CASE s.kind WHEN 'structured_xml' THEN 1 WHEN 'text_grid' THEN 2 ELSE 3 END, s.id DESC
                 LIMIT 1
             )
             WHERE d.procurement_id = ?
               AND d.removed_at IS NULL
               AND d.status = 'prepared'
               AND NOT EXISTS (
                   SELECT 1 FROM prc_procurement_documents pd
                   WHERE pd.procurement_id = ? AND pd.document_id = d.id AND pd.removed_at IS NOT NULL
               )
             ORDER BY d.id ASC
             FOR UPDATE OF d",
            [$procurementId, $procurementId],
        );

        if (count($rows) < 2) {
            return [];
        }

        /** @var array<string, list<array{
         *     id: int,
         *     version_id: int,
         *     title: string,
         *     ext: string,
         *     has_run: bool,
         *     priority: int,
         *     canonical_eligible: bool,
         *     repr_kind: string,
         *     repr_disk: string,
         *     repr_path: string,
         *     repr_size: int,
         *     repr_meta: ?string
         * }>> $groups
         */
        $groups = [];
        foreach ($rows as $row) {
            $stem = self::normalizeStem($row->string('title'), $row->nullableString('extension'));
            if ($stem === '') {
                continue;
            }
            $coverageJson = $row->string('coverage_manifest');
            if (! PrepareReuseService::isCoverageManifestComplete($coverageJson)) {
                continue;
            }
            $reprKind = $row->string('repr_kind');
            $reprMeta = $row->nullableString('repr_meta');
            $ext = self::resolveExtension($row->nullableString('extension'), $row->string('title'));
            $parentKey = (string) ($row->nullableInt('parent_document_id') ?? 'root');
            $groupKey = $parentKey.':'.$stem;

            $groups[$groupKey][] = [
                'id' => $row->int('id'),
                'version_id' => $row->int('current_version_id'),
                'title' => $row->string('title'),
                'ext' => $ext,
                'has_run' => $row->nullableString('current_analysis_run_id') !== null,
                'priority' => self::formatPriority($ext, $row->string('title'), $reprMeta),
                'canonical_eligible' => $this->isCanonicalRepresentationEligible($reprKind, $coverageJson, $reprMeta),
                'repr_kind' => $reprKind,
                'repr_disk' => $row->string('repr_disk'),
                'repr_path' => $row->string('repr_path'),
                'repr_size' => $row->int('repr_size'),
                'repr_meta' => $reprMeta,
            ];
        }

        $marked = [];
        foreach ($groups as $groupKey => $siblings) {
            if (count($siblings) < 2) {
                continue;
            }
            $canonicalCandidates = array_values(array_filter(
                $siblings,
                static fn (array $entry): bool => $entry['canonical_eligible'],
            ));
            if ($canonicalCandidates === []) {
                continue;
            }
            usort($canonicalCandidates, static function (array $left, array $right): int {
                return ($left['priority'] <=> $right['priority']) ?: ($left['id'] <=> $right['id']);
            });
            $best = $canonicalCandidates[0];
            $stem = substr($groupKey, (int) strpos($groupKey, ':') + 1);

            foreach ($siblings as $sibling) {
                if ($sibling['id'] === $best['id'] || $sibling['ext'] !== 'pdf' || $sibling['has_run']) {
                    continue;
                }
                if ($sibling['priority'] <= $best['priority']) {
                    continue;
                }
                if (! $this->corroboratesSiblingIdentity($stem, $best, $sibling)) {
                    continue;
                }

                $reason = self::versionBoundReason($sibling['version_id'], $best['version_id']);
                $updated = DB::update(
                    "UPDATE prc_documents
                     SET status = 'deduplicated_sibling',
                         deduplicated_by_document_id = ?,
                         deduplication_reason = ?,
                         updated_at = clock_timestamp()
                     WHERE id = ? AND status = 'prepared' AND current_version_id = ? AND deduplicated_by_document_id IS NULL",
                    [$best['id'], $reason, $sibling['id'], $sibling['version_id']],
                );

                if ($updated === 1) {
                    $intents->retirePendingLocked(
                        StageCode::Screening,
                        new SubjectKey(SubjectKind::DocumentVersion, $sibling['version_id']),
                    );
                    $marked[] = $sibling['id'];
                }
            }
        }

        return $marked;
    }

    private function isCanonicalRepresentationEligible(string $reprKind, string $coverageJson, ?string $metaJson): bool
    {
        if (! in_array($reprKind, [RepresentationKind::StructuredXml->value, RepresentationKind::TextGrid->value], true)) {
            return false;
        }
        if (! PrepareReuseService::isCoverageManifestComplete($coverageJson)) {
            return false;
        }
        if ($metaJson !== null && $metaJson !== '') {
            try {
                $decoded = json_decode($metaJson, associative: true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    return false;
                }
                $tool = $decoded['tool'] ?? null;
                $fallbackFrom = $decoded['fallback_from'] ?? null;
                if ($tool === 'libreoffice+pdftotext' || $fallbackFrom !== null) {
                    return false;
                }
                if (is_array($decoded['warnings'] ?? null) && $decoded['warnings'] !== []) {
                    return false;
                }
                if (($decoded['has_warnings'] ?? false) === true
                    || ($decoded['lost_content'] ?? false) === true
                    || ($decoded['has_lost_content'] ?? false) === true
                    || ($decoded['incomplete'] ?? false) === true
                    || ($decoded['truncated'] ?? false) === true) {
                    return false;
                }
                if (is_int($decoded['warnings_count'] ?? null) && $decoded['warnings_count'] > 0) {
                    return false;
                }
                if (is_array($decoded['unmapped'] ?? null)) {
                    foreach ($decoded['unmapped'] as $key => $count) {
                        if (is_string($key) && preg_match('/unparsable|lost|skipped|truncated|incomplete/i', $key) === 1
                            && (! is_int($count) || $count > 0)) {
                            return false;
                        }
                    }
                }
            } catch (\JsonException) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{repr_disk: string, repr_path: string, repr_size: int}  $canonical
     * @param  array{repr_disk: string, repr_path: string, repr_size: int}  $sibling
     */
    private function corroboratesSiblingIdentity(string $stem, array $canonical, array $sibling): bool
    {
        $canonHead = $this->readRepresentationHead($canonical['repr_disk'], $canonical['repr_path'], $canonical['repr_size']);
        if ($canonHead === null) {
            return false;
        }
        $siblingHead = $this->readRepresentationHead($sibling['repr_disk'], $sibling['repr_path'], $sibling['repr_size']);
        if ($siblingHead === null) {
            return false;
        }

        $canonNums = $this->extractEstimateIdentifiers($canonHead);
        $siblingNums = $this->extractEstimateIdentifiers($siblingHead);

        if ($canonNums !== [] && $siblingNums !== []) {
            return array_intersect($canonNums, $siblingNums) !== [];
        }

        if (! self::isAmbiguousStem($stem)) {
            return true;
        }

        $canonTokens = $this->extractDistinctiveContentTokens($canonHead);
        $siblingTokens = $this->extractDistinctiveContentTokens($siblingHead);

        return count(array_intersect_key($canonTokens, $siblingTokens)) >= 2;
    }

    private static function isAmbiguousStem(string $stem): bool
    {
        $tokens = preg_split('/\s+/u', trim($stem)) ?: [];
        $nonGeneric = [];
        $shortNumericCount = 0;
        foreach ($tokens as $token) {
            if ($token === '' || in_array($token, self::GENERIC_STEM_TOKENS, true)) {
                continue;
            }
            if (preg_match('/^\d{1,2}$/', $token) === 1) {
                $shortNumericCount++;

                continue;
            }
            $nonGeneric[] = $token;
        }

        // Multi-part hierarchical numeric codes (e.g. "лср 02 01 01") are identifying, unlike single ordinals ("приложение 1").
        if ($shortNumericCount >= 2) {
            return false;
        }

        if ($nonGeneric === []) {
            return true;
        }

        foreach ($nonGeneric as $token) {
            if (preg_match('/\d{3,}/', $token) === 1 || mb_strlen($token, 'UTF-8') >= 5) {
                return false;
            }
        }

        return count($nonGeneric) < 2;
    }

    private function readRepresentationHead(string $diskName, string $path, int $sizeBytes): ?string
    {
        if ($sizeBytes <= 0) {
            return null;
        }
        try {
            $stream = Storage::disk($diskName)->readStream($path);
            if (! is_resource($stream)) {
                return null;
            }
            try {
                // Один fread может вернуть меньше запрошенного даже у исправного потока.
                $expected = min(self::IDENTITY_PEEK_BYTES, $sizeBytes);
                $chunk = stream_get_contents($stream, $expected);

                return is_string($chunk) && strlen($chunk) === $expected && trim($chunk) !== '' ? $chunk : null;
            } finally {
                fclose($stream);
            }
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private function extractEstimateIdentifiers(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $ids = [];
        if (preg_match_all('/"(?:loc_num|doc_num|estimate_number|document_number)"\s*:\s*"([^"]{2,48})"/u', $text, $jsonMatches) > 0) {
            foreach ($jsonMatches[1] as $raw) {
                $norm = self::normalizeEstimateNumber($raw);
                if ($norm !== '' && preg_match('/\d/', $norm) === 1) {
                    $ids[$norm] = true;
                }
            }
        }
        if (preg_match_all('/(?:лср|смета|акт|кс-?2|кс-?3|№|no\.?)\s*(?:№|no\.?|#)?\s*([0-9][0-9a-zа-я.\/-]{1,31})/iu', $text, $textMatches) > 0) {
            foreach ($textMatches[1] as $raw) {
                $norm = self::normalizeEstimateNumber($raw);
                if ($norm !== '' && strlen($norm) >= 2) {
                    $ids[$norm] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /** @return array<string, true> */
    private function extractDistinctiveContentTokens(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lower = mb_strtolower($text, 'UTF-8');
        $rawTokens = preg_split('/[^\p{L}\p{N}-]+/u', $lower) ?: [];
        $tokens = [];
        foreach ($rawTokens as $token) {
            if (mb_strlen($token, 'UTF-8') < 4) {
                continue;
            }
            if (in_array($token, self::GENERIC_STEM_TOKENS, true) || in_array($token, ['page', 'sheet', 'record_type', 'header', 'data'], true)) {
                continue;
            }
            $tokens[$token] = true;
            if (count($tokens) >= 60) {
                break;
            }
        }

        return $tokens;
    }

    /**
     * @param  array{id: int, document_id: int, estimate_number: string, total_amount: numeric-string|null, currency: string, rows: int, priority: int, current_duplicate_of: ?int}  $a
     * @param  array{id: int, document_id: int, estimate_number: string, total_amount: numeric-string|null, currency: string, rows: int, priority: int, current_duplicate_of: ?int}  $b
     * @param  array<int, array<string, true>>  $fingerprints
     */
    private function estimatesMatch(array $a, array $b, array &$fingerprints): bool
    {
        if ($a['total_amount'] === null || $b['total_amount'] === null) {
            return false;
        }
        if ($a['currency'] !== $b['currency']) {
            return false;
        }

        $diff = bcsub($a['total_amount'], $b['total_amount'], 4);
        $absDiff = bccomp($diff, '0', 4) < 0 ? bcsub('0', $diff, 4) : $diff;
        if (bccomp($absDiff, '0.0500', 4) > 0) {
            return false;
        }

        $maxRows = max($a['rows'], $b['rows'], 1);
        $rowRatio = bcdiv((string) abs($a['rows'] - $b['rows']), (string) $maxRows, 6);
        if (bccomp($rowRatio, '0.020000', 6) > 0) {
            return false;
        }

        if ($a['estimate_number'] !== '' && $b['estimate_number'] !== '') {
            return $a['estimate_number'] === $b['estimate_number'];
        }

        if ($a['estimate_number'] !== '' || $b['estimate_number'] !== '') {
            return false;
        }

        // Fallback when both estimates have no estimate_number: require matching section/item fingerprint.
        $fpA = $fingerprints[$a['id']] ??= $this->loadFingerprint($a['id']);
        $fpB = $fingerprints[$b['id']] ??= $this->loadFingerprint($b['id']);
        if ($fpA === [] || $fpB === []) {
            return false;
        }

        $intersection = count(array_intersect_key($fpA, $fpB));
        $union = count($fpA + $fpB);

        return ($intersection / $union) >= 0.7;
    }

    /** @return array<string, true> */
    private function loadFingerprint(int $estimateId): array
    {
        $tokens = [];
        $sections = LedgerRow::all('SELECT title FROM prc_estimate_sections WHERE estimate_id = ? ORDER BY position ASC LIMIT 50', [$estimateId]);
        foreach ($sections as $section) {
            $norm = mb_strtolower(trim($section->string('title')), 'UTF-8');
            if ($norm !== '') {
                $tokens['s:'.$norm] = true;
            }
        }
        $items = LedgerRow::all('SELECT code, name FROM prc_estimate_items WHERE estimate_id = ? ORDER BY row_index ASC LIMIT 50', [$estimateId]);
        foreach ($items as $item) {
            $code = mb_strtolower(trim((string) ($item->nullableString('code') ?? '')), 'UTF-8');
            $name = mb_strtolower(trim($item->string('name')), 'UTF-8');
            if ($code !== '') {
                $tokens['c:'.$code] = true;
            } elseif ($name !== '') {
                $tokens['n:'.mb_substr($name, 0, 64, 'UTF-8')] = true;
            }
        }

        return $tokens;
    }

    /** @return numeric-string|null */
    private function normalizeDecimal(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if (! is_numeric($trimmed) || preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed) !== 1) {
            return null;
        }

        return bcadd($trimmed, '0', 4);
    }

    private static function normalizeCurrency(?string $currency): string
    {
        $trimmed = strtoupper(trim((string) ($currency ?? '')));

        return $trimmed !== '' ? $trimmed : 'UNKNOWN';
    }

    private static function resolveExtension(?string $extension, string $title): string
    {
        $ext = strtolower(trim((string) $extension));
        if ($ext !== '') {
            return ltrim($ext, '.');
        }

        return strtolower(pathinfo(trim($title), PATHINFO_EXTENSION));
    }

    private static function isScannedPdfMeta(?string $representationMetaJson): bool
    {
        if ($representationMetaJson === null || $representationMetaJson === '') {
            return false;
        }
        try {
            $decoded = json_decode($representationMetaJson, associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return false;
            }
            $ratio = $decoded['ocr_page_ratio'] ?? null;

            return (is_int($ratio) || is_float($ratio)) && (float) $ratio > self::SCANNED_PDF_OCR_RATIO_THRESHOLD;
        } catch (\JsonException) {
            return false;
        }
    }
}

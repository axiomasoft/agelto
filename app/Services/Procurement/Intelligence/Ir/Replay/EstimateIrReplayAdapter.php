<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Repositories\Procurement\Intelligence\Ir\RegionQueue;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Intelligence\Ir\Vision\RegionReview;
use App\Services\Procurement\Screening\EstimateCandidateScanner;

/**
 * Детерминированный replay-адаптер для смет и ВОР (`--scope=estimates`) поверх `document-ir/1`.
 *
 * Работает строго по уже собранным частям `grid` / `xml_tree` / `flow` / `layout`:
 * не обращается к `prc_document_blobs`, не создаёт download-задач и не вызывает LLM.
 */
final readonly class EstimateIrReplayAdapter implements IrReplayAdapter
{
    public const string SCOPE = 'estimates';

    public function scope(): string
    {
        return self::SCOPE;
    }

    public function supports(DocumentIrEnvelope $envelope, IrReplayCandidate $candidate): bool
    {
        $hints = $this->outlineKindHints($envelope);
        if (in_array('estimate', $hints, true) || in_array('vor', $hints, true)) {
            return true;
        }

        // A mixed document can contain both specifications and estimates.
        foreach ($envelope->parts as $part) {
            if (($part['kind'] ?? null) === 'flow' && is_array($part['blocks'] ?? null)) {
                $lines = array_filter(array_column($part['blocks'], 'text'), 'is_string');
                if ((new EstimateCandidateScanner)->scan(implode("\n", $lines))->valid()) {
                    return true;
                }
            }
        }

        $ext = strtolower((string) ($envelope->sourceExt ?? $candidate->extension ?? ''));
        if (in_array($ext, ['gge', 'gsfx'], true)) {
            return true;
        }

        return ($envelope->kindFlags & (DocumentIrEnvelope::KIND_GRID | DocumentIrEnvelope::KIND_XML_TREE)) !== 0;
    }

    public function replay(
        DocumentIrEnvelope $envelope,
        IrReplayCandidate $candidate,
        bool $dryRun,
    ): IrReplayOutcome {
        if ($envelope->piiState === PiiState::Unchecked) {
            return IrReplayOutcome::failed('pii_state_unchecked');
        }

        $sheets = 0;
        $rows = 0;
        $xmlParts = 0;
        $noiseParts = 0;

        foreach ($envelope->outline as $entry) {
            if (($entry['noise_hint'] ?? null) !== null) {
                $noiseParts++;
            }
        }

        foreach ($envelope->parts as $part) {
            $kind = $part['kind'] ?? null;
            if ($kind === 'grid') {
                $sheets++;
                $partRows = $part['rows'] ?? null;
                if (is_array($partRows)) {
                    $rows += count($partRows);
                }
            } elseif ($kind === 'xml_tree') {
                $xmlParts++;
            }
        }

        $review = (new LocalDocumentReview)->review($envelope);
        $pending = RegionReview::pending($envelope, $candidate->versionId, $candidate->contentSha256);

        $received = [];
        if ($pending !== []) {
            $received = app(RegionQueue::class)->accepted($candidate->versionId, hash('sha256', $envelope->toCanonicalJson()));
            if ($received !== []) {
                $pending = RegionReview::pending($envelope, $candidate->versionId, $candidate->contentSha256, $received);
            }
        }

        return IrReplayOutcome::processed([
            'received_regions' => count($received),
            'review' => $review,
            'pending_regions' => count($pending),
            'scope' => self::SCOPE,
            'dry_run' => $dryRun,
            'version_id' => $candidate->versionId,
            'sheets' => $envelope->meta['sheet_count'] ?? $sheets,
            'rows' => $rows,
            'xml_parts' => $xmlParts,
            'noise_parts' => $noiseParts,
            'builder_version' => $envelope->builderVersion,
        ]);
    }

    /**
     * @return list<string>
     */
    private function outlineKindHints(DocumentIrEnvelope $envelope): array
    {
        $hints = [];
        foreach ($envelope->outline as $entry) {
            $hint = $entry['kind_hint'] ?? null;
            if (is_string($hint) && $hint !== '') {
                $hints[] = strtolower(trim($hint));
            }
        }

        return array_values(array_unique($hints));
    }
}

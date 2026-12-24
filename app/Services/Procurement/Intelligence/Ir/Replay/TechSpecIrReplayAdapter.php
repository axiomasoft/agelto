<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Replay;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Regions\RegionRequirements;

/**
 * Детерминированный replay-адаптер для ТЗ и спецификаций (`--scope=tech_spec`) поверх `document-ir/1`.
 *
 * Проверяет готовность слепка для контракта `tech-spec-proposal/2` (02.2b/03.2):
 * очищенный `pii_state`, нешумовые секции `flow` / `layout` / `grid`, количество блоков.
 * Не обращается к `prc_document_blobs`, не создаёт download-задач и не вызывает платный ИИ.
 */
final readonly class TechSpecIrReplayAdapter implements IrReplayAdapter
{
    public const string SCOPE = 'tech_spec';

    public function scope(): string
    {
        return self::SCOPE;
    }

    public function supports(DocumentIrEnvelope $envelope, IrReplayCandidate $candidate): bool
    {
        $hints = $this->outlineKindHints($envelope);
        if (in_array('tech_spec', $hints, true) || in_array('specification', $hints, true)) {
            return true;
        }

        if (in_array('estimate', $hints, true) || in_array('vor', $hints, true) || in_array('marketplace_offer', $hints, true)) {
            return false;
        }

        return ($envelope->kindFlags & DocumentIrEnvelope::KIND_FLOW) !== 0;
    }

    public function replay(
        DocumentIrEnvelope $envelope,
        IrReplayCandidate $candidate,
        bool $dryRun,
    ): IrReplayOutcome {
        if ($envelope->piiState === PiiState::Unchecked) {
            return IrReplayOutcome::failed('pii_state_unchecked');
        }

        $sections = 0;
        $noiseParts = 0;
        $blocks = 0;

        foreach ($envelope->outline as $idx => $entry) {
            if (($entry['noise_hint'] ?? null) !== null) {
                $noiseParts++;

                continue;
            }

            $sections++;
            $part = $envelope->parts[$idx] ?? null;
            if (is_array($part) && is_array($part['blocks'] ?? null)) {
                $blocks += count($part['blocks']);
            }
        }

        $tables = RegionRequirements::inspect($envelope);

        return IrReplayOutcome::processed([
            'requirements' => array_sum(array_map(count(...), array_column($tables, 'rows'))),
            'unresolved' => array_sum(array_map(count(...), array_column($tables, 'unresolved'))),
            'scope' => self::SCOPE,
            'dry_run' => $dryRun,
            'version_id' => $candidate->versionId,
            'sections' => $sections,
            'blocks' => $blocks,
            'noise_parts' => $noiseParts,
            'builder_version' => $envelope->builderVersion,
            'pii_state' => $envelope->piiState->value,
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

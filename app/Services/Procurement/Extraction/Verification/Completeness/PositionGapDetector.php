<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Completeness;

use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;

final class PositionGapDetector
{
    private ?int $prevMajorPos = null;

    private ?string $prevRawPos = null;

    /** @return list<string> */
    public function detect(VerifiableRow $row, string $title, VerificationAccumulator $out): array
    {
        $missing = [];
        // Check source_position_number monotonicity (supports fractional 9.1, 9.2, 7.2.1).
        $parsedPos = self::parseSourcePositionNumber($row->sourcePositionNumber);
        if ($parsedPos !== null) {
            $major = $parsedPos[0];
            if ($this->prevMajorPos !== null && $major > $this->prevMajorPos + 1) {
                $missing = self::buildMissingPositionList($this->prevMajorPos, $major);
                $msg = sprintf(
                    'Разрыв нумерации позиций в «%s»: %s → %s (пропущены: %s).',
                    $title,
                    $this->prevRawPos ?? (string) $this->prevMajorPos,
                    $row->sourcePositionNumber ?? (string) $major,
                    implode(', ', $missing),
                );
                $out->record(new VerificationDiagnostic(
                    code: 'numbering_gap',
                    level: 2,
                    severity: 'warning',
                    message: $msg,
                    rowIndex: $row->rowIndex,
                    context: [
                        'previous' => $this->prevRawPos,
                        'current' => $row->sourcePositionNumber,
                        'missing' => $missing,
                    ],
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $out->addRowIssue($row->rowIndex, RowQualityReason::NumberingGap, $msg);
            }
            if ($this->prevMajorPos === null || $major >= $this->prevMajorPos) {
                $this->prevMajorPos = $major;
                $this->prevRawPos = $row->sourcePositionNumber;
            }
        }

        return $missing;
    }

    /**
     * @return non-empty-list<int>|null
     */
    private static function parseSourcePositionNumber(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $clean = trim(preg_replace('/^[№#\s]+/u', '', $raw) ?? '');
        $clean = rtrim($clean, '.');
        if ($clean === '' || preg_match('/^\d+(?:\.\d+)*$/D', $clean) !== 1) {
            return null;
        }

        return array_map(static fn (string $part): int => (int) $part, explode('.', $clean));
    }

    /**
     * @return list<string>
     */
    private static function buildMissingPositionList(int $prevMajor, int $currMajor): array
    {
        $count = $currMajor - $prevMajor - 1;
        if ($count <= 0) {
            return [];
        }
        if ($count > 50) {
            return [($prevMajor + 1).'..'.($currMajor - 1)];
        }

        return array_map(static fn (int $n): string => (string) $n, range($prevMajor + 1, $currMajor - 1));
    }
}

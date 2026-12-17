<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Completeness;

use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Services\Procurement\Extraction\Verification\Arithmetic\RoundingPolicy;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final class ChapterTotals
{
    /** @var array<int, array{sum: numeric-string, item_rows: int, priced_items: int, base_items: int}> */
    private array $chapters = [];

    /** @param  numeric-string|null  $rounded */
    public function add(int $chapter, ?string $rounded, bool $baseOnly): void
    {
        $this->chapters[$chapter] ??= ['sum' => '0.00', 'item_rows' => 0, 'priced_items' => 0, 'base_items' => 0];
        $this->chapters[$chapter]['item_rows']++;
        if ($rounded !== null) {
            $this->chapters[$chapter]['sum'] = EstimateBcMath::add($this->chapters[$chapter]['sum'], $rounded, 2);
            $this->chapters[$chapter]['priced_items']++;
        } elseif ($baseOnly) {
            $this->chapters[$chapter]['base_items']++;
        }
    }

    /**
     * @param  numeric-string  $declared
     * @param  VerifierConfig  $cfg
     */
    public function verifyRange(VerifiableRow $row, string $declared, array $cfg, VerificationAccumulator $out): bool
    {
        $range = self::chapterRange($row->name);
        if ($range === null) {
            return false;
        }

        [$first, $last] = $range;
        $sum = '0.00';
        $counts = ['item_rows' => 0, 'priced_items' => 0, 'base_items' => 0];
        foreach ($this->chapters as $number => $cost) {
            if ($number < $first || $number > $last) {
                continue;
            }
            $sum = EstimateBcMath::add($sum, $cost['sum'], 2);
            $counts['item_rows'] += $cost['item_rows'];
            $counts['priced_items'] += $cost['priced_items'];
            $counts['base_items'] += $cost['base_items'];
        }
        $total = EstimateBcMath::roundMoney($declared);
        $tol = RoundingPolicy::sectionTolerance($counts['priced_items'], $total, $cfg);
        if (! EstimateBcMath::withinTolerance($sum, $total, $tol, 2)) {
            $note = "Итог глав {$first}–{$last} равен {$total}, сумма позиций {$sum} (row_index={$row->rowIndex})";
            $out->record(new VerificationDiagnostic(
                code: 'section_subtotal_mismatch',
                level: 2,
                severity: 'error',
                message: $note,
                rowIndex: $row->rowIndex,
                expected: $sum,
                actual: $total,
                delta: EstimateBcMath::sub($total, $sum, 2),
                context: [...$counts, 'chapter_range' => $range],
            ));
            $out->anomalousRowIndexes[] = $row->rowIndex;
            $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $note);
        }

        return true;
    }

    /** @return array{int, int}|null */
    private static function chapterRange(string $label): ?array
    {
        if (preg_match('/^\s*(?:итого|всего)\s+по\s+(?:главам|гл\.)\s*(?:с\s+)?№?\s*(\d+)\s*(?:\p{Pd}|−|по)\s*№?\s*(\d+)\s*[.:]?\s*$/iu', $label, $match) !== 1) {
            return null;
        }
        $first = (int) $match[1];
        $last = (int) $match[2];

        return $first > 0 && $last >= $first ? [$first, $last] : null;
    }
}

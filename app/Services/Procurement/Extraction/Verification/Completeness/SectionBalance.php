<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Completeness;

use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Services\Procurement\Extraction\Verification\Arithmetic\RoundingPolicy;
use App\Services\Procurement\Extraction\Verification\Results\RepairTargets;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * Позиции между заголовком раздела или подраздела и его подытогом.
 *
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final class SectionBalance
{
    /** @var numeric-string */
    private string $sum = '0.00';

    private int $itemRows = 0;

    private int $baseItems = 0;

    /** @var list<int> */
    private array $pricedRows = [];

    /** @var list<int> */
    private array $pages = [];

    /** @var list<string> */
    private array $missing = [];

    public function __construct(
        public readonly string $title,
        public readonly ?int $headerRowIndex,
        private readonly int $estimateOrdinal,
        private readonly bool $subsection = false,
    ) {}

    public function includePage(?int $page): void
    {
        if ($page !== null) {
            $this->pages[] = $page;
        }
    }

    /**
     * @param  numeric-string|null  $rounded
     * @param  list<string>  $missing
     */
    public function add(VerifiableRow $row, ?string $rounded, bool $baseOnly, array $missing): void
    {
        $this->itemRows++;
        $this->includePage($row->pageNumber);
        foreach ($missing as $number) {
            $this->missing[] = $number;
        }

        if ($rounded !== null) {
            $this->sum = EstimateBcMath::add($this->sum, $rounded, EstimateBcMath::MONEY_PRECISION);
            $this->pricedRows[] = $row->rowIndex;
        } elseif ($baseOnly) {
            $this->baseItems++;
        }
    }

    public function hasItems(): bool
    {
        return $this->itemRows > 0;
    }

    public function hasPricedItems(): bool
    {
        return $this->pricedRows !== [];
    }

    /**
     * @param  numeric-string  $declared
     * @param  VerifierConfig  $cfg
     */
    public function verifySubtotal(VerifiableRow $row, string $declared, array $cfg, VerificationAccumulator $out): void
    {
        $priced = count($this->pricedRows);
        $tol = RoundingPolicy::sectionTolerance($priced, $declared, $cfg);
        if (EstimateBcMath::withinTolerance($this->sum, $declared, $tol, EstimateBcMath::MONEY_PRECISION)) {
            return;
        }

        $delta = EstimateBcMath::sub($declared, $this->sum, EstimateBcMath::MONEY_PRECISION);
        $affected = [...$this->pricedRows, $row->rowIndex];
        $out->anomalousRowIndexes = [...$out->anomalousRowIndexes, ...$affected];
        $scope = $this->subsection ? 'подраздела' : 'раздела';
        $note = "арифметика {$scope}: сумма позиций {$this->sum} ≠ subtotal {$declared} (row_index={$row->rowIndex})";
        $out->record(new VerificationDiagnostic(
            code: $this->subsection ? 'subsection_subtotal_mismatch' : 'section_subtotal_mismatch',
            level: 2,
            severity: 'error',
            message: $note,
            rowIndex: $row->rowIndex,
            expected: $this->sum,
            actual: $declared,
            delta: $delta,
            context: ['item_rows' => $this->itemRows, 'priced_items' => $priced, 'base_items' => $this->baseItems],
        ));
        foreach ($affected as $idx) {
            $out->addRowIssue($idx, RowQualityReason::ArithmeticMismatch, $note);
        }

        $out->repairTargets[] = $this->target($declared, $delta, $affected);
    }

    public function reportUnclosedGaps(VerificationAccumulator $out): void
    {
        if ($this->missing !== []) {
            $out->repairTargets[] = $this->target($this->sum, '0.00', $this->pricedRows);
        }
    }

    /** @param  list<int>  $affected */
    private function target(string $declared, string $delta, array $affected): SectionRepairTarget
    {
        [$start, $end] = RepairTargets::resolvePageBounds($this->pages);
        $header = $this->headerRowIndex ?? 'root';

        return new SectionRepairTarget(
            sectionId: $this->title,
            pageRange: RepairTargets::formatPageRange($this->pages),
            missingPositionNumbers: array_values(array_unique($this->missing)),
            declaredSubtotal: $declared,
            computedSubtotal: $this->sum,
            delta: $delta,
            anomalousRowIndexes: $affected,
            reason: 'section_gap_or_subtotal',
            estimateOrdinal: $this->estimateOrdinal,
            sectionIdentity: "estimate:{$this->estimateOrdinal}:section:{$header}:{$this->title}",
            pageStart: $start,
            pageEnd: $end,
        );
    }
}

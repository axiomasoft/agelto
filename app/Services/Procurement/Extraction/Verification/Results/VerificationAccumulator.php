<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Results;

use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\TaxRegime;

/** Состояние одной проверки, включая общую статистику НР и СП по строкам и итогам. */
final class VerificationAccumulator
{
    /** @var list<VerificationDiagnostic> */
    public array $diagnostics = [];

    /** @var list<SectionRepairTarget> */
    public array $repairTargets = [];

    /** @var list<int> */
    public array $anomalousRowIndexes = [];

    /** @var array<int, list<RowQualityReason>> */
    public array $rowReasons = [];

    /** @var array<int, list<string>> */
    public array $rowNotes = [];

    /** @var list<string> */
    public array $notes = [];

    /** @var array<string, mixed> */
    public array $metadata = [];

    /** @var array{integer: int, two_decimals: int, unrounded: int} */
    public array $nrSpHits = ['integer' => 0, 'two_decimals' => 0, 'unrounded' => 0];

    public bool $severeCompleteness = false;

    public bool $wholeRubleMode = false;

    public bool $scaleThousandDetected = false;

    public ?string $detectedNrSpRoundingMode = null;

    public ?TaxRegime $detectedTaxRegime = null;

    public ?string $resolvedGrandTotal = null;

    public ?string $computedGrandTotal = null;

    public ?string $grandTotalDelta = null;

    public ?string $nmckVariancePct = null;

    public function record(VerificationDiagnostic $diagnostic): void
    {
        $this->diagnostics[] = $diagnostic;
        $this->notes[] = $diagnostic->message;
    }

    public function addRowIssue(int $rowIndex, RowQualityReason $reason, string $note): void
    {
        $this->rowReasons[$rowIndex][] = $reason;
        $this->rowNotes[$rowIndex][] = $note;
    }
}

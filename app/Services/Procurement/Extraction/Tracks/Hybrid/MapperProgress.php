<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Extraction\HybridExcelExtractionOutcome;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;

final readonly class MapperProgress
{
    /** @param array<string,mixed> $telemetry */
    public static function escalate(
        ScreeningProgress $progress,
        string $reason,
        array $telemetry,
        ?ProcessUuid $physicalCallId = null,
        ?VerifiedReceipt $receipt = null,
    ): StagePartial {
        return new StagePartial(
            new ScreeningProgress(
                reaskOrdinal: $progress->reaskOrdinal,
                result: $progress->result,
                physicalCallId: $physicalCallId,
                receipt: $receipt,
                discovery: $progress->discovery,
                columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
                hybridExcelEscalated: true,
                hybridEscalationReason: $reason,
                consumedPurpose: TaskPurpose::ColumnMapper,
                hybridEscalationPayload: $telemetry,
            ),
            new MissingParts(['hybrid_escalated_to_llm']),
        );
    }

    public static function complete(
        ScreeningProgress $progress,
        ProcessUuid $physicalCallId,
        VerifiedReceipt $receipt,
        HybridExcelExtractionOutcome $outcome,
        string $canonicalJson,
    ): StagePartial {
        $outputHash = hash('sha256', $canonicalJson);
        $resultPayload = [
            'canonical_json' => $canonicalJson,
            'output_hash' => $outputHash,
            'physical_call_id' => $physicalCallId->value,
            'telemetry' => $outcome->telemetry,
            'column10_inspections' => $outcome->column10Inspections,
            'resource_source_locations' => $outcome->resourceSourceLocations,
            'row_diagnostics' => is_array($outcome->telemetry['row_diagnostics'] ?? null) ? $outcome->telemetry['row_diagnostics'] : [],
        ];

        return new StagePartial(
            new ScreeningProgress(
                reaskOrdinal: $progress->reaskOrdinal,
                result: $progress->result,
                physicalCallId: $physicalCallId,
                receipt: $receipt,
                discovery: $progress->discovery,
                columnMapperReaskOrdinal: $progress->columnMapperReaskOrdinal,
                hybridExcelCompleted: true,
                consumedPurpose: TaskPurpose::ColumnMapper,
                hybridOutputHash: $outputHash,
                hybridResultPayload: $resultPayload,
            ),
            new MissingParts(['hybrid_excel_publication']),
        );
    }
}

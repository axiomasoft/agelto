<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Dto\Procurement\Process\Execution\QueueName;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimatePromptPack;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Delivery\ProcessQueue;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Prompts\SubtypePromptPack;
use App\Services\Procurement\Process\Contracts\WorkQueueGroup;

final class ExtractionQueueGroup implements WorkQueueGroup
{
    public const string DEFAULT_QUEUE = ProcessQueue::Ai->value.'-'.StageCode::Extraction->value;

    public const string TECH_SPEC_QUEUE = ProcessQueue::Ai->value.'-tech-spec';

    public static function queues(): array
    {
        return [
            self::DEFAULT_QUEUE,
            ...array_map(self::queue(...), EstimatePromptPack::cases()),
            self::TECH_SPEC_QUEUE,
        ];
    }

    private static function queue(EstimatePromptPack $pack): string
    {
        return QueueName::forGroup(ProcessQueue::Ai, $pack->value)->value;
    }

    public function forWork(WorkId $id): string
    {
        $row = LedgerRow::one("SELECT r.screening_result->>'document_type' AS document_type,
                r.screening_result->>'estimate_subtype' AS subtype
            FROM prc_process_work w LEFT JOIN prc_analysis_windows a ON a.id=w.analysis_window_id
            JOIN prc_analysis_runs r ON r.id=coalesce(w.analysis_run_id, a.run_id)
            WHERE w.id=? AND w.stage='".StageCode::Extraction->value."' AND r.screening_disposition='".ScreeningDisposition::Extract->value."'", [$id->value->value]);
        $documentType = $row?->nullableString('document_type');
        if ($documentType === AiDocumentType::TechSpec->value) {
            return self::TECH_SPEC_QUEUE;
        }
        if ($documentType !== AiDocumentType::Estimate->value) {
            return self::DEFAULT_QUEUE;
        }
        $type = EstimateSubtype::tryFrom($row->nullableString('subtype') ?? '');

        return $type === null || $type === EstimateSubtype::Other
            ? self::DEFAULT_QUEUE
            : self::queue(SubtypePromptPack::resolvePack($type->value));
    }
}

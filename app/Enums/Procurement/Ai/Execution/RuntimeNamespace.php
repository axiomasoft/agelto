<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Execution;

enum RuntimeNamespace: string
{
    case LlmDocRoutingInputs = 'llm_doc_routing_inputs';
    case LlmRunExtractionContext = 'llm_run_extraction_context';
    case LlmRunColumnMapperContext = 'llm_run_column_mapper_context';
    case LlmRunGeminiInteraction = 'llm_run_gemini_interaction';
    case LlmGeminiFilePoll = 'llm_gemini_file_poll';
    case LlmWorkFailover = 'llm_work_failover';
    case LlmWorkCapacityEpoch = 'llm_work_capacity_epoch';
    case HybridExcelResult = 'hybrid_excel_result';
    case HybridExcelEscalation = 'hybrid_excel_escalation';
    case LlmRunRepairState = 'llm_run_repair_state';
    case LlmDocRepairState = 'llm_doc_repair_state';
    case LlmWorkEscalatedContext = 'llm_work_escalated_context';
    case LlmRunSecondOpinion = 'llm_run_second_opinion';
}

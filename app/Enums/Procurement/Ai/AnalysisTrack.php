<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

/**
 * Авторитетный трек маршрутизации документа после screening / ComplexityGuard.
 */
enum AnalysisTrack: string
{
    case Track1Native = 'track_1_native';
    case Track2aHybridExcel = 'track_2a_hybrid_excel';
    case Track2aSmetaRuStructured = 'track_2a_smeta_ru_structured';
    case Track2bExcelLlm = 'track_2b_excel_llm';
    case Track3Llm = 'track_3_llm';
    case NonEstimate = 'non_estimate';
}

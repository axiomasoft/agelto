<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use ControLlm\Attributes\Description;
use Spatie\LaravelData\Data;

/**
 * Шесть объективных сигналов сложности документа в ответе шага screening.
 */
final class ScreeningComplexitySignals extends Data
{
    public function __construct(
        #[Description('наличие двухуровневых цен (базисный и текущий уровень).')]
        public bool $has_two_level_pricing,
        #[Description('многострочная шапка таблицы сметы.')]
        public bool $has_multi_row_headers,
        #[Description('несколько логических смет в одном файле или на разных листах.')]
        public bool $has_multiple_estimates,
        #[Description('признаки деградировавшего OCR или нечитаемого скана.')]
        public bool $ocr_degraded,
        #[Description('требуется прямое чтение сырого PDF (vision) из-за отсутствия надёжного текстового слоя.')]
        public bool $requires_raw_pdf_vision,
        #[Description('оценка масштаба числа позиций: small/medium/large/huge.')]
        public EstimatedPositionsBucket $estimated_positions_bucket,
    ) {}
}

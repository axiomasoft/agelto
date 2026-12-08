<?php

declare(strict_types=1);

namespace App\Services\Procurement\Gold;

use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\FixtureClass;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Models\Procurement\Ai\Fixture;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Эталон скрининга берёт вердикт из Fixture::document_type для любого класса корпуса.
 * Форма — ScreeningResult; confidence=1.0 не участвует в сравнении. Summary берётся
 * из заметки или title. Classification_note у негативов — пояснение, не backend-решение.
 */
final readonly class ScreeningGoldBuilder
{
    /**
     * @return array{action: 'built'|'rejected', screening: array<string, mixed>|null, reason: string|null}
     */
    public function build(Fixture $fixture): array
    {
        try {
            $cardinality = $this->estimateCardinality($fixture);

            $payload = [
                'document_type' => $fixture->document_type->value,
                'confidence' => 1.0,
                'summary' => $fixture->notes ?? $fixture->title,
                'estimate_cardinality' => $cardinality->value,
                'tags' => [],
                'complexity_tier' => ScreeningComplexityTier::Medium->value,
                'complexity_signals' => [
                    'has_two_level_pricing' => false,
                    'has_multi_row_headers' => false,
                    'has_multiple_estimates' => $cardinality === EstimateCardinality::Multiple,
                    'ocr_degraded' => false,
                    'requires_raw_pdf_vision' => false,
                    'estimated_positions_bucket' => EstimatedPositionsBucket::Small->value,
                ],
                'estimate_subtype' => $fixture->document_type === AiDocumentType::Estimate ? EstimateSubtype::Other->value : null,
                'classification_note' => $fixture->effectiveClass() === FixtureClass::Negative ? $fixture->notes : null,
            ];

            ScreeningResult::validateAndCreate($payload);
        } catch (ValidationException $e) {
            $messages = [];

            foreach ($e->errors() as $field => $fieldMessages) {
                if (! is_array($fieldMessages)) {
                    continue;
                }

                $messages[] = "{$field}: ".implode('; ', array_filter($fieldMessages, is_string(...)));
            }

            return ['action' => 'rejected', 'screening' => null, 'reason' => 'ScreeningResult: '.implode('; ', $messages)];
        } catch (Throwable $e) {
            return ['action' => 'rejected', 'screening' => null, 'reason' => "ScreeningResult: {$e->getMessage()}"];
        }

        return ['action' => 'built', 'screening' => $payload, 'reason' => null];
    }

    private function estimateCardinality(Fixture $fixture): EstimateCardinality
    {
        if ($fixture->document_type !== AiDocumentType::Estimate) {
            return EstimateCardinality::None;
        }

        if ($fixture->owner_document_type !== AiDocumentType::Estimate) {
            return EstimateCardinality::Unknown;
        }

        $expected = $fixture->profileExpectedEstimates();
        if ($expected === null) {
            return EstimateCardinality::Unknown;
        }

        if ($expected < 1) {
            throw new RuntimeException('Fixture type_profile.expected_estimates для сметы должен быть >= 1.');
        }

        return $expected === 1 ? EstimateCardinality::Single : EstimateCardinality::Multiple;
    }
}

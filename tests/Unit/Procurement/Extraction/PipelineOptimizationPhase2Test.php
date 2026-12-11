<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Extraction;

use App\Dto\Procurement\Ai\Extraction\CarryOverContext;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Estimate\DiscrepancyTriageClass;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\Eval\EstimateBenchmarkEvaluator;
use App\Services\Procurement\Extraction\Overlay\EstimatePatchOverlayService;
use App\Services\Procurement\Extraction\Prompts\SubtypePromptPack;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Prepare\Gsfx\GsfxReader;
use App\Services\Procurement\Screening\DeterministicPreScreener;
use App\Services\Procurement\Screening\ScreeningPolicy;
use InvalidArgumentException;
use Tests\TestCase;

final class PipelineOptimizationPhase2Test extends TestCase
{
    public function test_gsfx_summary_estimate_preserves_position_totals_obosn_and_skips_blank_chapters(): void
    {
        $props = implode("\r\n", [
            'DocType=sdtConsCalc',
            'Attribs.ObjName=Газоснабжение п. Путь Октября',
            'Total=66764080',
            'GSmetaVersion=14.2.4.49098',
        ]);
        $xml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<Document>
  <Chapters>
    <Chapter Caption="Глава 1. Подготовка территории">
      <Summary Caption="Итого по главе 1" />
    </Chapter>
    <Chapter Caption="Глава 2. Основные объекты">
      <Position Number="1" Obosn="02-01-01" Caption="Газоснабжение">
        <Total Total="42801730" Sroy="42700390" Mont="101340" />
      </Position>
      <Position Number="2" Obosn="02-01-02" Caption="Земляные работы">
        <Total Total="2250710" Sroy="2250710" />
      </Position>
      <Total Total="45052440" />
      <Summary Caption="Итого по главам 1-2" Total="45052440" />
    </Chapter>
    <Chapter />
    <Chapter />
    <Chapter Caption="Глава 15. НДС">
      <Position Number="9" Caption="НДС, 20%">
        <Total Total="11127340" />
      </Position>
      <Summary Caption="Всего по сводному сметному расчету" Total="66764080" />
    </Chapter>
  </Chapters>
</Document>
XML;

        $doc = (new GsfxReader)->parse($props, $xml);
        $track = app(NativeEstimateTrack::class);
        $attached = $track->mapToAttachedResult('gsfx-reader', json_encode($doc->toArray(), JSON_THROW_ON_ERROR), [], 'ССР.gsfx');

        self::assertCount(1, $attached['estimates']);
        $est = $attached['estimates'][0];
        self::assertSame('summary_estimate', $est['passport']['estimate_type'] ?? null);
        self::assertSame('summary_estimate_3_01', $est['passport']['form_variant'] ?? null);
        self::assertSame('66764080.00', $est['total_amount'] ?? null);

        $headers = array_values(array_filter($est['rows'], static fn (array $r): bool => $r['row_type'] === 'section_header'));
        $items = array_values(array_filter($est['rows'], static fn (array $r): bool => $r['row_type'] === 'item'));
        // 3 named chapters preserved; 2 empty unnamed <Chapter /> nodes skipped.
        self::assertCount(3, $headers);
        self::assertCount(3, $items);
        self::assertSame('02-01-01', $items[0]['code'] ?? null);
        self::assertSame('42801730.00', $items[0]['total_price_curr'] ?? null);
        self::assertSame('02-01-02', $items[1]['code'] ?? null);
        self::assertSame('2250710.00', $items[1]['total_price_curr'] ?? null);
        self::assertSame('11127340.00', $items[2]['total_price_curr'] ?? null);
        // Chapter totals + cumulative summaries preserved in totals[].
        self::assertGreaterThanOrEqual(3, count($est['totals']));
    }

    public function test_deterministic_pre_screener_enforces_recall_guardrail(): void
    {
        $screener = new DeterministicPreScreener;

        $protocol = $screener->evaluate('Протокол_итогов.pdf', 'Протокол подведения итогов электронного аукциона № 123');
        self::assertTrue($protocol['skip_llm']);
        self::assertSame(AiDocumentType::Protocol, $protocol['document_type']);

        $vor = $screener->evaluate('Приложение_3.xlsx', 'Ведомость объемов работ QuantityTakeoff-3_01 без цен');
        self::assertFalse($vor['skip_llm']);
        self::assertSame('estimate_guardrail_hit', $vor['reason']);

        $scan = $screener->evaluate('Протокол_скан.pdf', 'Протокол подведения итогов', isLikelyScan: true);
        self::assertFalse($scan['skip_llm']);
    }

    public function test_structural_estimate_fingerprint_matches_renamed_pdf_siblings(): void
    {
        $fpExcel = ProcurementSiblingDeduplicator::structuralEstimateFingerprint('1 234 567,89', ['ФЕР01-01-001-01', 'ГЭСН 08-02-001', 'ТЦ_123'], 42);
        $fpPdf = ProcurementSiblingDeduplicator::structuralEstimateFingerprint('1234568.10', ['фер 010100101', 'гэсн0802001', 'тц123'], 42);

        self::assertNotNull($fpExcel);
        self::assertSame($fpExcel, $fpPdf);
    }

    public function test_screening_policy_supports_configurable_tech_spec_analyzer(): void
    {
        $policy = new ScreeningPolicy;
        $snapshot = new ScreeningPolicySnapshot(confidenceLow: 0.4, confidenceHigh: 0.75, ignoredByRule: false);
        $screening = ScreeningOutputV2::from([
            'document_type' => 'tech_spec',
            'confidence' => 0.95,
            'summary' => 'Техническое задание на ремонт кровли',
            'tags' => ['тз'],
            'classification_note' => 'ТЗ',
            'estimate_cardinality' => 'none',
            'estimate_subtype' => null,
            'is_estimate_candidate' => false,
            'detected_signals' => [],
            'complexity_tier' => 'low',
            'complexity_signals' => [
                'has_two_level_pricing' => false,
                'has_multi_row_headers' => false,
                'has_multiple_estimates' => false,
                'ocr_degraded' => false,
                'requires_raw_pdf_vision' => false,
                'estimated_positions_bucket' => 'small',
            ],
        ]);

        config()->set('ai.tech_spec_extraction_enabled', false);
        self::assertSame(ScreeningDisposition::Retain, $policy->decide($screening, $snapshot)->disposition);

        config()->set('ai.tech_spec_extraction_enabled', true);
        self::assertSame(ScreeningDisposition::Extract, $policy->decide($screening, $snapshot)->disposition);
    }

    public function test_reask_policy_v2_triages_rounding_and_digital_author_errors_at_zero_cost(): void
    {
        $policy = new ReaskPolicy;

        $roundingResult = new VerificationResult(
            status: EstimateValidationStatus::ArithmeticDiscrepancyFlagged,
            diagnostics: [],
            repairTargets: [new SectionRepairTarget(
                sectionId: 'Раздел 1',
                pageRange: null,
                missingPositionNumbers: [],
                declaredSubtotal: '1000.00',
                computedSubtotal: '1000.03',
                delta: '0.03',
                estimateOrdinal: 1,
                sectionIdentity: 'estimate:1:Раздел 1',
            )],
        );
        self::assertSame(DiscrepancyTriageClass::RoundingDrift, $policy->triage($roundingResult));

        $digitalAuthorResult = new VerificationResult(
            status: EstimateValidationStatus::ArithmeticDiscrepancyFlagged,
            diagnostics: [],
            repairTargets: [new SectionRepairTarget(
                sectionId: 'Раздел 1',
                pageRange: null,
                missingPositionNumbers: [],
                declaredSubtotal: '1000.00',
                computedSubtotal: '1250.00',
                delta: '250.00',
                estimateOrdinal: 1,
                sectionIdentity: 'estimate:1:Раздел 1',
            )],
        );
        self::assertSame(DiscrepancyTriageClass::ProbableAuthorError, $policy->triage($digitalAuthorResult, ocrPageRatio: 0.0));
        self::assertSame(DiscrepancyTriageClass::LikelyExtractionError, $policy->triage($digitalAuthorResult, ocrPageRatio: 0.9));
    }

    public function test_rfc_6902_overlay_applies_atomically_without_mutating_raw_layer(): void
    {
        $overlay = new EstimatePatchOverlayService;
        $raw = [
            'total_amount' => '13450.00',
            'rows' => [
                ['row_index' => 1, 'total_price_curr' => '13450.00'],
            ],
        ];

        $curated = $overlay->apply($raw, [
            ['op' => 'test', 'path' => '/rows/0/total_price_curr', 'value' => '13450.00'],
            ['op' => 'replace', 'path' => '/rows/0/total_price_curr', 'value' => '18450.00'],
            ['op' => 'replace', 'path' => '/total_amount', 'value' => '18450.00'],
        ]);

        // Layer 1 remains immutable.
        self::assertSame('13450.00', $raw['total_amount']);
        self::assertSame('18450.00', $curated['total_amount']);

        $this->expectException(InvalidArgumentException::class);
        $overlay->apply($raw, [
            ['op' => 'test', 'path' => '/rows/0/total_price_curr', 'value' => '99999.00'],
            ['op' => 'replace', 'path' => '/rows/0/total_price_curr', 'value' => '1.00'],
        ]);
    }

    public function test_subtype_packs_carry_over_and_benchmark_evaluator(): void
    {
        self::assertStringContainsString('Прил. 3', SubtypePromptPack::forSubtype('lsr_rim'));
        self::assertStringContainsString('QuantityTakeoff-3_01', SubtypePromptPack::forSubtype('vor'));
        self::assertCount(6, SubtypePromptPack::availablePacks());

        $carry = new CarryOverContext(activeSection: 'Раздел 3', columnsHint: ['№', 'Шифр'], previousLastPositionNumber: '47');
        self::assertStringContainsString('"prev_last_pos":"47"', $carry->toCompactJson());

        $eval = (new EstimateBenchmarkEvaluator)->compare(
            reference: ['rows_count' => 2, 'total_amount' => '300.00', 'item_totals' => ['100.00', '200.00']],
            candidate: ['rows_count' => 2, 'total_amount' => '300.01', 'item_totals' => ['200.00', '100.00'], 'total_tokens' => 4000, 'validation_status' => 'valid'],
        );
        self::assertSame(1.0, $eval['row_recall']);
        self::assertSame(1.0, $eval['numeric_exact_match_rate']);
        self::assertTrue($eval['grand_total_match']);
        self::assertSame(2000.0, $eval['tokens_per_row']);
    }
}

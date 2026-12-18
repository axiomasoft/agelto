<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Models\Procurement\Ai\EvalRun;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Screening\ScreeningEvalMetrics;
use Illuminate\Support\Facades\Storage;

/**
 * ветка `estimate:eval:run --task=screening` прогоняет `ScreeningProcessor`
 * по `prc_ai_dataset_examples(task=screening)` и сравнивает `document_type`
 * предсказания с `gold.document_type` через `ScreeningEvalMetrics`, независимый от extraction
 * `EvalMetrics` (§8.4).
 */
function screeningEvalFixturePath(): string
{
    return resource_path('corpus/estimates/samples/EST-PDF-PAGES-001.pdf');
}

function seedScreeningEvalDocumentVersion(Document $document): DocumentVersion
{
    $content = file_get_contents(screeningEvalFixturePath());
    $hash = hash('sha256', $content);
    $storagePath = "documents/{$hash}";

    Storage::disk('s3')->put($storagePath, $content);

    return DocumentVersion::factory()->create([
        'document_id' => $document->id,
        'content_hash' => $hash,
        'size_bytes' => strlen($content),
        'filename' => 'screening-fixture.pdf',
        'extension' => 'pdf',
        'mime' => 'application/pdf',
        'storage_path' => $storagePath,
        'downloaded_at' => now(),
    ]);
}

test('негатив, правильно классифицированный → accuracy 1.0 и FP 0', function (): void {
    $metrics = new ScreeningEvalMetrics;
    $prediction = ScreeningResult::from([
        'document_type' => 'unknown', 'confidence' => 0.95, 'summary' => 'fixture',
        'estimate_cardinality' => 'none', 'tags' => [],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false, 'has_multi_row_headers' => false, 'has_multiple_estimates' => false,
            'ocr_degraded' => false, 'requires_raw_pdf_vision' => false, 'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => null, 'classification_note' => null]);
    $result = $metrics->aggregate([$metrics->compare(['document_type' => 'unknown'], $prediction)]);
    expect($result['accuracy'])->toBe(1.0)
        ->and($result['false_positive_rate'])->toBe(0.0)
        ->and($result['false_negative_rate'])->toBe(null);
});

test('негатив, помеченный estimate → FP 1.0 и запись в перечне расхождений с кодом эталона', function (): void {
    $metrics = new ScreeningEvalMetrics;
    $prediction = ScreeningResult::from([
        'document_type' => 'estimate', 'confidence' => 0.95, 'summary' => 'fixture',
        'estimate_cardinality' => 'single', 'tags' => [],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false, 'has_multi_row_headers' => false, 'has_multiple_estimates' => false,
            'ocr_degraded' => false, 'requires_raw_pdf_vision' => false, 'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => 'lsr_bim', 'classification_note' => null]);
    $result = $metrics->aggregate([$metrics->compare(['document_type' => 'unknown'], $prediction)]);
    expect($result['accuracy'])->toBe(0.0)
        ->and($result['false_positive_rate'])->toBe(1.0)
        ->and($result['false_negative_rate'])->toBe(null);
});

test('смета, помеченная contract_draft → FN учтён', function (): void {
    $metrics = new ScreeningEvalMetrics;
    $prediction = ScreeningResult::from([
        'document_type' => 'contract_draft', 'confidence' => 0.95, 'summary' => 'fixture',
        'estimate_cardinality' => 'none', 'tags' => [],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false, 'has_multi_row_headers' => false, 'has_multiple_estimates' => false,
            'ocr_degraded' => false, 'requires_raw_pdf_vision' => false, 'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => null, 'classification_note' => null]);
    $result = $metrics->aggregate([$metrics->compare(['document_type' => 'estimate'], $prediction)]);
    expect($result['accuracy'])->toBe(0.0)
        ->and($result['false_positive_rate'])->toBe(null)
        ->and($result['false_negative_rate'])->toBe(1.0);
});

test('пустой датасет task=screening → insufficient_data без вызовов и код выхода 1', function () {
    $this->artisan('estimate:eval:run', ['--task' => 'screening'])->assertExitCode(1);

    expect(EvalRun::query()->count())->toBe(1)
        ->and(EvalRun::query()->firstOrFail()->ci_status)->toBe('insufficient_data')
        ->and(EvalResult::query()->count())->toBe(0);
});

test('--dry-run → ноль вызовов, статус dry_run и код выхода 1', function () {
    DatasetExample::factory()->create(['task' => 'screening']);

    $this->artisan('estimate:eval:run', ['--task' => 'screening', '--dry-run' => true])->assertExitCode(1);

    expect(EvalRun::query()->count())->toBe(1)
        ->and(EvalRun::query()->firstOrFail()->provider)->toBe('dry-run')
        ->and(EvalRun::query()->firstOrFail()->ci_status)->toBe('dry_run')
        ->and(EvalResult::query()->count())->toBe(0)
        ->and(Analysis::query()->count())->toBe(0);
});

test('extraction-ветка с пустым датасетом закрывается fail-closed (insufficient_data, код 1)', function () {
    $this->artisan('estimate:eval:run', ['--task' => 'extraction'])->assertExitCode(1);

    expect(EvalRun::query()->count())->toBe(1)
        ->and(EvalRun::query()->firstOrFail()->ci_status)->toBe('insufficient_data');
});

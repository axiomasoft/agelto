<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\PromptSuggestionKind;
use App\Enums\Procurement\Ai\PromptSuggestionStatus;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Ai\PromptSuggestion;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\PromptSuggestionStoreRepository;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * `PromptCritic` (`estimate:prompts:suggest`): дешёвый критик читает diff-отчёт и текущую
 * композицию промта шага, предлагает патч/hint и кладёт `pending` в очередь.
 */
function promptSuggestGoldDir(): string
{
    $folder = sys_get_temp_dir().'/prompt-suggest-'.Str::uuid();
    File::ensureDirectoryExists($folder);
    config(['ai.fixtures.gold_dir' => $folder]);

    return $folder;
}

beforeEach(function (): void {
    app(PromptSeeder::class)->run();
});

test('битое значение document_type отвергается границей записи предложений', function (): void {
    $store = app(PromptSuggestionStoreRepository::class);

    expect(fn () => $store->create([
        'uuid' => (string) Str::uuid7(),
        'kind' => PromptSuggestionKind::PromptPatch->value,
        'status' => PromptSuggestionStatus::Pending->value,
        'prompt_key' => EstimatePromptStep::ExtractionRows->value,
        'prompt_step' => EstimatePromptStep::ExtractionRows->value,
        'base_version' => 1,
        'proposed_content' => 'patch body',
        'document_type' => 'not-a-real-type',
        'analysis_step' => AnalysisStep::Extraction->value,
        'rationale' => 'invalid document type boundary check',
        'evidence' => ['rows[0]'],
    ]))->toThrow(InvalidArgumentException::class)
        ->and(PromptSuggestion::query()->count())->toBe(0);
});

test('битое значение analysis_step отвергается БД', function (): void {
    expect(fn () => AnalysisStep::from('not-a-real-step'))->toThrow(ValueError::class)
        ->and(fn () => PromptSuggestion::factory()->create(['analysis_step' => 'not-a-real-step']))->toThrow(ValueError::class);
});

test('--dry-run показывает вход критика и не делает ни одного вызова', function (): void {
    Storage::fake(config('ai.fixtures.disk'));
    Storage::fake(config('documents.disk'));
    $goldDir = promptSuggestGoldDir();

    $fixture = Fixture::factory()->create(['code' => 'EST-XLSX-SUGGEST-001', 'sha256' => hash('sha256', 'contenido-suggest')]);
    file_put_contents("{$goldDir}/EST-XLSX-SUGGEST-001.gold.json", json_encode(['estimates' => []], JSON_THROW_ON_ERROR));

    $document = Document::factory()->create(['procurement_id' => null, 'external_id' => 'fixture:EST-XLSX-SUGGEST-001']);
    $fixture->update(['document_id' => $document->id]);
    $version = DocumentVersion::factory()->create(['document_id' => $document->id, 'content_hash' => $fixture->sha256]);
    Analysis::factory()->create([
        'document_version_id' => $version->id,
        'step' => AnalysisStep::Extraction,
        'document_type' => 'estimate',
        'result' => ['estimates' => []],
    ]);

    $this->artisan('estimate:prompts:suggest', [
        '--code' => ['EST-XLSX-SUGGEST-001'],
        '--step' => [EstimatePromptStep::ExtractionRows->value],
        '--dry-run' => true,
    ])
        ->expectsOutputToContain('dry-run')
        ->assertExitCode(0);

    expect(PromptSuggestion::query()->count())->toBe(0);

    File::deleteDirectory($goldDir);
});

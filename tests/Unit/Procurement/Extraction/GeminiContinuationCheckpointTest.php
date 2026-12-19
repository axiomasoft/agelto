<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Screening\ScreeningStageCodec;

test('обе стадии сохраняют формат старых gemini_continuation и текст ошибки', function (ScreeningStageCodec|ExtractionStageCodec $codec): void {
    $screening = $codec instanceof ScreeningStageCodec;
    $stage = $screening ? 'screening' : 'extraction';
    $fields = $screening
        ? ['reask_ordinal' => 0, 'result' => null, 'blocked' => null, 'discovery' => null]
        : ['progress' => null, 'depths' => (object) [], 'reasks' => (object) [], 'blocked' => null];
    $decode = static function (mixed $raw) use ($codec, $fields, $screening): ExtractionProgress|ScreeningProgress {
        $json = json_encode([...$fields, 'gemini_continuation' => $raw], JSON_THROW_ON_ERROR);
        $progress = $codec->decodeCheckpoint(new VersionedPayload($json, $screening ? 2 : 1));
        assert($progress instanceof ExtractionProgress || $progress instanceof ScreeningProgress);

        return $progress;
    };

    $legacy = ['account' => 'a', 'model' => 'm', 'interaction_id' => 'i', 'document_bearing' => false, 'scope' => 's'];
    $expected = ['account' => 'a', 'model' => 'm', 'predecessor_id' => null, 'interaction_id' => 'i', 'document_bearing' => false, 'scope' => 's'];
    $nullable = $expected + ['catalog_account_id' => null, 'used_tokens' => null];
    $full = [...$expected, 'predecessor_id' => 'p', 'document_bearing' => true, 'catalog_account_id' => 'c', 'used_tokens' => 0];

    expect($decode($legacy + ['extra' => 1])->geminiContinuation)->toBe($expected)
        ->and($decode($nullable)->geminiContinuation)->toBe($nullable)
        ->and($decode($full)->geminiContinuation)->toBe($full);

    foreach ([null, ['interaction_id' => ''] + $legacy, ['used_tokens' => '1'] + $legacy] as $invalid) {
        expect(fn () => $decode($invalid))->toThrow(function (InvalidArgumentException $error) use ($stage): void {
            expect($error->getMessage())->toBe("Invalid {$stage} gemini_continuation checkpoint.")
                ->and($error->getCode())->toBe(0);
        });
    }
})->with([new ScreeningStageCodec, new ExtractionStageCodec]);

<?php

declare(strict_types=1);

use App\Exceptions\Procurement\Prepare\PreparationRecipeMismatch;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\DownloadFinalizer;
use App\Repositories\Procurement\Document\PrepareFinalizer;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\Tools\PaddleOcrFallback;
use App\Services\Procurement\Prepare\Tools\PdfPageRaster;
use App\Settings\DocumentAcquisitionSettings;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

test('сборка контейнера не читает OCR, отказ не создаёт рецепт, повтор фиксирует успешный снимок', function (): void {
    $reads = 0;
    app()->forgetInstance(DocumentAcquisitionSettings::class);
    app()->bind(DocumentAcquisitionSettings::class, static function () use (&$reads): never {
        $reads++;
        throw new RuntimeException('Cache unavailable');
    });
    $policy = app(PreparePolicy::class);
    $works = app(DocumentWorkRepository::class);
    app(DownloadFinalizer::class);
    app(PrepareFinalizer::class);
    expect($policy->durableDomain)->not->toBeEmpty()
        ->and($policy->resolvedHash())->toBeNull()
        ->and($reads)->toBe(0);
    expect(fn () => $policy->hash)->toThrow(PolicyUnavailableException::class);
    expect($policy->settingsUnavailable)->toBeTrue()
        ->and($policy->resolvedHash())->toBeNull()
        ->and($works->missingPreparationDocumentIds())->toBe([])
        ->and($reads)->toBe(3);

    $settings = (new ReflectionClass(DocumentAcquisitionSettings::class))->newInstanceWithoutConstructor();
    $settings->prepare_max_ocr_pages = 42;
    $settings->prepare_ocr_languages = 'eng';
    $settings->prepare_quality_threshold = 0.25;
    app()->instance(DocumentAcquisitionSettings::class, $settings);
    expect($policy->settingsUnavailable)->toBeFalse()
        ->and($works->resolvePreparationRecipe())->toBeTrue();
    $hash = $policy->hash;
    $settings->prepare_max_ocr_pages = 43;
    expect($policy->maxPages)->toBe(42)
        ->and($policy->languages)->toBe('eng')
        ->and($policy->qualityThreshold)->toBe(0.25)
        ->and($policy->hash)->toBe($hash)
        ->and(app(PreparePolicy::class)->hash)->not->toEqual($hash);
});

test('при первом развёртывании отсутствие настроек сохраняет значения из конфига', function (): void {
    config()->set('documents.prepare.max_ocr_pages', 52);
    app()->forgetInstance(DocumentAcquisitionSettings::class);
    app()->bind(DocumentAcquisitionSettings::class, static function (): never {
        throw MissingSettings::create(DocumentAcquisitionSettings::class, ['prepare_max_ocr_pages'], 'loading');
    });
    $policy = app(PreparePolicy::class);
    expect($policy->settingsUnavailable)->toBeFalse()
        ->and($policy->maxPages)->toBe(52)
        ->and($policy->resolvedHash())->toEqual($policy->hash);
});

test('OCR распознаёт текст по трём строкам в четырёх внутренних полосах', function (int $bands, int $lines, bool $expected): void {
    $pixels = str_repeat("\xff", 10000);
    for ($band = 2; $band < 2 + $bands; $band++) {
        for ($line = 0; $line < $lines; $line++) {
            $pixels = substr_replace($pixels, str_repeat("\0", 10), $band * 1000 + $line * 100 + 20, 10);
        }
    }

    $stream = fopen('php://temp', 'w+b');
    try {
        fwrite($stream, "P5\n100 100\n255\n".$pixels);
        rewind($stream);
        $raster = PdfPageRaster::inspect($stream, true, static function (): void {});
        expect($raster->hasBodyInk)->toBe($expected);
    } finally {
        fclose($stream);
    }
})->with([[3, 3, false], [4, 3, true], [6, 2, false]]);

test('проверка пустоты читает весь растр порциями, учитывает последний фрагмент и проверяет срок', function (): void {
    $stream = fopen('php://temp', 'w+b');
    try {
        fwrite($stream, "P5\n# comment\n1024 129\n255\n".str_repeat("\xff", 131072).str_repeat("\0", 1024));
        rewind($stream);
        $ticks = 0;
        $raster = PdfPageRaster::inspect($stream, false, static function () use (&$ticks): void {
            $ticks++;
        });
        expect($raster)->not->toBeNull()->and($raster->blankProof)->toBeNull()
            ->and($ticks)->toBeGreaterThanOrEqual(3);
        fseek($stream, 100);
        expect(PdfPageRaster::inspect($stream, false, static function (): void {}))->not->toBeNull();
        rewind($stream);
        expect(fn () => PdfPageRaster::inspect($stream, false, static function (): void {
            throw new ToolFailed('page_timeout', reason: 'page_timeout');
        }))->toThrow(ToolFailed::class, 'page_timeout');
    } finally {
        fclose($stream);
    }
});

test('локальный PaddleOCR меняет рецепт и сопоставляет только выбранные страницы', function (): void {
    $settings = (new ReflectionClass(DocumentAcquisitionSettings::class))->newInstanceWithoutConstructor();
    $settings->prepare_max_ocr_pages = 300;
    $settings->prepare_ocr_languages = 'rus+eng';
    $settings->prepare_quality_threshold = 0.1;
    app()->instance(DocumentAcquisitionSettings::class, $settings);
    $base = app(PreparePolicy::class)->hash->hex;
    config(['documents.prepare.paddle_bundle' => $digest = str_repeat('f', 64)]);
    expect(app(PreparePolicy::class)->hash->hex)->not->toBe($base);
    $format = static fn (array $pages): string => json_encode(['pages' => $pages, 'bundle' => $digest], JSON_THROW_ON_ERROR);
    $map = static fn (array $items) => PaddleOcrFallback::map($format($items), $digest, [2, 5]);
    $first = ['page' => 1, 'text' => 'Заголовок'];
    $second = ['page' => 2, 'text' => 'Итого 1000'];
    expect($map([$first, $second]))->toBe([2 => 'Заголовок', 5 => 'Итого 1000']);
    expect(fn () => PaddleOcrFallback::map($format([$first]), str_repeat('a', 64), [2]))
        ->toThrow(PreparationRecipeMismatch::class);
    expect(fn () => PaddleOcrFallback::map(json_encode(['bundle' => str_repeat('a', 64), 'pages' => []], JSON_THROW_ON_ERROR), $digest, [2, 5]))
        ->toThrow(PreparationRecipeMismatch::class);
    foreach ([[$first], [$second, $first], [$first, $first], [$first, ['page' => 2, 'text' => "[page:1]\nX"]]] as $bad) {
        expect(fn () => $map($bad))->toThrow(ToolFailed::class);
    }
});

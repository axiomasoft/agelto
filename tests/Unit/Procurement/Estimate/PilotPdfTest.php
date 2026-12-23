<?php

declare(strict_types=1);

use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\PdfPageTextReader;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;

test('поворот средней страницы PDF сохраняет рамку числа за исходной высотой и не меняет соседние страницы', function (): void {
    $workspace = PipelineTemporaryFile::createDirectory('pilot_pdf_');
    try {
        $pdf = resource_path('corpus/estimates/samples/EST-PDF-PILOT-001.pdf');
        $reader = new PdfPageTextReader(new BoundedToolProcess, app(PreparePolicy::class), $workspace, null, Monotonic::seconds() + 15);
        $texts = $reader->read($pdf, 3);
        $pages = $reader->geometry($pdf, $texts, ['native', 'native', 'native']);

        expect(array_column($pages, 'rotation'))->toBe([0, 270, 0])
            ->and(array_column($pages, 'width'))->toBe([750, 490, 750])
            ->and(array_column($pages, 'height'))->toBe([490, 750, 490])
            ->and(array_column($pages, 'unmapped'))->toBe([0, 0, 0]);

        foreach ($pages as $index => $page) {
            expect($page['words'])->toHaveCount(2);
            [$offset, $length, $x, $y] = $page['words'][1];
            expect(substr($texts[$index], $offset, $length))->toBe('37.25')
                ->and($x)->toBe($index === 1 ? 395 : 655)
                ->and($y > 490)->toBe($index === 1);
        }
    } finally {
        PipelineTemporaryFile::deleteDirectory($workspace);
    }
});

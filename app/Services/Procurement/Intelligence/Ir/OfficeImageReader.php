<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\OcrConverter;
use App\Services\Procurement\Prepare\Tools\OfficeObjects;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Support\Time\Monotonic;
use RuntimeException;
use ZipArchive;

/** Separate child inputs, addressed by the original ZIP index. No relationships or filenames are followed. */
final readonly class OfficeImageReader
{
    /** @return \Generator<int, array{status:string, sha?:string, data?:string, ext?:string}> */
    public function members(string $path, string $ext): \Generator
    {
        $inventory = OfficeObjects::inspect($path, $ext);
        if ($inventory === []) {
            return;
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Invalid Office container.');
        }
        $budget = 8388608;
        $remaining = 16;
        try {
            foreach ($inventory as [$index, $type, $size, $crc]) {
                if (! in_array($type, ['media', 'pictures'], true)) {
                    yield $index => ['status' => $type];

                    continue;
                }
                if ($index < 0 || $size < 1 || $size > $budget || $remaining-- <= 0) {
                    yield $index => ['status' => 'limit'];

                    continue;
                }
                $budget -= $size;
                $data = $zip->getFromIndex($index, $size + 1);
                if (! is_string($data) || strlen($data) !== $size || crc32($data) !== $crc) {
                    yield $index => ['status' => 'corrupt'];

                    continue;
                }
                $image = @getimagesizefromstring($data);
                if (! $image || ! in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
                    || $image[0] < 1 || $image[1] < 1 || $image[0] * $image[1] > 16000000) {
                    yield $index => ['status' => 'unsupported'];

                    continue;
                }
                yield $index => ['status' => 'image', 'sha' => hash('sha256', $data), 'data' => $data, 'ext' => $image[2] === IMAGETYPE_JPEG ? 'jpg' : 'png'];
            }
        } finally {
            $zip->close();
        }
    }

    public function prepare(string $data, string $extension, ExecutionContext $ctx, float $end): DocumentIrEnvelope
    {
        if (! in_array($extension, ['png', 'jpg'], true) || strlen($data) > 8388608 || $end <= microtime(true)) {
            throw new RuntimeException('Invalid Office image or deadline.');
        }

        return app(BoundedToolProcess::class)->inWorkspace('embedded_', static function (string $dir) use ($data, $extension, $ctx, $end): DocumentIrEnvelope {
            $path = $dir.'/image.'.$extension;
            if (file_put_contents($path, $data) !== strlen($data)) {
                throw new RuntimeException('Incomplete Office image.');
            }
            $pdf = $dir.'/image.pdf';
            // A single bitmap has no paper dimensions. Skip PDF page classification
            // and keep the searchable layer and coordinates from one OCR pass.
            app(BoundedToolProcess::class)->run([
                config()->string('ai.tools.tesseract_bin'), $path, $dir.'/image',
                '-l', app(OcrConverter::class)->languages(), '--dpi', '300', 'pdf',
            ], $dir, $ctx, Monotonic::seconds() + min(60, $end - microtime(true)), inputPath: $path);
            $read = app(PdfTextExtractor::class)->extractAnchoredPages($pdf, $dir, $ctx,
                Monotonic::seconds() + max(0, $end - microtime(true)), false, PageTextStatus::OcrText);
            $covered = count($read['pages']) === 1 && $read['pages'][0]->status === PageTextStatus::OcrText;

            return app(DocumentIrBuilder::class)->build(RepresentationKind::Text, $read['text'], $extension, meta: [
                'page_count' => $read['page_count'], 'page_geometry' => $read['page_geometry'], 'ocr_quality' => $covered ? 'ocr_high' : 'ocr_low',
            ]);
        });
    }
}

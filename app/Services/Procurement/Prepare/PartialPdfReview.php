<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Document\Storage\PartialPdfCheckpoint;
use App\Services\Procurement\Document\BlobStore;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Prepare\Tools\PdfBatchArtifact;
use App\Services\Procurement\Prepare\Tools\PdfPageGeometry;
use UnexpectedValueException;

/**
 * Внутренний просмотр после проверки прав на документ. Возвращает только
 * результат редактирования ПДн в памяти, без публикации или квитанции.
 */
final readonly class PartialPdfReview
{
    private const int MAX_BYTES = 16_777_216;

    public function __construct(
        private PartialPdfCheckpoint $checkpoints,
        private BlobStore $blobs,
        private DocumentIrBuilder $builder,
    ) {}

    public function read(int $procurementId, int $documentId, int $documentVersionId, string $workId): ?DocumentIrEnvelope
    {
        try {
            $work = new ProcessUuid($workId);
            $before = $this->checkpoints->current($procurementId, $documentId, $documentVersionId, $work);
            if ($before === null) {
                return null;
            }
            $ir = $this->assemble($before['manifest'], $work);
            $after = $this->checkpoints->current($procurementId, $documentId, $documentVersionId, $work);
            if ($ir->ocrQuality !== DocumentIrEnvelope::OCR_LOW || $after === null || $before['fingerprint'] !== $after['fingerprint']) {
                return null;
            }

            return $ir;
        } catch (\Throwable) {
            // Отсутствие доступа, повреждение и недоступное хранилище не раскрывают содержимое.
            return null;
        }
    }

    private function assemble(PrepareOcrCheckpoint $manifest, ProcessUuid $work): DocumentIrEnvelope
    {
        if ($manifest->originalPages > 4096 || count($manifest->batches) > 1024) {
            throw new UnexpectedValueException('PDF review limit exceeded.');
        }
        $remaining = self::MAX_BYTES;
        $remainingWords = PdfPageGeometry::MAX_WORDS;
        $lines = 0;
        $geometry = $bodies = $seen = [];
        foreach ($manifest->batches as $batch) {
            $artifact = $batch->artifact;
            $reservation = $artifact->reservation;
            if ($reservation->workId?->value !== $work->value || $reservation->attemptId === null || isset($seen[$reservation->id->value])
                || $artifact->sizeBytes < 1 || ($remaining -= $artifact->sizeBytes) < 0) {
                throw new UnexpectedValueException('Invalid PDF batch binding or size.');
            }
            $seen[$reservation->id->value] = true;
            $stream = fopen('php://memory', 'w+b');
            if ($stream === false) {
                throw new UnexpectedValueException('PDF review stream unavailable.');
            }
            try {
                $this->blobs->streamVerified($reservation, $artifact->hash, $artifact->sizeBytes, $stream);
                $boxes = [];
                $length = PdfBatchArtifact::extract($stream, $artifact->sizeBytes, $boxes, $remainingWords);
                $text = stream_get_contents($stream, offset: 0);
                if (! is_string($text) || strlen($text) !== $length || ($lines += substr_count($text, "\n")) > 100000) {
                    throw new UnexpectedValueException('Invalid PDF batch length.');
                }
                $bodies += self::parts($text, $batch);
                $numbers = array_column($batch->pages, 'page');
                foreach ($boxes as $box) {
                    $number = $box['page'] ?? null;
                    if (! is_int($number) || ! in_array($number, $numbers, true) || isset($geometry[$number])) {
                        throw new UnexpectedValueException('PDF geometry outside its batch.');
                    }
                    $geometry[$number] = $box;
                }
            } finally {
                fclose($stream);
            }
        }

        // Пропуски не сдвигают номера последующих страниц.
        $known = array_column($manifest->pages(), null, 'page');
        $pages = [];
        $content = '';
        for ($number = 1; $number <= $manifest->originalPages; $number++) {
            $pages[] = $known[$number] ?? new PreparePage($number, PageTextStatus::NotAttempted);
            $content .= $bodies[$number] ?? "[page:$number]\n\n";
        }

        return $this->builder->build(RepresentationKind::Text, $content, 'pdf', meta: [
            'prepare_pages' => $pages, 'page_geometry' => array_values($geometry),
            'page_count' => $manifest->originalPages, 'ocr_quality' => 'ocr_low',
            'prepare_recipe' => $manifest->recipeHash?->hex,
        ]);
    }

    /** @return array<int,string> */
    private static function parts(#[\SensitiveParameter] string $text, PreparedBatch $batch): array
    {
        if (! mb_check_encoding($text, 'UTF-8') || strpbrk($text, "\0\r\f") !== false || ! str_ends_with($text, "\n")
            || preg_match_all('/^\[page:\d+\]\h*(?:\n|$)/m', $text, $anchors, PREG_OFFSET_CAPTURE) !== count($batch->pages)
            || ($anchors[0][0][1] ?? null) !== 0) {
            throw new UnexpectedValueException('Invalid PDF page anchors.');
        }
        $parts = [];
        foreach ($batch->pages as $i => $page) {
            [$label, $start] = $anchors[0][$i] ?? throw new UnexpectedValueException('Missing PDF page anchor.');
            $end = $anchors[0][$i + 1][1] ?? strlen($text);
            if ($label !== "[page:$page->page]\n") {
                throw new UnexpectedValueException('Unexpected PDF page number.');
            }
            $part = substr($text, $start, $end - $start);
            $empty = trim(substr($part, strlen($label))) === '';
            if (($page->status === PageTextStatus::ProvedBlank && ! $empty)
                || (in_array($page->status, [PageTextStatus::NativeText, PageTextStatus::OcrText], true) && $empty)) {
                throw new UnexpectedValueException('PDF page evidence mismatch.');
            }
            $parts[$page->page] = $part;
        }

        return $parts;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Procurement\Intelligence\Ir\PrivatePreparation;
use App\Services\Procurement\Analyzers\Estimate\Eval\LocalEstimateSourcePreparer;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Prepare\DocxStructure;
use App\Services\Procurement\Prepare\NativeEstimateParser;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\LibreOfficeConverter;
use App\Services\Procurement\Prepare\Tools\OfficeObjects;
use App\Services\Procurement\Prepare\Tools\PdfPageGeometry;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Prepare\Tools\PlainTextReader;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Screening\EstimateCandidateScanner;
use App\Support\Files\MimeDetector;
use App\Support\Time\Monotonic;
use RuntimeException;

/**
 * Local preview only. Never registers uploads, creates work, publishes or calls a model.
 *
 * @phpstan-type Review array{status:string,positions:int,resources:int,signals:int,gaps:int,digest:?string}
 */
final readonly class LocalDocumentReview
{
    public const int UPLOAD_KIB = 12288;

    private const int LIMIT = 8388608;

    /** @return Review */
    public function file(string $path): array
    {
        if (str_contains($path, '://') || is_link($path) || ! is_file($path)
            || ! is_int($size = filesize($path)) || $size < 1 || $size > self::UPLOAD_KIB * 1024) {
            throw new RuntimeException('Локальный документ недоступен или превышает лимит.');
        }

        return app(BoundedToolProcess::class)->inWorkspace('review_', function (string $dir) use ($path, $size): array {
            $staged = $dir.'/input';
            if (! copy($path, $staged) || filesize($staged) !== $size) {
                throw new RuntimeException('Не удалось подготовить файл.');
            }
            $head = file_get_contents($staged, length: 65536);
            if ($head === false) {
                throw new RuntimeException('Не удалось прочесть файл.');
            }
            $ext = DocumentExtensionDetector::fromContent(MimeDetector::of($head), $head, localPath: $staged);
            if (! in_array($ext, ['xlsx', 'xls', 'pdf', 'rtf', 'doc', 'docx', 'odt', 'gsfx', 'gge', 'arps', 'xml', 'txt', 'csv'], true)) {
                throw new RuntimeException('Формат не поддерживается в локальной проверке.');
            }
            $input = $staged.'.'.$ext;
            if (! rename($staged, $input) || ! is_string($sha = hash_file('sha256', $input))) {
                throw new RuntimeException('Не удалось определить источник.');
            }
            $ctx = app(LocalEstimateSourcePreparer::class)->syntheticExecutionContext(new WorkId(ProcessUuid::random()), new ContentHash($sha));
            $end = microtime(true) + 120;
            if ($ext === 'xls' || $ext === 'xlsx') {
                $grid = app(TextGridRenderer::class)->render($input, $ext, $end, $ctx);
                if (! $grid || $grid['rows'] === 0) {
                    throw new RuntimeException('Сетка недоступна.');
                }
                $kind = RepresentationKind::TextGrid;
                $text = $grid['text'];
                $meta = ['workbook_manifest' => $grid['workbook_manifest'], 'office_objects' => OfficeObjects::inspect($input, $ext)];
            } elseif ($ext === 'txt' || $ext === 'csv') {
                $read = PlainTextReader::read($input, self::LIMIT);
                if ($read === null) {
                    throw new RuntimeException('Не удалось прочесть текст.');
                }
                $kind = RepresentationKind::Text;
                $text = $read['text'];
                $meta = $read['meta'];
            } elseif (in_array($ext, ['pdf', 'rtf', 'doc', 'docx', 'odt'], true)) {
                $tools = app(PdfPreparationTools::class);
                $deadline = Monotonic::seconds() + max(0, $end - microtime(true));
                $objects = OfficeObjects::inspect($input, $ext);
                $docx = $ext === 'docx' ? DocxStructure::read($input) : null;
                if ($ext !== 'pdf') {
                    $input = app(LibreOfficeConverter::class)->toPdf($input, $dir, $end, $ctx);
                }
                $count = $tools->pageCount($input, $dir, $ctx, $deadline);
                if ($count < 1 || $count > 16) {
                    throw new RuntimeException('Локальная проверка ограничена 16 страницами.');
                }
                $kind = RepresentationKind::Text;
                $text = '';
                $meta = ['docx_structure' => $docx, 'office_objects' => $objects, 'page_count' => $count, 'page_geometry' => [], 'ocr_quality' => 'native', 'prepare_pages' => []];
                $remainingWords = PdfPageGeometry::MAX_WORDS;
                for ($i = 0; $i < $count; $i += 4) {
                    $batch = $tools->batch($input, $dir, new PrepareRange($i, min($i + 4, $count)), $ctx, $deadline);
                    $text .= $batch->anchoredText;
                    foreach ($batch->pageGeometry as $pageGeometry) {
                        if (! is_array($pageGeometry['words'] ?? null)) {
                            throw new RuntimeException('Некорректные координаты PDF.');
                        }
                        $remainingWords -= count($pageGeometry['words']);
                    }
                    if ($remainingWords < 0 || strlen($text) > self::LIMIT) {
                        throw new RuntimeException('Превышен лимит локального разбора PDF.');
                    }
                    array_push($meta['page_geometry'], ...$batch->pageGeometry);
                    array_push($meta['prepare_pages'], ...$batch->pages);
                    if (array_any($batch->pages, static fn ($page) => $page->status === PageTextStatus::OcrText)) {
                        $meta['ocr_quality'] = 'ocr_high';
                    }
                }
            } else {
                $parsed = app(NativeEstimateParser::class)->parseLocal($input, $ext, deadlineAt: $end, execution: $ctx);
                $kind = $parsed['kind'];
                $text = $kind === RepresentationKind::StructuredXml ? $parsed['json'] : $parsed['text'];
                $meta = $parsed['meta'];
                $meta['has_attachments'] = array_any($parsed['entries'], static fn ($entry): bool => str_starts_with($entry->path, 'Attachments/'));
            }
            if (strlen($text) > self::LIMIT || microtime(true) >= $end) {
                throw new RuntimeException('Превышен лимит локального разбора.');
            }

            return $this->review((new DocumentIrBuilder)->build($kind, $text, $ext, meta: $meta), $end);
        });
    }

    /** @return Review */
    public function stored(int $versionId, string $sha): array
    {
        $current = app(CurrentDocumentIr::class);
        $ir = $current->read($versionId, $sha, requireExact: true);
        if ($ir !== null) {
            return $this->review($ir);
        }
        if (! config()->boolean('intel.ir.private_preparations') || ! ($ir = $current->read($versionId, $sha))
            || ($bytes = PrivatePreparation::forEnvelope($sha, $ir)?->read()) === null) {
            throw new RuntimeException('Нет подтверждённого слепка текущей версии.');
        }
        $result = $this->analyse($ir, $bytes, null);
        if ($current->read($versionId, $sha) != $ir) {
            throw new RuntimeException('Версия отозвана во время проверки.');
        }
        $result['status'] = 'private_review';
        $result['gaps'] = max(1, $result['gaps']);

        return $result;
    }

    /** @return Review */
    public function review(DocumentIrEnvelope $ir, ?float $deadline = null): array
    {
        $hash = $ir->meta['prepared_sha256'] ?? null;
        $text = is_string($hash) ? PreparedIrBytes::restore($ir, $hash) : null;

        return $this->analyse($ir, $text, $deadline);
    }

    /** @return Review */
    private function analyse(DocumentIrEnvelope $ir, #[\SensitiveParameter] ?string $text, ?float $deadline): array
    {
        $gaps = is_array($ir->meta['gaps'] ?? null) ? count($ir->meta['gaps']) : 1;
        $summary = ['status' => 'insufficient', 'positions' => 0, 'resources' => 0, 'signals' => 0, 'gaps' => $gaps, 'digest' => null];
        if ($text === null || strlen($text) > self::LIMIT) {
            $summary['gaps']++;

            return $summary;
        }
        $summary['status'] = 'review';
        $summary['signals'] = (new EstimateCandidateScanner)->summary($text)['regions'];
        $kind = $ir->meta['representation'] ?? null;
        if ($kind === RepresentationKind::TextGrid->value) {
            if (config()->boolean('intel.ir.region_dispatch')) {
                $tables = (new RegionEstimates)->parse($ir);
                if ($tables !== []) {
                    // Same physical coordinates and resource owners as publication.
                    // Do not append the general parser's second view of those rows.
                    foreach ($tables as $table) {
                        $summary['positions'] += count($table['rows']);
                        $summary['resources'] += count($table['resources'] ?? []);
                    }
                    $summary['digest'] = hash('sha256', json_encode($tables, JSON_THROW_ON_ERROR));

                    return $summary;
                }
            }
            $analysis = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($text, deadlineAt: $deadline ?? microtime(true) + 60, gridMerges: $ir->meta['grid_merges'] ?? null);
            $items = is_array($analysis['items'] ?? null) ? $analysis['items'] : [];
            if (($analysis['requires_header_fallback'] ?? true) !== false
                || ($analysis['row_limit_exceeded'] ?? true) !== false
                || ($analysis['unparsed_rows'] ?? null) !== 0
                || ($analysis['anomalous_ranges'] ?? null) !== []) {
                $summary['gaps']++;
            }
        } elseif (in_array($kind, [RepresentationKind::Text->value, RepresentationKind::PdfOcr->value], true)) {
            $analysis = (new FlowEstimateParser)->parse($ir);
            $items = $analysis['items'];
            $summary['gaps'] += $analysis['issues'];
        } elseif ($kind === RepresentationKind::StructuredXml->value && is_string($ir->meta['tool'] ?? null)) {
            $analysis = app(NativeEstimateTrack::class)->mapToAttachedResult($ir->meta['tool'], $text, $ir->meta);
            $items = array_filter($analysis['estimates'][0]['rows'], static fn (array $row): bool => $row['row_type'] === 'item');
        } else {
            return $summary;
        }
        $summary['positions'] = count($items);
        foreach ($items as $item) {
            if (is_array($item) && is_array($item['resources'] ?? null)) {
                $summary['resources'] += count($item['resources']);
            }
        }
        $summary['digest'] = hash('sha256', json_encode($analysis, JSON_THROW_ON_ERROR));
        if ($items !== [] && $summary['gaps'] === 0 && ! in_array($kind, [RepresentationKind::Text->value, RepresentationKind::PdfOcr->value], true)) {
            $summary['status'] = 'provisional';
        }

        return $summary;
    }
}

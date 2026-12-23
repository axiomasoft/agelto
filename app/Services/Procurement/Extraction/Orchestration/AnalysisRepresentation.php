<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\Execution\PreparedIrInput;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Settings\DocumentAcquisitionSettings;
use ControLlm\Errors\OperationDenied;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final class AnalysisRepresentation
{
    private const int DEFAULT_ARTIFACT_MAX_BYTES = 8_388_608;

    public function __construct(
        private readonly ?PreparePolicy $policy = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function text(AnalysisRunSnapshot $run, ?ExecutionContext $context = null): string
    {
        return $this->read($run, $context, false);
    }

    public function textForPlanning(AnalysisRunSnapshot $run): void
    {
        $text = $this->read($run, null, true);
        $this->source($text, $run->representationHash, $this->coverage($run), $this->inputs->extractionMetadata($run->representationId));
    }

    private function read(AnalysisRunSnapshot $run, ?ExecutionContext $context, bool $planning): string
    {
        $maxBytes = $this->maxArtifactBytes();
        $r = $this->inputs->textSource($run->representationId)
            ?? throw new OperationDenied('representation_missing');
        if ($r->int('version_id') !== $run->documentVersionId || $r->int('size_bytes') > $maxBytes || $r->string('hash') !== $run->representationHash->hex) {
            throw new OperationDenied('representation_bounds');
        }
        if (str_starts_with($run->requestedReason, PreparedIrInput::PREFIX)) {
            $text = PreparedIrInput::text($run, $planning);
            if ($text === null || strlen($text) !== $r->int('size_bytes')) {
                throw new DependencyUnavailable(Dependency::Storage);
            }

            return $text;
        }
        if ($r->bool('evicted')) {
            $restored = app(DocumentIrProof::class)->recover($run->documentVersionId, $r->string('source_hash'), $run->representationHash->hex);
            if ($restored === null || strlen($restored) !== $r->int('size_bytes')) {
                throw new DependencyUnavailable(Dependency::Storage);
            }

            return $restored;
        }
        try {
            $stream = Storage::disk($r->string('disk'))->readStream($r->string('storage_path'));
            if (! is_resource($stream)) {
                throw new DependencyUnavailable(Dependency::Storage);
            }
            try {
                $text = '';
                while (! feof($stream)) {
                    $context?->tick();
                    $chunk = fread($stream, 65536);
                    if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                        throw new DependencyUnavailable(Dependency::Storage);
                    }
                    $text .= $chunk;
                    if (strlen($text) > $maxBytes) {
                        throw new OperationDenied('representation_bounds');
                    }
                }
            } finally {
                fclose($stream);
            }
        } catch (FilesystemException $failure) {
            throw new DependencyUnavailable(Dependency::Storage, previous: $failure);
        }
        if (strlen($text) > $maxBytes || hash('sha256', $text) !== $run->representationHash->hex) {
            throw new OperationDenied('representation_hash_drift');
        }

        return $text;
    }

    public function coverage(AnalysisRunSnapshot $run): string
    {
        $row = $this->inputs->textCoverage($run->representationId);
        if ($row === null || $row->int('version') !== 1) {
            throw new OperationDenied('representation_missing');
        }

        return $row->string('coverage');
    }

    /** @return list<string> */
    public function pages(string $text): array
    {
        if (strlen($text) > $this->maxArtifactBytes() || ! mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('Invalid bounded prepared text.');
        }
        preg_match_all('/^\[page:([0-9]+)\]\r?$/m', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matches[0] === [] || count($matches[0]) > 4096 || trim(substr($text, 0, $matches[0][0][1])) !== '') {
            throw new \InvalidArgumentException('Independent page anchors required.');
        }
        $pages = [];
        foreach ($matches[0] as $i => [$marker, $offset]) {
            if (! isset($matches[1][$i]) || (int) $matches[1][$i][0] !== $i + 1) {
                throw new \InvalidArgumentException('Page anchors are ambiguous, missing or reordered.');
            }
            $start = $offset + strlen($marker);
            $end = $matches[0][$i + 1][1] ?? strlen($text);
            $pages[] = trim(substr($text, $start, $end - $start), "\r\n");
        }

        return $pages;
    }

    /** @param array<array-key,mixed>|null $metadata */
    public function source(string $text, ContentHash $hash, string $coverage, ?array $metadata = null): PageSourceManifest
    {
        if (ContentHash::of($text) != $hash) {
            throw new \InvalidArgumentException('Prepared source hash drift.');
        }
        if (strlen($text) > $this->maxArtifactBytes() || ! mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('Invalid bounded prepared text.');
        }
        $r = PayloadReader::json($coverage);
        $unit = $r->string('unit');
        $sourceUnits = $r->integer('source_units');
        if ($sourceUnits < 1 || $r->list('missing') !== []) {
            throw new \InvalidArgumentException('Complete independent preparation coverage required.');
        }
        $cursor = 0;
        foreach ($r->list('covered') as $range) {
            if (! is_array($range)
                || count($range) !== 2
                || ! array_key_exists(0, $range)
                || ! array_key_exists(1, $range)
                || $range[0] !== $cursor
                || ! is_int($range[1])
                || $range[1] <= $cursor) {
                throw new \InvalidArgumentException('Original page coverage has a gap.');
            }
            $cursor = $range[1];
        }
        if ($cursor !== $sourceUnits) {
            throw new \InvalidArgumentException('Preparation omitted original pages.');
        }

        $positions = null;
        $size = PageSourceManifest::LOGICAL_PAGE_LINES;
        if ($metadata !== null) {
            $positions = isset($metadata['position_manifest'])
                ? (PositionManifest::fromMeta($metadata, $hash->hex) ?? throw new \InvalidArgumentException('Invalid prepared position manifest.'))
                : new PositionManifest($hash->hex, 'unknown', []);
            if ($unit === 'row' && $positions->confidence !== 'unknown' && $positions->windowSpans === []) {
                $positions = PositionManifest::fromMeta(['position_manifest' => PositionManifestBuilder::preparedGrid($text, $positions)], $hash->hex)
                    ?? throw new \InvalidArgumentException('Invalid grid coordinates.');
            }
            if ($positions->confidence === 'estimated' && $positions->entries === []) {
                $positions = new PositionManifest($hash->hex, 'unknown', []);
            }
            if ($unit === 'row' && $positions->confidence === 'unknown') {
                $size = PageSourceManifest::GRID_WINDOW_LINES;
            }
        }
        if (in_array($unit, ['row', 'section'], true)) {
            $logicalPages = $unit === 'section'
                ? $this->structuredSectionPages($text)
                : $this->logicalPages($text, $size);
            $anchors = [];
            foreach ($logicalPages as $page => $content) {
                $anchors['page:'.$page] = $page;
                foreach (explode("\n", $content) as $line => $value) {
                    if (trim($value, " \t\n\r\0\x0B\x0C") !== '') {
                        $anchors['page:'.$page.':line:'.$line] = $page;
                    }
                }
            }

            return new PageSourceManifest($hash, count($logicalPages), $anchors, [], $positions, $size);
        }

        $pages = $this->pages($text);
        if ($unit !== 'page' || $sourceUnits !== count($pages)) {
            throw new \InvalidArgumentException('Complete independent preparation coverage required.');
        }
        $proof = [];
        foreach ($r->list('pages') as $entry) {
            if (! $entry instanceof \stdClass || ! is_int($entry->page ?? null) || ! is_string($entry->status ?? null)
                || isset($proof[$entry->page - 1])) {
                throw new \InvalidArgumentException('Original page proof required.');
            }
            $proof[$entry->page - 1] = $entry->status;
        }
        if (count($proof) !== count($pages)) {
            throw new \InvalidArgumentException('Missing original page proof.');
        }
        $anchors = $blank = [];
        foreach ($pages as $page => $content) {
            if (! in_array($proof[$page] ?? null, ['native_text', 'ocr_text', 'proved_blank'], true)) {
                throw new \InvalidArgumentException('Original page is not independently complete.');
            }
            $anchors['page:'.$page] = $page;
            if (trim($content, " \t\n\r\0\x0B\x0C") === '') {
                if ($proof[$page] !== 'proved_blank') {
                    throw new \InvalidArgumentException('Empty prepared page has no independent blank proof.');
                }
                $blank[] = $page;
            }
            $lines = explode("\n", $content);
            if (count($lines) >= 100000) {
                throw new \InvalidArgumentException('Source page exceeds anchor bound.');
            }
            $pageAnchors = 0;
            foreach ($lines as $line => $value) {
                if (trim($value, " \t\n\r\0\x0B\x0C") !== '') {
                    $anchors['page:'.$page.':line:'.$line] = $page;
                    $pageAnchors++;
                }
            }
            if ($pageAnchors > 4096 && ($positions === null || $positions->confidence === 'unknown')) {
                throw new \InvalidArgumentException('An indivisible source page exceeds the anchor bound.');
            }
        }

        return new PageSourceManifest($hash, count($pages), $anchors, $blank, $positions);
    }

    public function gridSlice(string $text, PageSourceManifest $source, RowRange $range): string
    {
        $owned = $source->gridAnchors($range);
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $body = [];
        for ($i = $range->start; $i < $range->end; $i++) {
            $coordinate = intdiv($i, $source->logicalPageLines) * 100000 + $i % $source->logicalPageLines;
            $anchor = PositionManifest::anchor($coordinate);
            if (isset($owned[$anchor])) {
                $body[] = "[{$anchor};row_index:{$coordinate}] ".($lines[$i] ?? throw new \InvalidArgumentException('Row outside TextGrid.'));
            }
        }

        return implode("\n", $body);
    }

    public function positionSlice(string $text, string $coverage, PageSourceManifest $source, PositionRange $range): string
    {
        $manifest = $source->positions ?? throw new \InvalidArgumentException('Missing position coordinates.');
        $pages = $this->resolvePagesForAnchoring($text, $coverage, $source->logicalPageLines);
        $owned = $source->positionAnchors($range);
        $first = $manifest->span($range->start)[0];
        $header = [];
        $section = null;
        $body = [];
        $starts = [];
        for ($id = $range->start; $id < $range->end; $id++) {
            [$from,$to] = $manifest->span($id);
            $starts[$from] = '[pos:'.($id - $range->start + 1).'] '.PositionManifest::anchor($from).'..'.PositionManifest::anchor($to);
        }
        // Контекст не содержит строк соседних позиций или их якорей. Даже
        // повторный запрос внутри одной страницы не видит уже принятые данные.
        $lastPage = max($owned);
        foreach ($pages as $page => $content) {
            if ($page > $lastPage) {
                break;
            }
            foreach (explode("\n", $content) as $line => $value) {
                $coordinate = $page * 100000 + $line;
                $anchor = PositionManifest::anchor($coordinate);
                if ($coordinate > $first && str_starts_with($value, '## SHEET:') && str_starts_with($manifest->entry($range->start)->containerKey, 'sheet:')) {
                    break 2;
                }
                if ($coordinate < $first && str_starts_with($value, '## SHEET:')) {
                    $header = [mb_substr($value, 0, 180)];
                    $section = null;
                }
                if (isset($owned[$anchor])) {
                    if (isset($starts[$coordinate])) {
                        $body[] = $starts[$coordinate];
                    }
                    $body[] = "[{$anchor};row_index:{$coordinate}] ".$value;
                } elseif ($coordinate < $first && $manifest->locate($coordinate) === null) {
                    if (preg_match('/^(?:\d+\t)?\s*(?:раздел|глава|подраздел)\b/iu', $value)) {
                        $section = "[read_only:{$anchor}] ".mb_substr($value, 0, 320);
                    } elseif (preg_match('/(?:наименование|обоснование|единица измерения|локальн.+смет|ведомость объёмов|^1\s+2\s+3\s+4)/iu', $value)) {
                        $header[] = "[read_only:{$anchor}] ".mb_substr($value, 0, 512);
                    }
                }
            }
        }

        return "[read_only]\n".implode("\n", array_slice($header, -4))."\n".$section."\n[/read_only]\n".implode("\n", $body);
    }

    public function anchored(string $text, ?PageRange $range = null, ?string $coverage = null, int $size = PageSourceManifest::LOGICAL_PAGE_LINES): string
    {
        if (strlen($text) > $this->maxArtifactBytes() || ! mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('Invalid bounded prepared text.');
        }

        $pages = $this->resolvePagesForAnchoring($text, $coverage, $size);

        $result = '';
        foreach ($pages as $page => $content) {
            if ($range !== null && ($page < $range->start || $page >= $range->end)) {
                continue;
            }
            $result .= '[page:'.$page."]\n";
            foreach (explode("\n", $content) as $line => $value) {
                $result .= '[page:'.$page.':line:'.$line.';row_index:'.($page * 100000 + $line).'] '.$value."\n";
            }
        }

        return $result;
    }

    /** @return list<string> */
    private function resolvePagesForAnchoring(string $text, ?string $coverage, int $size): array
    {
        if ($coverage !== null) {
            $unit = PayloadReader::json($coverage)->string('unit');

            return match ($unit) {
                'page' => $this->pages($text),
                'section' => $this->structuredSectionPages($text),
                'row' => $this->logicalPages($text, $size),
                default => throw new \InvalidArgumentException('Unsupported preparation coverage unit.'),
            };
        }

        if ($this->isPagedText($text)) {
            return $this->pages($text);
        }

        return $this->logicalPages($text);
    }

    private function isPagedText(string $text): bool
    {
        return preg_match('/^\[page:([0-9]+)\]\r?$/m', $text, $match, PREG_OFFSET_CAPTURE) === 1
            && $match[1][0] === '1'
            && trim(substr($text, 0, $match[0][1])) === '';
    }

    /** @return non-empty-list<string> */
    private function structuredSectionPages(string $text): array
    {
        if (trim($text) === '') {
            throw new \InvalidArgumentException('Independent page anchors required.');
        }

        $decoded = json_decode($text, true);
        if (! is_array($decoded) || $decoded === []) {
            return $this->logicalPages($text);
        }

        $lines = $this->structuredJsonLines($decoded);
        if ($lines === []) {
            return $this->logicalPages($text);
        }

        $chunks = array_chunk($lines, PageSourceManifest::LOGICAL_PAGE_LINES);
        if (count($chunks) > 4096) {
            throw new \InvalidArgumentException('Source exceeds logical page bound.');
        }

        return array_map(static fn (array $chunk): string => implode("\n", $chunk), $chunks);
    }

    /**
     * Flattens native structured estimate JSON (`gge`, `gsfx`, `arps`) into compact
     * single-line JSON records so large estimates stay bounded under the 65,536 anchor cap.
     *
     * @param  array<mixed, mixed>  $decoded
     * @return list<string>
     */
    private function structuredJsonLines(array $decoded): array
    {
        $lines = [];
        $header = [];
        $recordLists = [];

        foreach ($decoded as $key => $value) {
            if ($key === 'chapters' && is_array($value)) {
                $recordLists['chapters'] = $value;
            } elseif ($key === 'index_catalog' && is_array($value)) {
                $recordLists['index_catalog'] = $value;
            } elseif (is_array($value) && array_is_list($value) && in_array($key, ['sections', 'items', 'limited_costs', 'warnings', 'work_type_groups', 'add_zatr_glavas', 'coefficients'], true)) {
                $recordLists[$key] = $value;
            } else {
                $header[$key] = $value;
            }
        }

        if ($header !== []) {
            $lines[] = json_encode(['record_type' => 'header', 'data' => $header], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        foreach ($recordLists as $key => $entries) {
            if ($key === 'chapters') {
                $this->appendGsfxChapterLines($entries, [], $lines);

                continue;
            }
            if ($key === 'index_catalog') {
                foreach ($entries as $catalogType => $catalogItems) {
                    if (! is_array($catalogItems)) {
                        continue;
                    }
                    foreach ($catalogItems as $code => $entry) {
                        $lines[] = json_encode([
                            'record_type' => 'index',
                            'catalog' => $catalogType,
                            'code' => $code,
                            'data' => $entry,
                        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    }
                }

                continue;
            }

            $singular = rtrim((string) $key, 's');
            foreach ($entries as $index => $entry) {
                $lines[] = json_encode([
                    'record_type' => $singular,
                    'index' => $index,
                    'data' => $entry,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
        }

        if ($lines === []) {
            foreach ($decoded as $key => $entry) {
                $lines[] = json_encode([$key => $entry], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
        }

        return $lines;
    }

    /**
     * @param  array<mixed, mixed>  $chapters
     * @param  list<string>  $path
     * @param  list<string>  $lines
     */
    private function appendGsfxChapterLines(array $chapters, array $path, array &$lines): void
    {
        foreach ($chapters as $chapter) {
            if (! is_array($chapter)) {
                continue;
            }
            $caption = is_string($chapter['caption'] ?? null) ? $chapter['caption'] : '';
            $chapterPath = [...$path, $caption];
            $lines[] = json_encode([
                'record_type' => 'chapter',
                'path' => $chapterPath,
                'sys_id' => $chapter['sys_id'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            if (is_array($chapter['positions'] ?? null)) {
                foreach ($chapter['positions'] as $index => $position) {
                    $lines[] = json_encode([
                        'record_type' => 'position',
                        'chapter' => $chapterPath,
                        'index' => $index,
                        'data' => $position,
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
            }

            if (is_array($chapter['chapters'] ?? null) && $chapter['chapters'] !== []) {
                $this->appendGsfxChapterLines($chapter['chapters'], $chapterPath, $lines);
            }
        }
    }

    /** @return non-empty-list<string> */
    private function logicalPages(string $text, int $size = PageSourceManifest::LOGICAL_PAGE_LINES): array
    {
        if (trim($text) === '') {
            throw new \InvalidArgumentException('Independent page anchors required.');
        }
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $chunks = array_chunk($lines, max(1, $size));
        if (count($chunks) > 4096) {
            throw new \InvalidArgumentException('Source exceeds logical page bound.');
        }

        return array_map(static fn (array $chunk): string => implode("\n", $chunk), $chunks);
    }

    private function maxArtifactBytes(): int
    {
        try {
            return PreparedArtifactPublisher::resolveArtifactMaxBytes($this->policy ?? app(PreparePolicy::class));
        } catch (\Throwable) {
        }

        try {
            $settings = app(DocumentAcquisitionSettings::class);
            if ($settings->prepare_artifact_max_bytes > 0) {
                return $settings->prepare_artifact_max_bytes;
            }
        } catch (MissingSettings|QueryException) {
        }

        return self::DEFAULT_ARTIFACT_MAX_BYTES;
    }
}

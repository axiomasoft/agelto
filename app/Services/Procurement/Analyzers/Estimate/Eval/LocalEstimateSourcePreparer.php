<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Fixture\FixtureManifestReader;
use App\Services\Procurement\Prepare\Gsfx\GsfxReader;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Storage\FileLocationResolver;
use App\Support\Files\MimeDetector;
use App\Support\Time\Monotonic;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Разрешает локальный файл или код эталона (.pdf/.xlsx/.xls/.gsfx) и готовит
 * постранично-размеченный текст + PageSourceManifest для CLI `estimate:parse`.
 */
final readonly class LocalEstimateSourcePreparer
{
    public function __construct(
        private FixtureManifestReader $manifestReader,
        private FileLocationResolver $locations,
        private AnalysisRepresentation $representation,
        private TextGridRenderer $textGridRenderer,
        private GsfxReader $gsfxReader,
    ) {}

    /**
     * @return array{path: string, format: string, gold_path: ?string, source?: CorpusSource}|null
     */
    public function resolveSource(string $sourceArg): ?array
    {
        if (is_file($sourceArg)) {
            $realPath = realpath($sourceArg);
            if ($realPath === false) {
                return null;
            }
            $head = file_get_contents($realPath, length: 65536);
            $ext = is_string($head) ? DocumentExtensionDetector::fromContent(
                MimeDetector::of($head), $head, localPath: $realPath,
            ) : null;
            if (! in_array($ext, ['pdf', 'xlsx', 'xls', 'gsfx'], true)) {
                return null;
            }

            return ['path' => $realPath, 'format' => $ext, 'gold_path' => null];
        }

        $manifestPath = config('ai.fixtures.manifest_path');
        if (! is_string($manifestPath) || ! is_file($manifestPath)) {
            return null;
        }

        $manifest = $this->manifestReader->read($manifestPath);
        foreach ($manifest['fixtures'] as $entry) {
            if (! is_array($entry) || ($entry['code'] ?? null) !== $sourceArg) {
                continue;
            }
            $format = is_string($entry['source_format'] ?? null) ? strtolower($entry['source_format']) : '';
            if (! in_array($format, ['pdf', 'xlsx', 'xls', 'gsfx'], true)) {
                return null;
            }
            $goldPath = is_string($entry['gold_path'] ?? null) && is_file(base_path($entry['gold_path']))
                ? base_path($entry['gold_path'])
                : null;

            $sourceDir = config('ai.fixtures.source_dir');
            if (is_string($sourceDir) && is_string($entry['source_path'] ?? null)) {
                $source = CorpusSource::open(
                    $sourceDir,
                    $entry['source_path'],
                    is_int($entry['size_bytes'] ?? null) ? $entry['size_bytes'] : null,
                    is_string($entry['sha256'] ?? null) ? $entry['sha256'] : null,
                );
                if ($source !== null) {
                    return ['path' => $source->path, 'format' => $format, 'gold_path' => $goldPath, 'source' => $source];
                }
            }

            if (! is_string($entry['storage_path'] ?? null)) {
                continue;
            }

            $disk = Storage::disk($this->locations->currentFixturesDisk());
            if ($disk->exists($entry['storage_path'])) {
                $diskPath = $disk->path($entry['storage_path']);
                if (is_file($diskPath)) {
                    return ['path' => (string) realpath($diskPath), 'format' => $format, 'gold_path' => $goldPath];
                }
            }
        }

        return null;
    }

    /**
     * @return array{raw: string, anchored: string, hash: ContentHash, manifest: PageSourceManifest, coverage: RepresentationCoverage}
     */
    public function prepareDocument(string $path, string $format): array
    {
        if (in_array($format, ['xlsx', 'xls'], true)) {
            [$rawText, $coverage] = $this->prepareSpreadsheet($path, $format);
        } else {
            $rawText = match ($format) {
                'pdf' => $this->preparePdf($path),
                'gsfx' => $this->prepareGsfx($path),
                default => throw new \InvalidArgumentException("Unsupported format: {$format}"),
            };
            $coverage = $this->pageCoverage($rawText);
        }
        $hash = ContentHash::of($rawText);
        $coverageJson = $coverage->json();

        $manifest = $this->representation->source($rawText, $hash, $coverageJson);
        $anchored = $this->representation->anchored($rawText, new PageRange(0, $manifest->pageCount), coverage: $coverageJson);

        return [
            'raw' => $rawText,
            'anchored' => $anchored,
            'hash' => $hash,
            'manifest' => $manifest,
            'coverage' => $coverage,
        ];
    }

    private function preparePdf(string $path): string
    {
        $tmpDir = sys_get_temp_dir().'/agelto_parse_'.bin2hex(random_bytes(6));
        if (! mkdir($tmpDir, 0700, true) && ! is_dir($tmpDir)) {
            throw new \RuntimeException('Unable to create temporary preparation directory.');
        }

        try {
            $context = $this->syntheticExecutionContext(
                new WorkId(new ProcessUuid((string) Str::uuid())),
                ContentHash::of($path),
            );
            $deadline = Monotonic::seconds() + 180.0;
            $pdfTools = app(PdfPreparationTools::class);
            $pageCount = $pdfTools->pageCount($path, $tmpDir, $context, $deadline);
            $batch = $pdfTools->batch($path, $tmpDir, new PrepareRange(0, $pageCount), $context, $deadline);

            return $batch->anchoredText;
        } finally {
            foreach (glob($tmpDir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmpDir);
        }
    }

    private function pageCoverage(string $rawText): RepresentationCoverage
    {
        $pages = $this->representation->pages($rawText);
        $preparePages = [];
        foreach ($pages as $index => $content) {
            $preparePages[] = new PreparePage(
                page: $index + 1,
                status: trim($content) === '' ? PageTextStatus::ProvedBlank : PageTextStatus::NativeText,
            );
        }

        return new RepresentationCoverage(CoverageUnit::Page, count($pages), [new DocumentRange(0, count($pages))], [], $preparePages, 'complete');
    }

    /** @return array{string, RepresentationCoverage} */
    private function prepareSpreadsheet(string $path, string $format): array
    {
        $rendered = $this->textGridRenderer->render($path, $format);
        if (is_array($rendered) && $rendered['sheets'] > 0 && $rendered['rows'] > 0 && trim($rendered['text']) !== '') {
            $rows = $rendered['rows'];

            return [$rendered['text'], new RepresentationCoverage(CoverageUnit::Row, $rows, [new DocumentRange(0, $rows)], [])];
        }

        throw new \RuntimeException('Не удалось извлечь текстовую сетку из таблицы.');
    }

    private function prepareGsfx(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('Не удалось открыть GSFX ZIP-контейнер.');
        }

        try {
            $dataXml = $zip->getFromName('Data.xml');
            if (! is_string($dataXml) || $dataXml === '') {
                throw new \RuntimeException('В GSFX-контейнере отсутствует Data.xml.');
            }
            $properties = $zip->getFromName('Properties.txt');
            $doc = $this->gsfxReader->parse(is_string($properties) ? $properties : '', $dataXml);
        } finally {
            $zip->close();
        }

        $lines = [];
        if ($doc->passport->object_name !== null && $doc->passport->object_name !== '') {
            $lines[] = 'OBJECT: '.$doc->passport->object_name;
        }
        foreach ($doc->chapters as $chapter) {
            $lines[] = '## CHAPTER: '.$chapter->caption;
            foreach ($chapter->positions as $pos) {
                $lines[] = implode("\t", [
                    $pos->number ?? '',
                    $pos->code ?? '',
                    $pos->name,
                    $pos->unit ?? '',
                    $pos->quantity ?? '',
                    $pos->price_curr ?? $pos->price_base ?? '',
                ]);
            }
        }

        if ($lines === []) {
            $lines[] = '(empty gsfx document)';
        }

        return "[page:1]\n".implode("\n", $lines)."\n";
    }

    public function syntheticExecutionContext(WorkId $workId, ContentHash $inputHash): ExecutionContext
    {
        $clock = new class implements ProcessClock
        {
            public function dbNow(): DbInstant
            {
                return new DbInstant(new \DateTimeImmutable);
            }

            public function monotonicNs(): int
            {
                return Monotonic::nanoseconds();
            }

            public function sleep(Duration $duration): void
            {
                usleep($duration->milliseconds * 1000);
            }
        };
        $keeper = new class implements LeaseKeeper
        {
            public function heartbeat(ExecutionLease $lease): LeaseRenewal
            {
                return LeaseRenewal::renewed(new DbInstant(new \DateTimeImmutable('+360 seconds')));
            }

            public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
            {
                throw new \LogicException('Checkpoint not supported in CLI.');
            }
        };
        $lease = new ExecutionLease(
            $workId,
            new ProcessUuid((string) Str::uuid()),
            1,
            new ProcessUuid((string) Str::uuid()),
            new \DateTimeImmutable('+360 seconds'),
            1,
            $inputHash,
            0,
            null,
            StageCode::Screening,
            'cli-parse-estimate/1',
        );

        return new ExecutionContext(
            $lease,
            $keeper,
            $clock,
            Duration::seconds(240),
            Duration::seconds(360),
            new Duration(100),
            Duration::seconds(30),
            Duration::seconds(30),
        );
    }
}
